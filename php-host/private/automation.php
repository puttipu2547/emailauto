<?php
declare(strict_types=1);

function automationInstalled(): bool {
    try { query('SELECT message_id FROM mail_workflow LIMIT 1'); query('SELECT id FROM delivery_attempts LIMIT 1'); return true; }
    catch (PDOException $e) { if ($e->getCode()==='42S02') return false; throw $e; }
}
function automationState(): array {
    $state = json_decode(setting('automation','{}'),true);
    if (!is_array($state)) $state=[];
    // config.auto_draft from earlier versions never silently enables this release.
    return array_merge(['mode'=>'manual','since'=>0,'floor'=>0],$state);
}
function defaultReceipt(): string {
    return "เรียน ผู้ติดต่อ\n\nฝ่ายรับสมัครได้รับอีเมลของคุณแล้ว เลขอ้างอิง {reference}\nเจ้าหน้าที่จะตรวจสอบรายละเอียดและแจ้งขั้นตอนถัดไปทางอีเมลนี้\n\nข้อความนี้ยืนยันการรับอีเมลเท่านั้น ยังไม่ใช่การยืนยันว่าเอกสารครบ สมัครสำเร็จ หรือผ่านการคัดเลือก\n\nฝ่ายรับสมัครนักศึกษา";
}
function receiptTemplate(): array {
    $t=json_decode(setting('receipt_template','{}'),true);
    return array_merge(['text'=>defaultReceipt(),'approved'=>false],is_array($t)?$t:[]);
}
function referenceCode(int $id): string { return 'AD-'.str_pad((string)$id,8,'0',STR_PAD_LEFT); }
function receiptAnswer(int $id): string { return str_replace('{reference}',referenceCode($id),receiptTemplate()['text']); }
function setAutomation(string $mode, bool $confirmed): void {
    if (!in_array($mode,['manual','draft','send'],true)) throw new RuntimeException('กรุณาเลือกโหมดการทำงาน');
    if ($mode !== 'manual') {
        if (!automationInstalled()) throw new RuntimeException('นำเข้า migration-003-automation.sql ก่อนเปิดอัตโนมัติ');
        if (setting('token')==='') throw new RuntimeException('กรุณาเชื่อม Gmail ก่อน');
        if (!$confirmed) throw new RuntimeException('กรุณายืนยันว่าเข้าใจการทำงานของโหมดที่เลือก');
        if (count(activeKnowledge())===0 && !receiptTemplate()['approved']) throw new RuntimeException('กรุณาอนุมัติฐานคำตอบหรือข้อความรับเอกสารอย่างน้อยหนึ่งรายการ');
    }
    if (automationState()['mode']===$mode) return;
    $floor=(int)query('SELECT COALESCE(MAX(id),0) FROM messages')->fetchColumn();
    // One atomic settings write; stop can run while a worker owns the process lock.
    put('automation',json_encode(['mode'=>$mode,'since'=>time(),'floor'=>$floor],JSON_THROW_ON_ERROR));
}
function pauseAutomation(): void {
    put('automation',json_encode(['mode'=>'manual','since'=>time(),'floor'=>0],JSON_THROW_ON_ERROR));
}
function gmailMetadataFields(int $depth=6): string {
    $parts='filename,mimeType,body(data,size)';
    for($i=0;$i<$depth;$i++) $parts='filename,mimeType,body(data,size),parts('.$parts.')';
    return 'id,threadId,internalDate,snippet,payload(headers,'.$parts.')';
}
function attachmentNames(array $part): array {
    $names=[];
    if (($part['filename']??'')!=='') $names[]=$part['filename'];
    foreach($part['parts']??[] as $child) $names=array_merge($names,attachmentNames($child));
    // Conservatively flag an unexpanded nested MIME container.
    if (!isset($part['parts']) && str_starts_with($part['mimeType']??'','multipart/')) $names[]='ไฟล์แนบ/ส่วน MIME ที่ต้องเปิดตรวจใน Gmail';
    return array_values(array_unique($names));
}
function classifyInbound(string $text, array $attachments): string {
    if ($attachments || preg_match('/ส่งเอกสาร|แนบเอกสาร|ส่งใบสมัคร|ใบสมัครที่กรอก|attached|application form/iu',$text)) return 'documents';
    return 'enquiry';
}
function inboundText(array $payload, string $snippet): array {
    $plain=[]; $html=[]; $complete=true;
    $walk=function(array $p) use (&$walk,&$plain,&$html,&$complete): void {
        if (($p['filename']??'')!=='') return;
        $mime=$p['mimeType']??'';
        if (str_starts_with($mime,'multipart/') && !isset($p['parts'])) $complete=false;
        if (in_array($mime,['text/plain','text/html'],true)) {
            $encoded=$p['body']['data']??'';
            if ((int)($p['body']['size']??0)>0 && $encoded==='') $complete=false;
            $data=base64_decode(strtr($encoded,'-_','+/'),true);
            if ($data===false || !preg_match('//u',$data)) { $complete=false; return; }
            if ($mime==='text/plain') $plain[]=$data;
            else $html[]=html_entity_decode(strip_tags(preg_replace('/<(script|style)\b[^>]*>.*?<\/\1>/is','',$data)),ENT_QUOTES|ENT_HTML5,'UTF-8');
        }
        foreach($p['parts']??[] as $child) $walk($child);
    };
    $walk($payload);
    $text=trim(str_replace("\0",'',implode("\n",$plain?:$html)));
    if ($text==='') { $text=$snippet; $complete=false; }
    if (strlen($text)>45000) {
        $text=iconv('UTF-8','UTF-8//IGNORE',substr($text,0,44000)); $complete=false;
    }
    return [$text,$complete];
}
function recordWorkflow(int $messageId, array $gmail): void {
    $names=attachmentNames($gmail['payload']??[]);
    $h=headers($gmail);
    [$text,$complete]=inboundText($gmail['payload']??[],$gmail['snippet']??'');
    query('INSERT INTO mail_workflow(message_id,received_epoch,category,attachments_json,body_complete) VALUES(?,?,?,?,?)',
        [$messageId,(int)floor((int)($gmail['internalDate']??0)/1000),classifyInbound(($h['subject']??'').' '.$text,$names),json_encode($names,JSON_THROW_ON_ERROR),$complete?1:0]);
}
function automaticCandidate(array $message, array $workflow, array $state): bool {
    return in_array($state['mode'],['draft','send'],true) &&
        (int)$message['id']>(int)$state['floor'] && (int)$workflow['received_epoch']>(int)$state['since'] &&
        $workflow['case_state']==='new' && in_array($message['status'],['ready','review'],true);
}
function answerForAutomation(array $m, array $workflow): string {
    if (function_exists('geminiControlsMessage') && geminiControlsMessage($m)) return '';
    $h=json_decode($m['headers_json'],true,512,JSON_THROW_ON_ERROR);
    [$reply,,$status]=suggestion($m['subject'].' '.$m['preview'],$h,activeKnowledge(),$m['mailbox']);
    if ($status==='skipped') return '';
    if ($workflow['category']==='documents') return receiptTemplate()['approved'] ? receiptAnswer((int)$m['id']) : '';
    if (empty($workflow['body_complete'])) return '';
    return $status==='ready' ? $reply : '';
}
function automaticLimitsAllow(array $m, int $now): bool {
    // Count attempts, including uncertain ones, so failures cannot bypass limits.
    $hour=(int)query('SELECT COUNT(*) FROM delivery_attempts WHERE mailbox=? AND created_epoch>=?',[$m['mailbox'],$now-3600])->fetchColumn();
    $day=(int)query('SELECT COUNT(*) FROM delivery_attempts WHERE mailbox=? AND created_epoch>=?',[$m['mailbox'],$now-86400])->fetchColumn();
    $thread=(int)query('SELECT COUNT(*) FROM delivery_attempts WHERE mailbox=? AND thread_id=? AND created_epoch>=?',[$m['mailbox'],$m['thread_id'],$now-3600])->fetchColumn();
    return $hour<10 && $day<50 && $thread===0;
}
function threadAllowsAutomaticReply(array $thread,array $m,array $workflow): bool {
    if (empty($thread['messages'])) return false;
    $found=false;
    foreach($thread['messages'] as $entry) {
        if (($entry['id']??'')===$m['gmail_id']) { $found=true; continue; }
        if ((int)($entry['internalDate']??0)>=(int)$workflow['received_epoch']*1000) return false;
    }
    return $found;
}
/** Called under withLock. $transport is only supplied by isolated offline tests. */
function sendReply(int $id, string $text, bool $automatic=false, ?callable $transport=null, ?array $geminiProof=null): void {
    if (!automationInstalled()) throw new RuntimeException('ยังไม่ติดตั้งตารางบันทึกการส่ง');
    if (trim($text)==='' || strlen($text)>50000) throw new RuntimeException('กรุณาตรวจคำตอบก่อนส่ง');
    $m=query('SELECT * FROM messages WHERE id=? AND mailbox=?',[$id,setting('mailbox')])->fetch();
    if (!$m || !in_array($m['status'],['ready','review'],true)) throw new RuntimeException('รายการนี้ส่ง/สร้างร่างแล้ว หรือรอตรวจผล ไม่ส่งซ้ำ');
    if (query('SELECT id FROM delivery_attempts WHERE mailbox=? AND gmail_id=?',[$m['mailbox'],$m['gmail_id']])->fetchColumn()) throw new RuntimeException('มีบันทึกการส่งสำหรับอีเมลนี้แล้ว กรุณาตรวจใน Gmail');
    $w=query('SELECT * FROM mail_workflow WHERE message_id=?',[$id])->fetch();
    if ($automatic) {
        if (!$w || automationState()['mode']!=='send' || !automaticCandidate($m,$w,automationState())) return;
        if ($geminiProof!==null) {
            if (!function_exists('geminiAutoValid') || !geminiAutoValid($m,$w,$text,$geminiProof)) return;
        } else {
            $current=answerForAutomation($m,$w);
            if ($current==='' || !hash_equals($current,$text)) return;
        }
        if (!automaticLimitsAllow($m,time())) return;
    }
    $raw=mimeReply($m,$text);
    if ($automatic) $raw="Auto-Submitted: auto-replied\r\nX-Auto-Response-Suppress: All\r\n".$raw;
    if ($transport===null) {
        accessToken();
        $transport=fn(string $path,?array $body=null)=>gmail($path,$body);
    }
    if ($automatic) {
        $thread=$transport('threads/'.rawurlencode($m['thread_id']).'?format=metadata&fields=messages(id,internalDate,labelIds)',null);
        if (!threadAllowsAutomaticReply($thread,$m,$w)) {
            query("UPDATE messages SET status='review',reason=? WHERE id=?",['มีข้อความใหม่หรือมีการตอบแล้วใน Gmail กรุณาให้เจ้าหน้าที่ตรวจเธรด',$id]);
            // Hold this item until staff explicitly marks it new again.
            query("UPDATE mail_workflow SET case_state='waiting' WHERE message_id=?",[$id]);
            return;
        }
    }
    // Final mode check after token refresh and before claiming a delivery.
    if ($automatic && automationState()['mode']!=='send') return;
    db()->beginTransaction();
    try {
        query('INSERT INTO delivery_attempts(message_id,mailbox,gmail_id,thread_id,outcome,automatic,answer_sha256,created_epoch) VALUES(?,?,?,?,?,?,?,?)',
            [$id,$m['mailbox'],$m['gmail_id'],$m['thread_id'],'sending',$automatic?1:0,hash('sha256',$text),time()]);
        query("UPDATE messages SET status='sending',reply=? WHERE id=?",[$text,$id]);
        db()->commit();
    } catch(Throwable $e) { db()->rollBack(); throw $e; }
    // Stop may have arrived while committing the claim; keep a cancelled record.
    if ($automatic && automationState()['mode']!=='send') {
        query("UPDATE delivery_attempts SET outcome='cancelled',detail=? WHERE message_id=?",['หยุดก่อนเรียกส่ง Gmail',$id]);
        query("UPDATE messages SET status='review',reason=? WHERE id=?",['หยุดก่อนส่ง กรุณาตรวจบันทึกและดำเนินการใน Gmail',$id]);
        return;
    }
    try {
        $sent=$transport('messages/send',['threadId'=>$m['thread_id'],'raw'=>b64($raw)]);
        if (empty($sent['id'])) throw new RuntimeException('ไม่ได้รับรหัสยืนยันจาก Gmail');
        db()->beginTransaction();
        query("UPDATE delivery_attempts SET outcome='sent',provider_id=? WHERE message_id=?",[$sent['id'],$id]);
        query("UPDATE messages SET status='sent',reason=? WHERE id=?",[$automatic?'ส่งอัตโนมัติแล้ว':'เจ้าหน้าที่ส่งแล้ว',$id]);
        if ($w && $w['category']!=='documents') query("UPDATE mail_workflow SET case_state='done' WHERE message_id=?",[$id]);
        db()->commit();
    } catch(Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        query("UPDATE delivery_attempts SET outcome='uncertain',detail=? WHERE message_id=?",['ตรวจ Sent ใน Gmail ก่อน ไม่มีการลองส่งซ้ำอัตโนมัติ',$id]);
        query("UPDATE messages SET status='uncertain',reason=? WHERE id=?",['ไม่ทราบผลส่งแน่นอน กรุณาตรวจ Sent ใน Gmail',$id]);
        throw $e;
    }
}
function runAutomation(): void {
    if (!automationInstalled() || automationState()['mode']==='manual') return;
    refreshPendingSuggestions();
    $state=automationState();
    $eligible=receiptTemplate()['approved'] ? "(m.status='ready' OR w.category='documents')" : "m.status='ready'";
    $items=query("SELECT m.* FROM messages m JOIN mail_workflow w ON w.message_id=m.id WHERE m.mailbox=? AND m.id>? AND w.received_epoch>? AND m.status IN ('ready','review') AND w.case_state='new' AND $eligible ORDER BY m.id LIMIT 200",[setting('mailbox'),(int)$state['floor'],(int)$state['since']])->fetchAll();
    $done=0;
    foreach($items as $m) {
        $state=automationState();
        if ($state['mode']==='manual') break;
        $w=query('SELECT * FROM mail_workflow WHERE message_id=?',[$m['id']])->fetch();
        if (!automaticCandidate($m,$w,$state)) continue;
        $answer=answerForAutomation($m,$w);
        if ($answer==='') continue;
        try { if ($state['mode']==='draft') {
            // Recheck each item; never turn a pre-existing Gmail draft into a send.
            if (automationState()['mode']!=='draft') break;
            createDraft((int)$m['id'],$answer);
        } else {
            if (!automaticLimitsAllow($m,time())) continue;
            sendReply((int)$m['id'],$answer,true);
        } } catch (RuntimeException $e) {
            if (in_array($e->getMessage(),['ที่อยู่อีเมลไม่ถูกต้อง','ต้องตรวจอีเมลผู้รับโดยเจ้าหน้าที่'],true)) {
                query("UPDATE messages SET status='review',reason=? WHERE id=?",[$e->getMessage(),$m['id']]);
                query("UPDATE mail_workflow SET case_state='waiting' WHERE message_id=?",[$m['id']]);
                continue;
            }
            throw $e;
        }
        if (++$done>=5) break;
    }
}
function thaiTime(string|int $utc): string {
    if ($utc==='' || $utc===0) return 'ยังไม่มี';
    try { return (new DateTimeImmutable(is_int($utc)?'@'.$utc:$utc,new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Bangkok'))->format('d/m/Y H:i'); }
    catch(Throwable) { return 'ยังไม่มี'; }
}
function statusLabel(string $status): string {
    return ['review'=>'รอเจ้าหน้าที่','ready'=>'มีคำตอบแนะนำ','skipped'=>'ไม่ตอบอัตโนมัติ','drafted'=>'สร้างฉบับร่างแล้ว',
        'creating'=>'กำลังสร้างร่าง / รอตรวจผล','sending'=>'กำลังส่ง / รอตรวจผล','sent'=>'ส่งแล้ว','uncertain'=>'ต้องตรวจผลใน Gmail','expired'=>'ล้างเนื้อหาแล้ว'][$status]??$status;
}
