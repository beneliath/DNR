<?php
if(getenv('DNR_INTEGRATION_TEST')!=='1'||getenv('DNR_INTEGRATION_TARGET')!=='disposable')exit("Disposable suite required.\n");
require_once $source.'/audience_flow_runtime.php';
$flowStart=$checks;$fs=new AudienceStore($conn,1,1,'Flow qualification');$flowIds=[];$clock=time();
$heldJobs=$fs->all("SELECT id,state FROM marketing_campaign_deliveries WHERE flow_run_id=0 AND state IN ('scheduled','sending')");foreach($heldJobs as$held)$fs->write("UPDATE marketing_campaign_deliveries SET state='paused' WHERE id=?",[$held['id']]);
$flowTag=$fs->ensureTag('Flow entered');$flowOtherTag=$fs->ensureTag('Flow alternate');
// Keep the date-trigger target beyond the first worker page, even in focused runs.
$dateScanPeople=[];
for($i=0;$i<100;$i++)$dateScanPeople[]=$fs->savePerson(['email'=>'flow-date-scan-'.$i.'@example.test','email_status'=>'non-subscribed']);
$flowPerson=$fs->savePerson(['email'=>'flow-person@example.test','first_name'=>'Flow','email_status'=>'subscribed','consent_note'=>'Affirmatively requested fixture newsletter']);
$newFlow=static function(array $d,string $name='Flow fixture')use($fs,&$flowIds):array{$id=$fs->saveFlow($name,$d);$flowIds[]=$id;$fs->flowOperation($id,1,'activate');return $fs->flow($id);};
$enroll=static function(array $flow,?int $person=null,?int $at=null)use($fs,$flowPerson,$clock):?int{return $fs->flowLock((int)$flow['id'],fn()=>$fs->transaction(fn()=>audienceFlowEnroll($fs,$fs->flow((int)$flow['id']),$fs->flow((int)$flow['id'])['document'],$person??$flowPerson,'manual:'.bin2hex(random_bytes(8)),$at??$clock)));};
$stop=static function(int $id)use($fs):void{$r=$fs->flow($id);$fs->flowOperation($id,(int)$r['version'],'pause');};
$d=audienceFlowDefault();$d['nodes']=[['id'=>'tag','type'=>'tag','tag_id'=>$flowTag,'next'=>'']];$d['start']='tag';
$basic=$newFlow($d);$runId=$enroll($basic);audienceHttpExpect((bool)$runId,'A qualifying connection can enter an active flow');
// A realistic campaign photo used to overflow MySQL's sort buffer even on the flow overview.
$largeChoice=$fs->createCampaign(['name'=>'Newsletter with a banner','campaign_type'=>'regular']);
try{
    $draft=$fs->campaign($largeChoice)['draft'];
    $draft['design']=audienceDesignStarters('newsletter')['newsletter']['design'];
    $draft['send_time']['mode']='triggered';
    $fs->write('UPDATE marketing_campaigns SET draft_json=? WHERE audience_id=? AND id=?',[json_encode($draft,JSON_THROW_ON_ERROR),$fs->audienceId,$largeChoice]);
    foreach(['automations','flow-templates']as$view)audienceHttpExpect($editor('audience.php?view='.$view)['status']===200,'Large campaign designs do not block '.$view);
    $classic=$editor('audience.php?view=automations&tab=classic');
    $builder=$editor('audience.php?view=flow&id='.$basic['id']);
    audienceHttpExpect($classic['status']===200&&str_contains($classic['body'],'Convert Newsletter with a banner')&&$builder['status']===200&&str_contains($builder['body'],'Newsletter with a banner'),'Classic conversion and the flow editor still list eligible campaigns with large designs');
}finally{$fs->campaignOperation('archive',[$largeChoice],[$largeChoice=>1]);}
$renamePath='audience.php?view=automations&tab=flows&state=running&sort=updated&page=1&per_page=10';
$rename=['action'=>'flow_operation','operation'=>'rename','id'=>$basic['id'],'version'=>$basic['version'],'name'=>'  Renamed & running  '];
$renameToken=audienceHttpCsrf($editor($renamePath));
audienceHttpExpect($reviewer($renamePath,['csrf_token'=>audienceHttpCsrf($reviewer($renamePath))]+$rename)['status']===403,'Reviewers cannot rename flows');
audienceHttpExpect($editor($renamePath,['csrf_token'=>'invalid']+$rename)['status']===400,'Renaming requires CSRF');
foreach(['   ',str_repeat('a',101)]as$badName){
    $invalid=$editor($renamePath,['csrf_token'=>$renameToken,'format'=>'json','name'=>$badName]+$rename);
    audienceHttpExpect($invalid['status']===422&&$fs->flow((int)$basic['id'])['name']===$basic['name'],'Invalid rename preserves the original name');
}
$invalidForm=$editor($renamePath,['csrf_token'=>$renameToken,'name'=>'']+$rename);
audienceHttpExpect($invalidForm['status']===200&&preg_match('/<dialog id="flow-rename"[^>]+data-reopen-dialog/',$invalidForm['body'])
    &&str_contains($invalidForm['body'],'Enter a flow name.'),'An invalid form reopens Rename with its validation message');
$runBefore=$fs->one('SELECT * FROM marketing_flow_runs WHERE id=?',[$runId]);
$renamed=$editor($renamePath,['csrf_token'=>$renameToken]+$rename);
audienceHttpExpect($renamed['status']===302&&str_contains($renamed['headers'],$renamePath),'Renaming returns to the filtered list');
$after=$fs->flow((int)$basic['id']);
$metadata=array_flip(['name','updated_at','version']);
audienceHttpExpect($after['name']==='Renamed & running'&&(int)$after['version']===(int)$basic['version']+1
    &&array_diff_key($after,$metadata)===array_diff_key($basic,$metadata)
    &&$fs->one('SELECT * FROM marketing_flow_runs WHERE id=?',[$runId])===$runBefore,'A running rename preserves the map, revision, cursor and enrolled connection');
