<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require __DIR__ . '/lib.php';
function check(bool $value, string $label): void {
    if (!$value) { fwrite(STDERR, "FAIL $label\n"); exit(1); }
    echo "PASS $label\n";
}
$k = ['title'=>'Documents','keywords'=>'เอกสาร,documents','answer'=>'ข้อมูลทดสอบ','approved'=>0];
$h = ['from'=>'applicant@example.com'];
check(suggestion('เอกสาร',$h,[$k],'admissions@example.com')[2] === 'review', 'unapproved answer excluded');
$k['approved'] = 1;
check(suggestion('เอกสาร',$h,[$k],'admissions@example.com')[2] === 'ready', 'approved answer matched');
check(suggestion('เอกสาร',$h,[$k,$k],'admissions@example.com')[2] === 'review', 'ambiguous answers escalate');
check(suggestion('สถานะเอกสาร',$h,[$k],'admissions@example.com')[2] === 'review', 'personal status escalates');
check(suggestion('เอกสาร',$h+['auto-submitted'=>'auto-replied'],[$k],'admissions@example.com')[2] === 'skipped', 'automated mail skipped');
check(suggestion('เอกสาร',['from'=>'admissions@example.com'],[$k],'admissions@example.com')[2] === 'skipped', 'self mail skipped');
$specific=$k+['source_programme'=>'บัญชีบัณฑิต'];
check(suggestion('เอกสาร',$h,[$specific],'admissions@example.com')[2] === 'review','programme-specific answer cannot answer generic question');
check(suggestion('เอกสาร บัญชีบัณฑิต',$h,[$specific],'admissions@example.com')[2] === 'ready','programme-specific question matches correct source');
$m = ['headers_json'=>json_encode($h+['reply-to'=>'Officer <reply@example.com>','message-id'=>'<test@example.com>']), 'subject'=>'เอกสาร'];
$raw = mimeReply($m,'ข้อความทดสอบ');
check(str_contains($raw,'To: reply@example.com') && str_contains($raw,'In-Reply-To: <test@example.com>'), 'reply recipient and thread headers preserved');
$m['headers_json'] = json_encode(['from'=>"victim@example.com\r\nBcc: other@example.com"]);
try { mimeReply($m,'test'); check(false,'header injection rejected'); }
catch (RuntimeException) { check(true,'header injection rejected'); }
$secret = 'วลีทดสอบที่ตั้งเอง-ไม่ใช่กุญแจใช้งานจริง';
$cipher = encrypted('test-token', $secret);
check(decrypted($cipher, $secret) === 'test-token', 'custom Thai phrase encrypts and decrypts');
check(encrypted('test-token', $secret) !== $cipher, 'each encryption uses fresh randomness');
try { decrypted($cipher, 'wrong phrase'); check(false,'wrong key rejected'); }
catch (RuntimeException) { check(true,'wrong key rejected'); }
$changed = base64_decode(substr($cipher,3),true); $changed[44] = chr(ord($changed[44]) ^ 1);
try { decrypted('v2:'.base64_encode($changed), $secret); check(false,'tampered token rejected'); }
catch (RuntimeException) { check(true,'tampered token rejected'); }
$oldKey = random_bytes(32); $oldIv = random_bytes(12); $oldTag = '';
$oldCipher = openssl_encrypt('old-token','aes-256-gcm',$oldKey,OPENSSL_RAW_DATA,$oldIv,$oldTag);
check(decrypted(base64_encode($oldIv.$oldTag.$oldCipher),base64_encode($oldKey)) === 'old-token', 'original Base64 keys and stored tokens remain compatible');
check(decrypted(encrypted('new-token',base64_encode($oldKey)),base64_encode($oldKey)) === 'new-token', 'Base64 keys work with new token format');
echo "All offline checks passed. OAuth, MySQL and Gmail draft writes require integration testing.\n";
