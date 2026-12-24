<?php
declare(strict_types=1);
if(getenv('DNR_INTEGRATION_TEST')!=='1'||getenv('DNR_INTEGRATION_TARGET')!=='disposable')throw new RuntimeException('Disposable suite required.');
require_once '/var/www/html/bootstrap.php';
$username='ses-alert-admin-'.bin2hex(random_bytes(5));
// SES alerts require a verified administrator, but this fixture must not join unrelated digest queues.
$conn->execute_query("INSERT INTO users(username,email,email_verified_at,password,role,account_status,task_digest_enabled) VALUES (?,?,UTC_TIMESTAMP(),?,'admin','active',0)",[$username,$username.'@example.test',password_hash(bin2hex(random_bytes(32)),PASSWORD_DEFAULT)]);
echo "Verified administrator fixture prepared; no email sent.\n";

// Make part of the retired synthetic newsletter available to the restricted
// worker for a throughput check. Keep it cancelled until the worker test starts.
$scale = $conn->query("SELECT d.id, d.campaign_id FROM marketing_campaign_deliveries d
    JOIN marketing_campaigns c ON c.id=d.campaign_id AND c.audience_id=d.audience_id
    WHERE d.audience_id=1 AND c.name='Large confirmation no-send fixture' AND d.state='cancelled'")->fetch_assoc();
if (!$scale) throw new RuntimeException('Missing disposable large newsletter.');
$conn->execute_query("UPDATE marketing_campaigns SET deleted_at=NULL WHERE id=?", [$scale['campaign_id']]);
$count = 100 * max(1, min(8, (int)getenv('DNR_SES_BENCHMARK_PASSES'))) + 28;
$conn->execute_query("UPDATE marketing_contacts SET is_archived=0,deleted_at=NULL,email_status='subscribed'
    WHERE id IN (SELECT contact_id FROM (SELECT contact_id FROM marketing_campaign_recipients
        WHERE delivery_id=? ORDER BY id DESC LIMIT $count) r) AND email LIKE 'confirm-scale-%@example.invalid'", [$scale['id']]);