$staleRename=$editor($renamePath,['csrf_token'=>$renameToken,'format'=>'json','name'=>'Stale name']+$rename);
audienceHttpExpect($staleRename['status']===422&&$fs->flow((int)$basic['id'])['name']===$after['name'],'A stale rename cannot overwrite a newer name');
$sameName=$editor($renamePath,['csrf_token'=>$renameToken,'version'=>$after['version']]+$rename);
audienceHttpExpect($sameName['status']===302&&$fs->flow((int)$basic['id'])['version']===$after['version'],'Saving the current name keeps its version');
audienceHttpExpect(str_contains($editor($renamePath.'&q=Renamed')['body'],'Renamed &amp; running'),'Search displays the persisted name');
$basic=$after;
processAudienceFlows($conn,20,$clock);
audienceHttpExpect($fs->one('SELECT state FROM marketing_flow_runs WHERE id=?',[$runId])['state']==='completed','Native data action completes a flow');
audienceHttpExpect(in_array($flowTag,$fs->person($flowPerson)['tag_ids'],true),'Flow applies its scoped tag');
$eventsBefore=(int)$fs->one("SELECT COUNT(*) n FROM marketing_contact_events WHERE contact_id=? AND event_type='tags_changed'",[$flowPerson])['n'];processAudienceFlows($conn,20,$clock+1);
audienceHttpExpect((int)$fs->one("SELECT COUNT(*) n FROM marketing_contact_events WHERE contact_id=? AND event_type='tags_changed'",[$flowPerson])['n']===$eventsBefore,'Worker replay does not repeat a recorded effect');
audienceHttpExpect($enroll($basic)===null,'Default repeat policy prevents another entry');
$blocked=false;try{$fs->saveFlow('Illegal live edit',$d,(int)$basic['id'],(int)$basic['version']);}catch(InvalidArgumentException){$blocked=true;}audienceHttpExpect($blocked,'Running flows must pause before editing');$stop((int)$basic['id']);
$blocked=false;try{$fs->saveFlow('Stale flow',$d,(int)$basic['id'],1);}catch(InvalidArgumentException){$blocked=true;}audienceHttpExpect($blocked,'Stale map versions cannot overwrite current settings');
require __DIR__.'/audience_flow_outcomes_http.php';
foreach(['automations','flow-templates','flow','flow-report']as$v){$page=$editor('audience.php?view='.$v.($v==='flow'||$v==='flow-report'?'&id='.$basic['id']:''));audienceHttpExpect($page['status']===200&&!preg_match('/(?:Warning|Deprecated|Fatal error):/',$page['body']),'Flow HTTP surface renders '.$v);}
$nav=$editor('audience.php?view=automations');audienceHttpExpect(str_contains($nav['body'],'href="audience.php?view=automations"')&&!str_contains($nav['body'],'aria-disabled="true" tabindex="0" data-audience-tooltip="Map out'),'Automations is an available sidebar destination');
audienceHttpExpect(str_contains($nav['body'],'data-flow-onboarding')&&str_contains($nav['body'],'Get Started with Automation Flows')&&str_contains($nav['body'],'data-flow-task="delivery"'),'Upper-level Automations includes the native five-task setup guide');
audienceHttpExpect(!str_contains($nav['body'],'view=transactional'),'Transactional is removed from MessageMonkey navigation');
$overviewIds=[];foreach(['Overview older','Overview newer','Overview classic']as$name){$copy=$d;$copy['classic']=$name==='Overview classic';$overviewIds[]=$fs->saveFlow($name,$copy);}
$fs->write("UPDATE marketing_flows SET created_at='2026-01-01 00:00:00' WHERE id=?",[$overviewIds[0]]);$fs->write("UPDATE marketing_flows SET created_at='2026-02-01 00:00:00' WHERE id=?",[$overviewIds[1]]);
$overview=$editor('audience.php?view=automations&q=Overview&sort=oldest');audienceHttpExpect($overview['status']===200&&strpos($overview['body'],'Overview older')<strpos($overview['body'],'Overview newer')&&!str_contains($overview['body'],'<h2><a href="audience.php?view=flow&amp;id='.$overviewIds[2].'"'),'Overview applies stable oldest-first sorting and separates converted classic flows');
$classicOverview=$editor('audience.php?view=automations&tab=classic&q=Overview');audienceHttpExpect($classicOverview['status']===200&&str_contains($classicOverview['body'],'Overview classic')&&!str_contains($classicOverview['body'],'Overview older'),'Classic tab lists only converted classic workflows');
$classicPath='audience.php?view=automations&tab=classic&q=Overview';
$classicRename=['action'=>'flow_operation','operation'=>'rename','id'=>$overviewIds[2],'version'=>1,'name'=>'Overview renamed classic'];
audienceHttpExpect($editor($classicPath,['csrf_token'=>$renameToken]+$classicRename)['status']===302
    &&str_contains($editor($classicPath)['body'],'Overview renamed classic'),'A classic draft can be renamed in its own tab');
$fs->flowOperation($overviewIds[2],2,'archive');
$flowHits=json_decode($editor('audience.php?api=workspace_search&category=flows&q=Overview%20renamed%20classic')['body'],true,32,JSON_THROW_ON_ERROR)['groups'][0]['items'];
audienceHttpExpect(count($flowHits)===1&&$flowHits[0]['archived']===true&&$flowHits[0]['status']==='paused'
    &&$flowHits[0]['href']==='audience.php?view=flow-report&id='.$overviewIds[2]&&$reviewer($flowHits[0]['href'])['status']===200,
    'Archived flow search retains execution status and links to the accessible report');
