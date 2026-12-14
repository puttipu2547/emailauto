<?php
declare(strict_types=1);

function config(): array {
    static $c;
    if ($c === null) {
        $c = require __DIR__ . '/config.php';
        if (trim((string)($c['encryption_key'] ?? '')) === '' || $c['encryption_key'] === 'REPLACE_ME' ||
            !str_starts_with($c['base_url'], 'https://') ||
            !str_starts_with($c['admin_password_hash'], '$')) {
            throw new RuntimeException('ตั้งค่า encryption_key, base_url และ admin_password_hash ก่อนใช้งาน');
        }
    }
    return $c;
}
function db(): PDO {
    static $pdo;
    if (!$pdo) {
        $c = config();
        $pdo = new PDO($c['db_dsn'], $c['db_user'], $c['db_password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $pdo->exec("SET time_zone = '+00:00'");
    }
    return $pdo;
}
function query(string $sql, array $args = []): PDOStatement {
    $s = db()->prepare($sql); $s->execute($args); return $s;
}
function setting(string $name, string $default = ''): string {
    $v = query('SELECT value FROM settings WHERE name=?', [$name])->fetchColumn();
    return $v === false ? $default : (string)$v;
}
function put(string $name, string $value): void {
    query('INSERT INTO settings(name,value) VALUES(?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)', [$name, $value]);
}
function tokenKey(string $secret, string $salt): string {
    if (trim($secret) === '' || $secret === 'REPLACE_ME') throw new RuntimeException('กรุณาตั้ง encryption_key เป็นข้อความลับของคุณ');
    // Preserve existing installations that used a random Base64-encoded key.
    $raw = base64_decode($secret, true);
    if ($raw !== false && strlen($raw) === 32) return $raw;
    return hash_pbkdf2('sha256', $secret, $salt, 210000, 32, true);
}
function encrypted(string $plain, ?string $secret = null): string {
    $secret ??= config()['encryption_key'];
    $salt = random_bytes(16);
    $iv = random_bytes(12); $tag = '';
    $out = openssl_encrypt($plain, 'aes-256-gcm', tokenKey($secret, $salt), OPENSSL_RAW_DATA, $iv, $tag);
    if ($out === false) throw new RuntimeException('Token encryption failed');
    return 'v2:' . base64_encode($salt . $iv . $tag . $out);
}
function decrypted(string $value, ?string $secret = null): string {
    $secret ??= config()['encryption_key'];
    if (str_starts_with($value, 'v2:')) {
        $raw = base64_decode(substr($value, 3), true);
        if ($raw === false || strlen($raw) < 44) throw new RuntimeException('Invalid stored token');
        $key = tokenKey($secret, substr($raw, 0, 16));
        $raw = substr($raw, 16);
    } else {
        // Original token format used only a 32-byte Base64 key.
        $raw = base64_decode($value, true);
        $key = base64_decode($secret, true);
        if ($key === false || strlen($key) !== 32) throw new RuntimeException('กุญแจเปลี่ยนไป กรุณาเชื่อม Gmail ใหม่');
    }
    if ($raw === false || strlen($raw) < 28) throw new RuntimeException('Invalid stored token');
    $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    if ($plain === false) throw new RuntimeException('Cannot decrypt token');
    return $plain;
}
function http(string $address, ?array $data = null, ?string $token = null, bool $form = false): array {
    $ch = curl_init($address);
    $headers = ['Accept: application/json'];
    if ($token !== null) $headers[] = 'Authorization: Bearer ' . $token;
    $options = [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 25,
                CURLOPT_PROTOCOLS_STR => 'https', CURLOPT_FOLLOWLOCATION => false];
    if ($data !== null) {
        $headers[] = 'Content-Type: ' . ($form ? 'application/x-www-form-urlencoded' : 'application/json');
        $options[CURLOPT_POST] = true;
        $options[CURLOPT_POSTFIELDS] = $form ? http_build_query($data) : json_encode($data, JSON_THROW_ON_ERROR);
    }
    $options[CURLOPT_HTTPHEADER] = $headers; curl_setopt_array($ch, $options);
    $body = curl_exec($ch); $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    if ($body === false) throw new RuntimeException('เครือข่ายขัดข้อง กรุณาตรวจการเชื่อมต่อเซิร์ฟเวอร์');
    $result = json_decode($body, true);
    if ($status < 200 || $status >= 300 || !is_array($result)) {
        // Do not expose provider responses, tokens or mail contents in logs.
        throw new RuntimeException('Google API HTTP ' . $status . ' กรุณาตรวจสิทธิ์ โควตา หรือเชื่อมบัญชีใหม่');
    }
    return $result;
}
function saveToken(array $new): void {
    $existing = setting('token');
    $old = $existing !== '' ? json_decode(decrypted($existing), true, 512, JSON_THROW_ON_ERROR) : [];
    $new = array_merge($old, $new);
    $new['expires_at'] = time() + (int)($new['expires_in'] ?? 3600);
    put('token', encrypted(json_encode($new, JSON_THROW_ON_ERROR)));
}
function accessToken(): string {
    $raw = setting('token');
    if ($raw === '') throw new RuntimeException('กรุณาเชื่อม Gmail ก่อน');
    $t = json_decode(decrypted($raw), true, 512, JSON_THROW_ON_ERROR);
    if (($t['expires_at'] ?? 0) < time() + 90) {
        if (empty($t['refresh_token'])) throw new RuntimeException('กรุณาเชื่อม Gmail ใหม่เพื่ออนุญาตการทำงานเบื้องหลัง');
        $c = config();
        $t = http('https://oauth2.googleapis.com/token', [
            'client_id' => $c['google_client_id'], 'client_secret' => $c['google_client_secret'],
            'grant_type' => 'refresh_token', 'refresh_token' => $t['refresh_token'],
        ], null, true);
        saveToken($t);
    }
    return $t['access_token'];
}
function gmail(string $path, ?array $body = null): array {
    return http('https://gmail.googleapis.com/gmail/v1/users/me/' . $path, $body, accessToken());
}
function withLock(callable $fn): mixed {
    // Database-level lock also covers web/manual draft and token refresh operations.
    $name = 'admissions_' . substr(hash('sha256', config()['db_dsn']), 0, 32);
    if ((int)query('SELECT GET_LOCK(?,0)', [$name])->fetchColumn() !== 1) {
        throw new RuntimeException('มีงานกำลังทำงานอยู่ กรุณารอรอบถัดไป');
    }
    try { return $fn(); } finally { query('SELECT RELEASE_LOCK(?)', [$name]); }
}
function headers(array $message): array {
    $h = [];
    foreach ($message['payload']['headers'] ?? [] as $v) $h[strtolower($v['name'])] = $v['value'];
    return $h;
}
function suggestion(string $text, array $h, array $kb, string $mailbox): array {
    if (strtolower($h['auto-submitted'] ?? 'no') !== 'no' ||
        isset($h['list-id']) || in_array(strtolower($h['precedence'] ?? ''), ['bulk','list','junk'], true) ||
        stripos($h['from'] ?? '', $mailbox) !== false ||
        preg_match('/(?:no[._-]?reply|mailer-daemon|postmaster)@/i', $h['from'] ?? '')) {
        return ['', 'อีเมลอัตโนมัติ จดหมายกลุ่ม หรือจากบัญชีตนเอง', 'skipped'];
    }
    if (preg_match('/สถานะ|เลขบัตร|ผลการสมัคร|ชำระเงิน|status|payment/iu', $text)) {
        return ['', 'ข้อมูลผู้สมัครหรือการเงิน: ต้องตรวจโดยเจ้าหน้าที่', 'review'];
    }
    $hits = [];
    foreach ($kb as $k) {
        if (!(bool)$k['approved']) continue;
        // A programme-specific source must not answer a generic enquiry.
        if (!empty($k['source_programme']) && !preg_match('/'.preg_quote($k['source_programme'],'/').'/iu',$text)) continue;
        foreach (explode(',', $k['keywords']) as $word) {
            $word = trim($word);
            if ($word !== '' && preg_match('/' . preg_quote($word, '/') . '/iu', $text)) {
                $hits[] = $k; break;
            }
        }
    }
    if (count($hits) !== 1) return ['', 'ไม่พบคำตอบที่ชัดเจนเพียงหัวข้อเดียว', 'review'];
    return ["เรียน ผู้ติดต่อ\n\n" . $hits[0]['answer'], 'ฐานคำตอบ: ' . $hits[0]['title'], 'ready'];
}
function b64(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function mimeReply(array $m, string $text): string {
    $h = json_decode($m['headers_json'], true, 512, JSON_THROW_ON_ERROR);
    $to = $h['reply-to'] ?? $h['from'] ?? '';
    if (preg_match('/[\r\n]/', $to) || !preg_match('/(?:<([^<>]+)>|^([^<>]+)$)/', $to, $parts)) {
        throw new RuntimeException('ที่อยู่อีเมลไม่ถูกต้อง');
    }
    $to = trim(($parts[1] ?? '') ?: ($parts[2] ?? ''));
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('ต้องตรวจอีเมลผู้รับโดยเจ้าหน้าที่');
    $subject = preg_replace('/[\r\n]+/', ' ', $m['subject']);
    if (!preg_match('/^re:/i', $subject)) $subject = 'Re: ' . $subject;
    $encoded = [];
    // Fold RFC 2047 encoded words without splitting UTF-8 characters.
    preg_match_all('/.{1,10}/us', $subject, $chunks);
    foreach ($chunks[0] as $chunk) $encoded[] = '=?UTF-8?B?' . base64_encode($chunk) . '?=';
    $lines = ['To: ' . $to, 'Subject: ' . implode("\r\n ", $encoded), 'MIME-Version: 1.0',
              'Content-Type: text/plain; charset=UTF-8', 'Content-Transfer-Encoding: base64'];
    if (filter_var($m['mailbox']??'',FILTER_VALIDATE_EMAIL)) {
        $lines[]='From: '.$m['mailbox'];
        $lines[]='Date: '.gmdate('D, d M Y H:i:s').' +0000';
        $domain=substr($m['mailbox'],strrpos($m['mailbox'],'@')+1);
        $lines[]='Message-ID: <admissions-'.bin2hex(random_bytes(16)).'@'.$domain.'>';
    }
    $messageId = $h['message-id'] ?? '';
    if (preg_match('/^<[^<>\s]+>$/', $messageId)) {
        $lines[] = 'In-Reply-To: ' . $messageId; $lines[] = 'References: ' . $messageId;
    }
    return implode("\r\n", $lines) . "\r\n\r\n" . chunk_split(base64_encode($text), 76, "\r\n");
}
function createDraft(int $id, string $text): void {
    if (trim($text) === '' || strlen($text) > 50000) throw new RuntimeException('กรุณาตรวจข้อความตอบกลับ');
    $m = query('SELECT * FROM messages WHERE id=? AND mailbox=?', [$id, setting('mailbox')])->fetch();
    if (!$m || !in_array($m['status'], ['ready','review','skipped'], true)) {
        throw new RuntimeException('รายการนี้สร้างร่างแล้ว หรืออยู่ระหว่างตรวจผลการสร้างร่าง');
    }
    $raw = mimeReply($m, $text);
    // Refresh token before reserving a write to Gmail.
    accessToken();
    query("UPDATE messages SET status='creating', reply=? WHERE id=?", [$text, $id]);
    try {
        $d = gmail('drafts', ['message' => ['threadId' => $m['thread_id'], 'raw' => b64($raw)]]);
        if (empty($d['id'])) throw new RuntimeException('Missing draft ID');
        query("UPDATE messages SET status='drafted', draft_id=? WHERE id=?", [$d['id'], $id]);
    } catch (Throwable $e) {
        query("UPDATE messages SET status='uncertain', reason=? WHERE id=?", ['ตรวจ Draft ใน Gmail ก่อนดำเนินการต่อ: ผลการเขียนไม่แน่นอน', $id]);
        throw $e;
    }
}
function syncInbox(): int {
    requireStorage();
    if (setting('token') === '') throw new RuntimeException('ยังไม่ได้เชื่อม Gmail');
    $mailbox = setting('mailbox'); $start = setting('scan_after');
    $hasWorkflow=automationInstalled();
    $kb = activeKnowledge();
    $until = setting('scan_until');
    if ($until === '') { $until = (string)(time() + 1); put('scan_until', $until); }
    $params = ['q' => 'in:inbox after:' . $start . ' before:' . $until, 'maxResults' => 30];
    $page = setting('page_token');
    if ($page !== '') $params['pageToken'] = $page;
    $listing = gmail('messages?' . http_build_query($params));
    $count = 0;
    foreach ($listing['messages'] ?? [] as $item) {
        if (query('SELECT id FROM messages WHERE mailbox=? AND gmail_id=?', [$mailbox, $item['id']])->fetchColumn()) continue;
        requireStorage();
        $m = gmail('messages/' . rawurlencode($item['id']) . ($hasWorkflow ? '?format=full&fields='.rawurlencode(gmailMetadataFields()) : '?format=metadata'));
        $h = headers($m); $subject = $h['subject'] ?? '';
        $preview = html_entity_decode($m['snippet'] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if ($hasWorkflow) [$preview,] = inboundText($m['payload']??[],$preview);
        [$reply, $reason, $status] = suggestion($subject . ' ' . $preview, $h, $kb, $mailbox);
        db()->beginTransaction();
        try {
            $insert=query('INSERT IGNORE INTO messages(mailbox,gmail_id,thread_id,sender,subject,preview,headers_json,reply,reason,status) VALUES(?,?,?,?,?,?,?,?,?,?)',
                  [$mailbox, $m['id'], $m['threadId'], $h['from'] ?? '', $subject, $preview, json_encode($h, JSON_THROW_ON_ERROR), $reply, $reason, $status]);
            if ($hasWorkflow && $insert->rowCount()===1) recordWorkflow((int)db()->lastInsertId(),$m);
            db()->commit();
        } catch(Throwable $e) { db()->rollBack(); throw $e; }
        $count++;
    }
    // Advance only after a complete page; retrying a partially processed page is safe.
    put('page_token', $listing['nextPageToken'] ?? '');
    if (empty($listing['nextPageToken'])) {
        put('scan_after', (string)((int)$until - 1)); put('scan_until', '');
    }
    runGeminiQueue();
    runAutomation();
    put('last_success', gmdate('c')); put('last_error', '');
    return $count;
}

require_once __DIR__ . '/admissions.php';
require_once __DIR__ . '/automation.php';
require_once __DIR__ . '/operations.php';
require_once __DIR__ . '/gemini.php';
