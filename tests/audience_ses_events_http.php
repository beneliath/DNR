<?php
require_once $source.'/audience_ses_notifications.php';require_once $source.'/audience_ses_inbox.php';
$startSesEvents=$checks;$ses=$campaignStore->sesSettings();$key=openssl_pkey_new(['private_key_bits'=>2048,'private_key_type'=>OPENSSL_KEYTYPE_RSA]);$csr=openssl_csr_new(['commonName'=>'SNS integration fixture'],$key);$x509=openssl_csr_sign($csr,null,$key,1);openssl_x509_export($x509,$cert);
$signSes=static function(array $event,string $notification)use($key,$ses):array{$d=['Type'=>'Notification','MessageId'=>$notification,'TopicArn'=>$ses['topic_arn'],'Timestamp'=>gmdate('c'),'Message'=>json_encode($event),'SignatureVersion'=>'2','SigningCertURL'=>'https://sns.us-east-1.amazonaws.com/SimpleNotificationService-fixture.pem','Signature'=>'pending'];openssl_sign((new \Aws\Sns\MessageValidator())->getStringToSign(new \Aws\Sns\Message($d)),$sig,$key,OPENSSL_ALGO_SHA256);$d['Signature']=base64_encode($sig);return $d;};
$sesEvent=static function(array $recipient,string $kind)use($campaignStore,$ses):array{$token=bin2hex(random_bytes(32));$person=$campaignStore->person((int)$recipient['contact_id']);$mid='ses-fixture-'.$recipient['id'];$campaignStore->write("UPDATE marketing_campaign_recipients SET provider='ses',ses_correlation=?,provider_message_id=?,provider_account_id=?,provider_region=? WHERE id=?",[$token,$mid,$ses['aws_account_id'],$ses['region'],$recipient['id']]);return ['eventType'=>$kind,'mail'=>['sendingAccountId'=>$ses['aws_account_id'],'messageId'=>$mid,'destination'=>[$person['email']],'timestamp'=>gmdate('c'),'tags'=>['moed-receipt'=>[$token],'moed-account'=>[hash('sha256',currentAccountKey())]]]];};
$receiptCampaign=$campaignStore->createCampaign(['name'=>'Delivery receipt fixtures','campaign_type'=>'plain-text']);
$receiptVersion=0;
$makeReceiptRecipient=static function(int $contactId,int $sentAt)use($campaignStore,$receiptCampaign,&$receiptVersion):array{
    $sent=gmdate('Y-m-d H:i:s',$sentAt);
    $key=bin2hex(random_bytes(32));
    $campaignStore->write("INSERT INTO marketing_campaign_deliveries
        (audience_id,campaign_id,confirmed_version,state,due_at,timezone,snapshot_ciphertext,asset_key,recipient_count,actor_id,actor_label)
        VALUES (1,?,?,'completed',?,'UTC','',?,1,?,'Receipt fixture')",[$receiptCampaign,++$receiptVersion,$sent,$key,$campaignStore->actorId]);
    $deliveryId=(int)$campaignStore->db->insert_id;
    $campaignStore->write("INSERT INTO marketing_campaign_recipients
        (audience_id,delivery_id,contact_id,email_hash,context_ciphertext,token_hash,message_id,state,next_attempt_at,delivery_started_at,accepted_at)
        VALUES (1,?,?,?,'',?,?,'accepted',?,?,?)",[$deliveryId,$contactId,audienceDispatchEmailHash($campaignStore->person($contactId)['email']),$key,'<'.$key.'@example.test>',$sent,$sent,$sent]);
    return ['id'=>(int)$campaignStore->db->insert_id,'contact_id'=>$contactId];
};
$confirmation=['Type'=>'SubscriptionConfirmation','MessageId'=>'ses-subscription-fixture','TopicArn'=>$ses['topic_arn'],'Timestamp'=>gmdate('c',time()-5),'Message'=>'Confirm subscription','Token'=>'fixture-token','SubscribeURL'=>'https://untrusted.example/','SignatureVersion'=>'2','SigningCertURL'=>'https://sns.us-east-1.amazonaws.com/SimpleNotificationService-fixture.pem','Signature'=>'pending'];
$signEnvelope=static function(array $data)use($key):array{openssl_sign((new \Aws\Sns\MessageValidator())->getStringToSign(new \Aws\Sns\Message($data)),$signature,$key,OPENSSL_ALGO_SHA256);$data['Signature']=base64_encode($signature);return $data;};
$subscriptionArn=$ses['topic_arn'].':aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';$requested=[];$subscriptionFetch=static function(string $url)use($cert,&$requested):string{$requested[]=$url;return $cert;};$subscriptionConfirm=static function($store,$message,$settings)use($subscriptionArn):string{$request=audienceSnsConfirmationRequest($message,$settings);if($request['AuthenticateOnUnsubscribe']!=='true'||$request['TopicArn']!==$settings['topic_arn'])throw new RuntimeException('Unscoped confirmation.');return $subscriptionArn;};
audienceHttpExpect(audienceSnsReceive($campaignStore,$signEnvelope($confirmation),$subscriptionFetch,$subscriptionConfirm)==='confirmed'&&$campaignStore->sesSettings()['subscription_arn']===$subscriptionArn&&!str_contains(implode(' ',$requested),'untrusted.example'),'Signed subscription confirms through the trusted SNS endpoint');
$oldUnsubscribe=array_replace($confirmation,['Type'=>'UnsubscribeConfirmation','MessageId'=>'ses-old-unsubscribe','Timestamp'=>gmdate('c',time()-10)]);audienceSnsReceive($campaignStore,$signEnvelope($oldUnsubscribe),$subscriptionFetch);audienceHttpExpect($campaignStore->sesSettings()['subscription_arn']===$subscriptionArn,'Old unsubscribe cannot remove a newer subscription');
$event=$sesEvent($rr,'Delivery');$signed=$signSes($event,'ses-delivery-fixture');$fetch=static fn()=>$cert;
audienceHttpExpect(audienceSnsReceive($campaignStore,$signed,$fetch)==='accepted'&&audienceSnsReceive($campaignStore,$signed,$fetch)==='duplicate','Signed SES delivery receipt deduplicates');
$rejected=false;try{audienceSnsReceive($campaignStore,array_replace($signed,['Message'=>'tampered']),$fetch);}catch(\Aws\Sns\Exception\InvalidSnsMessageException){$rejected=true;}audienceHttpExpect($rejected,'Tampered SES notification rejected');
$foreign=$event;$foreign['mail']['sendingAccountId']='999999999999';audienceHttpExpect(audienceSnsReceive($campaignStore,$signSes($foreign,'ses-foreign'),$fetch)==='ignored','Different AWS account ignored');
$foreign=$event;$foreign['mail']['tags']['moed-account']=[hash('sha256','another-moed-account')];audienceHttpExpect(audienceSnsReceive($campaignStore,$signSes($foreign,'ses-moed-foreign'),$fetch)==='ignored','Different MOED account ignored');
$foreign=$event;$foreign['mail']['destination']=['other@example.test'];audienceHttpExpect(audienceSnsReceive($campaignStore,$signSes($foreign,'ses-email-mismatch'),$fetch)==='ignored','Receipt cannot target a different email');
$open=$event;$open['eventType']='Open';audienceHttpExpect(audienceSnsReceive($campaignStore,$signSes($open,'ses-open-ignore'),$fetch)==='ignored','SES opens do not duplicate native analytics');
require __DIR__.'/audience_hard_bounce_threshold_http.php';
// Keep one-bounce fixtures for diagnostics, restoration, and the restricted worker.
$campaignStore->write("UPDATE marketing_audiences SET settings_json=JSON_SET(settings_json,'$.hard_bounce_threshold',1) WHERE id=1");
$bounce=$sesEvent($runtimeRows[1],'Bounce');$bounce['bounce']=['bounceType'=>'Permanent','timestamp'=>gmdate('c')];audienceSnsReceive($campaignStore,$signSes($bounce,'ses-hard-bounce'),$fetch);audienceHttpExpect($campaignStore->person((int)$runtimeRows[1]['contact_id'])['email_status']==='cleaned','Verified hard bounce suppresses the matching connection');
$campaignComplaintPerson=(int)$runtimeRows[2]['contact_id'];
$signedComplaint=$signSes($sesEvent($runtimeRows[2],'Complaint'),'ses-complaint');
$complaintSettings = $campaignStore->one('SELECT settings_json FROM marketing_audiences WHERE id=1')['settings_json'];
$campaignStore->write("UPDATE marketing_audiences SET settings_json=JSON_SET(settings_json,'$.auto_archive_unsubscribed',CAST('true' AS JSON)) WHERE id=1");
audienceHttpExpect(audienceSnsReceive($campaignStore,$signedComplaint,$fetch)==='accepted'
    &&audienceSnsReceive($campaignStore,$signedComplaint,$fetch)==='duplicate'
    &&$campaignStore->person($campaignComplaintPerson)['email_status']==='unsubscribed'
    &&(bool)$campaignStore->person($campaignComplaintPerson)['is_archived'],
    'Verified campaign complaint suppresses marketing, archives the connection when configured, and deduplicates');
$campaignStore->write('UPDATE marketing_audiences SET settings_json=? WHERE id=1', [$complaintSettings]);
$complaintRules=['match'=>'all','rules'=>[['field'=>'email_complaint','operator'=>'ever','value'=>'']]];
audienceHttpExpect($campaignStore->flowMatches($campaignComplaintPerson,$complaintRules)
    &&!$campaignStore->flowMatches((int)$runtimeRows[1]['contact_id'],$complaintRules),'Historical complaint rule matches a campaign receipt and excludes a hard bounce');
$recentComplaintRules=$complaintRules;
$recentComplaintRules['rules'][0]=['field'=>'email_complaint','operator'=>'last_days','value'=>'1'];
audienceHttpExpect($campaignStore->flowMatches($campaignComplaintPerson,$recentComplaintRules),'Complaint dates use the provider receipt timestamp');
$delayed=$sesEvent($runtimeRows[3],'DeliveryDelay');audienceSnsReceive($campaignStore,$signSes($delayed,'ses-delay'),$fetch);$counts=$campaignStore->deliveryReport($runtimeJob);audienceHttpExpect(array_sum(array_column($counts,'delayed'))===1,'SES delays appear in campaign reports');
$campaignStore->write("UPDATE marketing_campaign_recipients SET state='uncertain' WHERE id=?",[$rr['id']]);audienceSnsReceive($campaignStore,$signSes($event,'ses-reconcile'),$fetch);audienceHttpExpect($campaignStore->one('SELECT state FROM marketing_campaign_recipients WHERE id=?',[$rr['id']])['state']==='accepted','Verified receipt reconciles uncertain API outcome without resend');
$curl=curl_init('http://127.0.0.1/audience_ses_events.php');curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POSTFIELDS=>json_encode(array_replace($signed,['Signature'=>'invalid']))]);curl_exec($curl);audienceHttpExpect(curl_getinfo($curl,CURLINFO_RESPONSE_CODE)===403,'Public SNS route rejects invalid signatures');unset($curl);
$queueBefore=(int)$campaignStore->one('SELECT COUNT(*) n FROM marketing_ses_inbox')['n'];
foreach([
    ['Type'=>'SubscriptionConfirmation'],
    ['SigningCertUrl'=>$signed['SigningCertURL']],
    ['Subject'=>['unexpected'=>'object']],
    ['MessageId'=>['unexpected'=>'array']],
    ['Timestamp'=>42],
    ['Signature'=>['unexpected'=>'array']],
]as$invalidFields){
    $curl=curl_init('http://127.0.0.1/audience_ses_events.php');
    curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>10,CURLOPT_HTTPHEADER=>['Content-Type: application/json'],CURLOPT_POSTFIELDS=>json_encode(array_replace($signed,$invalidFields),JSON_THROW_ON_ERROR)]);
    curl_exec($curl);audienceHttpExpect(curl_getinfo($curl,CURLINFO_RESPONSE_CODE)===403,'Malformed SNS envelopes are rejected before queueing');unset($curl);
}
audienceHttpExpect((int)$campaignStore->one('SELECT COUNT(*) n FROM marketing_ses_inbox')['n']===$queueBefore,'Malformed public requests consume no durable SNS rows');
audienceHttpExpect($public('audience_delivery_event.php')['status']===405,'Legacy event route refuses GET');
require __DIR__.'/audience_test_delivery_events_http.php';
require __DIR__.'/audience_bounce_diagnostics_http.php';
require __DIR__.'/audience_cleaned_restore_http.php';
try { require __DIR__.'/audience_cleaned_review_http.php'; }
catch (Throwable $error) {
    fwrite(STDERR,'Cleaned review fixture: '.$error->getMessage().' at '.$error->getFile().':'.$error->getLine()."\n");
    throw $error;
}
require __DIR__.'/audience_uncertainty_review_http.php';
// Queue real signed envelopes through the network-isolated public route. The
// dedicated mail-role suite verifies them without any external AWS calls.
$queuedConfirm=$signEnvelope($confirmation+['FixtureCertificate'=>$cert]);
audienceSnsEnqueue($campaignStore,$queuedConfirm);audienceSnsEnqueue($campaignStore,$queuedConfirm);
audienceHttpExpect((int)$campaignStore->one('SELECT COUNT(*) n FROM marketing_ses_inbox')['n']===1,'Webhook retries deduplicate within a connection generation');
$queuedSendTime=time()+1;
$queuedBounce=$sesEvent($makeReceiptRecipient((int)$rr['contact_id'],$queuedSendTime),'Bounce');$queuedBounce['bounce']=['bounceType'=>'Permanent','bounceSubType'=>'NoEmail','timestamp'=>gmdate('c',$queuedSendTime),
    'bouncedRecipients'=>[['emailAddress'=>$queuedBounce['mail']['destination'][0],'status'=>'5.1.1','action'=>'failed','diagnosticCode'=>'smtp; 550 queued diagnostic retained']]];
