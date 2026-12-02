<?php
/** Create a fictional, already-voided request for localhost view/archive/delete testing. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || getenv('DNR_LOCAL_SAMPLE_DATA') !== 'localhost:8080') {
    exit("Explicit localhost sample-data opt-in required.\n");
}
if (!is_file('/usr/local/etc/php/conf.d/zz-dnr-development.ini')) {
    throw new RuntimeException('Development bind-mounted runtime required.');
}
require_once '/var/www/html/bootstrap.php';
require_once '/var/www/html/reimbursement_helpers.php';
require_once '/var/www/html/reimbursement_submission_helpers.php';
if (currentAccountKey() !== 'shalom-in-messiah'
    || !in_array(parse_url(applicationPublicUrl(''), PHP_URL_HOST), ['localhost', '127.0.0.1'], true)) {
    throw new RuntimeException('Only the localhost primary account may be seeded.');
}

$db = applicationDatabaseConnection();
$marker = 'Local sample dataset: localhost-void-reimbursement-v1';
$json = static fn(array $value): string => json_encode($value, JSON_THROW_ON_ERROR);
$path = null;
// Serialize repeat runs without resetting any archive/delete testing already performed.
if ((int)$db->query("SELECT GET_LOCK('localhost-void-reimbursement-v1',10)")->fetch_row()[0] !== 1) {
    throw new RuntimeException('Another sample-data operation is running.');
}
try {
    lockPersistentFiles();
    $db->begin_transaction();
    try {
        $existing = $db->execute_query('SELECT id,request_hash,status,is_archived FROM reimbursement_requests WHERE bookkeeper_note=? ORDER BY id DESC LIMIT 1 FOR UPDATE', [$marker])->fetch_assoc();
        $created = !$existing;
        if ($existing) {
            if ($existing['status'] !== 'voided') throw new RuntimeException('Existing sample is not a VOID record.');
            $id = (int)$existing['id'];
            $record = reimbursementRecord($db, $id);
            if (!$record) throw new RuntimeException('Existing sample history is unavailable.');
            $expenseIds = array_column($record['context']['items'], 'expense_id');
        } else {
            // Keep the sample with the owner of the existing local reimbursement example.
            $ownerRow = $db->query("SELECT u.id FROM users u JOIN reimbursement_requests r ON r.user_id=u.id WHERE r.id=19 AND u.account_status='active'")->fetch_assoc()
                ?: $db->query("SELECT id FROM users WHERE role='admin' AND account_status='active' ORDER BY id LIMIT 1")->fetch_assoc();
            if (!$ownerRow) throw new RuntimeException('An active local request owner is required.');
            $ownerId = (int)$ownerRow['id'];
            $owner = reimbursementOwner($db, $ownerId);
            $owner['display_name'] = '[SAMPLE VOID] ' . $owner['display_name'];
            $owner['email'] = 'sample-owner@example.invalid';
            $setup = array_replace(reimbursementSetup($db), [
                'account_name'=>'Fictional Localhost Reimbursement Sample',
                'bookkeeper_first_name'=>'Sample', 'bookkeeper_last_name'=>'Bookkeeper',
                'bookkeeper_email'=>'sample-bookkeeper@example.invalid', 'bookkeeper_phone'=>'',
                'cc_email'=>'', 'reviewer_email'=>'',
            ]);
            $center = $db->query("SELECT id,coa_number,description FROM reimbursement_cost_centers WHERE is_archived=0 ORDER BY (coa_number='5294') DESC,id LIMIT 1")->fetch_assoc();
            if (!$center) throw new RuntimeException('An active expense account is required.');
            $date = (new DateTimeImmutable('now', new DateTimeZone('America/Chicago')))->format('Y-m-d');
            $now = $db->query('SELECT UTC_TIMESTAMP()')->fetch_row()[0];
            $reason = 'Fictional localhost sample: the office-supplies amount was entered incorrectly. This request is VOID; its expenses are available for correction and a new request. No email was sent.';
            $hash = bin2hex(random_bytes(8));
            $db->execute_query("INSERT INTO reimbursement_requests (user_id,request_hash,start_date,end_date,status,submitted_at,bookkeeper_note,owner_name_snapshot,voided_at,voided_by,voided_by_label,void_reason,void_expense_count,void_receipt_count,void_total_cents) VALUES (?,?,?,?,'voided',?,?,?,?,?,?,?,2,0,6125)",
                [$ownerId,$hash,$date,$date,$now,$marker,$owner['display_name'],$now,$ownerId,'Local Sample Fixture',$reason]);
            $id = (int)$db->insert_id;
            $items = [];
            foreach ([['Office Supplies',4250], ['Local Travel',1875]] as [$merchant,$amount]) {
                $merchant = '[SAMPLE VOID] ' . $merchant;
                $description = 'Fictional expense from VOID sample request #' . $id . '. Available for correction and rebatching; not a real reimbursement.';
                $db->execute_query('INSERT INTO reimbursement_expenses (user_id,expense_date,merchant,description,amount_cents,cost_center_id) VALUES (?,?,?,?,?,?)',
                    [$ownerId,$date,$merchant,$description,$amount,(int)$center['id']]);
                $items[] = ['expense_id'=>(int)$db->insert_id, 'expense_date'=>$date, 'merchant'=>$merchant,
                    'description'=>$description, 'amount_cents'=>$amount, 'expense_type'=>'expense',
                    'coa_number'=>$center['coa_number'], 'coa_description'=>$center['description']];
            }
            // These are released expenses: intentionally no reimbursement_request_items links.
            $expenseIds = array_column($items, 'expense_id');
            $request = $db->execute_query('SELECT * FROM reimbursement_requests WHERE id=?', [$id])->fetch_assoc();
            $context = ['request'=>$request, 'owner'=>$owner, 'setup'=>$setup, 'items'=>$items, 'receipts'=>[]];
            $context['request']['status'] = 'submitted';
            $path = reimbursementBuildPackage($context);
            $key = storePersistentFileFromPath($db, $path, reimbursementPackageBase($request).'.zip', 'application/zip', filesize($path), hash_file('sha256',$path));
            $snapshot = ['template_version'=>REIMBURSEMENT_SUBMISSION_TEMPLATE_VERSION, 'context'=>$context,
                'recipients'=>['to'=>['sample-bookkeeper@example.invalid'], 'cc'=>['sample-owner@example.invalid'], 'bcc'=>[]], 'deliveries'=>[]];
            $db->execute_query('INSERT INTO reimbursement_submissions (id,attachment_key,snapshot_ciphertext,record_ciphertext) VALUES (?,?,?,?)',
                [$id,$key,\Dnr\Security\ApplicationKey::seal($json($snapshot)),\Dnr\Security\ApplicationKey::seal($json(reimbursementHistoricalRecord($snapshot)))]);
            reimbursementEvent($db,'request',$id,'sample_created','Fictional localhost sample only. No email was sent or queued. Two fictional expenses were left available for rebatching.',$ownerId);
            reimbursementEvent($db,'request',$id,'voided',$reason,$ownerId);
        }
        $latest = $db->execute_query('SELECT MAX(created_at) FROM reimbursement_requests WHERE id<>?', [$id])->fetch_row()[0];
        $db->execute_query('UPDATE reimbursement_requests SET created_at=GREATEST(UTC_TIMESTAMP(),DATE_ADD(COALESCE(?,UTC_TIMESTAMP()),INTERVAL 1 SECOND)) WHERE id=?', [$latest,$id]);
        if ((int)$db->execute_query('SELECT COUNT(*) FROM reimbursement_email_deliveries WHERE request_id=?', [$id])->fetch_row()[0] !== 0) {
            throw new RuntimeException('Sample must not have dispatchable messages.');
        }
        $db->commit();
    } catch (Throwable $e) { $db->rollback(); throw $e; }
    echo $json(['created'=>$created,'request_id'=>$id,'status'=>'VOID','expense_ids'=>$expenseIds,'total'=>'$61.25',
        'url'=>'http://localhost:8080/a/shalom-in-messiah/reimbursement_request.php?id='.$id,
        'external_messages_sent'=>0,'messages_queued'=>0]), "\n";
} finally {
    if ($path !== null) @unlink($path);
    $db->query("SELECT RELEASE_LOCK('localhost-void-reimbursement-v1')");
}
