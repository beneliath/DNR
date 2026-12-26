<?php
if(getenv('DNR_INTEGRATION_TEST')!=='1'||getenv('DNR_INTEGRATION_TARGET')!=='disposable')exit("Disposable suite required.\n");
$completionStart=$checks;
$ses=$campaignStore->sesSettings();$limitsPath='audience.php?view=delivery&tab=limits';$adminToken=audienceHttpCsrf($admin($limitsPath));
$limitForm=['csrf_token'=>$adminToken,'action'=>'delivery_ses_operation','version'=>$ses['version'],'operation'=>'check'];
audienceHttpExpect($editor($limitsPath,array_replace($limitForm,['csrf_token'=>$token]))['status']===403,'Only admin can recheck SES');
audienceHttpExpect($admin($limitsPath,array_replace($limitForm,['csrf_token'=>'invalid']))['status']===400,'SES operation requires CSRF');
audienceHttpExpect($admin($limitsPath,$limitForm)['status']===302,'Admin queues SES connection check');
audienceHttpExpect(str_contains($admin($limitsPath,$limitForm)['body'],'changed'),'Stale SES operation rejected');
$conn->query("UPDATE marketing_ses_settings SET check_state='ready',checked_at=UTC_TIMESTAMP() WHERE audience_id=1");
foreach(['limits','activity','events']as$tab){$response=$admin('audience.php?view=delivery&tab='.$tab);audienceHttpExpect($response['status']===200&&!preg_match('/Warning:|Fatal error:/',$response['body']),'Delivery tab '.$tab.' renders');}
$conn->query("INSERT INTO marketing_tags(audience_id,name) VALUES (1,'Runtime fixture')");$runtimeTag=(int)$conn->insert_id;$runtimePeople=[];
for($i=0;$i<8;$i++){$conn->execute_query("INSERT INTO marketing_contacts(audience_id,email,first_name,email_status,notes,timezone) VALUES (1,?,?,'subscribed','',?)",['runtime'.$i.'@example.test','Runtime '.$i,$i%2?'Asia/Tokyo':'America/Chicago']);$pid=(int)$conn->insert_id;$runtimePeople[]=$pid;$conn->execute_query('INSERT INTO marketing_contact_tags(contact_id,tag_id) VALUES (?,?)',[$pid,$runtimeTag]);}
$makeRuntime=static function(array $extra=[])use($campaignStore,$conn,$runtimeTag):int{
 $id=$campaignStore->createCampaign(['name'=>'Runtime test','campaign_type'=>'plain-text']);
 $draft=['recipients_saved'=>true,'target'=>'tag:'.$runtimeTag,'include'=>['tag:'.$runtimeTag],'exclude'=>[],'subject'=>'Runtime *|FNAME|*','from_name'=>'Fixture','from_email'=>'sender@dispatch.example','text'=>'Visit https://example.test/news','send_time'=>['mode'=>'now','timezone'=>'UTC','delivery'=>'specific'],'tracking'=>['opens'=>true,'clicks'=>true,'plain_clicks'=>true]];
 $conn->execute_query('UPDATE marketing_campaigns SET draft_json=? WHERE id=?',[json_encode(array_replace($draft,$extra)),$id]);return $id;
};
$confirmRuntime=static function(int $id)use($campaignStore,$dispatchAudience,$dispatchBase):int{$c=$campaignStore->campaign($id);$r=$campaignStore->reviewCampaignDispatch($id,$dispatchAudience,$dispatchBase);return $campaignStore->confirmCampaignDispatch($id,(int)$c['version'],$r['proof'],$dispatchAudience,$dispatchBase);};
$testsPrior=(int)$campaignStore->one("SELECT COUNT(*) n FROM marketing_service_mail WHERE kind='test'")['n'];
$runtimeId=$makeRuntime();$runtimeVersion=$campaignStore->campaign($runtimeId)['version'];$testPath='audience.php?view=campaign&id='.$runtimeId;$testForm=['csrf_token'=>$token,'action'=>'campaign_test','id'=>$runtimeId,'version'=>$runtimeVersion,'request_key'=>str_repeat('a',64),'test_recipients'=>'test-one@example.test, test-two@example.test, test-one@example.test','test_instructions'=>'Review the fixture'];
audienceHttpExpect($reviewer($testPath,array_replace($testForm,['csrf_token'=>$reviewToken]))['status']===403,'Reviewer cannot send tests');
audienceHttpExpect($editor($testPath,array_replace($testForm,['csrf_token'=>'bad']))['status']===400,'Test requires CSRF');
audienceHttpExpect($editor($testPath,$testForm)['status']===302,'Test queues from checklist');$testsBefore=(int)$campaignStore->one("SELECT COUNT(*) n FROM marketing_service_mail WHERE kind='test'")['n'];
audienceHttpExpect($testsBefore===$testsPrior+2&&$editor($testPath,$testForm)['status']===302&&(int)$campaignStore->one("SELECT COUNT(*) n FROM marketing_service_mail WHERE kind='test'")['n']===$testsBefore,'Duplicate request and repeated recipient are idempotent');
$testMessages=[];processAudienceServiceMail($conn,5,static function($m)use(&$testMessages){$testMessages[]=$m;return 'accepted';});
audienceHttpExpect(count($testMessages)===2&&str_starts_with($testMessages[0]['subject'],'[Test]')&&str_contains($testMessages[0]['text'],'?test=1')&&!str_contains($testMessages[0]['text'],'audience_track.php')&&str_starts_with($testMessages[0]['text'],"Review the fixture\n\n"),'Test uses samples, personal message, no tracking and inert subscription links');
$template=$campaignStore->createEmailTemplate('Runtime reusable test',audienceDesignStarters()['newsletter']['design']);
$templatePath='audience.php?view=designer&kind=template&id='.$template;
audienceHttpExpect(str_contains($editor($templatePath)['body'],'<option>sender@dispatch.example</option>'),'Reusable-template test dialog offers this account’s SES sender');
$res=$editor($templatePath,['csrf_token'=>$token,'action'=>'design_test','version'=>1,'request_key'=>str_repeat('b',64),'test_recipients'=>'template@example.test','test_from'=>'sender@dispatch.example','test_subject'=>'Reusable template','test_instructions'=>"Review <b>this test</b>.\nSecond line."]);
audienceHttpExpect($res['status']===200&&(json_decode($res['body'],true)['queued']??0)===1,'Reusable template supports test delivery');
$testPayload=audienceJson(\Dnr\Security\ApplicationKey::open($campaignStore->one("SELECT payload_ciphertext FROM marketing_service_mail WHERE audience_id=1 AND kind='test' AND state='queued' ORDER BY id DESC LIMIT 1")['payload_ciphertext']));
audienceHttpExpect(str_contains($testPayload['message']['html'],'Review &lt;b&gt;this test&lt;/b&gt;.')&&str_contains($testPayload['message']['html'],"<br />\nSecond line.")&&str_starts_with($testPayload['message']['text'],"Review <b>this test</b>.\nSecond line."),'Template test queues the personal message in both HTML and plain-text alternatives');
$subjectCampaign=$campaignStore->createCampaign(['name'=>'Missing-subject test fixture','campaign_type'=>'regular']);
$subjectDraft=['design'=>audienceDesignStarters()['newsletter']['design'],'from_name'=>'Fixture','from_email'=>'sender@dispatch.example','preview_text'=>'Keep this preview'];
$campaignStore->write('UPDATE marketing_campaigns SET draft_json=? WHERE audience_id=1 AND id=?',[json_encode($subjectDraft,JSON_THROW_ON_ERROR),$subjectCampaign]);
$subjectPath='audience.php?view=designer&id='.$subjectCampaign;
$subjectScreen=$editor($subjectPath);
audienceHttpExpect($subjectScreen['status']===200&&str_contains($subjectScreen['body'],'name="test_subject"')&&str_contains($subjectScreen['body'],'Changes to the subject are saved to this campaign'),'Campaign test dialog exposes the missing subject and explains saving');
$subjectTest=['csrf_token'=>$token,'action'=>'design_test','version'=>1,'request_key'=>str_repeat('f',64),'test_recipients'=>'subject-fixture@example.test'];
$missingSubject=$editor($subjectPath,$subjectTest);
audienceHttpExpect($missingSubject['status']===422&&str_contains($missingSubject['body'],'Add a subject line')&&!str_contains($missingSubject['body'],'email content'),'Missing subject is identified independently of existing email content');
$subjectSave=['csrf_token'=>$token,'action'=>'design_subject','version'=>1,'subject'=>'Review & approve'];
audienceHttpExpect($editor($subjectPath,array_replace($subjectSave,['subject'=>'  ']))['status']===422&&$campaignStore->campaign($subjectCampaign)['version']==1,'An empty subject leaves the draft unchanged');
audienceHttpExpect($reviewer($subjectPath,array_replace($subjectSave,['csrf_token'=>$reviewToken]))['status']===403&&$editor($subjectPath,array_replace($subjectSave,['csrf_token'=>'invalid']))['status']===400,'Saving a test subject retains editor and CSRF requirements');
$subjectSaved=$editor($subjectPath,$subjectSave);$subjectRow=$campaignStore->campaign($subjectCampaign);
audienceHttpExpect($subjectSaved['status']===200&&(json_decode($subjectSaved['body'],true)['version']??0)===2&&$subjectRow['draft']['subject']==='Review & approve'&&$subjectRow['draft']['preview_text']==='Keep this preview'&&$subjectRow['draft']['design']==$subjectDraft['design'],'Test subject is saved with a new version while preserving preview text and design');
audienceHttpExpect($editor($subjectPath,$subjectSave)['status']===422&&$editor($templatePath,$subjectSave)['status']===422&&$editor('audience.php?view=designer&id='.$foreignCampaign,$subjectSave)['status']===422,'Stale, template and foreign campaign subject writes are rejected');
$subjectQueued=$editor($subjectPath,array_replace($subjectTest,['version'=>2]));
audienceHttpExpect($subjectQueued['status']===200&&(json_decode($subjectQueued['body'],true)['queued']??0)===1,'An initially missing subject can be saved in the designer and used for a test');
$subjectPayload=audienceJson(\Dnr\Security\ApplicationKey::open($campaignStore->one("SELECT payload_ciphertext FROM marketing_service_mail WHERE audience_id=1 AND kind='test' ORDER BY id DESC LIMIT 1")['payload_ciphertext']));
audienceHttpExpect($subjectPayload['message']['email']==='subject-fixture@example.test'&&$subjectPayload['message']['subject']==='[Test] Review & approve','Queued test uses the explicitly saved campaign subject');
$conn->query("UPDATE marketing_ses_settings SET checked_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 HOUR) WHERE audience_id=1");
audienceHttpExpect(str_contains($editor($templatePath)['body'],'<option>sender@dispatch.example</option>'),'Expired SES verification does not hide the previously verified template sender');
audienceHttpExpect(!$campaignStore->sendingReadiness('sender@dispatch.example',audienceJson($dispatchAudience['settings_json']))['ready'],'Ordinary campaign approval still requires fresh SES verification');
$staleTest=['csrf_token'=>$token,'action'=>'design_test','version'=>1,'request_key'=>str_repeat('e',64),'test_recipients'=>'stale-check@example.test','test_from'=>'sender@dispatch.example','test_subject'=>'Expired connection verification'];
$res=$editor($templatePath,$staleTest);
audienceHttpExpect($res['status']===200&&(json_decode($res['body'],true)['queued']??0)===1,'Template test queues for worker revalidation after cached verification expires');
$queuedTests=(int)$campaignStore->one("SELECT COUNT(*) n FROM marketing_service_mail WHERE kind='test'")['n'];
audienceHttpExpect($editor($templatePath,$staleTest)['status']===200&&(int)$campaignStore->one("SELECT COUNT(*) n FROM marketing_service_mail WHERE kind='test'")['n']===$queuedTests,'Expired-check test requests remain idempotent');
audienceHttpExpect($editor($templatePath,array_replace($staleTest,['test_from'=>'other@dispatch.example']))['status']===422,'Expired-check test cannot use another sender');
$conn->query("UPDATE marketing_ses_settings SET check_state='attention' WHERE audience_id=1");
audienceHttpExpect(!str_contains($editor($templatePath)['body'],'<option>sender@dispatch.example</option>')&&$editor($templatePath,$staleTest)['status']===422,'Known verification failures still block the sender and test queue');
audienceHttpExpect((int)$campaignStore->one("SELECT COUNT(*) n FROM marketing_service_mail WHERE kind='test'")['n']===$queuedTests,'Blocked tests enqueue no messages');
// The dedicated-worker suite exercises the real refresh path with an injected SES provider.
$conn->query("UPDATE marketing_ses_settings SET check_state='ready',checked_at=UTC_TIMESTAMP() WHERE audience_id=1");
processAudienceServiceMail($conn,5,static fn()=> 'development');
$runtimeJob=$confirmRuntime($runtimeId);$runtimeSent=[];processAudienceCampaignDelivery($conn,20,static function($m)use(&$runtimeSent){$runtimeSent[]=$m;return 'accepted';});
$runtimeRows=$campaignStore->all('SELECT * FROM marketing_campaign_recipients WHERE delivery_id=? ORDER BY id',[$runtimeJob]);$rr=$runtimeRows[0];$ctx=audienceJson(\Dnr\Security\ApplicationKey::open($rr['context_ciphertext']));$snap=audienceJson(\Dnr\Security\ApplicationKey::open($campaignStore->campaignDelivery($runtimeId)['snapshot_ciphertext']));
audienceHttpExpect(count($runtimeSent)===8&&str_contains($runtimeSent[0]['text'],'audience_track.php'),'Each recipient gets signed tracked links');
$track='audience_track.php?'.http_build_query(['token'=>$ctx['token'],'open'=>1,'sig'=>hash_hmac('sha256','open',$snap['tracking_key'])]);
audienceHttpExpect($public($track)['status']===200&&$public($track)['status']===200&&(int)$campaignStore->one("SELECT COUNT(*) n FROM marketing_message_events WHERE recipient_id=? AND event_type='open'",[$rr['id']])['n']===1,'Open pixel deduplicates browser refresh');
audienceHttpExpect($public(preg_replace('/sig=[a-f0-9]+/','sig='.str_repeat('0',64),$track))['status']===404,'Unsigned tracking rejected');
$encoded=rtrim(strtr(base64_encode('https://example.test/news'),'+/','-_'),'=');$click='audience_track.php?'.http_build_query(['token'=>$ctx['token'],'url'=>$encoded,'sig'=>hash_hmac('sha256',$encoded,$snap['tracking_key'])]);
audienceHttpExpect($public($click)['status']===302&&str_contains($public($click)['headers'],'Location: https://example.test/news'),'Signed click redirects without fetching destination');
$httpEncoded=rtrim(strtr(base64_encode('http://legacy.example.test/news'),'+/','-_'),'=');
$httpClick='audience_track.php?'.http_build_query(['token'=>$ctx['token'],'url'=>$httpEncoded,'sig'=>hash_hmac('sha256',$httpEncoded,$snap['tracking_key'])]);
$httpRedirect=$public($httpClick);
audienceHttpExpect($httpRedirect['status']===302&&str_contains($httpRedirect['headers'],'Location: http://legacy.example.test/news'),'Signed HTTP links redirect to the authored destination without fetching it');
// Exercise the legacy fallback even when an earlier suite published a preference center.
$runtimeCenters=$campaignStore->all("SELECT id FROM marketing_collection_resources WHERE audience_id=1 AND kind='preferences' AND state='published' AND deleted_at IS NULL");
try{
foreach($runtimeCenters as$center)$campaignStore->write("UPDATE marketing_collection_resources SET state='draft' WHERE id=?",[$center['id']]);
$prefs='audience_subscription.php?token='.$ctx['token'].'&preferences=1';$prefsPage=$editor($prefs);$prefsCsrf=audienceHttpCsrf($prefsPage);$person=$campaignStore->person((int)$rr['contact_id']);$tagsBefore=$person['tag_ids'];
audienceHttpExpect($prefsPage['status']===200&&str_contains($prefsPage['body'],'Update Your Preferences')&&!preg_match('/Warning:|Fatal error:/',$prefsPage['body']),'Private preferences renders');
audienceHttpExpect($editor($prefs,['csrf_token'=>'bad','preference_action'=>'save','version'=>$person['version']])['status']===400,'Preferences require CSRF');
$res=$editor($prefs,['csrf_token'=>$prefsCsrf,'preference_action'=>'save','version'=>$person['version'],'first_name'=>'Updated by recipient','last_name'=>'Test','timezone'=>'Asia/Tokyo','email'=>'attacker@example.test','email_status'=>'cleaned','tag_ids'=>[]]);$person=$campaignStore->person((int)$rr['contact_id']);
audienceHttpExpect($res['status']===200&&$person['first_name']==='Updated by recipient'&&$person['email']===$ctx['context']['EMAIL']&&$person['email_status']==='subscribed'&&$person['tag_ids']===$tagsBefore,'Preferences preserve email, consent and private tags');
$legacyPreference=$campaignStore->one("SELECT details_json FROM marketing_contact_events WHERE contact_id=? AND event_type='preferences' ORDER BY id DESC LIMIT 1",[$rr['contact_id']]);
audienceHttpExpect((audienceJson($legacyPreference['details_json']??'')['interaction_location']['ip_address']??'')==='127.0.0.1','Private preferences record the verified visitor address');
}finally{foreach($runtimeCenters as$center)$campaignStore->write("UPDATE marketing_collection_resources SET state='published' WHERE id=?",[$center['id']]);}
$runtimeAudienceSettings = $campaignStore->one('SELECT settings_json FROM marketing_audiences WHERE id=1')['settings_json'];
$campaignStore->write("UPDATE marketing_audiences SET settings_json=JSON_SET(settings_json,'$.auto_archive_unsubscribed',CAST('true' AS JSON)) WHERE id=1");
try {
    $unsubscribePath = 'audience_subscription.php?token='.$ctx['token'];
    $result = $public($unsubscribePath, ['List-Unsubscribe'=>'One-Click']);
    $archivedRecipient = $campaignStore->person((int)$rr['contact_id']);
    $archivedProfile = $editor('audience.php?view=contact&id='.$archivedRecipient['id']);
    audienceHttpExpect($result['status']===200 && (bool)$archivedRecipient['is_archived'] && $archivedRecipient['email_status']==='unsubscribed'
        && $archivedRecipient['tag_ids']===$tagsBefore && $archivedProfile['status']===200
        && str_contains($archivedProfile['body'],'Archived · excluded from campaigns'),
        'One-click unsubscribe archives the same profile and keeps its history and tags');

    $campaignStore->mutatePerson((int)$archivedRecipient['id'], (int)$archivedRecipient['version'], 'restore');
    $public($unsubscribePath, ['unsubscribe'=>'1']);
    $restoredRecipient = $campaignStore->person((int)$archivedRecipient['id']);
    $archiveEvents = $campaignStore->personActivity((int)$archivedRecipient['id'], 'contact_archived', 0, 0, false);
    $optOut = $campaignStore->one('SELECT email_hash FROM marketing_email_optouts WHERE audience_id=1 AND email_hash=?', [$rr['email_hash']]);
    audienceHttpExpect(!(bool)$restoredRecipient['is_archived'] && $restoredRecipient['email_status']==='unsubscribed'
        && $optOut && $archiveEvents['total']===1 && (audienceJson($archiveEvents['rows'][0]['details_json'])['automatic']??false)===true,
        'Restore and repeated unsubscribe preserve the opt-out without adding another archive event');
} finally {
    $campaignStore->write('UPDATE marketing_audiences SET settings_json=? WHERE id=1', [$runtimeAudienceSettings]);
}
$unsubscribeEvent=$campaignStore->one("SELECT details_json FROM marketing_contact_events WHERE contact_id=? AND event_type='status' AND JSON_UNQUOTE(JSON_EXTRACT(details_json,'$.source'))='Campaign unsubscribe' ORDER BY id DESC LIMIT 1",[$rr['contact_id']]);
audienceHttpExpect((audienceJson($unsubscribeEvent['details_json']??'')['interaction_location']['ip_address']??'')==='127.0.0.1','One-click unsubscribe records the verified visitor address');
$campaignStore->requestSubscriptionConfirmation((int)$rr['contact_id'],$dispatchBase);$confirmMail=$campaignStore->one("SELECT * FROM marketing_service_mail WHERE kind='confirmation' ORDER BY id DESC LIMIT 1");$payload=audienceJson(\Dnr\Security\ApplicationKey::open($confirmMail['payload_ciphertext']));preg_match('/confirm=([a-f0-9]{64})/',$payload['message']['text'],$match);$confirmationToken=$match[1];
audienceHttpExpect(!$campaignStore->confirmSubscription($confirmationToken)&&$public('audience_subscription.php?confirm='.$confirmationToken)['status']===200,'Undelivered confirmation and GET do not subscribe');
processAudienceServiceMail($conn,5,static fn()=> 'development');audienceHttpExpect(!$campaignStore->confirmSubscription($confirmationToken),'Development receipt cannot grant consent');
$conn->execute_query("UPDATE marketing_service_mail SET state='accepted' WHERE id=?",[$confirmMail['id']]);
$confirmationPage=$editor('audience_subscription.php?confirm='.$confirmationToken);
$confirmationCsrf=audienceHttpCsrf($confirmationPage);
$confirmationResult=$editor('audience_subscription.php?confirm='.$confirmationToken,['csrf_token'=>$confirmationCsrf]);
audienceHttpExpect($confirmationResult['status']===200&&$campaignStore->person((int)$rr['contact_id'])['email_status']==='subscribed'&&!$campaignStore->confirmSubscription($confirmationToken),'Delivered consent through the public confirmation form is one use and clears opt-out');
$confirmationEvent=$campaignStore->one("SELECT details_json FROM marketing_contact_events WHERE contact_id=? AND event_type='subscription-confirmed' ORDER BY id DESC LIMIT 1",[$rr['contact_id']]);
audienceHttpExpect((audienceJson($confirmationEvent['details_json']??'')['interaction_location']['ip_address']??'')==='127.0.0.1','Subscription confirmation records the verified visitor address');
$unsubReport=$campaignStore->deliveryReport($runtimeJob);audienceHttpExpect((int)$unsubReport[0]['unsubscribed']===1,'Report attributes unsubscribe to the message capability used');
$campaignStore->recordDeliveryEvent((int)$rr['id'],'complaint',hash('sha256','older-than-fresh-consent'),'provider',gmdate('Y-m-d H:i:s',time()-3600));audienceHttpExpect($campaignStore->person((int)$rr['contact_id'])['email_status']==='subscribed','An older provider event cannot override freshly confirmed consent');
require __DIR__.'/audience_ses_events_http.php';
$report=$editor('audience.php?view=campaign-delivery&id='.$runtimeId);audienceHttpExpect($report['status']===200&&str_contains($report['body'],'Email Report')&&!preg_match('/Warning:|Fatal error:/',$report['body']),'Observed metrics and receipts render');
$reportDocument=new DOMDocument();
@$reportDocument->loadHTML($report['body']);
$reportCards=(new DOMXPath($reportDocument))->query('//div[@class="campaign-report-cards"]/a');
audienceHttpExpect($reportCards->length===8,'Every Email Report metric opens its own list');
$reportMatches=static function(string $href) use ($editor): array {
    $page=$editor($href);
    $document=new DOMDocument();
    @$document->loadHTML($page['body']);
    $xpath=new DOMXPath($document);
    $ids=array_map(static fn($node)=>(int)$node->getAttribute('value'),
        iterator_to_array($xpath->query('//tr[@data-connection-row]//input[@data-person-select]')));
    return [$page,$ids,$xpath];
};
foreach ($reportCards as $card) {
    $href=$card->getAttribute('href');
    parse_str(parse_url($href,PHP_URL_QUERY),$reportQuery);
    $reportRule=audienceJson($reportQuery['rules'])['rules'][0];
    $metric=$reportRule['operator'];
    audienceHttpExpect($reportQuery['view']==='contacts' && $reportQuery['archived']==='all'
        && $reportRule['field']==='email_report' && (int)$reportRule['value']===(int)$runtimeJob,
        'The list includes archived connections and uses the exact campaign delivery');
    [$matches,$matchIds,$matchLinks]=$reportMatches($href);
    $count=(int)$card->getElementsByTagName('strong')->item(0)->textContent;
    audienceHttpExpect($matches['status']===200 && count($matchIds)===$count
        && str_contains($matches['body'],AUDIENCE_EMAIL_REPORT_METRICS[$metric].' · Runtime test'),
        "The $metric card opens a named Connections filter matching the report");
    if ($metric==='complaints') audienceHttpExpect(in_array($campaignComplaintPerson,$matchIds,true),'Archived complaint recipient is listed');
    if ($metric==='delayed') audienceHttpExpect($matchIds===[(int)$runtimeRows[3]['contact_id']],'Delay is linked to its recipient');
    if ($metric==='delivered') {
        $donorHref=$matchLinks->evaluate('string(//a[normalize-space()="Donors Only"]/@href)');
        audienceHttpExpect($donorHref!=='' && $reportMatches($donorHref)[1]===[],'A delivery alone does not qualify a connection as a donor');
        $campaignStore->saveDonation((int)$rr['contact_id'],['donated_at'=>'2026-01-01 12:00:00','amount'=>'5.00']);
        [$donors,$donorIds,$donorLinks]=$reportMatches($donorHref);
        audienceHttpExpect($donors['status']===200 && $donorIds===[(int)$rr['contact_id']],'Only the matching donor with a recorded gift appears');
        $allHref=$donorLinks->evaluate('string(//a[normalize-space()="Show All Matches"]/@href)');
        audienceHttpExpect($allHref!=='' && $reportMatches($allHref)[1]===$matchIds,'Returning to all matches preserves the delivery filter');
    }
}
// Experimental dispatch is disabled; ordinary non-clicker resend remains independent.
$disabledId=$makeRuntime(['experiment'=>['kind'=>'ab','variables'=>['subject'=>['One','Two']],'percent'=>50,'hours'=>1,'winner'=>'manual']]);
$blocked=false;try{$confirmRuntime($disabledId);}catch(InvalidArgumentException){$blocked=true;}audienceHttpExpect($blocked&&!$campaignStore->campaignDelivery($disabledId),'Experimental draft cannot enter dispatch');
$blocked=false;try{audienceDispatchWorkerReady($conn,1,['draft'=>['experiment'=>['kind'=>'ab']]]);}catch(DomainException){$blocked=true;}audienceHttpExpect($blocked,'Worker independently refuses an experimental snapshot');
$blocked=false;try{audienceChooseWinner($conn,1,'0');}catch(InvalidArgumentException){$blocked=true;}audienceHttpExpect($blocked,'Winner release is disabled');
$expId=$makeRuntime(['resend'=>['enabled'=>true,'segment'=>'non-clickers','ignore_bots'=>true,'days'=>1,'time'=>'09:00','subject'=>'Follow-up']]);$expJob=$confirmRuntime($expId);
$expSent=[];processAudienceCampaignDelivery($conn,20,static function($m)use(&$expSent){$expSent[]=$m;return 'accepted';});audienceHttpExpect(count($expSent)===6,'Ordinary delivery sends the exact eligible audience');
$original=$campaignStore->one("SELECT * FROM marketing_campaign_recipients WHERE delivery_id=? AND state='accepted' ORDER BY id LIMIT 1",[$expJob]);$campaignStore->recordDeliveryEvent((int)$original['id'],'click',hash('sha256','human-click'),'browser',gmdate('Y-m-d H:i:s'),['bot'=>false]);
$conn->execute_query('UPDATE marketing_campaign_deliveries SET resend_due_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 MINUTE) WHERE id=?',[$expJob]);processAudienceLifecycle($conn);$resends=$campaignStore->all("SELECT * FROM marketing_campaign_recipients WHERE delivery_id=? AND phase='resend'",[$expJob]);
audienceHttpExpect(count($resends)===5,'Only original accepted non-clickers are queued for resend');processAudienceLifecycle($conn);audienceHttpExpect((int)$campaignStore->one("SELECT COUNT(*) n FROM marketing_campaign_recipients WHERE delivery_id=? AND phase='resend'",[$expJob])['n']===5,'Resend creation is idempotent');
$resendSent=[];processAudienceCampaignDelivery($conn,20,static function($m)use(&$resendSent){$resendSent[]=$m;return 'accepted';});audienceHttpExpect(count($resendSent)===5&&$resendSent[0]['subject']==='Follow-up','Resends use separate messages and replacement subject');
$cancelId=$makeRuntime(['resend'=>['enabled'=>true,'segment'=>'non-clickers','ignore_bots'=>true,'days'=>1,'time'=>'09:00']]);$cancelJob=$confirmRuntime($cancelId);$j=$campaignStore->campaignDelivery($cancelId);$campaignStore->campaignRuntimeOperation($cancelId,(int)$j['version'],'cancel-resend');processAudienceCampaignDelivery($conn,20,static fn()=> 'accepted');$j=$campaignStore->campaignDelivery($cancelId);audienceHttpExpect($j['resend_created_at']!==null,'Pending resend can be cancelled independently');
$optId=$makeRuntime(['send_time'=>['mode'=>'schedule','delivery'=>'optimized','timezone'=>'UTC','local'=>gmdate('Y-m-d',time()+86400).' 09:00','utc'=>gmdate('Y-m-d',time()+86400).' 09:00:00']]);$optReview=$campaignStore->reviewCampaignDispatch($optId,$dispatchAudience,$dispatchBase);audienceHttpExpect(str_contains($optReview['snapshot']['draft']['send_time']['optimization_basis'],'Not enough'),'Optimization honestly falls back without audience history');
// Named resend membership stays frozen even if the live tag changes after confirmation.
$conn->query("INSERT INTO marketing_tags(audience_id,name) VALUES (1,'Frozen resend fixture')");$frozenTag=(int)$conn->insert_id;
$frozenPeople=array_map('intval',array_column($campaignStore->all("SELECT contact_id FROM marketing_campaign_recipients WHERE delivery_id=? AND phase<>'resend' ORDER BY contact_id LIMIT 2",[$expJob]),'contact_id'));
foreach($frozenPeople as$personId)$conn->execute_query('INSERT INTO marketing_contact_tags(contact_id,tag_id) VALUES (?,?)',[$personId,$frozenTag]);
$frozenId=$makeRuntime(['resend'=>['enabled'=>true,'segment'=>'tag:'.$frozenTag,'days'=>1,'time'=>'09:00','subject'=>'Frozen follow-up']]);$frozenJob=$confirmRuntime($frozenId);
$frozenSnapshot=json_decode(\Dnr\Security\ApplicationKey::open($campaignStore->campaignDelivery($frozenId)['snapshot_ciphertext']),true);
audienceHttpExpect(!empty($frozenSnapshot['resend_membership_frozen'])&&!isset($frozenSnapshot['resend_allowed_ids']),'Named resends avoid an audience-sized snapshot ID array');
$conn->execute_query('DELETE FROM marketing_contact_tags WHERE tag_id=?',[$frozenTag]);
$conn->execute_query("UPDATE marketing_campaign_recipients SET state='accepted' WHERE delivery_id=?",[$frozenJob]);
$conn->execute_query("UPDATE marketing_campaign_deliveries SET state='completed',resend_due_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 MINUTE) WHERE id=?",[$frozenJob]);
processAudienceLifecycle($conn);
$frozenResends=array_map('intval',array_column($campaignStore->all("SELECT contact_id FROM marketing_campaign_recipients WHERE delivery_id=? AND phase='resend' ORDER BY contact_id",[$frozenJob]),'contact_id'));
audienceHttpExpect($frozenResends===$frozenPeople,'Named resend uses original sealed membership after the live tag is emptied');
$frozenDelivery=$campaignStore->campaignDelivery($frozenId);$campaignStore->campaignDeliveryOperation($frozenId,(int)$frozenDelivery['version'],'cancel');
$warpId=$makeRuntime(['send_time'=>['mode'=>'schedule','delivery'=>'timewarp','timezone'=>'UTC','local'=>gmdate('Y-m-d',time()+3*86400).' 09:00','utc'=>gmdate('Y-m-d',time()+3*86400).' 09:00:00']]);
$warpJob=$confirmRuntime($warpId);
$conn->execute_query('UPDATE marketing_campaign_deliveries SET due_at=UTC_TIMESTAMP() WHERE id=?',[$warpJob]);
$warpSent=[];
$warpTransport=static function($message)use(&$warpSent){$warpSent[]=$message['email'];return 'accepted';};
processAudienceCampaignDelivery($conn,1,$warpTransport);
audienceHttpExpect(!$warpSent&&!$campaignStore->campaignDeliveryCounts($warpJob),'Timewarp keeps the audience open until a matching connection is due');
$j=$campaignStore->campaignDelivery($warpId);
$snapshot=json_decode(\Dnr\Security\ApplicationKey::open($j['snapshot_ciphertext']),true);
$wall=gmdate('Y-m-d H:i',time()+2*3600); // Tokyo is due, Chicago is still waiting.
$snapshot['draft']['send_time']['local']=$wall;
$snapshot['draft']['send_time']['utc']=$wall.':00';
$conn->execute_query('UPDATE marketing_campaign_deliveries SET due_at=UTC_TIMESTAMP(),snapshot_ciphertext=? WHERE id=?',[\Dnr\Security\ApplicationKey::seal(json_encode($snapshot)),$warpJob]);
processAudienceCampaignDelivery($conn,1,$warpTransport);
$warpTimes=array_column($campaignStore->all("SELECT DISTINCT next_attempt_at FROM marketing_campaign_recipients WHERE delivery_id=? AND state='queued' ORDER BY next_attempt_at",[$warpJob]),'next_attempt_at');
audienceHttpExpect(count($warpSent)===1&&$warpTimes===[audienceLocalSendTime($wall,'Asia/Tokyo'),audienceLocalSendTime($wall,'America/Chicago')],'Timewarp builds once and keeps recipient-local due times');
$j=$campaignStore->campaignDelivery($warpId);$campaignStore->campaignDeliveryOperation($warpId,(int)$j['version'],'cancel');
audienceHttpExpect($campaignStore->campaign($warpId)['status']==='paused','Cancelling after sending starts does not return the email to Draft');
$campaignStore->queueCampaignTest($runtimeId,(int)$campaignStore->campaign($runtimeId)['version'],['test_recipients'=>'deferred-test@example.test','request_key'=>str_repeat('d',64)],$dispatchAudience,$dispatchBase);
processAudienceServiceMail($conn,1,static fn()=>throw new MailBudgetDeferredException(gmdate('Y-m-d H:i:s',time()+3600),'Paid allocation used.'));$deferredMail=$campaignStore->one('SELECT * FROM marketing_service_mail ORDER BY id DESC LIMIT 1');
audienceHttpExpect($deferredMail['state']==='queued'&&(int)$deferredMail['attempts']===0&&$deferredMail['payload_ciphertext']!==''&&str_contains($deferredMail['error_message'],'allocation'),'Quota deferral retains test payload without burning retry attempt');
$conn->execute_query('UPDATE marketing_service_mail SET next_attempt_at=UTC_TIMESTAMP() WHERE id=?',[$deferredMail['id']]);processAudienceServiceMail($conn,1,static fn()=> 'accepted');
// All fictional jobs finish here; the following privilege fixture remains the only runnable campaign.
audienceHttpExpect((int)$campaignStore->one("SELECT COUNT(*) n FROM marketing_service_mail WHERE state IN ('queued','processing')")['n']===0,'Service fixtures leave no pending messages');
echo 'Delivery completion HTTP/storage: '.($checks-$completionStart)." checks passed; no external mail.\n";
