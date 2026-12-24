<?php
declare(strict_types=1);
if(getenv('DNR_INTEGRATION_TEST')!=='1'||getenv('DNR_INTEGRATION_TARGET')!=='disposable')exit("Disposable suite required.\n");
require_once '/var/www/html/bootstrap.php';
require_once '/var/www/html/inbound_ingestion_helpers.php';
require_once '/var/www/html/audience_inbox_runtime.php';
restore_exception_handler(); // Report failing assertions in this disposable suite.
$db=applicationDatabaseConnection();
if(!str_starts_with($db->query('SELECT CURRENT_USER() u')->fetch_assoc()['u'],'dnrmailingest@'))throw new RuntimeException('Restricted ingestion identity required.');
$checks=0;
$expect=static function(bool $ok,string $why)use(&$checks):void{if(!$ok)throw new RuntimeException($why);$checks++;};
$thread=$db->query("SELECT t.id,r.id route_id FROM marketing_inbox_threads t JOIN marketing_inbox_routes r ON r.audience_id=t.audience_id AND r.source='thread' AND r.reference_id=t.id WHERE t.audience_id=1 AND t.sender_email='inbox-person@example.test' AND t.contact_id IS NOT NULL ORDER BY t.id LIMIT 1")->fetch_assoc();
if(!$thread)throw new RuntimeException('Inbox association fixture missing.');
$address=audienceInboxAddress(inboundEmailGatewayAddress(),currentAccountKey(),(int)$thread['route_id'],accountMailSigningKey());
$mailbox=new class implements Dnr\Infrastructure\InboundMailbox {
    public array $messages=[];
    public int $generation=1729;
    public function uidValidity():int{return $this->generation;}
    public function uidNext():int{return count($this->messages)+1;}
    public function uidsBetween(int $first,int $last):array{return array_values(array_filter(array_keys($this->messages),static fn($uid)=>$uid>=$first&&$uid<=$last));}
    public function fetchRawMessage(int $uid):string{return $this->messages[$uid];}
    public function abort():void{}
};
$key=inboundMailboxKey('inbox-qualification.example.test',993,'fixture','INBOX');
syncInboundMailbox($db,$mailbox,$key,'Disposable Inbox gateway');
$make=static function(string $name,string $to,string $kind='dmarc',string $extra='',string $sender='inbox-person@example.test'):string{
    $id='gateway-'.$name.'@example.test';
    $payload=json_encode(['kind'=>$kind,'from'=>$sender,'id'=>hash('sha256',$id)],JSON_THROW_ON_ERROR);
    $key=hash_hmac('sha256','dnr:proton-sender-auth:key:v1',Dnr\Security\InboundRoutingKey::bytes(),true);
    $assertion='v1.'.rtrim(strtr(base64_encode($payload),'+/','-_'),'=').'.'.hash_hmac('sha256',"dnr:proton-sender-auth:v1\n".$payload,$key);
    return "From: Inbox <$sender>\r\nTo: $to\r\nMessage-ID: <$id>\r\nSubject: Gateway qualification\r\nX-Dnr-Sender-Authentication: $assertion\r\n$extra"
        ."MIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=qualification\r\n\r\n--qualification\r\nContent-Type: text/plain\r\n\r\nGateway qualification content\r\n--qualification\r\nContent-Type: image/png\r\nContent-Disposition: attachment; filename=qualification.png\r\nContent-Transfer-Encoding: base64\r\n\r\niVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl6ks8AAAAASUVORK5CYII=\r\n--qualification--\r\n";
};
$mailbox->messages=[1=>$make('valid',$address),2=>$make('unverified',$address,'unverified'),3=>$make('automatic',$address,'internal',"Auto-Submitted: auto-replied\r\n"),4=>$make('forged',preg_replace('/\.([a-f0-9]{32})@/','.00000000000000000000000000000000@',$address))];
$mailbox->messages[5]=$mailbox->messages[1];
$campaignRoute=$db->query("SELECT id FROM marketing_inbox_routes WHERE audience_id=1 AND source='email' AND reference_id=0 AND enabled=1")->fetch_assoc();
if (!$campaignRoute) throw new RuntimeException('Campaign reply route fixture missing.');
$campaignAddress=audienceInboxAddress(inboundEmailGatewayAddress(),currentAccountKey(),(int)$campaignRoute['id'],accountMailSigningKey());
$mailbox->messages[6]=$make('campaign-review',inboundEmailGatewayAddress(),'unverified',"Cc: $campaignAddress\r\nReferences: <inbox-original@example.test>\r\n");
$mailbox->messages[7]=$make('campaign-auto',$campaignAddress,'unverified',"Auto-Submitted: auto-replied\r\n");
$chronBefore=(int)$db->query('SELECT COUNT(*) n FROM engagement_chron_entries')->fetch_assoc()['n'];
syncInboundMailbox($db,$mailbox,$key,'Disposable Inbox gateway');
$expected=['valid'=>'processed','unverified'=>'review','automatic'=>'rejected','forged'=>'review','campaign-review'=>'processed','campaign-auto'=>'rejected'];
foreach($expected as$name=>$status){
    $m=$db->execute_query('SELECT id FROM inbound_email_messages WHERE rfc_message_id=?',['gateway-'.$name.'@example.test'])->fetch_assoc();
    $expect($m!==null,'Mailbox discovery retains '.$name);
    $expect(processInboundEmailMessage($db,(int)$m['id'])===$status,'Gateway outcome '.$name);
}
$message=$db->query("SELECT id,thread_id FROM marketing_inbox_messages WHERE rfc_message_id='<gateway-valid@example.test>'")->fetch_assoc();
$expect((int)($message['thread_id']??0)===(int)$thread['id'],'Verified reply associates the exact signed conversation');
$expect((int)$db->query("SELECT COUNT(*) n FROM marketing_inbox_messages WHERE rfc_message_id='<gateway-valid@example.test>'")->fetch_assoc()['n']===1,'Redelivered UID creates one Inbox message');
$expect((int)$db->execute_query('SELECT COUNT(*) n FROM marketing_inbox_attachments WHERE message_id=?',[$message['id']])->fetch_assoc()['n']===1,'Gateway attachment survives native parse, queue and Inbox storage');
$expect((int)$db->query('SELECT COUNT(*) n FROM engagement_chron_entries')->fetch_assoc()['n']===$chronBefore,'Inbox messages never leak into ordinary Chron filing');
$expect(syncInboundMailbox($db,$mailbox,$key,'Disposable Inbox gateway')===0,'Repeated poll does not import completed UIDs');
$proofFor=static function(string $name)use($db):?array{return $db->execute_query('SELECT r.sender_verified,r.authentication_method FROM marketing_inbox_route_receipts r JOIN inbound_email_messages m ON m.id=r.inbound_id WHERE r.audience_id=1 AND m.rfc_message_id=?',['gateway-'.$name.'@example.test'])->fetch_assoc()?:null;};
$verified=$proofFor('valid');$unverified=$proofFor('unverified');
$campaign=$db->query("SELECT t.id,t.contact_id,t.sender_verified,m.references_json,m.id message_id FROM inbound_email_messages source
    JOIN marketing_inbox_messages m ON m.audience_id=1 AND m.source_key=LOWER(HEX(source.deduplication_hash))
    JOIN marketing_inbox_threads t ON t.audience_id=m.audience_id AND t.id=m.thread_id WHERE source.rfc_message_id='gateway-campaign-review@example.test'")->fetch_assoc();
$expect($campaign && (int)$campaign['id']!==(int)$thread['id'] && !$campaign['sender_verified'] && $campaign['contact_id']===null
    && json_decode($campaign['references_json'],true)===[] && (int)$proofFor('campaign-review')['sender_verified']===0,'Unverified campaign mail in Cc creates an isolated conversation and preserves the unverified receipt');
$expect((int)$db->execute_query('SELECT COUNT(*) n FROM marketing_inbox_attachments WHERE message_id=?',[$campaign['message_id']])->fetch_assoc()['n']===1,'Campaign review keeps the validated attachment');
$expect($verified!==null&&(int)$verified['sender_verified']===1,'A valid authenticated signed message records receiving proof');
$expect($unverified!==null&&(int)$unverified['sender_verified']===0,'An unverified sender never produces verified receiving proof');
$expect($proofFor('forged')===null,'A forged account route cannot produce receiving proof');
$receiptCount=(int)$db->query('SELECT COUNT(*) n FROM marketing_inbox_route_receipts WHERE audience_id=1')->fetch_assoc()['n'];
$m=$db->execute_query('SELECT id FROM inbound_email_messages WHERE rfc_message_id=?',['gateway-valid@example.test'])->fetch_assoc();processInboundEmailMessage($db,(int)$m['id']);
$expect((int)$db->query('SELECT COUNT(*) n FROM marketing_inbox_route_receipts WHERE audience_id=1')->fetch_assoc()['n']===$receiptCount,'Repeated processing does not duplicate receiving evidence');
try{$db->query("UPDATE marketing_inbox_route_receipts SET sender_verified=0");throw new RuntimeException('Receiving worker rewrote immutable evidence');}catch(mysqli_sql_exception $e){$expect($e->getCode()===1142,'Receiving worker can insert evidence but cannot rewrite it');}
// Correspondence is polled independently of the shared routing mailbox.
$recipient = protonCorrespondenceRecipient();
$expect($recipient === 'team@correspondence.example.test' && protonCorrespondenceEnabled($db), 'Confirmed routing for the configured owner enables the label');
$sender = 'inbox-worker-ready@example.test';
$person = (int)$db->execute_query('SELECT id FROM marketing_contacts WHERE audience_id=1 AND email=?',[$sender])->fetch_column();
$expect($person > 0, 'Active connection fixture missing');
$store = new AudienceStore($db,1,0,'Inbox gateway');
$preference = static fn() => $db->execute_query('SELECT * FROM marketing_inbox_preferences WHERE audience_id=1 AND email_hash=?',[hash('sha256',$sender)])->fetch_assoc();
$before = $preference();
$find = static fn($name) => $db->execute_query("SELECT * FROM marketing_inbox_messages WHERE source_key=?",
    [hash('sha256','message-id:gateway-'.$name.'@example.test')])->fetch_assoc();
$label = clone $mailbox;
$labelKey = inboundMailboxKey('inbox-qualification.example.test',993,'correspondence-fixture',PROTON_CORRESPONDENCE_MAILBOX);
$poll = static fn() => syncInboundMailbox($db,$label,$labelKey,PROTON_CORRESPONDENCE_MAILBOX,correspondenceLabel:true);
$first = $make('first',$recipient,'dmarc',"Date: Wed, 10 Jan 2024 15:04:05 -0600\r\n",$sender);
$mailbox->messages[] = $first;
syncInboundMailbox($db,$mailbox,$key,'Disposable Inbox gateway');
$expect(!$find('first'), 'An ordinary mailbox sighting alone cannot start correspondence');
$firstId = (int)$db->query("SELECT id FROM inbound_email_messages WHERE rfc_message_id='gateway-first@example.test'")->fetch_column();
$expect(processInboundEmailMessage($db,$firstId)==='review','An unmarked original initially stays in Incoming Mail review');
$label->messages = [
    1=>$first, $first,
    $make('next','other@example.test','internal',"Cc: $recipient\r\nIn-Reply-To: <gateway-first@example.test>\r\n",$sender),
    $make('unknown',$recipient,'dmarc','', 'unknown-sender@example.test'),
    $make('unsafe',$recipient,'unverified',"References: <gateway-first@example.test>\r\n",$sender),
    $make('different','other@example.test','dmarc','',$sender),
    $make('auto',$recipient,'internal',"Auto-Submitted: auto-replied\r\n",$sender),
    $make('routed',$recipient,'dmarc',"Cc: $address\r\n",$sender),
    str_replace('Gateway qualification content','[MOED@another-account#E13.invalid]', $make('marker',$recipient,'dmarc','',$sender)),
    $make('self',$recipient,'internal','',$recipient),
];
putenv('DNR_ACCOUNTS_ENABLED=1');
putenv('DNR_ACCOUNT_MODE=member');
$expect($poll()===0 && !$find('first'), 'Member accounts cannot claim the shared label');
putenv('DNR_ACCOUNT_MODE=primary');
putenv('DNR_ACCOUNTS_ENABLED=0');
$expect($poll()===count($label->messages), 'The first label poll handles already labeled mail without reconciliation');
$original = $find('first');
$conversation = $store->inboxThread((int)$original['thread_id']);
$expect((int)$conversation['contact_id']===$person && $conversation['folder']==='todo' && $conversation['source']==='direct'
    && (int)$conversation['source_ref']===AUDIENCE_INBOX_PROTON_LABEL, 'Verified original links to the exact connection');
$expect(str_starts_with($original['occurred_at'],'2024-01-10 21:04:05') && $original['sender_email']===$sender
    && $original['email_subject']==='Gateway qualification' && $original['body_text']==='Gateway qualification content',
    'Original time, sender, subject and text survive filing');
$expect((int)$db->execute_query('SELECT COUNT(*) FROM marketing_inbox_attachments WHERE message_id=?',[$original['id']])->fetch_column()===1,'Label import keeps validated files');
$expect($db->execute_query('SELECT status FROM inbound_email_messages WHERE id=?',[$firstId])->fetch_column()==='processed',
    'Label filing resolves the earlier unassigned incoming message');
$expect($find('next')['thread_id']===$original['thread_id'], 'A verified Cc reply with matching references joins the conversation');
$expect($preference()===$before, 'Historical imports do not renew consent or opt-out dates');
foreach (['unknown'=>1,'unsafe'=>0] as $name=>$verified) {
    $held = $find($name);
    $review = $store->inboxThread((int)$held['thread_id']);
    $expect($review['folder']==='review' && $review['contact_id']===null && (int)$review['sender_verified']===$verified
        && $held['thread_id']!==$original['thread_id'], 'Isolated for sender review: '.$name);
    if (!$verified) $expect($held['rfc_message_id']==='' && $held['references_json']==='[]','Untrusted references cannot select a thread');
}
foreach (['different','auto','routed','marker','self'] as $name) $expect(!$find($name), 'Skipped label item: '.$name);
$expect($poll()===0,'Second label poll is idle');
$label->messages[] = $make('older',$recipient,'dmarc',"Date: Tue, 9 Jan 2024 15:04:05 -0600\r\nReferences: <gateway-first@example.test>\r\n",$sender);
$poll();
$expect($find('older')['thread_id']===$original['thread_id'] && $store->inboxThread((int)$original['thread_id'])['last_activity_at']===$conversation['last_activity_at'],
    'Filing an earlier message preserves the latest activity time');
$label->generation++;
$poll();
$expect((int)$db->execute_query('SELECT COUNT(*) FROM marketing_inbox_messages WHERE thread_id=?',[$original['thread_id']])->fetch_column()===3,
    'Duplicate UID, relabeling and UID generation reset preserve a single copy');

// In the multi-account configuration only untouched, unassigned IMAP review can be claimed.
putenv('DNR_ACCOUNTS_ENABLED=1');
putenv('DNR_ACCOUNT_MAIL_ENABLED=1');
foreach (['unassigned','assigned','collision'] as $name) {
    $raw = $make($name,$recipient,'dmarc','',$sender);
    $stored = receiveAccountInboundMail($db,'imap','label-test-'.$name,parseInboundEmail($raw));
    if ($name==='assigned') $db->execute_query("UPDATE platform_inbound_mail SET status='pending',account_key='other-account' WHERE id=?",[$stored['id']]);
    $label->messages[] = $name==='collision' ? str_replace('Gateway qualification content','Different body',$raw) : $raw;
}
$poll();
$expect($find('unassigned') && !$find('assigned') && !$find('collision'), 'Only an identical, unassigned shared review can be claimed');
$shared = $db->query("SELECT account_key,status,payload FROM platform_inbound_mail WHERE transport_key='label-test-unassigned'")->fetch_assoc();
$expect($shared['account_key']===currentAccountKey() && $shared['status']==='delivered' && $shared['payload']===null,
    'Shared review loses its copy after delivery to the owner');

// The dedicated worker may read only the two labels and Sent. An unexpected body fetch,
// SELECT, flag mutation, or login to the shared gateway fails this transcript.
$personalRaw = $make('secondary', $recipient, 'dmarc', "Date: Mon, 15 Jan 2024 10:00:00 -0600\r\n", $sender);
$parent = "In-Reply-To: <gateway-secondary@example.test>\r\n";
$reply = $make('sent-reply', $sender, 'internal', $parent."Date: Tue, 16 Jan 2024 10:00:00 -0600\r\n", $recipient);
$followUp = $make('sent-follow-up', $sender, 'internal',
    "References:\r\n <gateway-sent-reply@example.test> <gateway-sent-follow-up@example.test>\r\nDate: Wed, 17 Jan 2024 10:00:00 -0600\r\n", $recipient);
$sent = [
    1=>$make('sent-unrelated', $sender, 'internal', '', $recipient),
    2=>$make('sent-other-recipient', 'inbox-person@example.test', 'internal', $parent, $recipient),
    3=>$make('sent-auto', $sender, 'internal', $parent."Auto-Submitted: auto-replied\r\n", $recipient),
    4=>$make('sent-alias', $sender, 'internal', $parent, 'other@example.test'),
    5=>$make('sent-group', $sender, 'internal', $parent."Cc: other@example.test\r\n", $recipient),
    6=>$make('sent-ambiguous', $sender, 'internal', $parent."References: <gateway-first@example.test>\r\n", $recipient),
    7=>$make('sent-blind', $sender, 'internal', $parent."Bcc: other@example.test\r\n", $recipient),
    8=>$make('sent-multiple', $sender.', other@example.test', 'internal', $parent, $recipient),
    9=>$make('sent-unverified', $sender, 'internal', "In-Reply-To: <gateway-unsafe@example.test>\r\n", $recipient),
    10=>$reply, 11=>$reply,
];
$fetch = static fn(int $uid, string $section, string $data): string =>
    "* $uid FETCH (UID $uid BODY[$section] {".strlen($data)."}\r\n".$data.")\r\n";
$fields = 'HEADER.FIELDS (FROM TO CC BCC MESSAGE-ID IN-REPLY-TO REFERENCES AUTO-SUBMITTED X-AUTOREPLY X-AUTORESPOND PRECEDENCE)';
$replyFields = substr($fields,0,-1).' X-DNR-SENDER-AUTHENTICATION)';
$reader = 'reply-reader@example.test';
$references = $receiptThreads = [];
foreach ($db->query("SELECT s.provider_message_id, m.rfc_message_id, m.thread_id FROM marketing_service_mail s
    JOIN marketing_inbox_messages m ON m.service_mail_id=s.id WHERE s.provider_message_id LIKE 'receipt-%'
    UNION ALL SELECT provider_message_id, message_id, NULL FROM marketing_campaign_recipients WHERE provider_message_id LIKE 'newsletter-%'") as $row) {
    $references[$row['provider_message_id']] = audienceInboxReplyReference($row['rfc_message_id']);
    if ($row['thread_id']) $receiptThreads[$row['provider_message_id']] = (int)$row['thread_id'];
}
$readerThread = $receiptThreads['receipt-personal'];
$fallbackThread = $receiptThreads['receipt-separate'];
$expect($readerThread!==$fallbackThread && $store->inboxThread($readerThread)['status']==='done'
    && $store->inboxThread($fallbackThread)['status']==='done', 'Two Done conversations belong to the same reader');
$receipt = "In-Reply-To: <receipt-personal@us-east-1.amazonses.com>\r\n";
$directParent = $receipt."References: ".$references['receipt-personal']." <receipt-personal@us-east-1.amazonses.com>\r\n";
$unmarkedParent = "In-Reply-To: <receipt-separate@us-east-1.amazonses.com>\r\n"
    ."References: <older@example.test>\r\n <receipt-separate@us-east-1.amazonses.com>\r\n";
$newsletterParent = "References:\r\n ".$references['newsletter-tracked']." <newsletter-tracked@us-east-1.amazonses.com>\r\n";
$newsletterId = "In-Reply-To: <newsletter-tracked@us-east-1.amazonses.com>\r\n";
$exactNewsletter = $newsletterId.$newsletterParent;
$candidate = static fn($name,$chain,$auth='dmarc')=>$make($name,$recipient,$auth,$chain,$reader);
$incoming = [
    1=>$candidate('direct-match',$directParent),
    2=>$candidate('direct-match',$directParent),
    3=>$candidate('news-match',$newsletterParent),
    4=>$candidate('news-again',$newsletterParent),
    5=>$candidate('wrong-region',str_replace('us-east-1','us-west-2',$directParent)),
    6=>$candidate('wrong-domain',str_replace('amazonses.com','amazonses.com.invalid',$directParent)),
    7=>$candidate('disabled-tracking',str_replace('newsletter-tracked','newsletter-disabled',$newsletterParent)),
    8=>$candidate('sender-failed',$directParent,'unverified'),
    9=>$make('wrong-connection',$recipient,'dmarc',$directParent,$sender),
    10=>$candidate('conflicting',$directParent."References: <receipt-separate@us-east-1.amazonses.com>\r\n"),
    11=>$candidate('autoresponder',$directParent."Auto-Submitted: auto-replied\r\n"),
    12=>$candidate('extra-address',$directParent."Cc: other@example.test\r\n"),
    13=>$make('wrong-alias','other@example.test','dmarc',$directParent,$reader),
    14=>$candidate('ordinary-inbound',''),
    15=>str_replace('Gateway qualification content','[MOED@another-account#E13.invalid]', $candidate('moed-marker',$directParent)),
    16=>$candidate('second-reply',"References: <receipt-personal@us-east-1.amazonses.com> ".$references['receipt-followup']." <receipt-followup@us-east-1.amazonses.com>\r\n"),
    17=>$candidate('ses-without-marker',$unmarkedParent),
    18=>$candidate('wrong-marker',str_replace($references['receipt-personal'],$references['receipt-separate'],$directParent)),
    19=>$candidate('unrelated-parent',"In-Reply-To: <different@elsewhere.test>\r\n".$newsletterParent),
    20=>$candidate('unrelated-ses',"In-Reply-To: <unrelated@us-east-1.amazonses.com>\r\n".$newsletterParent),
    21=>$candidate('ses-without-marker',$unmarkedParent),
    22=>$candidate('news-without-marker',"In-Reply-To: <newsletter-tracked@us-east-1.amazonses.com>\r\n"),
    23=>$candidate('no-parent',"References: <receipt-personal@us-east-1.amazonses.com>\r\n"),
    24=>$candidate('untrusted-parent',$unmarkedParent,'unverified'),
    25=>$make('other-connection',$recipient,'dmarc',$unmarkedParent,$sender),
    26=>$candidate('ambiguous-parent',$receipt."References: <receipt-separate@us-east-1.amazonses.com>\r\n"),
    27=>$candidate('multiple-parents',$receipt.$receipt),
    28=>$candidate('invalid-marker',$receipt."References: <broken@replies.message-monkey.invalid>\r\n"),
    29=>$candidate('untracked-parent',"In-Reply-To: <newsletter-disabled@us-east-1.amazonses.com>\r\n"),
    30=>$candidate('unknown-parent',str_replace('In-Reply-To: <receipt-separate','In-Reply-To: <unknown',$unmarkedParent)),
    31=>$candidate('other-region',str_replace('us-east-1','us-west-2',$unmarkedParent)),
    32=>$candidate('spf-campaign-review',$exactNewsletter,'spf-review'),
    33=>$candidate('spf-campaign-review',$exactNewsletter,'spf-review'),
    34=>$candidate('review-personal',$directParent,'spf-review'),
    35=>$candidate('review-no-parent',$newsletterParent,'spf-review'),
    36=>$candidate('review-no-marker',$newsletterId,'spf-review'),
    37=>$candidate('review-wrong-marker',str_replace($references['newsletter-tracked'],$references['receipt-personal'],$exactNewsletter),'spf-review'),
    38=>$candidate('review-region',str_replace('us-east-1','us-west-2',$exactNewsletter),'spf-review'),
    39=>$candidate('review-extra',$exactNewsletter."References: <other@example.test>\r\n",'spf-review'),
    40=>$make('review-sender',$recipient,'spf-review',$exactNewsletter,$sender),
    41=>$candidate('review-raw',$exactNewsletter."Authentication-Results: mail.protonmail.ch; spf=pass; dmarc=none header.from=example.test\r\n",'unverified'),
    42=>$candidate('review-auto',$exactNewsletter."Auto-Submitted: auto-replied\r\n",'spf-review'),
    43=>$candidate('review-multiple',$exactNewsletter."Cc: another@example.test\r\n",'spf-review'),
    44=>$candidate('review-repeat-id',$newsletterId.$exactNewsletter,'spf-review'),
    45=>$candidate('review-ancestor',str_replace('References:', 'References: <other@example.test>',$exactNewsletter),'spf-review'),
];
foreach (range(34,45) as $uid) {
    $expect(messageMonkeyReplyTarget($db, parseInboundEmail($incoming[$uid]), manual:true) === null,
        'A manual label cannot relax campaign review conditions for UID '.$uid);
}
$reviewEnvelope = parseInboundEmail($incoming[32]);
$expectedReview = messageMonkeyReplyTarget($db,$reviewEnvelope);
$expect(!empty($expectedReview['review']) && !inboundEmailSenderAuthentication($reviewEnvelope,true)['trusted']
    && $expectedReview === messageMonkeyReplyTarget($db,$reviewEnvelope,manual:true), 'Both labels offer the same unverified match');
$expect(!importMessageMonkeyReply($db,parseInboundEmail($incoming[37]),$expectedReview),
    'A changed full message cannot inherit a header-only match');
$selectedReply = $candidate('selected-review',$exactNewsletter,'spf-review');
$sharedReply = receiveAccountInboundMail($db,'imap','selected-review',parseInboundEmail($selectedReply));
$label->messages[] = $selectedReply;
$label->messages[] = $selectedReply;
$poll();
$selectedMessage = $find('selected-review');
$selectedThread = $store->inboxThread((int)$selectedMessage['thread_id']);
$expect($selectedThread['folder']==='review' && !$selectedThread['contact_id'] && !$selectedThread['sender_verified']
    && (int)$selectedThread['source_ref']===$expectedReview['campaignRecipient']
    && json_decode($selectedMessage['references_json'],true)===$expectedReview['references']
    && !messageMonkeyReplyTarget($db,parseInboundEmail($selectedReply))
    && $db->execute_query('SELECT status FROM platform_inbound_mail WHERE id=?',[$sharedReply['id']])->fetch_column()==='delivered',
    'Filing the manual label first claims the matching original without losing review evidence or duplicating it');
foreach (['SELECT payload_ciphertext FROM marketing_service_mail LIMIT 0','SELECT context_ciphertext FROM marketing_campaign_recipients LIMIT 0'] as $forbidden) {
    try { $db->query($forbidden); throw new RuntimeException('Reply matching exposed encrypted messages'); }
    catch (mysqli_sql_exception $e) { $expect(in_array($e->getCode(),[1142,1143],true),'Only delivery metadata is available'); }
}
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if (!$server) throw new RuntimeException('Cannot start the disposable correspondence fixture.');
$port = (int)explode(':', stream_socket_get_name($server, false))[1];
$env = array_replace(getenv(), [
    'DNR_IMAP_HOST'=>'127.0.0.1', 'DNR_IMAP_PORT'=>(string)$port, 'DNR_IMAP_SECURITY'=>'none',
    'DNR_IMAP_USERNAME'=>'gateway-fixture', 'DNR_IMAP_PASSWORD'=>'unused', 'DNR_IMAP_PASSWORD_FILE'=>'',
    'DNR_CORRESPONDENCE_IMAP_USERNAME'=>'second-fixture', 'DNR_CORRESPONDENCE_IMAP_PASSWORD'=>'synthetic',
    'DNR_CORRESPONDENCE_IMAP_PASSWORD_FILE'=>'', 'DNR_ACCOUNT_MODE'=>'primary',
    'DNR_INBOUND_BATCH_SIZE'=>(string)max(count($incoming), count($sent)),
    'DNR_ACCOUNTS_ENABLED'=>'1', 'DNR_ACCOUNT_MAIL_ENABLED'=>'1',
]);
$beforeQueue = $db->query('SELECT id,status,attempts FROM platform_inbound_mail ORDER BY id')->fetch_all();
$beforeOutbox = (int)$db->query('SELECT COUNT(*) FROM marketing_inbox_notifications WHERE email_checked_at IS NULL')->fetch_column();
$donorCount = static fn() => (int)$db->execute_query("SELECT COUNT(*) FROM marketing_inbox_threads WHERE source='direct' AND source_ref=?",
    [AUDIENCE_INBOX_DONOR_MAIL])->fetch_column();
$beforeDonor = $donorCount();
$alias = 'gratitude@example.test';
$owner = 'private-owner@example.test';
$donorSecret = tempnam(sys_get_temp_dir(), 'donor-fixture-');
file_put_contents($donorSecret, json_encode(['account'=>currentAccountKey(), 'alias'=>$alias, 'username'=>$owner, 'password'=>'fixture-only']));
register_shutdown_function(static fn() => unlink($donorSecret));
foreach (['missing', 'original', 'unlabeled', 'repeat', 'reindexed'] as $pass) {
    $present = $pass !== 'missing';
    $donorEnabled = $pass !== 'missing';
    $env['DNR_DONOR_CORRESPONDENCE_FILE'] = $donorEnabled ? $donorSecret : '';
    $process = proc_open([PHP_BINARY,'/opt/dnr/bin/process_inbound_mail.php','--correspondence-only'],
        [0=>['file','/dev/null','r'],1=>['file','/dev/null','w'],2=>STDERR], $pipes, null, $env);
    if (!is_resource($process)) throw new RuntimeException('Cannot start correspondence worker.');
    $socket = stream_socket_accept($server, 10);
    if (!$socket) throw new RuntimeException('The correspondence worker did not connect.');
    stream_set_timeout($socket, 5);
    fwrite($socket,"* OK private IMAP fixture\r\n");
    $commands = [
        'LOGIN "second-fixture" "synthetic"'=>'',
        'LIST "" "Labels/MOED Correspondence"'=>$present ? "* LIST (\\HasNoChildren) \"/\" \"Labels/MOED Correspondence\"\r\n" : '',
    ];
    if ($present) {
        $count = (int)($pass === 'original');
        $commands['EXAMINE "Labels/MOED Correspondence"'] = "* $count EXISTS\r\n* OK [UIDVALIDITY 41] valid\r\n* OK [UIDNEXT 2] next\r\n";
        if ($count) {
            $commands['UID SEARCH UID 1:1'] = "* SEARCH 1\r\n";
            $commands['UID FETCH 1 (UID RFC822.SIZE BODY.PEEK[])'] = $fetch(1, '', $personalRaw);
        }
    }
    $autoPresent = in_array($pass,['unlabeled','repeat','reindexed'],true);
    $commands['LIST "" "Labels/MessageMonkey Replies"']=$autoPresent ? "* LIST (\\HasNoChildren) \"/\" \"Labels/MessageMonkey Replies\"\r\n" : '';
    if ($autoPresent) {
        $autoGeneration=$pass==='reindexed' ? 56 : 55;
        $total = count($incoming);
        $commands['EXAMINE "Labels/MessageMonkey Replies"']="* $total EXISTS\r\n* OK [UIDVALIDITY $autoGeneration] valid\r\n* OK [UIDNEXT ".($total+1)."] next\r\n";
        if ($pass!=='repeat') {
            $commands["UID SEARCH UID 1:$total"]='* SEARCH '.implode(' ',array_keys($incoming))."\r\n";
            foreach ($incoming as $uid=>$raw) {
                preg_match_all('/^(?:From|To|Cc|Bcc|Message-ID|In-Reply-To|References|Auto-Submitted|X-Dnr-Sender-Authentication):[^\r\n]*(?:\r\n[ \t]+[^\r\n]*)*/mi',$raw,$headers);
                $commands["UID FETCH $uid (UID BODY.PEEK[$replyFields])"]=$fetch($uid,$replyFields,implode("\r\n",$headers[0])."\r\n\r\n");
                if ($uid===15 || ($pass==='unlabeled' && in_array($uid,[1,3,4,16,17,22,32],true))) {
                    $commands["UID FETCH $uid (UID RFC822.SIZE BODY.PEEK[])"]=$fetch($uid,'',$raw);
                }
            }
        }
    }
    // First reply is available on the same poll as its parent. The next reply
    // arrives after the original loses its label and the conversation is trashed.
    [$generation,$next,$candidates,$full] = match ($pass) {
        'missing' => [91,1,[],[]],
        'original' => [91,12,$sent,[10]],
        'unlabeled' => [91,13,[12=>$followUp],[12]],
        'repeat' => [91,13,[],[]],
        'reindexed' => [92,3,[1=>$reply,2=>$followUp],[]],
    };
    $commands['LIST "" "Sent"'] = "* LIST (\\HasNoChildren \\Sent) \"/\" \"Sent\"\r\n";
    $commands['EXAMINE "Sent"'] = '* '.($next-1)." EXISTS\r\n* OK [UIDVALIDITY $generation] valid\r\n* OK [UIDNEXT $next] next\r\n";
    if ($candidates) {
        $range = array_key_first($candidates).':'.($next-1);
        $commands['UID SEARCH UID '.$range.' FROM "'.$recipient.'"'] = '* SEARCH '.implode(' ',array_keys($candidates))."\r\n";
        foreach ($candidates as $uid=>$raw) {
            preg_match_all('/^(?:From|To|Cc|Bcc|Message-ID|In-Reply-To|References|Auto-Submitted):[^\r\n]*(?:\r\n[ \t]+[^\r\n]*)*/mi', $raw, $headers);
            $commands["UID FETCH $uid (UID BODY.PEEK[$fields])"] = $fetch($uid, $fields, implode("\r\n",$headers[0])."\r\n\r\n");
            if (in_array($uid, $full, true)) $commands["UID FETCH $uid (UID RFC822.SIZE BODY.PEEK[])"] = $fetch($uid, '', $raw);
        }
    }
    $commands['LOGOUT'] = "* BYE\r\n";
    foreach ($commands as $command=>$response) {
        $line = fgets($socket);
        $expect(is_string($line) && preg_match('/^(DNR\d+) (.*)\r\n$/D',$line,$parts) && $parts[2]===$command,
            'Worker pass '.$pass.' expected '.strtok($command,' ').' in the read-only transcript, got '.(isset($parts[2])?strtok($parts[2],' '):'no command'));
        fwrite($socket, $response.$parts[1]." OK done\r\n");
    }
    fclose($socket);
    if ($donorEnabled) require __DIR__.'/audience_donor_mail_gateway.php';
    $expect(proc_close($process)===0 && (bool)$find('secondary')===$present,'The original must be labeled before its reply can be filed');
    if ($pass === 'original') {
        $expect((int)$db->query("SELECT COUNT(*) FROM inbound_mailbox_state WHERE mailbox_label LIKE 'Donor correspondence / %'
            AND consecutive_failures=1 AND scanned_uid=0")->fetch_column()===4,
            'A rejected donor login leaves all four cursors untouched while the original mailbox succeeds');
        $personal = $find('secondary');
        $outgoing = $find('sent-reply');
        $expect($outgoing && $outgoing['thread_id']===$personal['thread_id'] && $outgoing['direction']==='outbound'
            && $outgoing['sender_email']===$recipient && $outgoing['service_mail_id']===null && $outgoing['actor_id']===null,
            'A Sent reply joins the linked thread without a local delivery or sender');
        $expect($outgoing['body_text']==='Gateway qualification content' && $outgoing['occurred_at']==='2024-01-16 16:00:00.000000'
            && $outgoing['rfc_message_id']==='<gateway-sent-reply@example.test>'
            && json_decode($outgoing['references_json'],true)===['<gateway-secondary@example.test>'],
            'Sent time, reply body, parent and actual Message-ID survive filing');
        $expect((int)$db->execute_query('SELECT COUNT(*) FROM marketing_inbox_attachments WHERE message_id=?',[$outgoing['id']])->fetch_column()===1,
            'Validated reply attachment is retained');
        $db->execute_query("UPDATE marketing_inbox_threads SET status='trash' WHERE id=?",[$personal['thread_id']]);
    }
}
fclose($server);
$findDonor = static fn($name) => $db->execute_query('SELECT * FROM marketing_inbox_messages WHERE rfc_message_id=?',
    ['<gateway-'.$name.'@example.test>'])->fetch_assoc();
$donorSent = $findDonor('donor-sent');
$donorReply = $findDonor('donor-reply');
$expect(!$find('donor-sent') && !inboundImportWasRecorded($db, hash('sha256','message-id:gateway-donor-reply@example.test',true)),
    'Donor letters do not consume ordinary mailbox receipts');
$expect($donorSent && $donorSent['direction']==='outbound' && $donorSent['sender_email']===$alias
    && $donorSent['occurred_at']==='2024-01-17 16:00:00.000000' && !$donorSent['service_mail_id']
    && $donorReply && $donorReply['direction']==='inbound' && $findDonor('donor-new'),
    'Initial donor thank-you and historical and incremental replies survive an IMAP reset');
$expect($findDonor('donor-filed')['direction']==='inbound' && $findDonor('donor-filed-new')['direction']==='inbound',
    'All Mail imports existing and new replies outside the Inbox');
$filedLetter = $findDonor('donor-filed-sent');
$expect($filedLetter['direction']==='outbound' && $filedLetter['sender_email']===$alias
    && $filedLetter['occurred_at']==='2024-01-18 16:00:00.000000' && !$filedLetter['service_mail_id']
    && $findDonor('donor-filed-sent-new')['direction']==='outbound' && !$findDonor('donor-filed-mismatch'),
    'All Mail backfills dated outbound letters, picks up new ones and rechecks the alias on the full message');
$expect((int)$db->query("SELECT COUNT(*) FROM inbound_mailbox_state WHERE mailbox_label LIKE 'Donor correspondence / %'
    AND scanned_uid=observed_uid AND last_checked_at IS NOT NULL AND consecutive_failures=0")->fetch_column()===4,
    'Both All Mail directions, Sent and Inbox independently catch up after reindexing');
foreach (['donor-sent','donor-reply','donor-new','donor-filed','donor-filed-new','donor-filed-sent','donor-filed-sent-new'] as $item) {
    $threadId = (int)$findDonor($item)['thread_id'];
    $letter = $store->personDonorLetter($person, $threadId);
    $expect($letter && $letter['connection_email']===$sender && $letter['body_text']==='Gateway qualification content',
        'A matching connection gets the letter text without a filename notice');
    try { $store->inboxThread($threadId); throw new RuntimeException('Profile letter accessible as an Inbox conversation'); }
    catch (InvalidArgumentException) {}
}
foreach (['donor-review','donor-unverified','donor-filed-review'] as $item) {
    $held = $store->inboxThread((int)$findDonor($item)['thread_id']);
    $expect(!$held['contact_id'] && $held['folder']==='review' && audienceIsDonorMail($held), 'Unmatched or unverified donor requires review');
}
$expect($donorCount()===$beforeDonor+10 && !$findDonor('donor-mismatch') && !$findDonor('donor-recipient-substring'),
    'No duplicates across folders, unrelated mail or mismatched full bodies');
$expect((int)$db->query("SELECT COUNT(*) FROM marketing_inbox_attachments a JOIN marketing_inbox_messages m ON m.id=a.message_id
    WHERE m.rfc_message_id LIKE '<gateway-donor-%'")->fetch_column()===0, 'No donor folder stores attachments, including mail awaiting review');
$expect((int)$db->query("SELECT COUNT(*) FROM marketing_inbox_notifications n JOIN marketing_inbox_messages m ON m.id=n.message_id
    WHERE m.rfc_message_id LIKE '<gateway-donor-%'")->fetch_column()===0, 'No historical or new donor alerts');
$news=$find('news-match');
$expect((int)$find('direct-match')['thread_id']===$readerThread && (int)$find('second-reply')['thread_id']===$readerThread
    && $store->inboxThread($readerThread)['status']==='todo','Verified incoming replies reopen the exact Done conversation');
$fallback = $find('ses-without-marker');
$expect($fallback && (int)$fallback['thread_id']===$fallbackThread && $store->inboxThread($fallbackThread)['status']==='todo'
    && json_decode($fallback['references_json'],true)===['<receipt-separate@us-east-1.amazonses.com>'],
    'An authenticated reply with only the direct SES delivery and older mail reopens the exact Done thread');
$expect($news && $news['thread_id']===$find('news-again')['thread_id'] && $news['thread_id']===$find('news-without-marker')['thread_id']
    && (int)$news['thread_id']!==$readerThread
    && $store->inboxThread((int)$news['thread_id'])['source']==='email','Repeated newsletter replies form a separate linked email thread');
$expect((int)$db->execute_query("SELECT COUNT(*) FROM marketing_inbox_messages WHERE direction='inbound' AND sender_email=?
    AND rfc_message_id LIKE '<gateway-%'",[$reader])->fetch_column()===6,
    'Only the six verified replies survive duplicate UIDs and a reindex');
$pending = $find('spf-campaign-review');
$held = $store->inboxThread((int)$pending['thread_id']);
$expect($held['folder']==='review' && $held['source']==='email' && !(int)$held['sender_verified'] && $held['contact_id']===null
    && (int)$held['source_ref']===$expectedReview['campaignRecipient'] && $held['id']!=$news['thread_id']
    && $pending['rfc_message_id']==='' && json_decode($pending['references_json'],true)===$expectedReview['references'],
    'A matching SPF-only reply is isolated from the verified newsletter conversation and stores only server-derived references');
$expect((int)$db->execute_query('SELECT COUNT(*) FROM marketing_inbox_notifications WHERE message_id=?',[$pending['id']])->fetch_column()===0
    && !importProtonCorrespondence($db,$reviewEnvelope), 'No alert or duplicate copy when the other label is polled');
foreach (range(34,45) as $uid) {
    $expect(!inboundImportWasRecorded($db,parseInboundEmail($incoming[$uid])['deduplication_hash']), 'No review import for UID '.$uid);
}
$expect((int)$db->execute_query('SELECT COUNT(*) FROM marketing_inbox_attachments WHERE message_id=?',[$news['id']])->fetch_column()===1,
    'A validated attachment is retained for a tracked newsletter reply');
$manualTarget = messageMonkeyReplyTarget($db, parseInboundEmail($incoming[23]), manual: true);
$expect(($manualTarget['thread'] ?? 0) === $readerThread,
    'Manual filing can still match a verified delivery when a mail client removes the marker');
foreach (['wrong-region','wrong-domain','disabled-tracking','sender-failed','wrong-connection','conflicting','autoresponder','extra-address','wrong-alias','moed-marker',
    'wrong-marker','unrelated-parent','unrelated-ses','ordinary-inbound','no-parent','untrusted-parent','other-connection',
    'ambiguous-parent','multiple-parents','invalid-marker','untracked-parent','unknown-parent','other-region'] as $ignored) {
    $expect(!$find($ignored) && !inboundImportWasRecorded($db,hash('sha256','message-id:gateway-'.$ignored.'@example.test',true)),
        'An unmatched candidate stays in Proton without a receipt for '.$ignored);
}
$expect((int)$db->query('SELECT COUNT(*) FROM engagement_chron_entries')->fetch_column()===$chronBefore,'The reply filter leaves Chron unchanged');
$expect((int)$db->query("SELECT COUNT(*) FROM inbound_mailbox_state WHERE mailbox_label='Labels/MessageMonkey Replies'
    AND uid_validity=56 AND scanned_uid=".count($incoming)." AND consecutive_failures=0")->fetch_column()===1,'Independent read-only reply label cursor');
$personal = $find('secondary');
$expect((int)$store->inboxThread((int)$personal['thread_id'])['contact_id']===$person, 'Secondary Bridge links the existing connection');
$expect($beforeQueue===$db->query('SELECT id,status,attempts FROM platform_inbound_mail ORDER BY id')->fetch_all(),
    'The correspondence worker never drains or forwards through the platform queue');
$expect((int)$db->execute_query('SELECT COUNT(*) FROM marketing_inbox_notifications WHERE message_id=?
    AND (email_checked_at IS NULL OR email_mail_id IS NOT NULL)',[$personal['id']])->fetch_column()===0,
    'A correspondence import cannot queue an outbound notification');
$expect((int)$db->query("SELECT COUNT(*) FROM inbound_email_messages WHERE rfc_message_id='gateway-secondary@example.test'")->fetch_column()===0,
    'The correspondence copy stays out of general Incoming Mail');
$continued = $find('sent-follow-up');
$after = $store->inboxThread((int)$personal['thread_id']);
$expect($continued && $continued['thread_id']===$personal['thread_id'] && $after['status']==='trash'
    && json_decode($continued['references_json'],true)===['<gateway-sent-reply@example.test>']
    && (int)$after['last_inbound_id']===(int)$personal['id'] && (int)$after['last_message_id']===(int)$continued['id'],
    'References-only reply in Sent preserves Trash and the inbound boundary after removing the label');
$expect((int)$db->execute_query('SELECT COUNT(*) FROM marketing_inbox_messages WHERE thread_id=?',[$personal['thread_id']])->fetch_column()===3,
    'Duplicate UID, polling again and recreating the Sent mailbox each preserve a single copy');
foreach (['sent-unrelated','sent-other-recipient','sent-auto','sent-alias','sent-group','sent-ambiguous',
    'sent-blind','sent-multiple','sent-unverified'] as $skipped) {
    $expect(!$find($skipped) && !inboundImportWasRecorded($db,hash('sha256','message-id:gateway-'.$skipped.'@example.test',true)),
        'No message or import receipt for '.$skipped);
}
$expect($preference()===$before && (int)$db->query('SELECT COUNT(*) FROM marketing_inbox_notifications WHERE email_checked_at IS NULL')->fetch_column()===$beforeOutbox,
    'Sent archival leaves opt-outs and queued notifications untouched');
$expect((int)$db->query("SELECT COUNT(*) FROM inbound_email_messages WHERE rfc_message_id LIKE 'gateway-sent-%'")->fetch_column()===0,
    'No Sent mail enters Incoming Mail');
$expect((int)$db->query("SELECT COUNT(*) FROM inbound_mailbox_state WHERE mailbox_label='Sent' AND scanned_uid=2 AND uid_validity=92 AND last_imported_at IS NOT NULL AND consecutive_failures=0")->fetch_column()===1,
    'Sent has an independent durable cursor and handles replay after UID validity changes');
echo "Inbox gateway qualification passed ($checks checks) including signed routes and Proton label imports.\n";
