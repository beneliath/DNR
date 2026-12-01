<?php
declare(strict_types=1);
if(getenv('DNR_INTEGRATION_TEST')!=='1'||getenv('DNR_INTEGRATION_TARGET')!=='disposable')throw new RuntimeException('Disposable suite required.');
require_once '/var/www/html/bootstrap.php';
$username='ses-alert-admin-'.bin2hex(random_bytes(5));
// SES alerts require a verified administrator, but this fixture must not join unrelated digest queues.
$conn->execute_query("INSERT INTO users(username,email,email_verified_at,password,role,account_status,task_digest_enabled) VALUES (?,?,UTC_TIMESTAMP(),?,'admin','active',0)",[$username,$username.'@example.test',password_hash(bin2hex(random_bytes(32)),PASSWORD_DEFAULT)]);
echo "Verified administrator fixture prepared; no email sent.\n";
