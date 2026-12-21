<?php
declare(strict_types=1);
require_once __DIR__.'/../src/functions.php';
require_once __DIR__.'/../src/audience_notification_state.php';

$expect=static function(bool $condition,string $message):void{if(!$condition)throw new RuntimeException($message);};
foreach([1,30,365,36500,'30',' 90 ']as$value)$expect(audienceNotificationRetentionDays($value)===(int)$value,'Valid retention days');
foreach([0,-1,36501,'3.5','1e2',[],null,'','03','365001']as$value)$expect(audienceNotificationRetentionDays($value)===null,'Invalid retention days');
$today=new DateTimeImmutable('2026-12-03 18:45:00',new DateTimeZone('UTC'));
$expect(audienceNotificationRetentionCutoff(30,$today)==='2026-11-03 00:00:00.000000','Retention uses the Audit Log UTC-day cutoff');
$expect(audienceNotificationRetentionCutoff(1,new DateTimeImmutable('2028-03-01T08:00:00Z'))==='2028-02-29 00:00:00.000000','Leap-day boundary');
$row=['id'=>7,'job_type'=>'export','state'=>'complete','name'=>'Example export','errors'=>0,'updated_at'=>'2026-11-03 00:00:00'];
$item=audienceNotificationItem('job',$row);
$expect($item['key']===hash('sha256','job:7:complete:2026-11-03 00:00:00'),'Existing dismissal identities remain valid');
$expect($item['occurred_at']===audienceNotificationRetentionCutoff(30,$today),'An exact midnight timestamp is retained');
$expect($item['href']==='audience.php?view=job&id=7','History uses the normal job destination');
$row['state']='failed';
$expect(audienceNotificationItem('job',$row)['key']!==$item['key'],'A changed job remains a separate notification');
$record=array_replace($row,['state'=>'complete','total'=>25,'processed'=>25,'added'=>0,'updated'=>24,'skipped'=>1,'errors'=>0,'error_message'=>'']);
$history=['notification_key'=>$item['key'],'target_url'=>$item['href'],'label'=>$item['label'],'description'=>$item['description']];
$presentation=audienceNotificationHistoryPresentation($history,'job',$record);
$expect($presentation['related_item']==='Example export'&&$presentation['result']==='25 of 25 processed'&&$presentation['result_detail']==='1 skipped','Export history shows its saved name and matching result counts');
$record['updated_at']='2026-11-03 00:01:00';
$expect(audienceNotificationHistoryPresentation($history,'job',$record)['result']==='Complete','A later job version does not rewrite the earlier notification result');
$expect(str_contains(audienceNotificationHistoryPresentation($history,'job',null)['result_detail'],'no longer available'),'Removed jobs have an explicit fallback');
$inbox=audienceNotificationHistoryPresentation(['description'=>'Open conversation','label'=>'New Inbox message'],'inbox',[
    'subject'=>'Meeting follow-up','sender_name'=>'Alex Example','sender_email'=>'alex@example.test']);
$expect($inbox['related_item']==='Meeting follow-up'&&$inbox['related_detail']==='Alex Example <alex@example.test>'&&$inbox['result']==='Message Received','Inbox history shows the conversation and sender');
$prefix=str_repeat('é',73)."e\u{0301}";
$expect(emailSubjectPreview($prefix.'123456')===$prefix.'123456','An 80-character subject stays complete');
$longInbox=audienceNotificationHistoryPresentation(['description'=>'Open conversation','label'=>'New Inbox message'],'inbox',[
    'subject'=>$prefix.'1234567','sender_name'=>'','sender_email'=>'alex@example.test']);
$expect($longInbox['related_item']===$prefix.' [...]','Long subject previews preserve whole characters and end in a visible marker');
$contact=audienceNotificationHistoryPresentation(['description'=>'Review connection activity','label'=>'New audience subscription'],'contact',[
    'first_name'=>'Alex','last_name'=>'Example','email'=>'alex@example.test']);
$expect($contact['related_item']==='Alex Example'&&$contact['related_detail']==='alex@example.test'&&$contact['result']==='Subscribed','Subscription history shows the connection and event outcome');
$expect(audienceNotificationHistoryTarget('audience.php?view=inbox&thread=17')===['type'=>'inbox','id'=>17],'History resolves its local conversation destination');
$expect(audienceNotificationHistoryTarget('https://example.test/audience.php?view=job&id=1')===['type'=>'','id'=>0],'History does not resolve external destinations');
echo "Notification history identity and retention tests passed.\n";
