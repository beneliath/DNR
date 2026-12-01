<?php
declare(strict_types=1);
// Included by the disposable mail-role suite. Every AWS call and send is synthetic.
$pending=$db->query("SELECT d.id delivery_id,d.campaign_id,d.state delivery_state,c.status campaign_state
    FROM marketing_campaign_deliveries d JOIN marketing_campaigns c ON c.id=d.campaign_id
    WHERE d.flow_run_id=0 AND d.state IN ('scheduled','sending') AND d.due_at<=UTC_TIMESTAMP()
    ORDER BY d.due_at,d.id LIMIT 1")->fetch_assoc();
if(!$pending)throw new RuntimeException('A pending campaign is required for verification recovery coverage.');
$recipientState=static fn()=>$db->execute_query('SELECT id,state,attempts,started_at,delivery_started_at,provider_message_id FROM marketing_campaign_recipients WHERE delivery_id=? ORDER BY id',[$pending['delivery_id']])->fetch_all(MYSQLI_ASSOC);
$originalRecipients=$recipientState();
$deliveryState=static fn()=>$db->execute_query('SELECT state,error_message FROM marketing_campaign_deliveries WHERE id=?',[$pending['delivery_id']])->fetch_assoc();
$restoreActive=static function()use($db,$pending):void{
    $db->execute_query('UPDATE marketing_campaign_deliveries SET state=? WHERE id=?',[$pending['delivery_state'],$pending['delivery_id']]);
    $db->execute_query('UPDATE marketing_campaigns SET status=? WHERE id=?',[$pending['campaign_state'],$pending['campaign_id']]);
};
$noSend=static function():never{throw new RuntimeException('Verification failure reached the send transport.');};
$validDns=static fn()=>['v=DMARC1; p=quarantine'];
$unavailableDns=static fn(string $host,string $type)=>audienceSendingDns($host,$type,static fn()=>false);
$recheck=static function(callable $dns)use($db,$factory):void{
    $db->query("UPDATE marketing_ses_settings SET check_started_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 6 MINUTE),checked_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 11 MINUTE) WHERE audience_id=1");
    if(processAudienceSesSetup($db,1,$factory,$dns)!==1)throw new RuntimeException('Expected connection recheck did not run.');
};

// A genuinely missing policy still requires intervention and cannot send.
$recheck(static fn()=>[]);
if($db->query('SELECT check_state FROM marketing_ses_settings WHERE audience_id=1')->fetch_assoc()['check_state']!=='attention')throw new RuntimeException('Missing DMARC was treated as a temporary outage.');
processAudienceCampaignDelivery($db,10,$noSend);
if($deliveryState()['state']!=='paused'||$recipientState()!==$originalRecipients)throw new RuntimeException('Invalid domain configuration did not pause before claiming a recipient.');
$recheck($validDns);
processAudienceCampaignDelivery($db,10,$noSend);
if($deliveryState()['state']!=='paused')throw new RuntimeException('Configuration recovery resumed a campaign that requires review.');
$restoreActive();

// DNS failure must retain the approved delivery and retry on a bounded cadence.
$recheck($unavailableDns);
$waiting=$db->query('SELECT * FROM marketing_ses_settings WHERE audience_id=1')->fetch_assoc();
if($waiting['check_state']!=='queued'||$waiting['checked_at']!==null||!str_contains($waiting['error_message'],'DNS verification is temporarily unavailable'))throw new RuntimeException('DNS outage was reported as invalid configuration.');
$checksBefore=$fakeSes->checks;
if(processAudienceSesSetup($db,1,$factory,$validDns)!==0||$fakeSes->checks!==$checksBefore)throw new RuntimeException('Temporary verification ignored its retry cooldown.');
processAudienceCampaignDelivery($db,10,$noSend);
if($deliveryState()['state']!==$pending['delivery_state']||!str_contains($deliveryState()['error_message'],'automatically')||$recipientState()!==$originalRecipients)throw new RuntimeException('Temporary verification paused the campaign or consumed a recipient attempt.');

// A user pause during the interruption is never undone by automatic recovery.
$db->execute_query("UPDATE marketing_campaign_deliveries SET state='paused' WHERE id=?",[$pending['delivery_id']]);
$db->execute_query("UPDATE marketing_campaigns SET status='paused' WHERE id=?",[$pending['campaign_id']]);
$recheck($validDns);
processAudienceCampaignDelivery($db,10,$noSend);
if($deliveryState()['state']!=='paused'||$recipientState()!==$originalRecipients)throw new RuntimeException('Verification recovery overrode a manual pause.');
$restoreActive();

// The dispatch-time freshness check must use the same recovery path as periodic checks.
$db->query("UPDATE marketing_ses_settings SET checked_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 HOUR) WHERE audience_id=1");
try{
    audienceSesWorkerReady($db,1,$ses['from_email'],audienceSesBinding($ses),$factory,$unavailableDns);
    throw new RuntimeException('Expired verification allowed delivery during a DNS outage.');
}catch(MailBudgetDeferredException $error){
    if(strtotime($error->retryAt.' UTC')<time()+50)throw new RuntimeException('Verification retry was not delayed.');
}
processAudienceCampaignDelivery($db,10,$noSend);
if($deliveryState()['state']!==$pending['delivery_state']||$recipientState()!==$originalRecipients)throw new RuntimeException('Dispatch-time DNS failure changed recipient outcomes.');

// A temporary AWS verification outage is also retryable; it does not imply a send receipt.
$fakeSes->checkFailure=new \Aws\Exception\AwsException('SECRET',new \Aws\Command('GetAccount'),['response'=>new \GuzzleHttp\Psr7\Response(503)]);
try{$recheck($validDns);}finally{$fakeSes->checkFailure=null;}
if($db->query('SELECT check_state FROM marketing_ses_settings WHERE audience_id=1')->fetch_assoc()['check_state']!=='queued')throw new RuntimeException('AWS verification outage permanently blocked recovery.');
processAudienceCampaignDelivery($db,10,$noSend);
if($deliveryState()['state']!==$pending['delivery_state']||$recipientState()!==$originalRecipients)throw new RuntimeException('AWS verification outage consumed a recipient.');

// The existing send test now runs this same campaign without a resume operation.
$recheck($validDns);
$readyAgain=$db->query('SELECT * FROM marketing_ses_settings WHERE audience_id=1')->fetch_assoc();
if(audienceSesReasons($readyAgain,$ses['from_email'])||$recipientState()!==$originalRecipients||$fakeSes->sent)throw new RuntimeException('Recovery did not preserve pending work and delivery receipts.');
echo "Transient DNS/AWS verification waits, retries and recovers without manual resume; missing policies and manual pauses remain blocked.\n";