$archivedRename=$editor($classicPath,['csrf_token'=>$renameToken,'version'=>3,'name'=>'Archived rename','format'=>'json']+$classicRename);
audienceHttpExpect($archivedRename['status']===422&&$fs->flow($overviewIds[2],false,true)['name']==='Overview renamed classic','Archived flows cannot be renamed by direct POST');
audienceHttpExpect($editor('audience.php?view=automations&sort=unknown')['status']===400,'Overview rejects unknown SQL sort choices');
audienceHttpExpect($editor('audience.php?view=flow-templates&sort=name')['status']===200,'Catalog sorting remains independent from overview sorting');
$flowIds=[...$flowIds,...$overviewIds];
$catalog=$editor('audience.php?view=flow-templates');audienceHttpExpect(str_contains($catalog['body'],'data-flow-template-integration')&&str_contains($catalog['body'],'data-flow-template-sort')&&str_contains($catalog['body'],'Re-Engage Connections'),'Catalog includes native integrations, sorting and categorized templates');
foreach(['split','followup','cleanup']as$preview){$page=$editor('audience.php?view=flow-templates&preview='.$preview);audienceHttpExpect($page['status']===200&&str_contains($page['body'],'flow-preview-connector')&&str_contains($page['body'],'Use this flow')&&!preg_match('/(?:Warning|Fatal error):/',$page['body']),'Real graph preview renders '.$preview);}
audienceHttpExpect(!str_contains($editor('audience.php?view=flow&id='.$basic['id'])['body'],'data-flow-add="split"'),'Step palette does not offer percentage testing');
$cleanup=$newFlow(audienceFlowDefault('cleanup'),'Status cleanup fixture');$cleanupPeople=[];$serviceBefore=(int)$fs->one('SELECT COUNT(*) n FROM marketing_service_mail')['n'];
foreach(['unsubscribed','cleaned']as$status){$person=$fs->savePerson(['email'=>'cleanup-'.$status.'@example.test','email_status'=>'non-subscribed']);$cleanupPeople[]=$person;$fs->write('UPDATE marketing_contacts SET email_status=? WHERE id=?',[$status,$person]);$fs->event($person,'status',['from'=>'subscribed','to'=>$status]);}
$reconfirmed=$fs->savePerson(['email'=>'cleanup-reconfirmed@example.test','email_status'=>'subscribed','consent_note'=>'Affirmative fixture signup']);$fs->event($reconfirmed,'status',['from'=>'subscribed','to'=>'unsubscribed']);$fs->event($reconfirmed,'subscription-confirmed',['from'=>'unsubscribed','to'=>'subscribed']);
processAudienceFlows($conn,20,$clock+1);
foreach($cleanupPeople as$person){$p=$fs->person($person);audienceHttpExpect((bool)$p['is_archived']&&in_array($p['email_status'],['unsubscribed','cleaned'],true),'Both cleanup triggers archive without changing consent');}
audienceHttpExpect(!$fs->person($reconfirmed)['is_archived'],'Cleanup does not archive a connection who reconfirmed before the old event was processed');
audienceHttpExpect($serviceBefore===(int)$fs->one('SELECT COUNT(*) n FROM marketing_service_mail')['n'],'Cleanup creates no email work');$stop((int)$cleanup['id']);
$reviewFlows=$reviewer('audience.php?view=automations');audienceHttpExpect($reviewFlows['status']===200&&!str_contains($reviewFlows['body'],'data-open-dialog="flow-create"'),'Reviewer can read flows without editing controls');
audienceHttpExpect($reviewer('audience.php?view=automations',['csrf_token'=>$reviewToken,'action'=>'flow_create','name'=>'Forbidden'])['status']===403,'Reviewer cannot create a flow');
audienceHttpExpect($editor('audience.php?view=automations',['csrf_token'=>'invalid','action'=>'flow_create','name'=>'CSRF'])['status']===400,'Flow mutation requires CSRF');
$created=$editor('audience.php?view=automations',['csrf_token'=>$token,'action'=>'flow_create','name'=>'HTTP flow','template'=>'welcome']);preg_match('/id=(\d+)/',$created['headers'],$createdMatch);$httpFlow=(int)($createdMatch[1]??0);$flowIds[]=$httpFlow;audienceHttpExpect($created['status']===302&&$httpFlow>0,'Creation opens a persisted draft map');
$invalidMap=$d;$invalidMap['nodes'][0]['next']='tag';$invalid=$editor('audience.php?view=flow',['csrf_token'=>$token,'action'=>'flow_save','format'=>'json','id'=>$httpFlow,'name'=>'Loop','version'=>1,'document'=>json_encode($invalidMap)]);audienceHttpExpect($invalid['status']===422&&isset(json_decode($invalid['body'],true)['error']),'Cyclic map returns an actionable JSON error');
$saved=$editor('audience.php?view=flow',['csrf_token'=>$token,'action'=>'flow_save','format'=>'json','id'=>$httpFlow,'name'=>'HTTP flow','version'=>1,'document'=>json_encode($d)]);audienceHttpExpect($saved['status']===200&&json_decode($saved['body'],true)['version']===2,'Autosave persists a versioned native map');
$stale=$editor('audience.php?view=flow',['csrf_token'=>$token,'action'=>'flow_save','format'=>'json','id'=>$httpFlow,'name'=>'Stale','version'=>1,'document'=>json_encode($d)]);audienceHttpExpect($stale['status']===422,'Stale autosave fails without replacing data');
$foreignFlow=$otherStore->saveFlow('Foreign flow',audienceFlowDefault());
audienceHttpExpect($editor($renamePath,['csrf_token'=>$renameToken,'id'=>$foreignFlow,'version'=>1,'format'=>'json']+$rename)['status']===422
    &&$otherStore->flow($foreignFlow)['name']==='Foreign flow','Renaming cannot cross audience boundaries');
