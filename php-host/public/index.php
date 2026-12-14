<?php
declare(strict_types=1);
ini_set('display_errors', '0');
// Keep all other files outside the website document root.
require '/www/server/email-private/lib.php';
ini_set('session.use_strict_mode', '1');
session_name('admissions_session');
session_set_cookie_params(['lifetime' => 0, 'path' => '/email', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax']);
session_start();
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; script-src 'sha256-e/CSDxZX2aAcnSfiL0NpjaxIHGn7DYhlUfBaQvak/RY='; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src data:; form-action 'self' https://accounts.google.com; base-uri 'none'; frame-ancestors 'none'");
$_SESSION['csrf'] ??= bin2hex(random_bytes(32));
function e(mixed $s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function home(string $view = ''): never {
    $allowed=['admissions','inbox','settings','answers','send_preview'];
    header('Location: ' . config()['base_url'] . '/' . (in_array($view,$allowed,true) ? '?view='.$view : ''), true, 303); exit;
}
function csrf(): void {
    if (!hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) throw new RuntimeException('คำขอหมดอายุ กรุณาโหลดหน้าใหม่');
}
function formToken(): string { return '<input type="hidden" name="csrf" value="' . e($_SESSION['csrf']) . '">'; }
$error = ''; $notice = $_SESSION['notice'] ?? ''; unset($_SESSION['notice']);
$authenticated = !empty($_SESSION['admin']) && time() - ($_SESSION['seen'] ?? 0) < 3600;
if ($authenticated) $_SESSION['seen'] = time();
try {
    config(); db();
    if ($authenticated && ($_SERVER['REQUEST_METHOD']??'GET')==='GET' && ($_GET['view']??'')==='categories') home('admissions');
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 6*1024*1024 || (!$_POST && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0)) throw new RuntimeException('ข้อมูลอัปโหลดเกินขนาดที่ PHP ของเว็บไซต์อนุญาต กรุณาใช้ไฟล์เล็กลงหรือกรอกข้อความแทน');
        csrf(); $action = (string)($_POST['action'] ?? '');
        if ($action === 'login') {
            $ip = hash('sha256', $_SERVER['REMOTE_ADDR'] ?? 'unknown');
            $attempt = query('SELECT * FROM login_attempts WHERE ip_hash=?', [$ip])->fetch();
            if ($attempt && (int)$attempt['started'] > time() - 900 && (int)$attempt['attempts'] >= 5) throw new RuntimeException('ลองเข้าสู่ระบบหลายครั้ง กรุณารอ 15 นาที');
            if (!password_verify((string)($_POST['password'] ?? ''), config()['admin_password_hash'])) {
                if (!$attempt || (int)$attempt['started'] < time() - 900) query('REPLACE INTO login_attempts VALUES(?,1,?)', [$ip, time()]);
                else query('UPDATE login_attempts SET attempts=attempts+1 WHERE ip_hash=?', [$ip]);
                throw new RuntimeException('รหัสผ่านไม่ถูกต้อง');
            }
            query('DELETE FROM login_attempts WHERE ip_hash=?', [$ip]);
            session_regenerate_id(true); $_SESSION['admin'] = true; $_SESSION['seen'] = time(); home();
        }
        if (!$authenticated) throw new RuntimeException('กรุณาเข้าสู่ระบบ');
        if ($action==='gemini_settings') {
            withLock(fn()=>setGeminiSettings($_POST));
            $_SESSION['notice']='บันทึก Gemini แล้ว การตั้งค่านี้มีผลกับอีเมลใหม่เท่านั้น';
            header('Location: '.config()['base_url'].'/?view=settings&section=gemini#desk-gemini',true,303); exit;
        }
        if ($action==='gemini_probe') {
            withLock(function() {
                $cfg=geminiSettings();
                if ($cfg['key']==='') throw new RuntimeException('กรุณาบันทึก API key ก่อนทดสอบ');
                try {
                    $result=geminiInterpret(geminiRequest($cfg,['subject'=>'Office hours test','body'=>'What time does the example office open?','approved_answer'=>'The example office opens at nine.']));
                    if ($result['draft']==='') throw new RuntimeException('Gemini ไม่คืนร่างทดสอบ');
                } catch(Throwable $e) { throw new RuntimeException('ทดสอบ Gemini ไม่สำเร็จ กรุณาตรวจคีย์ โมเดล หรือโควตา'); }
                put('gemini_health','ทดสอบด้วยข้อมูลสมมติสำเร็จ '.gmdate('Y-m-d H:i').' UTC');
            });
            $_SESSION['notice']='Gemini ตอบคำถามตัวอย่างได้ ไม่ได้ใช้หรือส่งอีเมลจริง';
            header('Location: '.config()['base_url'].'/?view=settings&section=gemini#desk-gemini',true,303); exit;
        }
        if ($action==='reply_category') {
            $category=withLock(fn()=>saveReplyCategory($_POST));
            $_SESSION['notice']='บันทึกหมวดแล้ว';
            header('Location: '.config()['base_url'].'/?view=admissions&category='.rawurlencode($category),true,303); exit;
        }
        if ($action==='delete_reply_category') {
            $id=is_string($_POST['category_id']??null)?$_POST['category_id']:'';
            withLock(fn()=>removeReplyCategory($id,isset($_POST['delete_confirmed'])));
            $_SESSION['notice']='ลบหมวดว่างแล้ว ไม่ได้ลบคำตอบ'; home('admissions');
        }
        if($action==='line_settings') {
            withLock(fn()=>saveNotificationConfig($_POST));
            $_SESSION['notice']='บันทึก LINE แล้ว รอ Cron ตรวจงาน ไม่ส่งอีเมลแทนคุณ';home('settings');
        }
        if ($action==='pause') { pauseAutomation(); $_SESSION['notice']='ปิดการตอบอัตโนมัติแล้ว งานที่เริ่มส่งให้ Gmail ไปแล้วอาจยังเสร็จต่อได้'; home(); }
        if ($action==='automation') {
            $requestedMode=(string)($_POST['mode']??'');
            withLock(fn()=>setAutomation($requestedMode,$requestedMode==='draft'||isset($_POST['confirmed'])));
            if (($_POST['from_inbox']??'')==='1') {
                $_SESSION['notice']='เปิดตอบอัตโนมัติแล้ว มีผลกับอีเมลใหม่เท่านั้น'; home();
            }$_SESSION['notice']='บันทึกโหมดแล้ว มีผลกับอีเมลใหม่หลังเปิด ต้องมี Cron เรียกทำงานตามรอบ'; home('settings');
        }
        if ($action==='receipt_template') {
            $text=trim((string)($_POST['receipt_text']??''));
            if ($text==='' || strlen($text)>18000 || !str_contains($text,'{reference}')) throw new RuntimeException('กรอกข้อความรับเรื่องและคง {reference} ไว้สำหรับเลขอ้างอิง');
            if (isset($_POST['approved']) && !isset($_POST['reviewed'])) throw new RuntimeException('กรุณายืนยันว่าตรวจข้อความตอบรับแล้ว');
            withLock(fn()=>put('receipt_template',json_encode(['text'=>$text,'approved'=>isset($_POST['approved'])],JSON_THROW_ON_ERROR)));
            $_SESSION['notice']='บันทึกข้อความรับเรื่องแล้ว'; home('settings');
        }
        if ($action==='case_state') {
            if (!automationInstalled()) throw new RuntimeException('ติดตั้ง migration-003-automation.sql ก่อน');
            $state=(string)($_POST['case_state']??''); $id=(int)($_POST['id']??0);
            if (!in_array($state,['new','waiting','done'],true)) throw new RuntimeException('สถานะงานไม่ถูกต้อง');
            withLock(function() use($state,$id) {
                if (!query('SELECT id FROM messages WHERE id=? AND mailbox=?',[$id,setting('mailbox')])->fetchColumn()) throw new RuntimeException('ไม่พบอีเมล');
                query('UPDATE mail_workflow SET case_state=? WHERE message_id=?',[$state,$id]);
            });
            $_SESSION['notice']='อัปเดตสถานะงานแล้ว'; home('inbox');
        }
        if ($action==='preview_send') {
            $id=(int)($_POST['id']??0); $text=trim((string)($_POST['reply']??''));
            if ($text==='' || strlen($text)>50000) throw new RuntimeException('กรุณาตรวจคำตอบก่อนส่ง');
            $m=query('SELECT * FROM messages WHERE id=? AND mailbox=?',[$id,setting('mailbox')])->fetch();
            if (!$m || !in_array($m['status'],['ready','review'],true)) throw new RuntimeException('รายการนี้ต้องตรวจสถานะใน Gmail ก่อนส่ง');
            mimeReply($m,$text);
            $_SESSION['send_preview']=['id'=>$id,'text'=>$text,'at'=>time()]; home('send_preview');
        }
        if ($action==='send_confirm') {
            $pending=$_SESSION['send_preview']??[];
            if (!$pending || time()-$pending['at']>600 || !isset($_POST['confirmed'])) throw new RuntimeException('กรุณาตรวจผู้รับและยืนยันการส่งใหม่');
            unset($_SESSION['send_preview']);
            session_write_close(); withLock(fn()=>sendReply((int)$pending['id'],$pending['text'])); session_start();
            $_SESSION['notice']='ส่งคำตอบผ่าน Gmail แล้ว'; home('inbox');
        }
        if (in_array($action,['upload_source','save_source'],true)) {
            if (!admissionsInstalled()) throw new RuntimeException('กรุณานำเข้า migration-002-admissions.sql ในฐานข้อมูลแอปนี้ก่อน');
            if ($action === 'upload_source') {
                $id = withLock(fn() => uploadSource($_POST,$_FILES));
                $_SESSION['notice'] = ($_POST['save_mode'] ?? '') === 'ready'
                    ? 'บันทึกคำตอบ #'.$id.' ให้ใช้ตอบแล้ว ยังไม่ได้ส่งอีเมลจากปุ่มนี้'
                    : 'เก็บ #'.$id.' เป็นร่างแล้ว ระบบจะยังไม่นำคำตอบนี้ไปใช้';
            } else {
                withLock(fn() => saveSource($_POST));
                $_SESSION['notice'] = 'บันทึกฉบับใหม่แล้ว คำตอบที่ยังไม่สร้าง Draft ได้รับการตรวจตามข้อมูลล่าสุด';
            }
            home('admissions');
        }
        if ($action === 'logout') { $_SESSION = []; session_destroy(); home(); }
        if ($action === 'connect') {
            $c = config();
            if (empty($c['google_client_id']) || $c['google_client_id'] === 'REPLACE_ME') throw new RuntimeException('กรุณาตั้ง Google OAuth client ใน config.php');
            $_SESSION['oauth'] = ['state' => bin2hex(random_bytes(32)), 'verifier' => b64(random_bytes(64)), 'at' => time()];
            $o = $_SESSION['oauth'];
            $params = ['client_id' => $c['google_client_id'], 'redirect_uri' => $c['base_url'] . '/?action=callback',
                'response_type' => 'code', 'scope' => 'https://www.googleapis.com/auth/gmail.readonly https://www.googleapis.com/auth/gmail.compose',
                'access_type' => 'offline', 'prompt' => 'consent select_account', 'state' => $o['state'],
                'code_challenge' => b64(hash('sha256', $o['verifier'], true)), 'code_challenge_method' => 'S256'];
            header('Location: https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query($params)); exit;
        }
        if ($action === 'disconnect') {
            withLock(function () { pauseAutomation(); put('token', ''); put('mailbox', ''); put('page_token', ''); put('scan_until', ''); });
            $_SESSION['notice'] = 'ตัดการเชื่อมต่อในระบบแล้ว การถอนสิทธิ์แอปทำได้ในบัญชี Google'; home();
        }
        if ($action === 'sync') {
            // Release PHP session lock so other tabs can still open while syncing.
            session_write_close(); $n = withLock(fn() => syncInbox()); session_start();
            $_SESSION['notice'] = 'ตรวจอีเมลแล้ว พบใหม่ ' . $n . ' ฉบับ'; home('inbox');
        }
        if ($action === 'draft') {
            $id = (int)($_POST['id'] ?? 0); $reply = (string)($_POST['reply'] ?? '');
            session_write_close(); withLock(fn() => createDraft($id, $reply)); session_start();
            $_SESSION['notice'] = 'สร้างฉบับร่างแล้ว ยังไม่ส่ง เปิด Gmail เพื่อตรวจและส่ง'; home('inbox');
        }
        if ($action === 'knowledge') {
            $title = trim((string)($_POST['title'] ?? '')); $keywords = trim((string)($_POST['keywords'] ?? '')); $answer = trim((string)($_POST['answer'] ?? ''));
            if ($title === '' || strlen($title) > 500 || $keywords === '' || $answer === '' || strlen($answer) > 20000) throw new RuntimeException('กรุณากรอกหัวข้อ คำค้น และคำตอบให้ครบ');
            withLock(function () use ($title, $keywords, $answer) {
                $id = (int)($_POST['id'] ?? 0); $approved = isset($_POST['approved']) ? 1 : 0;
                if ($id) query('UPDATE knowledge SET title=?,keywords=?,answer=?,approved=? WHERE id=?', [$title,$keywords,$answer,$approved,$id]);
                else query('INSERT INTO knowledge(title,keywords,answer,approved) VALUES(?,?,?,?)', [$title,$keywords,$answer,$approved]);
                // Re-evaluate unsent suggestions when approved content changes.
                refreshPendingSuggestions();
            });
            $_SESSION['notice'] = 'บันทึกฐานคำตอบแล้ว'; home('answers');
        }
    }
    if (($_GET['action'] ?? '') === 'source_file') {
        if (!$authenticated) { http_response_code(403); exit('กรุณาเข้าสู่ระบบ'); }
        sourceDownload((int)($_GET['id'] ?? 0));
    }
    if (($_GET['action'] ?? '') === 'callback') {
        if (!$authenticated) throw new RuntimeException('เซสชันหมดอายุ เข้าสู่ระบบแล้วเชื่อม Gmail ใหม่');
        $o = $_SESSION['oauth'] ?? []; unset($_SESSION['oauth']);
        if (!$o || time() - $o['at'] > 600 || !hash_equals($o['state'], (string)($_GET['state'] ?? ''))) throw new RuntimeException('OAuth state ไม่ถูกต้องหรือหมดอายุ');
        if (isset($_GET['error']) || empty($_GET['code'])) throw new RuntimeException('ไม่ได้รับอนุญาต กรุณาตรวจ Test users และสิทธิ์แอป');
        withLock(function () use ($o) {
            $c = config();
            $t = http('https://oauth2.googleapis.com/token', ['client_id'=>$c['google_client_id'], 'client_secret'=>$c['google_client_secret'],
                'grant_type'=>'authorization_code', 'code'=>(string)$_GET['code'], 'redirect_uri'=>$c['base_url'].'/?action=callback', 'code_verifier'=>$o['verifier']], null, true);
            if (empty($t['refresh_token'])) throw new RuntimeException('ไม่ได้รับ refresh token กรุณาถอนสิทธิ์แอปใน Google แล้วเชื่อมใหม่');
            $granted = explode(' ', $t['scope'] ?? '');
            foreach (['https://www.googleapis.com/auth/gmail.readonly','https://www.googleapis.com/auth/gmail.compose'] as $scope) {
                if (!in_array($scope,$granted,true)) throw new RuntimeException('ยังอนุญาตสิทธิ์อ่าน Gmail และจัดการ Draft ไม่ครบ กรุณาเชื่อมใหม่');
            }
            $profile = http('https://gmail.googleapis.com/gmail/v1/users/me/profile', null, $t['access_token']);
            $mail = $profile['emailAddress'];
            $oldMailbox = setting('mailbox');
            db()->beginTransaction();
            try {
                put('token',''); saveToken($t); put('mailbox',$mail); pauseAutomation();
                if ($oldMailbox !== $mail) {
                    put('scan_after',(string)(time()-1)); put('page_token',''); put('scan_until',''); put('last_success',''); put('last_error','');
                }
                db()->commit();
            } catch (Throwable $e) {
                db()->rollBack(); throw $e;
            }
        });
        $_SESSION['notice'] = 'เชื่อม Gmail แล้ว ระบบเริ่มตรวจอีเมลที่เข้าหลังเชื่อมบัญชี'; home();
    }
} catch (Throwable $ex) {
    $error = $ex instanceof PDOException ? 'เชื่อมฐานข้อมูลไม่ได้ กรุณาตรวจ config.php และนำเข้า schema.sql' : ($ex instanceof Error ? 'ตั้งค่าระบบไม่ครบ กรุณาตรวจ PHP extensions และไฟล์ config' : $ex->getMessage());
}
$kb = []; $messages = []; $mailbox = ''; $last = ''; $lastError = '';
if ($authenticated) {
    try {
        $kb = query('SELECT * FROM knowledge ORDER BY id DESC')->fetchAll();
        $mailbox = setting('mailbox'); $last = setting('last_success'); $lastError = setting('last_error');
        $messages = query('SELECT * FROM messages WHERE mailbox=? ORDER BY id DESC LIMIT 50', [$mailbox])->fetchAll();
    } catch (Throwable) { $error = 'อ่านข้อมูลไม่ได้ กรุณาตรวจฐานข้อมูลและการติดตั้ง'; }
}
require '/www/server/email-private/desk-view.php';
