<?php
// Included by the disposable reimbursement workflow suite after submission checks.
require_once $source . '/reimbursement_void_helpers.php';
(function () use ($conn, $requestId, $users, $editor, $admin, $reviewer, $input, $source, &$requests, &$expenses, &$deliveryIds): void {
    $path = 'reimbursement_request.php?id=' . $requestId;
    $page = $editor($path);
    $csrf = reimbursementCsrf($page);
    $snapshot = reimbursementSnapshot($conn, $requestId);
    $item = $snapshot['context']['items'][0];
    $expenseId = (int)$item['expense_id'];
    $reason = "Wrong amount entered.\nCorrect <script>alert(1)</script> & recheck receipt.";
    $post = ['action'=>'void','csrf_token'=>$csrf,'reason'=>$reason,'confirm_void'=>'1'];
    expectReimbursement($page['status'] === 200 && str_contains($page['body'], 'data-reimbursement-void-open'), 'Owner sees void action');
    expectReimbursement(str_contains($admin($path)['body'], 'data-reimbursement-void-open'), 'Admin sees void action on another owner request');
    expectReimbursement($reviewer($path, $post)['status'] === 404, 'Unrelated user cannot void another request');
    expectReimbursement($editor($path, array_replace($post,['csrf_token'=>'invalid']))['status'] === 400, 'Void requires CSRF');
    expectReimbursement(str_contains($editor($path, array_replace($post,['reason'=>' ']))['body'], 'Enter the reason'), 'Void requires a reason');
    expectReimbursement(str_contains($editor($path, array_replace($post,['confirm_void'=>'']))['body'], 'Confirm that'), 'Void requires confirmation');
    expectReimbursementRejected(fn()=>voidReimbursementRequest($conn,$requestId,$users['reviewer'],false,'Other owner',true), 'Service enforces ownership');
    $adminPost = array_replace($post, ['csrf_token' => reimbursementCsrf($admin($path))]);
    $archived = $editor('reimbursement_requests.php', ['csrf_token' => $csrf, 'action' => 'archive', 'id' => $requestId]);
    expectReimbursement($archived['status'] === 302, 'Submitted request can be archived before voiding');
    $archivedRequest = $conn->execute_query('SELECT * FROM reimbursement_requests WHERE id=?', [$requestId])->fetch_assoc();
    $archivedItems = $conn->execute_query('SELECT * FROM reimbursement_request_items WHERE request_id=? ORDER BY expense_id', [$requestId])->fetch_all(MYSQLI_ASSOC);
    $archivedDeliveries = $conn->execute_query('SELECT * FROM reimbursement_email_deliveries WHERE request_id=? ORDER BY id', [$requestId])->fetch_all(MYSQLI_ASSOC);
    foreach ([[$editor, $post], [$admin, $adminPost]] as [$client, $stalePost]) {
        $archivedPage = $client($path);
        expectReimbursement($archivedPage['status'] === 200 && !str_contains($archivedPage['body'], 'data-reimbursement-void-open')
            && !str_contains($archivedPage['body'], 'id="reimbursement-void-dialog"'), 'Archived request hides void button and dialog for owner and Admin');
        $rejected = $client($path, $stalePost);
        expectReimbursement($rejected['status'] === 200 && str_contains($rejected['body'], 'Restore this request to Active from the Requests page before voiding it.'),
            'A void form opened before archiving is rejected for owner and Admin');
    }
    expectReimbursementRejected(fn()=>voidReimbursementRequest($conn,$requestId,$users['editor'],false,'Archived owner request',true), 'Service rejects voiding an archived owner request');
    expectReimbursementRejected(fn()=>voidReimbursementRequest($conn,$requestId,$users['admin'],true,'Archived Admin request',true), 'Admin cannot bypass the archive restriction');
    expectReimbursement($conn->execute_query('SELECT * FROM reimbursement_requests WHERE id=?', [$requestId])->fetch_assoc() === $archivedRequest,
        'Rejected void leaves archived request and void metadata unchanged');
    expectReimbursement($conn->execute_query('SELECT * FROM reimbursement_request_items WHERE request_id=? ORDER BY expense_id', [$requestId])->fetch_all(MYSQLI_ASSOC) === $archivedItems,
        'Rejected void keeps archived expenses locked to their request');
    expectReimbursement($conn->execute_query('SELECT * FROM reimbursement_email_deliveries WHERE request_id=? ORDER BY id', [$requestId])->fetch_all(MYSQLI_ASSOC) === $archivedDeliveries,
        'Rejected void neither cancels original deliveries nor queues void notices');
    $restored = $editor('reimbursement_requests.php?show=archived', ['csrf_token' => $csrf, 'action' => 'restore', 'id' => $requestId]);
    expectReimbursement($restored['status'] === 302 && !(int)$conn->execute_query('SELECT is_archived FROM reimbursement_requests WHERE id=?', [$requestId])->fetch_row()[0],
        'Owner can restore the request to Active before voiding');
    foreach ([$editor, $admin] as $client) expectReimbursement(str_contains($client($path)['body'], 'data-reimbursement-void-open'),
        'Restoring the request makes void available again for owner and Admin');
    $delivery = $conn->execute_query("SELECT * FROM reimbursement_email_deliveries WHERE request_id=? AND status='cancelled' ORDER BY id LIMIT 1",[$requestId])->fetch_assoc();
    $did = (int)$delivery['id'];
    $conn->execute_query("UPDATE reimbursement_email_deliveries SET status='processing',processing_started_at=UTC_TIMESTAMP() WHERE id=?",[$did]);
    $claim = stampEmailDeliveryClaim($conn,'reimbursement_email_deliveries',$did);
    startEmailDelivery($conn,'reimbursement_email_deliveries',$did,$claim['claim_token']);
    expectReimbursementRejected(fn()=>voidReimbursementRequest($conn,$requestId,$users['editor'],false,'Wait for SMTP',true), 'In-flight original SMTP must settle before void');
    $conn->execute_query('UPDATE reimbursement_email_deliveries SET delivery_started_at=NULL WHERE id=?',[$did]);
    // A deliberate unique conflict exercises rollback after original-mail cancellation.
    $target = $snapshot['recipients']['to'][0];
    $conn->execute_query("INSERT INTO reimbursement_email_deliveries(request_id,request_hash,recipient_hash,recipient_type,message_kind,status) VALUES (?,?,?,'to','void','failed')",[$requestId,$snapshot['context']['request']['request_hash'],hash('sha256',$target,true)]);
    $conflict = (int)$conn->insert_id;
    try { voidReimbursementRequest($conn,$requestId,$users['editor'],false,'Rollback',true); throw new RuntimeException('Expected queue uniqueness failure'); }
    catch (mysqli_sql_exception $e) { expectReimbursement($e->getCode() === 1062,'Queue failure rolls back void transaction'); }
    expectReimbursement($conn->execute_query('SELECT status FROM reimbursement_requests WHERE id=?',[$requestId])->fetch_row()[0] === 'submitted', 'Failed queue leaves request submitted');
    expectReimbursement($conn->execute_query('SELECT status FROM reimbursement_email_deliveries WHERE id=?',[$did])->fetch_row()[0] === 'processing', 'Failed queue rolls back cancellation');
    expectReimbursement((int)$conn->execute_query('SELECT COUNT(*) FROM reimbursement_request_items WHERE request_id=?',[$requestId])->fetch_row()[0] > 0, 'Failed queue retains expense locks');
    $conn->execute_query('DELETE FROM reimbursement_email_deliveries WHERE id=?',[$conflict]);
    $package = $editor('download_reimbursement.php?id='.$requestId.'&format=zip')['body'];
    $conn->query("UPDATE reimbursement_setup SET bookkeeper_email='changed@example.test',cc_email='changed-cc@example.test' WHERE id=1");
    $result = $editor($path,$post);
    expectReimbursement($result['status'] === 303,'Owner voids submitted request over HTTP');
    preg_match('/^Location: ([^\r\n]+)/m',$result['headers'],$location);
    expectReimbursement(str_starts_with($location[1] ?? '', 'reimbursements.php?state=available&owner_id='.$users['editor'].'&start_date=2026-01-01&end_date=2026-12-31'), 'Voiding redirects to available expenses within original dates and owner');
    $availablePage=$editor($location[1]);
    expectReimbursement($availablePage['status']===200 && str_contains($availablePage['body'],'Notices with your reason are queued') && str_contains($availablePage['body'],'value="'.$expenseId.'"'), 'Redirect shows confirmation and released expense for selection');
    $voided = $conn->execute_query('SELECT * FROM reimbursement_requests WHERE id=?',[$requestId])->fetch_assoc();
    expectReimbursement($voided['status'] === 'voided' && $voided['void_reason'] === $reason && (int)$voided['voided_by'] === $users['editor'],'Void stores reason, actor and status');
    expectReimbursement((int)$conn->execute_query('SELECT COUNT(*) FROM reimbursement_request_items WHERE request_id=?',[$requestId])->fetch_row()[0] === 0,'Void releases active expense associations');
    try { startEmailDelivery($conn,'reimbursement_email_deliveries',$did,$claim['claim_token']); throw new LogicException('Cancelled claim sent'); }
    catch (RuntimeException $e) { expectReimbursement(true,'Original claimed but unsent email cannot start after void'); }
    $notices = $conn->execute_query("SELECT * FROM reimbursement_email_deliveries WHERE request_id=? AND message_kind='void' ORDER BY id",[$requestId])->fetch_all(MYSQLI_ASSOC);
    array_push($deliveryIds, ...array_column($notices,'id'));
    $expected = array_merge(...array_values($snapshot['recipients'])); sort($expected);
    $actual = [];
    foreach ($notices as $notice) {
        $message = decryptQueuedReimbursementEmail($notice['payload_ciphertext']);
        $actual[] = $message['recipient'];
        expectReimbursement(str_contains($message['body'],$reason) && str_contains($message['html_body'],htmlspecialchars($reason,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')), 'Every recipient receives complete reason in text and HTML');
        expectReimbursement(!str_contains($message['html_body'],'<script>') && !str_contains($message['html_body'],'catalog@example.test') && !str_contains($message['body'],'catalog@example.test'), 'Reason is escaped and Bcc is private in message bodies');
        expectReimbursement(!in_array('catalog@example.test',array_merge(...array_values($message['visible_recipients'])),true), 'Bcc does not leak into visible headers');
        expectReimbursement(reimbursementEmailAttachments($conn,$notice,$message) === [],'Void notice carries no payment package');
    }
    sort($actual);
    expectReimbursement($actual === $expected,'Void uses exact original distribution despite changed settings, including owner');
    expectReimbursement(!in_array('changed@example.test',$actual,true),'New bookkeeper does not replace original distribution');
    expectReimbursement($editor('download_reimbursement.php?id='.$requestId.'&format=zip')['body'] === $package,'Voiding preserves original package bytes');
    expectReimbursementRejected(fn()=>recoverReimbursementDelivery($conn,$requestId,$did,$users['editor'],false,'resend_delivery','Stale original action',true),'Original submission cannot be resent after void');
    expectReimbursement($editor($path,array_replace($post,['action'=>'correction']))['status'] === 410,'A stale correction cannot change a voided request');
    expectReimbursementRejected(fn()=>deleteReimbursementRequest($conn,$requestId,$users['admin'],true),'Voided history cannot be deleted');
    $expense = $conn->execute_query('SELECT * FROM reimbursement_expenses WHERE id=?',[$expenseId])->fetch_assoc();
    saveReimbursementExpense($conn,$users['editor'],array_replace($input,['version'=>$expense['version'],'merchant'=>'Corrected replacement merchant','amount'=>'70.00']),[],$expenseId);
    $replacement = createReimbursementRequest($conn,$users['editor'],'2026-01-01','2026-12-31',[$expenseId]); $requests[]=$replacement;
    expectReimbursement(voidReimbursementRequest($conn,$requestId,$users['editor'],false,'Repeated old form',true) === 0,'Repeated void is idempotent');
    expectReimbursement((int)$conn->execute_query('SELECT request_id FROM reimbursement_request_items WHERE expense_id=?',[$expenseId])->fetch_row()[0] === $replacement,'Repeated void cannot release rebatching links');
    $history = $editor($path);
    expectReimbursement(str_contains($history['body'],'Original Request Total') && str_contains($history['body'],htmlspecialchars($item['merchant'],ENT_QUOTES,'UTF-8')) && !str_contains($history['body'],'Corrected replacement merchant'),'Voided page keeps frozen expense history after correction');
    expectReimbursement(!str_contains($history['body'],'data-reimbursement-void-open') && str_contains($history['body'],'Void Notification'),'Voided page shows notices without repeat void button');
    $list=$editor('reimbursement_requests.php?status=voided');
    expectReimbursement($list['status']===200 && str_contains($list['body'],$voided['request_hash']) && str_contains($list['body'],reimbursementMoney((int)$voided['void_total_cents'])),'Voided list preserves original count and amount');
    $noticeId=(int)$notices[0]['id'];
    $originalNotice=decryptQueuedReimbursementEmail($notices[0]['payload_ciphertext']);
    $conn->execute_query("UPDATE reimbursement_email_deliveries SET status='failed',payload_ciphertext=NULL WHERE id=?",[$noticeId]);
    recoverReimbursementDelivery($conn,$requestId,$noticeId,$users['admin'],true,'retry_delivery','Retry void notice',true);
    $restored=decryptQueuedReimbursementEmail($conn->execute_query('SELECT payload_ciphertext FROM reimbursement_email_deliveries WHERE id=?',[$noticeId])->fetch_row()[0]);
    expectReimbursement($restored === $originalNotice,'Admin can recover exact void notice with reason after payload retirement');
    $conn->execute_query('UPDATE reimbursement_submissions SET record_ciphertext=NULL,created_at=UTC_TIMESTAMP()-INTERVAL 366 DAY WHERE id=?',[$requestId]);
    maintainQueuedReimbursementEmail($conn);
    expectReimbursement(reimbursementSnapshot($conn,$requestId) === null && reimbursementRecord($conn,$requestId)['context']['items'][0] === $item,'Old recovery snapshot retires only after durable history is saved');
    expectReimbursement(reimbursementVoidNoticeSnapshot($conn,$requestId)['deliveries'][(string)$noticeId]['body'] === $originalNotice['body'],'Void notice recovery is independent of original submission expiry');
    // Another request proves non-owner Admin permission and claimed notice processing.
    $nextContext=reimbursementSubmissionContext($conn,$replacement,$users['editor']);
    queueReimbursementSubmission($conn,$replacement,$users['editor'],reimbursementReviewFingerprint($nextContext));
    $adminPage=$admin('reimbursement_request.php?id='.$replacement);
    $adminVoid=$admin('reimbursement_request.php?id='.$replacement,['csrf_token'=>reimbursementCsrf($adminPage),'action'=>'void','reason'=>'Admin corrected an error.','confirm_void'=>'1']);
    expectReimbursement($adminVoid['status']===303 && $conn->execute_query('SELECT status FROM reimbursement_requests WHERE id=?',[$replacement])->fetch_row()[0]==='voided','Non-owner Admin can void over HTTP');
    expectReimbursement(str_contains($adminVoid['headers'],'Location: reimbursements.php?state=available&owner_id='.$users['editor']), 'Admin returns to the request owner expenses');
    array_push($deliveryIds,...array_column($conn->execute_query('SELECT id FROM reimbursement_email_deliveries WHERE request_id=?',[$replacement])->fetch_all(MYSQLI_ASSOC),'id'));
    $claim=claimQueuedReimbursementEmail($conn);
    expectReimbursement($claim !== null && $claim['message_kind']==='void' && $claim['attachment_key']==='','Worker claims an attachment-free void notice');
    startEmailDelivery($conn,'reimbursement_email_deliveries',$claim['id'],$claim['claim_token']);
    completeQueuedReimbursementEmail($conn,$claim['id'],$claim['claim_token']);
    expectReimbursement($conn->execute_query('SELECT status FROM reimbursement_email_deliveries WHERE id=?',[$claim['id']])->fetch_row()[0]==='sent','Worker completes notice without releasing original resend protections');
})();
