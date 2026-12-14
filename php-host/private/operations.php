<?php
declare(strict_types=1);
function storagePolicy(): array {
    return ['documents_bytes'=>200*1024*1024,'database_bytes'=>256*1024*1024,'minimum_free_bytes'=>512*1024*1024,'content_days'=>30];
}
function documentUsage(): int {
    $dir=__DIR__.'/uploads'; $bytes=0;
    if (!is_dir($dir)) return 0;
    foreach(new DirectoryIterator($dir) as $file) {
        if ($file->isLink()) throw new RuntimeException('พบ symbolic link ใน uploads กรุณาให้ผู้ดูแลตรวจ ไม่คำนวณพื้นที่แบบไม่ครบ');
        if ($file->isFile()) $bytes+=$file->getSize();
    }
    return $bytes;
}
function storageSnapshot(): array {
    // Only this application's tables; no cross-site database scan.
    $names=['settings','knowledge','messages','login_attempts','admission_sources','mail_workflow','delivery_attempts'];
    $marks=implode(',',array_fill(0,count($names),'?'));
    $size=query('SELECT COALESCE(SUM(DATA_LENGTH+INDEX_LENGTH),0) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('.$marks.')',$names)->fetchColumn();
    $free=@disk_free_space(__DIR__);
    return ['documents'=>documentUsage(),'database'=>(int)$size,'free'=>$free===false?null:(int)$free,'at'=>time()];
}
function storagePressure(array $s,int $incoming=0): array {
    $p=storagePolicy(); $reasons=[];
    if ($s['documents']+$incoming>$p['documents_bytes']) $reasons[]='ไฟล์ประกาศถึงเพดาน 200 MB';
    if ($s['database']>=$p['database_bytes']) $reasons[]='ฐานข้อมูลแอปถึงเพดานประมาณ 256 MB';
    if ($s['free']===null) $reasons[]='อ่านพื้นที่ว่างดิสก์ไม่ได้';
    elseif ($s['free']-$incoming<$p['minimum_free_bytes']) $reasons[]='ดิสก์เหลือว่างต่ำกว่า 512 MB';
    return $reasons;
}
function requireStorage(int $incoming=0,bool $document=false): void {
    $s=storageSnapshot();
    if (!$document) $s['documents']=0; // PDF quota must not stop incoming student email.
    $reasons=storagePressure($s,$incoming);
    put('storage_last',json_encode($s,JSON_THROW_ON_ERROR));
    if ($reasons) throw new RuntimeException('พักรับข้อมูลใหม่: '.implode(' / ',$reasons).' ข้อมูลเดิมยังอยู่');
}
function retentionCandidates(): array {
    $cutoff=gmdate('Y-m-d H:i:s',time()-storagePolicy()['content_days']*86400);
    return query("SELECT id FROM messages WHERE created_at<? AND (headers_json<>'{}' OR preview<>'' OR reply<>'' OR sender<>'' OR subject<>'') ORDER BY id LIMIT 500",[$cutoff])->fetchAll(PDO::FETCH_COLUMN);
}
function maintainStorage(bool $apply=false): int {
    $ids=retentionCandidates();
    if (!$apply) return count($ids);
    if ($ids) {
        $marks=implode(',',array_fill(0,count($ids),'?'));
        db()->beginTransaction();
        try {
            query("UPDATE messages SET sender='',subject='',preview='',headers_json='{}',reply='',reason='ล้างเนื้อหาครบ 30 วัน',status=CASE WHEN status IN ('review','ready','skipped') THEN 'expired' ELSE status END WHERE id IN ($marks)",$ids);
            if (automationInstalled()) query("UPDATE mail_workflow SET attachments_json='[]' WHERE message_id IN ($marks)",$ids);
            db()->commit();
        } catch(Throwable $e) { db()->rollBack(); throw $e; }
    }
    query('DELETE FROM login_attempts WHERE started<?',[time()-86400]);
    put('maintenance_last',gmdate('c'));
    return count($ids);
}
function notificationConfig(): array {
    $c=json_decode(setting('line_config','{}'),true);
    return array_merge(['enabled'=>false,'recipient'=>'','token'=>''],is_array($c)?$c:[]);
}
function saveNotificationConfig(array $input): void {
    $c=notificationConfig();
    $enabled=isset($input['line_enabled']); $recipient=trim((string)($input['line_recipient']??''));
    $token=trim((string)($input['line_token']??''));
    if ($recipient!=='' && !preg_match('/^U[0-9a-f]{32}$/i',$recipient)) throw new RuntimeException('ใช้ LINE user ID ที่ขึ้นต้น U ตามด้วยอักขระ 32 ตัว');
    if ($token!=='' && (strlen($token)>2000 || preg_match('/[\r\n]/',$token))) throw new RuntimeException('รูปแบบ LINE token ไม่ถูกต้อง');
    if ($token!=='') $c['token']=encrypted($token);
    if ($enabled && ($recipient==='' || $c['token']==='')) throw new RuntimeException('กรอก LINE user ID และ Channel access token ก่อนเปิด');
    $c['enabled']=$enabled; $c['recipient']=$recipient;
    put('line_config',json_encode($c,JSON_THROW_ON_ERROR));
    // Discard pending message for old destination, never deliver it to a new one.
    put('line_pending',''); put('line_status','บันทึกแล้ว รอ Cron ตรวจงานครั้งถัดไป');
}
function linePush(string $token,array $body,string $key): void {
    $ch=curl_init('https://api.line.me/v2/bot/message/push');
    curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>json_encode($body,JSON_THROW_ON_ERROR),CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>20,CURLOPT_PROTOCOLS_STR=>'https',CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_HTTPHEADER=>['Content-Type: application/json','Authorization: Bearer '.$token,'X-Line-Retry-Key: '.$key]]);
    $result=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
    if ($result===false || !in_array($status,[200,409],true)) throw new RuntimeException('LINE API HTTP '.$status.' ตรวจ token ผู้รับ และโควตา');
}
function notificationSummary(): array {
    $mailbox=setting('mailbox');
    $join=automationInstalled()?" LEFT JOIN mail_workflow w ON w.message_id=m.id ":'';
    $where=automationInstalled()?" AND COALESCE(w.case_state,'new')<>'done'":'';
    $pending=automationInstalled()?"(m.status IN ('review','ready','drafted','uncertain','sending','creating') OR (w.category='documents' AND m.status='sent'))":"m.status IN ('review','ready','drafted','uncertain','sending','creating')";
    $row=query("SELECT COUNT(*) AS n,COALESCE(MAX(m.id),0) AS latest FROM messages m $join WHERE m.mailbox=? AND $pending $where",[$mailbox])->fetch();
    $issues=[];
    if (setting('last_error')!=='') $issues[]='ตรวจอีเมลไม่สำเร็จ';
    $last=setting('last_success');
    if (setting('token')!=='' && ($last==='' || strtotime($last)<time()-900)) $issues[]='ไม่พบการตรวจอีเมลสำเร็จใน 15 นาที';
    $s=storageSnapshot();
    $p=storagePolicy();
    if ($s['documents']>=.8*$p['documents_bytes'] || $s['database']>=.8*$p['database_bytes'] || $s['free']===null || $s['free']<2*$p['minimum_free_bytes']) $issues[]='พื้นที่ควรตรวจสอบ';
    return ['count'=>(int)$row['n'],'latest'=>(int)$row['latest'],'issues'=>$issues];
}
/** One bounded digest, not a row per email. Transport injectable for offline tests. */
function runNotifications(?callable $transport=null): void {
    $c=notificationConfig(); if (!$c['enabled']) return;
    $now=time(); $pending=json_decode(setting('line_pending','null'),true);
    if ($pending && $now-$pending['created']>=20*3600) {
        // Never automatically replace an ambiguous request with a new retry key.
        put('line_status','ผลแจ้งเตือนค้างเกิน 20 ชั่วโมง กรุณาตรวจ LINE และบันทึกการตั้งค่าใหม่เพื่อปลดล็อก');return;
    }
    $last=json_decode(setting('line_last','{}'),true)?:[];
    if ($pending && $now<($pending['next']??0)) return;
    if (!$pending) {
        $summary=notificationSummary(); $sig=hash('sha256',json_encode($summary));
        if ($summary['count']===0 && !$summary['issues']) return;
        if ($now-(int)($last['at']??0)<900) return;
        if (($last['signature']??'')===$sig && $now-(int)($last['at']??0)<4*3600) return;
        $hex=bin2hex(random_bytes(16));$key=substr($hex,0,8).'-'.substr($hex,8,4).'-4'.substr($hex,13,3).'-a'.substr($hex,17,3).'-'.substr($hex,20,12);
        $text='Admissions Desk: มีงานรอดูแล '.$summary['count'].' เรื่อง';
        if ($summary['issues']) $text.="\n".implode(' / ',$summary['issues']);
        $text.="\nเปิดตรวจ: ".config()['base_url'].'/?view=inbox';
        $pending=['created'=>$now,'next'=>$now,'signature'=>$sig,'key'=>$key,'body'=>['to'=>$c['recipient'],'messages'=>[['type'=>'text','text'=>$text]]]];
        put('line_pending',json_encode($pending,JSON_THROW_ON_ERROR));
    }
    try {
        ($transport??'linePush')(decrypted($c['token']),$pending['body'],$pending['key']);
        put('line_last',json_encode(['at'=>$now,'signature'=>$pending['signature']],JSON_THROW_ON_ERROR));
        put('line_pending',''); put('line_status','LINE รับคำขอแล้ว '.gmdate('c').' (ไม่ยืนยันการอ่าน)');
    } catch(Throwable) {
        $pending['next']=$now+900;put('line_pending',json_encode($pending,JSON_THROW_ON_ERROR));
        put('line_status','ส่ง LINE ไม่สำเร็จ จะลองใหม่หลัง 15 นาทีด้วยรหัสเดิม กรุณาตรวจ token/โควตา');
    }
}