audienceHttpExpect($editor('audience.php?view=flow&id='.$foreignFlow)['status']===404,'Flow map IDs remain audience scoped');
audienceHttpExpect($editor('audience.php?view=flow-report&id='.$foreignFlow)['status']===404,'Flow reports remain audience scoped');
audienceHttpExpect($reviewer('audience.php?view=flow-report&id='.$basic['id'].'&download=csv')['status']===403,'Reviewer cannot export flow executions');
$export=$editor('audience.php?view=flow-report&id='.$basic['id'].'&download=csv');audienceHttpExpect($export['status']===200&&str_contains($export['body'],'flow-person@example.test'),'Flow export uses native execution rows');
// Old entries keep their graph through a paused edit; new entries use the new revision.
$delay=$d;$delay['nodes']=[['id'=>'delay','type'=>'delay','seconds'=>60,'next'=>'tag'],['id'=>'tag','type'=>'tag','tag_id'=>$flowOtherTag,'next'=>'']];$delay['start']='delay';$delayed=$newFlow($delay,'Versioned delay');$delayedRun=$enroll($delayed);processAudienceFlows($conn,20,$clock);$stop((int)$delayed['id']);
processAudienceFlows($conn,20,$clock+120);audienceHttpExpect(!in_array($flowOtherTag,$fs->person($flowPerson)['tag_ids'],true),'Pause stops data actions even when a delay has elapsed');
$paused=$fs->flow((int)$delayed['id']);$replacement=$delay;$replacement['nodes'][1]['tag_id']=$flowTag;$fs->saveFlow('Versioned delay',$replacement,(int)$paused['id'],(int)$paused['version']);$paused=$fs->flow((int)$paused['id']);$fs->flowOperation((int)$paused['id'],(int)$paused['version'],'activate');processAudienceFlows($conn,20,$clock+120);
audienceHttpExpect(in_array($flowOtherTag,$fs->person($flowPerson)['tag_ids'],true),'Resume executes the waiting person’s original immutable revision');$stop((int)$paused['id']);
// Waiting uses events after arrival and branches only once.
$wait=$d;$wait['nodes']=[['id'=>'wait','type'=>'wait','trigger'=>['type'=>'tag','id'=>$flowTag],'timeout'=>300,'yes'=>'yes','no'=>'no'],['id'=>'yes','type'=>'update','field'=>'first_name','value'=>'Matched','next'=>''],['id'=>'no','type'=>'update','field'=>'first_name','value'=>'Timed out','next'=>'']];$wait['start']='wait';$waiting=$newFlow($wait,'Wait for native event');$waitRun=$enroll($waiting);processAudienceFlows($conn,1,$clock);
processAudienceFlows($conn,10,$clock+31);audienceHttpExpect($fs->person($flowPerson)['first_name']==='Flow','A preexisting tag cannot satisfy a wait event');
$person=$fs->person($flowPerson);$fs->mutatePerson($flowPerson,(int)$person['version'],'untag',['tag_id'=>$flowTag]);$person=$fs->person($flowPerson);$fs->mutatePerson($flowPerson,(int)$person['version'],'tag',['tag_id'=>$flowTag]);processAudienceFlows($conn,20,$clock+62);
audienceHttpExpect($fs->person($flowPerson)['first_name']==='Matched','A new tag event takes the matching wait branch');$stop((int)$waiting['id']);
// Repeat and entry filters are enforced independently of a caller supplying a real ID.
$repeat=$d;$repeat['settings']['repeat']=true;$repeat['settings']['cooldown']=1;$repeat['entry']=['match'=>'all','rules'=>[['field'=>'email','operator'=>'is','value'=>'flow-person@example.test']]];$repeated=$newFlow($repeat,'Reentry rules');$repeatRun=$enroll($repeated);processAudienceFlows($conn,20,$clock);
// The database records the entry time. A slow CI run can create this entry
// several seconds after the suite clock was captured.
$repeatEntry=$fs->one('SELECT state,started_at FROM marketing_flow_runs WHERE id=?',[$repeatRun]);
audienceHttpExpect(($repeatEntry['state']??'')==='completed','Reentry fixture completed its original run');
$cooldownEnds=strtotime($repeatEntry['started_at'].' UTC')+86400;
audienceHttpExpect($enroll($repeated,null,$cooldownEnds-1)===null,'Cooldown blocks reentry until the full day elapses');
audienceHttpExpect($enroll($repeated,null,$cooldownEnds)!==null,'Completed connections can reenter when their cooldown ends');
audienceHttpExpect($enroll($repeated,$otherPerson)===null,'A foreign-audience connection cannot enroll');$stop((int)$repeated['id']);
// Legacy percentage documents remain inspectable, but cannot be activated.
$split=$d;$split['nodes']=[['id'=>'split','type'=>'split','percent'=>50,'yes'=>'yes','no'=>'no'],['id'=>'yes','type'=>'tag','tag_id'=>$flowTag],['id'=>'no','type'=>'tag','tag_id'=>$flowOtherTag]];$split['start']='split';$splitId=$fs->saveFlow('Unsupported legacy percentage',$split);$flowIds[]=$splitId;$splitBlocked=false;
try{$fs->flowOperation($splitId,1,'activate');}catch(InvalidArgumentException){$splitBlocked=true;}
audienceHttpExpect($splitBlocked&&$fs->flow($splitId)['state']==='draft','Percentage testing cannot be enabled through a direct request');
$exit=$d;$exit['exit']=['match'=>'all','rules'=>[['field'=>'tags','operator'=>'any','value'=>[$flowTag]]]];$exiting=$newFlow($exit,'Exit rules');$exitRun=$enroll($exiting);processAudienceFlows($conn,20,$clock);audienceHttpExpect($fs->one('SELECT state FROM marketing_flow_runs WHERE id=?',[$exitRun])['state']==='exited','Native exit conditions are checked before any effect');$stop((int)$exiting['id']);
// Signup events are durable and permission-aware; a no-op tag edit does not enroll.
$eventDoc=$d;$eventDoc['trigger']=['type'=>'signup'];$eventDoc['entry']=['match'=>'all','rules'=>[['field'=>'email','operator'=>'starts','value'=>'flow-signup']]];$signing=$newFlow($eventDoc,'Signup trigger');
$fs->savePerson(['email'=>'flow-signup-pending@example.test','email_status'=>'pending']);$signedPerson=$fs->savePerson(['email'=>'flow-signup@example.test','email_status'=>'subscribed','consent_note'=>'Affirmative fixture request']);processAudienceFlows($conn,20,$clock);
audienceHttpExpect((int)$fs->one('SELECT COUNT(*) n FROM marketing_flow_runs WHERE flow_id=?',[$signing['id']])['n']===1&&in_array($flowTag,$fs->person($signedPerson)['tag_ids'],true),'Only a subscribed signup enters from native events');processAudienceFlows($conn,20,$clock+1);audienceHttpExpect((int)$fs->one('SELECT COUNT(*) n FROM marketing_flow_runs WHERE flow_id=?',[$signing['id']])['n']===1,'Cursor replay does not duplicate signup enrollment');$stop((int)$signing['id']);
// Node pause and flow removal preserve history and cancel pending actions.
$nodal=$newFlow($delay,'Pause one step');$nodeRun=$enroll($nodal);$fs->flowOperation((int)$nodal['id'],(int)$nodal['version'],'pause_node','delay');processAudienceFlows($conn,20,$clock);audienceHttpExpect(!$fs->one('SELECT id FROM marketing_flow_steps WHERE run_id=?',[$nodeRun]),'An individually paused step queues without running');$nodal=$fs->flow((int)$nodal['id']);$fs->flowOperation((int)$nodal['id'],(int)$nodal['version'],'remove');audienceHttpExpect($fs->one('SELECT state FROM marketing_flow_runs WHERE id=?',[$nodeRun])['state']==='exited','Removing a flow exits queued people');$nodal=$fs->flow((int)$nodal['id'],false,true);$fs->flowOperation((int)$nodal['id'],(int)$nodal['version'],'restore');audienceHttpExpect($fs->flow((int)$nodal['id'])['state']==='draft','Restoring never reactivates execution');
// A native email action uses the exact existing suppression/receipt pipeline with a disposable adapter.
$conn->query("UPDATE marketing_ses_settings SET check_state='ready',checked_at=UTC_TIMESTAMP() WHERE audience_id=1");
$flowEmail=$makeDispatch('Flow email snapshot',false);$mail=$d;$mail['nodes']=[['id'=>'email','type'=>'email','campaign_id'=>$flowEmail]];$mail['start']='email';
$gatedFlow=$fs->saveFlow('Production approval gate',$mail);$flowIds[]=$gatedFlow;$productionBefore=(int)$fs->one('SELECT production_access FROM marketing_ses_settings WHERE audience_id=1')['production_access'];
$conn->query('UPDATE marketing_ses_settings SET production_access=0 WHERE audience_id=1');$approvalBlocked=false;
try{$fs->flowOperation($gatedFlow,1,'activate');}catch(InvalidArgumentException){$approvalBlocked=true;}
audienceHttpExpect($approvalBlocked&&$fs->flow($gatedFlow)['state']==='draft','A complete email flow cannot activate without SES production approval');
audienceHttpExpect(!(int)$fs->one('SELECT COUNT(*) n FROM marketing_flow_revisions WHERE flow_id=?',[$gatedFlow])['n'],'Rejected email activation creates no executable revision');
$fs->write('UPDATE marketing_ses_settings SET production_access=? WHERE audience_id=1',[$productionBefore]);
$emailFlow=$newFlow($mail,'Email action');$mailRun=$enroll($emailFlow);processAudienceFlows($conn,10,$clock);
$flowDelivery=$fs->one('SELECT * FROM marketing_campaign_deliveries WHERE flow_run_id=?',[$mailRun]);audienceHttpExpect((bool)$flowDelivery,'Email step creates a private native recipient snapshot');
$originalCampaign=$fs->campaign($flowEmail);$messages=[];$transport=static function($message)use(&$messages):string{$messages[]=$message;return 'accepted';};
$fs->flowOperation((int)$emailFlow['id'],(int)$emailFlow['version'],'pause');processAudienceCampaignDelivery($conn,10,$transport);audienceHttpExpect(!$fs->one("SELECT id FROM marketing_campaign_recipients WHERE delivery_id=? AND state='accepted'",[$flowDelivery['id']]),'Pausing the flow stops queued email dispatch');
$emailFlow=$fs->flow((int)$emailFlow['id']);$fs->flowOperation((int)$emailFlow['id'],(int)$emailFlow['version'],'activate');processAudienceCampaignDelivery($conn,30,$transport);processAudienceFlows($conn,20,$clock+31);
$mailState=$fs->one('SELECT state,error_message,node_key,due_at FROM marketing_flow_runs WHERE id=?',[$mailRun]);if($mailState['state']!=='completed')echo 'Flow mail diagnostic: '.json_encode(['run'=>$mailState,'delivery'=>$fs->one('SELECT state,error_message FROM marketing_campaign_deliveries WHERE id=?',[$flowDelivery['id']]),'recipient'=>$fs->one('SELECT state,error_message FROM marketing_campaign_recipients WHERE delivery_id=?',[$flowDelivery['id']])])."\n";
audienceHttpExpect($fs->one('SELECT state FROM marketing_flow_runs WHERE id=?',[$mailRun])['state']==='completed','Accepted email receipt advances the flow');
audienceHttpExpect($fs->campaign($flowEmail)['status']===$originalCampaign['status'],'Flow sending does not change the source campaign lifecycle');
$beforeMail=count($messages);processAudienceCampaignDelivery($conn,30,$transport);processAudienceFlows($conn,20,$clock+62);audienceHttpExpect(count($messages)===$beforeMail,'Completed email action cannot send again');$stop((int)$emailFlow['id']);
// A click can arrive between email acceptance and entering the next wait.
$quick=$mail;$quick['nodes'][0]['next']='wait';$quick['nodes'][]=['id'=>'wait','type'=>'wait','trigger'=>['type'=>'click','id'=>$flowEmail],'timeout'=>259200,'yes'=>'','no'=>''];$quickFlow=$newFlow($quick,'Fast click after welcome');$quickRun=$enroll($quickFlow);processAudienceFlows($conn,20,$clock);
$quickRecipient=$fs->one('SELECT r.id FROM marketing_campaign_recipients r JOIN marketing_campaign_deliveries d ON d.id=r.delivery_id WHERE d.flow_run_id=?',[$quickRun]);
// Simulated provider acceptance and click; no transport is invoked for this fixture.
$fs->write("UPDATE marketing_campaign_recipients SET state='accepted' WHERE id=?",[$quickRecipient['id']]);
$fs->write("INSERT INTO marketing_message_events(audience_id,recipient_id,event_type,event_key,source,event_at,details_json) VALUES (1,?,'click',?,'fixture',UTC_TIMESTAMP(),'{\"bot\":false}')",[$quickRecipient['id'],hash('sha256','fast-click:'.$quickRun)]);
processAudienceFlows($conn,20,$clock+31);processAudienceFlows($conn,20,$clock+62);
audienceHttpExpect($fs->one('SELECT state FROM marketing_flow_runs WHERE id=?',[$quickRun])['state']==='completed','A fast click is retained before the email-to-wait transition');
$quickResult=audienceJson($fs->one("SELECT result_json FROM marketing_flow_steps WHERE run_id=? AND node_key='wait'",[$quickRun])['result_json']);audienceHttpExpect(($quickResult['path']??'')==='yes','Fast engagement takes the clicked path, never the timeout reminder');$stop((int)$quickFlow['id']);
$converted=$editor('audience.php?view=automations',['csrf_token'=>$token,'action'=>'flow_classic','name'=>'Classic fixture','classic'=>json_encode(['trigger'=>['type'=>'signup'],'emails'=>[['campaign_id'=>$flowEmail,'delay_seconds'=>60]]])]);audienceHttpExpect($converted['status']===302,'Supported classic workflow converts to a draft');
// More trigger sources, branch decisions and recipient suppression.
$onlyFlowPerson=['match'=>'all','rules'=>[['field'=>'email','operator'=>'is','value'=>'flow-person@example.test']]];
$profileDoc=$d;$profileDoc['trigger']=['type'=>'profile','field'=>'first_name'];$profileDoc['entry']=$onlyFlowPerson;$profileFlow=$newFlow($profileDoc,'Profile field trigger');$fp=$fs->person($flowPerson);$fs->saveProfileSection($flowPerson,(int)$fp['version'],'details',['first_name'=>'Profile changed','last_name'=>$fp['last_name'],'custom'=>$fp['custom']]);processAudienceFlows($conn,20,$clock+2);
audienceHttpExpect((int)$fs->one('SELECT COUNT(*) n FROM marketing_flow_runs WHERE flow_id=?',[$profileFlow['id']])['n']===1,'An actual profile field change triggers its flow');$stop((int)$profileFlow['id']);
$samePerson=$fs->person($flowPerson);$sameUpdate=$d;$sameUpdate['nodes']=[['id'=>'same','type'=>'update','field'=>'first_name','value'=>$samePerson['first_name']]];$sameUpdate['start']='same';$sameFlow=$newFlow($sameUpdate,'No-op profile action');$enroll($sameFlow);$profileEvents=(int)$fs->one("SELECT COUNT(*) n FROM marketing_contact_events WHERE contact_id=? AND event_type='contact_updated'",[$flowPerson])['n'];processAudienceFlows($conn,20,$clock);
audienceHttpExpect((int)$fs->one("SELECT COUNT(*) n FROM marketing_contact_events WHERE contact_id=? AND event_type='contact_updated'",[$flowPerson])['n']===$profileEvents,'A no-op data action cannot emit a profile-change trigger');audienceHttpExpect((int)$fs->person($flowPerson)['version']===(int)$samePerson['version'],'A no-op data action preserves connection version');$stop((int)$sameFlow['id']);
$tagDoc=$d;$tagDoc['trigger']=['type'=>'tag','id'=>$flowTag];$tagDoc['entry']=$onlyFlowPerson;$tagFlow=$newFlow($tagDoc,'No-op tag trigger');$fp=$fs->person($flowPerson);$fs->mutatePerson($flowPerson,(int)$fp['version'],'tag',['tag_id'=>$flowTag]);processAudienceFlows($conn,20,$clock+3);
audienceHttpExpect((int)$fs->one('SELECT COUNT(*) n FROM marketing_flow_runs WHERE flow_id=?',[$tagFlow['id']])['n']===0,'Reapplying an existing tag cannot trigger a flow');$fp=$fs->person($flowPerson);$fs->mutatePerson($flowPerson,(int)$fp['version'],'untag',['tag_id'=>$flowTag]);$fp=$fs->person($flowPerson);$fs->mutatePerson($flowPerson,(int)$fp['version'],'tag',['tag_id'=>$flowTag]);processAudienceFlows($conn,20,$clock+4);audienceHttpExpect((int)$fs->one('SELECT COUNT(*) n FROM marketing_flow_runs WHERE flow_id=?',[$tagFlow['id']])['n']===1,'A newly added tag triggers exactly one flow');$stop((int)$tagFlow['id']);
$flowGroup=$fs->saveGroup(['name'=>'Flow trigger choices','display_type'=>'checkboxes','options'=>[['name'=>'Flow group entry']]],0,0);$flowOption=(int)$fs->one('SELECT id FROM marketing_group_options WHERE category_id=? ORDER BY id LIMIT 1',[$flowGroup])['id'];
$groupDoc=$d;$groupDoc['trigger']=['type'=>'group','id'=>$flowOption];$groupDoc['entry']=$onlyFlowPerson;$groupFlow=$newFlow($groupDoc,'Group trigger');$fp=$fs->person($flowPerson);$fs->mutatePerson($flowPerson,(int)$fp['version'],'group',['option_id'=>$flowOption]);processAudienceFlows($conn,20,$clock+5);audienceHttpExpect((int)$fs->one('SELECT COUNT(*) n FROM marketing_flow_runs WHERE flow_id=?',[$groupFlow['id']])['n']===1,'Scoped group membership changes are durable triggers');$stop((int)$groupFlow['id']);
$timeoutFlow=$newFlow($wait,'Wait timeout');$timeoutRun=$enroll($timeoutFlow);processAudienceFlows($conn,1,$clock);processAudienceFlows($conn,20,$clock+301);audienceHttpExpect($fs->person($flowPerson)['first_name']==='Timed out','A timed-out wait takes its No path once');$stop((int)$timeoutFlow['id']);
$conditional=$d;$conditional['nodes']=[['id'=>'condition','type'=>'condition','rules'=>['match'=>'all','rules'=>[['field'=>'email_status','operator'=>'is','value'=>'subscribed']]],'yes'=>'yes','no'=>'no'],['id'=>'yes','type'=>'update','field'=>'first_name','value'=>'Yes branch'],['id'=>'no','type'=>'update','field'=>'first_name','value'=>'No branch']];$conditional['start']='condition';$conditionFlow=$newFlow($conditional,'Conditional path');$conditionRun=$enroll($conditionFlow);processAudienceFlows($conn,20,$clock);audienceHttpExpect($fs->person($flowPerson)['first_name']==='Yes branch','Conditional rules use the current scoped audience state');$stop((int)$conditionFlow['id']);
$scanDateEntries=static function(array $flow,int $at)use($fs,$conn):void{
    $passes=1+(int)$fs->one('SELECT COUNT(*) n FROM marketing_contacts WHERE audience_id=? AND deleted_at IS NULL AND is_archived=0',[$fs->audienceId])['n'];
    $previous=0;
    do{
        processAudienceFlows($conn,20,$at);
        $cursor=(int)(audienceJson($fs->flow((int)$flow['id'])['cursor_json'])['date']??0);
        audienceHttpExpect($cursor===0||$cursor>$previous,'Date-trigger scans advance across contact pages');
        $previous=$cursor;
    }while($cursor!==0&&--$passes>0);
    audienceHttpExpect($cursor===0,'Date-trigger scans complete a bounded pass through the audience');
};
$annual=$d;$annual['trigger']=['type'=>'anniversary','time'=>'00:00','offset'=>0];$annual['settings']['timezone']='UTC';$annual['settings']['recipient_timezone']=false;$annual['settings']['repeat']=true;$annual['entry']=$onlyFlowPerson;$annualFlow=$newFlow($annual,'Annual milestone');$scanDateEntries($annualFlow,$clock);$scanDateEntries($annualFlow,$clock+60);audienceHttpExpect((int)$fs->one('SELECT COUNT(*) n FROM marketing_flow_runs WHERE flow_id=?',[$annualFlow['id']])['n']===1,'Annual date scans deduplicate one occurrence per connection and date');$stop((int)$annualFlow['id']);
$flowDateField=$fs->saveField(['label'=>'Flow date','merge_tag'=>'FLOWDATE','field_type'=>'date','is_public'=>1],0,0);$fp=$fs->person($flowPerson);$fp['custom'][(string)$flowDateField]=gmdate('Y-m-d',$clock+86400);$fs->write('UPDATE marketing_contacts SET custom_json=? WHERE audience_id=1 AND id=?',[json_encode((object)$fp['custom']),$flowPerson]);$dated=$d;$dated['trigger']=['type'=>'date','field'=>(string)$flowDateField,'time'=>'00:00','offset'=>-1];$dated['settings']['timezone']='UTC';$dated['settings']['recipient_timezone']=false;$dated['entry']=$onlyFlowPerson;$datedFlow=$newFlow($dated,'Date offset');$scanDateEntries($datedFlow,$clock);audienceHttpExpect((int)$fs->one('SELECT COUNT(*) n FROM marketing_flow_runs WHERE flow_id=?',[$datedFlow['id']])['n']===1,'A signed date offset resolves in the configured time zone');$stop((int)$datedFlow['id']);
foreach($dateScanPeople as$person)$fs->write('UPDATE marketing_contacts SET is_archived=1 WHERE audience_id=? AND id=?',[$fs->audienceId,$person]);
$originFlow=$newFlow($d,'Origin flow');$chain=$d;$chain['trigger']=['type'=>'flow','id'=>(int)$originFlow['id']];$chain['entry']=$onlyFlowPerson;$chainFlow=$newFlow($chain,'Chained flow');$enroll($originFlow);processAudienceFlows($conn,20,$clock);audienceHttpExpect((int)$fs->one('SELECT COUNT(*) n FROM marketing_flow_runs WHERE flow_id=?',[$chainFlow['id']])['n']===1,'Native completion starts a downstream flow');$stop((int)$originFlow['id']);$stop((int)$chainFlow['id']);
$clickDoc=$d;$clickDoc['trigger']=['type'=>'click','id'=>$flowEmail];$clickDoc['entry']=$onlyFlowPerson;$clickFlow=$newFlow($clickDoc,'Observed click trigger');$mailRecipient=$fs->one('SELECT id FROM marketing_campaign_recipients WHERE delivery_id=?',[$flowDelivery['id']]);$fs->recordDeliveryEvent((int)$mailRecipient['id'],'click',hash('sha256','flow-bot-click'),'browser',gmdate('Y-m-d H:i:s'),['bot'=>true]);processAudienceFlows($conn,20,$clock);audienceHttpExpect((int)$fs->one('SELECT COUNT(*) n FROM marketing_flow_runs WHERE flow_id=?',[$clickFlow['id']])['n']===0,'Recognized bot clicks cannot enroll a connection');$fs->recordDeliveryEvent((int)$mailRecipient['id'],'click',hash('sha256','flow-real-click'),'browser',gmdate('Y-m-d H:i:s'),['bot'=>false]);processAudienceFlows($conn,20,$clock+1);audienceHttpExpect((int)$fs->one('SELECT COUNT(*) n FROM marketing_flow_runs WHERE flow_id=?',[$clickFlow['id']])['n']===1,'Native observed click enrolls its exact recipient');$stop((int)$clickFlow['id']);
$surveyRow=$fs->one("SELECT id,published_revision FROM marketing_collection_resources WHERE audience_id=1 AND kind='survey' AND deleted_at IS NULL AND published_revision IS NOT NULL ORDER BY id LIMIT 1");
if(!$surveyRow)throw new RuntimeException('Published survey fixture required.');$surveyDoc=$d;$surveyDoc['trigger']=['type'=>'survey','id'=>(int)$surveyRow['id']];$surveyDoc['entry']=$onlyFlowPerson;$surveyFlow=$newFlow($surveyDoc,'Verified survey trigger');foreach([null,$flowPerson]as$person)$fs->write('INSERT INTO marketing_collection_responses(audience_id,resource_id,revision_id,receipt_hash,visitor_hash,contact_id,payload_ciphertext) VALUES (1,?,?,?,?,?,?)',[$surveyRow['id'],$surveyRow['published_revision'],hash('sha256',random_bytes(20)),hash('sha256',random_bytes(20)),$person,\Dnr\Security\ApplicationKey::seal('{}')]);processAudienceFlows($conn,20,$clock);audienceHttpExpect((int)$fs->one('SELECT COUNT(*) n FROM marketing_flow_runs WHERE flow_id=?',[$surveyFlow['id']])['n']===1,'Only the verified survey response can enroll an existing connection');$stop((int)$surveyFlow['id']);
// Native dispatch still rechecks permission after an automation queues an email.
$toSuppress=$fs->savePerson(['email'=>'flow-suppressed@example.test','email_status'=>'subscribed','consent_note'=>'Affirmative fixture request']);$suppressionFlow=$newFlow($mail,'Dispatch suppression');$suppressRun=$enroll($suppressionFlow,$toSuppress);processAudienceFlows($conn,10,$clock);$person=$fs->person($toSuppress);$fs->mutatePerson($toSuppress,(int)$person['version'],'unsubscribe');processAudienceCampaignDelivery($conn,30,$transport);processAudienceFlows($conn,20,$clock+31);$suppressedRecipient=$fs->one('SELECT p.state FROM marketing_campaign_recipients p JOIN marketing_campaign_deliveries d ON d.id=p.delivery_id WHERE d.flow_run_id=?',[$suppressRun]);audienceHttpExpect($suppressedRecipient['state']==='suppressed','A queued flow email is suppressed after consent is withdrawn');$stop((int)$suppressionFlow['id']);
$uncertainFlow=$newFlow($mail,'Ambiguous receipt');$uncertainRun=$enroll($uncertainFlow);processAudienceFlows($conn,10,$clock);processAudienceCampaignDelivery($conn,30,static function(){throw new RuntimeException('private provider diagnostic');});processAudienceFlows($conn,20,$clock+31);$uncertainState=$fs->one('SELECT state,error_message FROM marketing_flow_runs WHERE id=?',[$uncertainRun]);audienceHttpExpect($uncertainState['state']==='failed'&&!str_contains($uncertainState['error_message'],'private'),'Ambiguous delivery stops the run without exposing provider details');$retryUncertain=$editor('audience.php?view=flow-report&id='.$uncertainFlow['id'],['csrf_token'=>$token,'action'=>'flow_retry','format'=>'json','id'=>$uncertainFlow['id'],'run_id'=>$uncertainRun]);audienceHttpExpect($retryUncertain['status']===422,'The replay control cannot repeat an uncertain email');$stop((int)$uncertainFlow['id']);
$searchFlows=json_decode($editor('audience.php?api=workspace_search&q=HTTP%20flow&category=flows')['body'],true);audienceHttpExpect(($searchFlows['groups'][0]['items'][0]['href']??'')==='audience.php?view=flow&id='.$httpFlow,'Workspace search finds persisted MessageMonkey flows only');