$queuedComplaint=$sesEvent($runtimeRows[3],'Complaint');
foreach([[$queuedBounce,'queued-hard-bounce'],[$queuedComplaint,'queued-complaint']]as[$payload,$mid])audienceSnsEnqueue($campaignStore,$signSes($payload,$mid)+['FixtureCertificate'=>$cert]);
$forged=$signSes($event,'queued-tampered')+['FixtureCertificate'=>$cert];$forged['Message']='{"tampered":true}';
$curl=curl_init('http://127.0.0.1/audience_ses_events.php');curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POSTFIELDS=>json_encode($forged)]);curl_exec($curl);audienceHttpExpect(curl_getinfo($curl,CURLINFO_RESPONSE_CODE)===202,'Structurally valid envelope queues without synchronous AWS access');unset($curl);
audienceSnsEnqueue($campaignStore,$signSes($testEvent($receiptTests[0],'Send',gmdate('c')),'queued-test-send')+['FixtureCertificate'=>$cert]);
$blocked=false;try{$conn->query('SELECT payload_ciphertext FROM marketing_ses_inbox');}catch(mysqli_sql_exception $e){$blocked=in_array($e->getCode(),[1142,1143],true);}audienceHttpExpect($blocked,'Web role cannot retrieve SNS tokens or recipient envelopes');
$blocked=false;try{$conn->query("UPDATE marketing_ses_inbox SET state='done'");}catch(mysqli_sql_exception $e){$blocked=in_array($e->getCode(),[1142,1143],true);}audienceHttpExpect($blocked,'Web role cannot mark queued events as authenticated');
echo 'SES signed event/storage: '.($checks-$startSesEvents)." checks passed.\n";
