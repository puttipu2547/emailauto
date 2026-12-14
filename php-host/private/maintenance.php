<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require __DIR__.'/lib.php';
try {
    $apply=in_array('--apply',$argv,true);
    $n=withLock(fn()=>maintainStorage($apply));
    echo ($apply?'APPLIED':'DRY RUN').": $n messages (max 500 per run); Gmail originals untouched\n";
    echo json_encode(storageSnapshot(),JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
} catch(Throwable){fwrite(STDERR,"Maintenance failed; check configuration/database/permissions.\n");exit(1);}