// Failed data effects roll back, retain attempt history, and can be explicitly retried.
$retryTag=$fs->ensureTag('Flow repairable tag');$repairDoc=$d;$repairDoc['nodes'][0]['tag_id']=$retryTag;$repairFlow=$newFlow($repairDoc,'Repairable data effect');$repairRun=$enroll($repairFlow);$fs->write('DELETE FROM marketing_tags WHERE audience_id=1 AND id=?',[$retryTag]);processAudienceFlows($conn,20,$clock);
$failedStep=$fs->one('SELECT state,result_json FROM marketing_flow_steps WHERE run_id=?',[$repairRun]);audienceHttpExpect($failedStep&&$failedStep['state']==='failed','A failed effect is recorded without committing partial data');
$fs->write("INSERT INTO marketing_tags(id,audience_id,name) VALUES (?,1,'Flow repairable tag')",[$retryTag]);$repair=$editor('audience.php?view=flow-report&id='.$repairFlow['id'],['csrf_token'=>$token,'action'=>'flow_retry','id'=>$repairFlow['id'],'run_id'=>$repairRun]);audienceHttpExpect($repair['status']===302,'A failed data step can be explicitly retried');processAudienceFlows($conn,20,time()+1);$repairedStep=audienceJson($fs->one('SELECT result_json FROM marketing_flow_steps WHERE run_id=?',[$repairRun])['result_json']);audienceHttpExpect($fs->one('SELECT state FROM marketing_flow_runs WHERE id=?',[$repairRun])['state']==='completed'&&array_column($repairedStep['history'],'state')===['failed','completed'],'Successful retry preserves its prior failure and commits the effect once');$stop((int)$repairFlow['id']);

