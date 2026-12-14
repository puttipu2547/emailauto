<?php
declare(strict_types=1);
return [
    'base_url' => 'https://allaround.online/email',
    'db_dsn' => 'mysql:host=localhost;dbname=admissions_email;charset=utf8mb4',
    'db_user' => 'admissions_email',
    'db_password' => 'REPLACE_ME',
    'admin_password_hash' => 'REPLACE_ME',
    // Choose your own private phrase; no Base64 conversion needed.
    // Keep it unchanged after connecting Gmail. Existing Base64 keys also work.
    'encryption_key' => 'REPLACE_ME',
    'google_client_id' => 'REPLACE_ME',
    'google_client_secret' => 'REPLACE_ME',
    // Legacy option retained for older versions. This release uses the web mode control.
    'auto_draft' => false,
];
