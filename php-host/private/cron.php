<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/lib.php';
try {
    $n = withLock(function() {
        // Retention precedes Gmail so expired OAuth cannot prevent cleanup.
        if(time()-(int)setting('maintenance_epoch','0')>3600) {
            maintainStorage(true); put('maintenance_epoch',(string)time());
        }
        try { $count=syncInbox(); }
        catch(Throwable $e) {
            put('last_error',gmdate('c').' ตรวจอีเมลไม่สำเร็จ กรุณาตรวจการเชื่อมต่อและพื้นที่');
            try { runNotifications(); } catch(Throwable) { put('line_status','ตรวจงานแจ้งเตือนไม่สำเร็จ'); }
            throw $e;
        }
        try { runNotifications(); } catch(Throwable) { put('line_status','ตรวจงานแจ้งเตือนไม่สำเร็จ'); }
        return $count;
    });
    echo gmdate('c') . " OK new=$n\n";
} catch (Throwable $e) {
    $message = $e->getMessage();
    if (str_contains($message, 'มีงานกำลังทำงานอยู่')) { echo "SKIP busy\n"; exit(0); }
    // Do not log SQL exceptions containing message data or credentials.
    $safe = $e instanceof PDOException ? 'Database error: ตรวจการตั้งค่าและตาราง' : $message;
    try { put('last_error', gmdate('c') . ' ' . $safe); } catch (Throwable) {}
    fwrite(STDERR, gmdate('c') . ' ERROR ' . $safe . "\n"); exit(1);
}
