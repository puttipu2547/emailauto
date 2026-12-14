<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
foreach (['curl','pdo','pdo_mysql','openssl','session'] as $extension) {
    if (!extension_loaded($extension)) { fwrite(STDERR, "Missing extension: $extension\n"); exit(1); }
}
$stage = 'configuration file';
try {
    if (!is_readable(__DIR__ . '/config.php')) throw new RuntimeException('config.php missing or not readable');
    $c = require __DIR__ . '/config.php';
    if (!is_array($c)) throw new RuntimeException('config.php must return an array');
    foreach (['base_url','db_dsn','db_user','db_password','admin_password_hash','encryption_key'] as $name) {
        if (!is_string($c[$name] ?? null) || trim($c[$name]) === '' || $c[$name] === 'REPLACE_ME') {
            throw new RuntimeException('Missing or placeholder setting: ' . $name);
        }
    }
    if (!str_starts_with($c['base_url'],'https://')) throw new RuntimeException('base_url must start with https://');
    if ((password_get_info($c['admin_password_hash'])['algoName'] ?? 'unknown') === 'unknown') {
        throw new RuntimeException('admin_password_hash is not a recognized password hash. Copy the complete generated hash, including its leading $');
    }
    require __DIR__ . '/lib.php';
    $key = base64_decode($c['encryption_key'], true);
    if (!function_exists('tokenKey') && ($key === false || strlen($key) !== 32)) {
        throw new RuntimeException('Old lib.php does not support custom encryption phrases. Upload the updated lib.php');
    }
    config(); echo "PASS configuration\n";
    $stage = 'database connection';
    db(); echo "PASS database connection\n";
    foreach (['settings','knowledge','messages','login_attempts'] as $table) {
        $stage = 'table ' . $table;
        query('SELECT 1 FROM ' . $table . ' LIMIT 1');
        echo "PASS $stage\n";
    }
    $stage = 'database lock';
    withLock(fn() => true);
    if (function_exists('automationInstalled')) {
        echo automationInstalled() ? "PASS automation tables\n" : "INFO import migration-003-automation.sql for send/mode controls\n";
        echo 'Mode: ' . automationState()['mode'] . "\n";
    }
    if (function_exists('admissionsInstalled')) {
        echo admissionsInstalled() ? "PASS admission_sources\n" : "INFO admissions upload module: import migration-002-admissions.sql to enable\n";
        foreach (['fileinfo','iconv','zlib'] as $extension) {
            if (!extension_loaded($extension)) echo "INFO PDF upload needs PHP extension: $extension (text entry still available)\n";
        }
        echo is_file(__DIR__.'/vendor/autoload.php') ? "PASS PDF library present\n" : "INFO PDF text extraction library not uploaded\n";
    }
    echo "OK: PHP, configuration, database, schema, database lock\n";
    echo "Callback: " . config()['base_url'] . "/?action=callback\n";
    echo "Connected: " . (setting('token') !== '' ? 'yes' : 'no') . "\n";
} catch (Throwable $e) {
    fwrite(STDERR, "FAIL stage: $stage\n");
    if ($e instanceof PDOException) {
        $driver = (int)($e->errorInfo[1] ?? 0);
        $hints = [1045=>'Database username/password rejected.',1044=>'Database user lacks access to this database.',
                  1049=>'Database name does not exist.',1146=>'Table missing: import schema.sql into the configured database.',
                  1142=>'Database user lacks table permissions.',2002=>'Cannot reach MySQL: check host, socket and service.',
                  2005=>'Cannot resolve database host.',2006=>'MySQL connection lost.'];
        fwrite(STDERR, 'SQLSTATE: ' . $e->getCode() . '; driver code: ' . $driver . "\n");
        fwrite(STDERR, ($hints[$driver] ?? 'Check database configuration and permissions.') . "\n");
    } elseif ($e instanceof ParseError) {
        fwrite(STDERR, 'PHP syntax error on line ' . $e->getLine() . '. Check quotes, commas and brackets; do not share config values.' . "\n");
    } elseif ($e instanceof RuntimeException && $stage === 'configuration file') {
        // Only show our own validation messages. Provider/DB errors never reach this branch.
        fwrite(STDERR, $e->getMessage() . "\n");
    } else {
        fwrite(STDERR, "Check this stage's configuration and PHP modules; secret values are intentionally omitted.\n");
    }
    exit(1);
}