// Leave one data-only run queued for the dedicated mail-role privilege suite.
$multiPeople=[];for($i=0;$i<3;$i++)$multiPeople[]=$fs->savePerson(['email'=>'multi-trigger-'.$i.'@example.test','email_status'=>'non-subscribed']);
$multiDoc=audienceFlowDefault();$multiDoc['trigger']=['type'=>'signup'];$multiDoc['additional_triggers']=[['type'=>'tag','id'=>$flowTag],['type'=>'profile','field'=>'first_name']];$multiDoc['nodes']=[['id'=>'finish','type'=>'exit']];$multiDoc['start']='finish';
$multiFlow=$newFlow($multiDoc,'Three-trigger fixture');
$fs->event($multiPeople[0],'subscription_changed',['from'=>'non-subscribed','to'=>'subscribed']);
$fs->event($multiPeople[1],'tags_changed',['added'=>[$flowTag],'removed'=>[]]);
$fs->event($multiPeople[2],'contact_updated',['changed_fields'=>['first_name']]);
processAudienceFlows($conn,20,time()+1);processAudienceFlows($conn,20,time()+2);
$multiRuns=$fs->all('SELECT contact_id FROM marketing_flow_runs WHERE audience_id=1 AND flow_id=?',[$multiFlow['id']]);
audienceHttpExpect(count($multiRuns)===3&&!array_diff($multiPeople,array_map('intval',array_column($multiRuns,'contact_id'))),'Each starting trigger enrolls and repeated scans do not duplicate entries');
$stop((int)$multiFlow['id']);
$workerDoc=$d;$workerDoc['nodes']=[['id'=>'worker','type'=>'update','field'=>'first_name','value'=>'Worker qualified']];$workerDoc['start']='worker';$workerFlow=$newFlow($workerDoc,'Restricted worker flow');$enroll($workerFlow);
foreach($heldJobs as$held)$fs->write('UPDATE marketing_campaign_deliveries SET state=? WHERE id=?',[$held['state'],$held['id']]);
echo 'Flow HTTP and execution checks passed: '.($checks-$flowStart)."\n";
