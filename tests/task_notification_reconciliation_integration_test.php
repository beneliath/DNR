<?php
declare(strict_types=1);
if (getenv('DNR_INTEGRATION_TEST') !== '1' || getenv('DNR_INTEGRATION_TARGET') !== 'disposable') {
    exit("Task notification reconciliation requires a disposable database.\n");
}
ob_start();
$source = getenv('DNR_TEST_SOURCE_DIR') ?: __DIR__ . '/../src';
require_once $source . '/bootstrap.php';
require_once $source . '/task_notification_reconciliation.php';
require_once $source . '/queue_health_helpers.php';
require_once $source . '/email_delivery_claim_helpers.php';
require_once __DIR__ . '/integration_auth_helpers.php';
$db = applicationDatabaseConnection();
$password = configurationSecret('DNR_TEST_MAIL_DISPATCH_PASSWORD');
if ($password === '') throw new RuntimeException('Restricted dispatch credentials required.');
$worker = new mysqli(getenv('DB_HOST') ?: 'db', 'dnrmaildispatch', $password, getenv('MYSQL_DATABASE') ?: 'dnr');
$worker->set_charset('utf8mb4');
$checks = 0; $users = []; $sessions = [];
$expect = static function (bool $ok, string $message) use (&$checks): void {
    if (!$ok) throw new RuntimeException($message);
    $checks++;
};
$reject = static function (callable $action, string $message) use ($expect): void {
    try { $action(); } catch (InvalidArgumentException|DomainException $error) { $expect(true, $message); return; }
    $expect(false, $message);
};
$request = static function (string $cookie = '', ?array $post = null): array {
    $curl = curl_init('http://127.0.0.1/task_notification_review.php');
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_HEADER=>true, CURLOPT_COOKIE=>$cookie, CURLOPT_TIMEOUT=>20]);
    if ($post !== null) curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($post));
    $raw = curl_exec($curl);
    if (!is_string($raw)) throw new RuntimeException(curl_error($curl));
    return ['status'=>curl_getinfo($curl, CURLINFO_RESPONSE_CODE), 'body'=>substr($raw, curl_getinfo($curl, CURLINFO_HEADER_SIZE))];
};
$row = static fn(int $id): array => $worker->execute_query('SELECT * FROM notification_outbox WHERE id=?', [$id])->fetch_assoc();
$uncertain = static fn(): int => array_column(applicationQueueHealth($db)['queues'], 'uncertain', 'key')['task_mail'];
$originalCount = $uncertain();
try {
    foreach (['admin','editor','inactive'] as $role) {
        $name = 'task-review-' . $role . '-' . bin2hex(random_bytes(5));
        $assignedRole = $role === 'inactive' ? 'admin' : $role;
        $db->execute_query("INSERT INTO users(username,password,role,account_status) VALUES (?,?,?,'active')",
            [$name,password_hash($name,PASSWORD_DEFAULT),$assignedRole]);
        $users[$role] = (int)$db->insert_id;
        session_id('task-review-' . bin2hex(random_bytes(16))); startSecureSession();
        $_SESSION = ['user_id'=>$users[$role], 'username'=>$name, 'role'=>$assignedRole,
            'authenticated_role'=>$assignedRole, 'auth_complete'=>true, '_csrf_token'=>bin2hex(random_bytes(32))];
        completeIntegrationTestMfaSession();
        $sessions[$role] = ['id'=>session_id(), 'cookie'=>session_name().'='.session_id(), 'csrf'=>$_SESSION['_csrf_token']];
        session_write_close();
    }
    $db->execute_query("UPDATE users SET account_status='inactive' WHERE id=?", [$users['inactive']]);
    $make = static function (string $state = 'delivery_uncertain') use ($worker, $users): int {
        static $offset = 0;
        $worker->execute_query("INSERT INTO notification_outbox(user_id,notification_type,digest_date,status,attempts,payload_ciphertext,recipient_hash,
            smtp_message_id,claim_token,delivery_started_at,processing_started_at,last_error)
            VALUES (?,'daily_task_digest',DATE_SUB(UTC_DATE(),INTERVAL ? DAY),?,1,'encrypted-fixture',UNHEX(SHA2('fixture@example.test',256)),?,?,
                UTC_TIMESTAMP()-INTERVAL 60 SECOND,UTC_TIMESTAMP()-INTERVAL 60 SECOND,'SMTP acceptance could not be confirmed.')",
            [$users['admin'],++$offset,$state,'<fixture-'.bin2hex(random_bytes(12)).'@dnr.invalid>',bin2hex(random_bytes(16))]);
        return (int)$worker->insert_id;
    };
    $id = $make(); $before = $row($id);
    $expect($uncertain() === $originalCount+1, 'New uncertain task deliveries must alert');
    foreach (['SELECT payload_ciphertext FROM notification_outbox LIMIT 1', 'SELECT claim_token FROM notification_outbox LIMIT 1'] as $sql) {
        $denied = false;
        try { $db->query($sql); } catch (mysqli_sql_exception $error) { $denied = in_array($error->getCode(), [1142,1143], true); }
        $expect($denied, 'The review route must not gain access to encrypted bodies or worker claim tokens');
    }
    $expect($request()['status'] === 302, 'Review requires authentication');
    $expect($request($sessions['editor']['cookie'])['status'] === 403, 'Editors cannot open review');
    $page = $request($sessions['admin']['cookie']);
    $expect($page['status'] === 200 && !preg_match('/(?:Warning|Fatal error):/', $page['body']), 'Admin review renders cleanly');
    $dom = new DOMDocument(); @$dom->loadHTML($page['body']); $xpath = new DOMXPath($dom);
    $form = $xpath->query('//form[input[@name="id" and @value="'.$id.'"]]')->item(0);
    $expect($form !== null, 'The notification has its own review form');
    $post = [];
    foreach ($xpath->query('.//input[@type="hidden"]', $form) as $input) $post[$input->getAttribute('name')] = $input->getAttribute('value');
    $note = trim('<script>fixture</script>' . str_repeat('évidence ', 40));
    $post += ['outcome'=>'unknown', 'note'=>$note, 'confirmed'=>'1'];
    $expect($request($sessions['admin']['cookie'], array_replace($post,['csrf_token'=>'bad']))['status'] === 400, 'CSRF validation blocks an invalid token');
    $expect($request($sessions['editor']['cookie'], array_replace($post,['csrf_token'=>$sessions['editor']['csrf']]))['status'] === 403, 'Direct editor POST is forbidden');
    $expect($request($sessions['admin']['cookie'], array_replace($post,['confirmed'=>'0']))['status'] === 303 && $row($id)['reconciled_at'] === null, 'Explicit evidence confirmation is required');
    $expect($request($sessions['admin']['cookie'], $post)['status'] === 303, 'Admin can submit an unknown-outcome review');
    $after = $row($id);
    $expect($after['status'] === 'delivery_uncertain' && $after['reconciliation_outcome'] === 'unknown'
        && $after['reconciliation_note'] === $note, 'Unknown outcomes retain their true state and full evidence');
    foreach (['attempts','smtp_message_id','payload_ciphertext','delivery_started_at','last_error','sent_at','claim_token'] as $field) {
        $expect($after[$field] === $before[$field], 'Review must not alter original delivery evidence: ' . $field);
    }
    $expect($uncertain() === $originalCount, 'A reviewed unknown outcome no longer repeats an alert');
    $page = $request($sessions['admin']['cookie']);
    $expect(!str_contains($page['body'], '<script>fixture</script>') && str_contains($page['body'], '&lt;script&gt;fixture'), 'Evidence is escaped in HTML');
    $proof = taskNotificationReviewProof($after);
    $reject(fn()=>reconcileTaskNotification($db,$id,$proof,$users['editor'],'accepted','receipt'), 'The helper independently checks administrator role');
    $reject(fn()=>reconcileTaskNotification($db,$id,$proof,$users['inactive'],'accepted','receipt'), 'An inactive administrator cannot reconcile');
    $reject(fn()=>reconcileTaskNotification($db,$id,taskNotificationReviewProof($before),$users['admin'],'accepted','receipt'), 'A stale form cannot overwrite another review');
    $reject(fn()=>reconcileTaskNotification($db,$id,$proof,$users['admin'],'accepted','receipt','2000-01-01T00:00:00'), 'Provider acceptance cannot precede sending');
    $acceptedAt = gmdate('Y-m-d\TH:i:s', time()-30);
    reconcileTaskNotification($db,$id,$proof,$users['admin'],'accepted','Proton Sent UID 123; matched exact Message-ID',$acceptedAt);
    $accepted = $row($id);
    $expect($accepted['status'] === 'sent' && $accepted['payload_ciphertext'] === null
        && $accepted['sent_at'] === str_replace('T',' ',$acceptedAt), 'A later verified receipt resolves uncertainty without a send');
    foreach (['attempts','smtp_message_id','delivery_started_at','last_error','claim_token'] as $field) $expect($accepted[$field] === $before[$field], 'Acceptance preserves attempt evidence: '.$field);
    $reject(fn()=>reconcileTaskNotification($db,$id,$proof,$users['admin'],'accepted','receipt'), 'Repeated submission cannot resolve twice');
    $audits = $db->execute_query("SELECT details FROM security_audit_log WHERE entity_type='notification_outbox' AND entity_id=? AND event_type='task_notification_reconciled' ORDER BY id", [$id])->fetch_all(MYSQLI_ASSOC);
    $expect(count($audits) === 2 && str_contains($audits[0]['details'],'Outcome: unknown') && str_contains($audits[1]['details'],'Outcome: accepted'), 'Both reviews have durable audit events');
    $evidence = $db->execute_query("SELECT details FROM security_audit_log WHERE entity_type='notification_outbox' AND entity_id=? AND event_type='task_notification_review_evidence' ORDER BY id", [$id])->fetch_all(MYSQLI_ASSOC);
    $text = implode('', array_map(static fn(array $event): string => preg_replace('/^Evidence \d+: /','',$event['details']),$evidence));
    $expect(str_starts_with($text,$note), 'All original Unicode evidence survives a later receipt');
    $fresh = $make();
    $expect($uncertain() === $originalCount+1, 'A new uncertain delivery still alerts after an older review');
    $stale = taskNotificationReviewProof($row($fresh));
    $worker->execute_query('UPDATE notification_outbox SET attempts=attempts+1 WHERE id=?',[$fresh]);
    $reject(fn()=>reconcileTaskNotification($db,$fresh,$stale,$users['admin'],'accepted','receipt'), 'A changed attempt invalidates its review proof');
    reconcileTaskNotification($db,$fresh,taskNotificationReviewProof($row($fresh)),$users['admin'],'accepted','Provider receipt; timestamp unavailable');
    $expect($row($fresh)['sent_at'] === null, 'Do not invent a provider timestamp');
    $pending = $make('pending');
    $reject(fn()=>reconcileTaskNotification($db,$pending,taskNotificationReviewProof($row($pending)),$users['admin'],'accepted','receipt'), 'Queued mail cannot be reconciled as sent');

    $active = $make('processing'); $lost = $make('processing');
    $activeBefore = $row($active);
    $refresh = smtpDeliveryProgress($worker,'notification_outbox',$active,$activeBefore['claim_token']);
    $wrong = smtpDeliveryProgress($worker,'notification_outbox',$lost,'not-current');
    $worker->execute_query('UPDATE notification_outbox SET processing_started_at=UTC_TIMESTAMP()-INTERVAL 540 SECOND WHERE id=?',[$active]);
    $worker->execute_query('UPDATE notification_outbox SET processing_started_at=UTC_TIMESTAMP()-INTERVAL 590 SECOND WHERE id=?',[$lost]);
    sleep(16);
    $refresh();
    $expect(strtotime($row($active)['processing_started_at'].' UTC') >= time()-2, 'Active final-ACK waiting renews the queue lease');
    $expect($row($active)['delivery_started_at'] === $activeBefore['delivery_started_at'] && $row($active)['attempts'] === $activeBefore['attempts'], 'Renewal retains original send time and attempt count');
    $failed = false; try { $wrong(); } catch (RuntimeException) { $failed = true; }
    $expect($failed, 'An obsolete claim cannot renew a newer worker claim');
    expireUncertainEmailDeliveries($worker,'notification_outbox',600);
    $expect($row($active)['status'] === 'processing' && $row($lost)['status'] === 'delivery_uncertain', 'Only the abandoned claim expires while SMTP is waiting');
    echo json_encode(['task_notification_reconciliation_checks'=>$checks],JSON_THROW_ON_ERROR)."\n";
} finally {
    foreach ($users as $id) $db->execute_query('DELETE FROM users WHERE id=?',[$id]);
    foreach ($sessions as $session) {
        session_id($session['id']); startSecureSession(); session_destroy();
    }
}
