<?php
// Included inside the authenticated, disposable Audience HTTP suite.
if(getenv('DNR_INTEGRATION_TEST')!=='1'||getenv('DNR_INTEGRATION_TARGET')!=='disposable'||!isset($campaignStore,$editor,$reviewer))exit("Disposable HTTP suite required.\n");
$c2start=$checks;$c2audience=$campaignStore->one('SELECT * FROM marketing_audiences WHERE id=1');
$c2reject=static function(callable $call,string $message):void{try{$call();}catch(InvalidArgumentException){audienceHttpExpect(true,$message);return;}throw new RuntimeException($message);};
$c2create=static function(string $type,string $name)use($editor,$token):int{$response=$editor('audience.php?view=campaigns',['csrf_token'=>$token,'action'=>'campaign_create','campaign_type'=>$type,'name'=>$name]);audienceHttpExpect($response['status']===302,'Create '.$type);preg_match('/id=(\d+)/',$response['headers'],$m);return (int)$m[1];};
$c2id=$c2create('regular','Completion regular fixture');$c2url='audience.php?view=campaign&id='.$c2id;
$c2section=static function(string $section,array $values=[])use($editor,$token,$campaignStore,$c2id,$c2url):array{return $editor($c2url,['csrf_token'=>$token,'action'=>'campaign_section','id'=>$c2id,'version'=>$campaignStore->campaign($c2id)['version'],'section'=>$section]+$values);};
audienceHttpExpect(audienceCampaignType($campaignStore->campaign($c2id))==='regular','Regular email type survives storage');
$c2plain=$c2create('plain-text','Completion plain-text fixture');
$c2denied=$editor('audience.php?view=designer&id='.$c2plain);audienceHttpExpect($c2denied['status']===302&&str_contains($c2denied['headers'],'view=campaign&id='.$c2plain),'Unavailable designer returns to the campaign instead of a dead-end page');
$c2notice=$editor('audience.php?view=campaign&id='.$c2plain);audienceHttpExpect($c2notice['status']===200&&str_contains($c2notice['body'],'id="campaign-designer-unavailable"')&&preg_match('/id="campaign-designer-unavailable"[^>]*data-reopen-dialog/',$c2notice['body']),'Returned campaign opens the designer-unavailable dialog');
audienceHttpExpect(!preg_match('/id="campaign-designer-unavailable"[^>]*data-reopen-dialog/',$editor('audience.php?view=campaign&id='.$c2plain)['body']),'Designer notice is consumed after the redirect');
foreach([$c2id,$c2plain]as$c2trackingId)audienceHttpExpect(audienceCampaignTracking($campaignStore->campaign($c2trackingId)['draft']['tracking'])===['opens'=>true,'clicks'=>true,'plain_clicks'=>true,'inbox'=>true,'video'=>true],'Every new campaign stores all Settings & Tracking options enabled');
$c2reject(fn()=>$campaignStore->createCampaign(['name'=>'Unsupported fixture','campaign_type'=>'unsupported']),'Unsupported email type rejected');
foreach(['regular'=>'Completion regular fixture','plain-text'=>'Completion plain-text fixture']as$type=>$name){$r=$editor('audience.php?view=campaigns&type='.$type);audienceHttpExpect($r['status']===200&&str_contains($r['body'],$name),'Effective campaign type filter '.$type);}
audienceHttpExpect($c2section('tracking',['opens'=>'1','plain_clicks'=>'1','inbox'=>'1'])['status']===302,'Tracking preferences save');
$c2draft=$campaignStore->campaign($c2id)['draft'];audienceHttpExpect($c2draft['tracking']['opens']&&!$c2draft['tracking']['clicks']&&$c2draft['tracking']['inbox'],'Tracking values persist');
$c2tag=$campaignStore->ensureTag('Completion recipients');$c2exclude=$campaignStore->ensureTag('Completion exclusion');
$c2person=$campaignStore->savePerson(['email'=>'completion-subscriber@example.test','email_status'=>'subscribed','consent_note'=>'Disposable fixture consent','tag_ids'=>[$c2tag]]);
$c2suppressed=$campaignStore->savePerson(['email'=>'completion-suppressed@example.test','email_status'=>'unsubscribed','tag_ids'=>[$c2tag]]);
$c2save=$c2section('to',['advanced_recipients'=>'1','include'=>['tag:'.$c2tag],'exclude'=>['tag:'.$c2exclude],'personalize_to'=>'1','to_merge'=>'FNAME']);
audienceHttpExpect($c2save['status']===302,'Advanced recipients save');
$c2malformed=$c2section('to',['advanced_recipients'=>'1','include'=>[['nested'=>'tag:1']]]);audienceHttpExpect($c2malformed['status']===200&&!preg_match('/Warning:|Fatal error:/',$c2malformed['body']),'Malformed nested recipients recover without PHP warnings');
$c2malformed=$c2section('to',['advanced_recipients'=>'1','include'=>'invalid']);audienceHttpExpect($c2malformed['status']===200&&!preg_match('/Warning:|Fatal error:/',$c2malformed['body']),'Scalar recipients recover without count failure');
$c2draft=$campaignStore->campaign($c2id)['draft'];[$c2where,$c2params]=$campaignStore->campaignTarget($c2draft);$c2targets=$campaignStore->all("SELECT c.id FROM marketing_contacts c WHERE $c2where",$c2params);
audienceHttpExpect(array_map('intval',array_column($c2targets,'id'))===[$c2person]&&$c2draft['personalize_to'],'Advanced targeting suppresses opt-outs and persists personalization');
$c2preview=$editor($c2url,['csrf_token'=>$token,'action'=>'campaign_preview','id'=>$c2id,'advanced_recipients'=>'1','include'=>['tag:'.$c2tag],'exclude'=>['tag:'.$c2tag]]);$c2previewData=json_decode($c2preview['body'],true);audienceHttpExpect($c2preview['status']===200&&$c2previewData['count']===0&&$c2previewData['people']===[],'Recipient preview uses exclusions in both count and list');
$c2beforePreview=$campaignStore->campaign($c2id);
$c2preview=$editor($c2url,['csrf_token'=>$token,'action'=>'campaign_preview','id'=>$c2id,'advanced_recipients'=>'1','include'=>['tag:'.$c2tag]]);$c2previewData=json_decode($c2preview['body'],true);
audienceHttpExpect($c2preview['status']===200&&$c2previewData['count']===1&&array_map('intval',array_column($c2previewData['people'],'id'))===[$c2person]&&$c2previewData['people'][0]['email']==='completion-subscriber@example.test','Recipient preview lists only eligible subscribed connections from unsaved selections');
audienceHttpExpect($campaignStore->campaign($c2id)===$c2beforePreview,'Recipient preview does not save or change the campaign');
audienceHttpExpect($reviewer($c2url,['csrf_token'=>audienceHttpCsrf($reviewer($c2url)),'action'=>'campaign_preview','advanced_recipients'=>'1'])['status']===403,'Reviewer cannot query campaign recipient previews');
audienceHttpExpect($c2section('to',['advanced_recipients'=>'1','include'=>['tag:99999999']])['status']===200,'Unavailable recipient definition rejected');
audienceHttpExpect($c2section('send_time',['send_mode'=>'schedule','timezone'=>'America/Chicago','delivery_date'=>'2026-11-10','delivery_time'=>'09:30','delivery'=>'specific'])['status']===302,'Delivery preferences save');
audienceHttpExpect($campaignStore->campaign($c2id)['draft']['send_time']['utc']==='2026-11-10 15:30:00','Schedule stores daylight-saving-aware UTC');
$c2badTime=$c2section('send_time',['send_mode'=>'schedule','timezone'=>'America/Chicago','delivery_date'=>'2027-03-14','delivery_time'=>'02:30']);audienceHttpExpect(str_contains($c2badTime['body'],'does not exist')&&str_contains($c2badTime['body'],'value="02:30"'),'Invalid daylight saving time retains input');
audienceHttpExpect($c2section('send_time',['send_mode'=>'triggered','trigger_tag'=>$c2tag])['status']===302,'Tag trigger configuration saves');
audienceHttpExpect($c2section('resend',['enabled'=>'1','days'=>'3','time'=>'09:00','segment'=>'non-openers','ignore_bots'=>'1','resend_subject'=>'Follow-up'])['status']===302,'Resend preferences save');
$c2invalidResend=$c2section('resend',['enabled'=>'1','days'=>'40','time'=>'09:00','segment'=>'non-openers','resend_subject'=>'Keep this entry']);audienceHttpExpect(str_contains($c2invalidResend['body'],'data-reopen-dialog')&&str_contains($c2invalidResend['body'],'Keep this entry'),'Invalid resend keeps form values');
audienceHttpExpect($c2section('social',['enabled'=>'1','card_title'=>'Public fixture title','card_description'=>'A public description','card_image'=>''])['status']===302,'Social card metadata saves');
audienceHttpExpect(str_contains($c2section('social',['enabled'=>'1','card_title'=>'*|FNAME|*'])['body'],'cannot contain merge tags'),'Social card merge tag rejected');
$c2reject(fn()=>$campaignStore->createCampaign(['name'=>'Disabled experiment','campaign_type'=>'ab']),'A/B creation is rejected server-side');
$c2invalidResponse=$c2section('experiment',['experiment_kind'=>'ab']);audienceHttpExpect(str_contains($c2invalidResponse['body'],'not available in MessageMonkey')&&empty($campaignStore->campaign($c2id)['draft']['experiment']),'Direct experiment configuration is rejected without mutation');
$c2design=audienceDesignStarters()['blank']['design'];$c2design['rows'][0]['columns'][0][0]['text']='Base version';
$c2designUrl='audience.php?view=designer&id='.$c2id;
$c2saveDesign=static function(int $variant,array $design)use($editor,$token,$campaignStore,$c2id,$c2designUrl):array{return $editor($c2designUrl.'&variant='.$variant,['csrf_token'=>$token,'action'=>'design_save','version'=>$campaignStore->campaign($c2id)['version'],'design'=>json_encode($design)]);};
audienceHttpExpect($c2saveDesign(0,$c2design)['status']===200,'Base design saves');
audienceHttpExpect($editor($c2designUrl.'&variant=1')['status']===404,'Experimental content variants are unavailable');
audienceHttpExpect($editor($c2designUrl.'&variant=7')['status']===404,'Unavailable variation denied');
audienceHttpExpect($editor($c2designUrl.'&variant=01')['status']===404,'Ambiguous variation identifier denied');
$c2review='audience.php?view=campaign-review&id='.$c2id;
foreach([$c2url,$c2review]as$identityPreviewUrl){$identityPage=$editor($identityPreviewUrl);preg_match('/data-email-preview="([^"]+)"/',$identityPage['body'],$identityFrame);$identityHtml=html_entity_decode($identityFrame[1]??'',ENT_QUOTES,'UTF-8');audienceHttpExpect($identityHtml!==''&&!str_contains($identityHtml,'*|LIST:COMPANY|*')&&!str_contains($identityHtml,'*|LIST:ADDRESS|*'),'Checklist and team review resolve Brand Kit footer identity');}

audienceHttpExpect($editor($c2review,['csrf_token'=>$token,'action'=>'campaign_comment','id'=>$c2id,'body'=>'Please review this fixture.'])['status']===302,'Team review comment saves');
audienceHttpExpect(str_contains($reviewer($c2review)['body'],'Please review this fixture.'),'Reviewer can preview draft and comments');
audienceHttpExpect($reviewer($c2review,['csrf_token'=>$reviewToken,'action'=>'campaign_comment','id'=>$c2id,'body'=>'Denied'])['status']===403,'Read-only reviewer cannot add comments');
$c2manager='audience.php?view=campaign-manager';
$c2planInput=['csrf_token'=>$token,'action'=>'campaign_plan_save','id'=>0,'version'=>0,'name'=>'Completion plan','goal'=>'Make an Announcement','start'=>'2026-10-01','end'=>'2026-10-31','notes'=>'Campaign notes','opens'=>'1','clicks'=>'1'];
$c2planResponse=$editor($c2manager,$c2planInput);audienceHttpExpect($c2planResponse['status']===302,'Campaign Manager plan creates');preg_match('/id=(\d+)/',$c2planResponse['headers'],$m);$c2planId=(int)$m[1];$c2planUrl='audience.php?view=campaign-plan&id='.$c2planId;
audienceHttpExpect($campaignStore->campaignPlan($c2planId)['data']['goal']==='Make an announcement'
    &&str_contains($editor($c2planUrl)['body'],'value="Make an announcement" selected>Make an Announcement</option>'),'The saved campaign goal stays selected when its display label is title cased');
audienceHttpExpect($reviewer($c2manager,array_replace($c2planInput,['csrf_token'=>$reviewToken]))['status']===403,'Reviewer cannot create plan');
$c2foreignPlan=$otherStore->saveCampaignPlan(['name'=>'Foreign plan','goal'=>'Other','start'=>'2026-10-01','end'=>'2026-10-31'],0,0);
audienceHttpExpect($editor('audience.php?view=campaign-plan&id='.$c2foreignPlan)['status']===404,'Foreign plan inaccessible');
$c2touch=['csrf_token'=>$token,'action'=>'campaign_touchpoint_save','id'=>0,'version'=>0,'plan_id'=>$c2planId,'touchpoint_type'=>'task','name'=>'October checklist task','start_at'=>'2026-10-16T09:00','end_at'=>'2026-10-16T10:00','state'=>'not-started','notes'=>'Complete review'];
audienceHttpExpect($editor($c2planUrl,$c2touch)['status']===302,'Touchpoint creates inside plan');
$c2point=$campaignStore->one('SELECT * FROM marketing_campaign_touchpoints WHERE audience_id=1 AND name=?',[$c2touch['name']]);
audienceHttpExpect($editor($c2planUrl,array_replace($c2touch,['id'=>$c2point['id'],'version'=>99,'name'=>'Retain my task']))['status']===200,'Stale touchpoint shows validation inside original plan');
$c2failed=$editor($c2planUrl,array_replace($c2touch,['id'=>$c2point['id'],'version'=>1,'end_at'=>'2026-10-15T10:00','name'=>'Retain my task']));audienceHttpExpect(str_contains($c2failed['body'],'Retain my task')&&str_contains($c2failed['body'],'End date must follow'),'Invalid touchpoint retains values');
audienceHttpExpect($editor($c2planUrl,array_replace($c2touch,['plan_id'=>$c2foreignPlan]))['status']===200,'Foreign plan association denied');
audienceHttpExpect((int)$campaignStore->one('SELECT COUNT(*) n FROM marketing_campaign_touchpoints WHERE audience_id=1 AND plan_id=?',[$c2foreignPlan])['n']===0,'No foreign-plan write');
$c2emailTouch=array_replace($c2touch,['name'=>'Email touchpoint','touchpoint_type'=>'email','campaign_id'=>$c2id,'use_plan_tracking'=>'1']);audienceHttpExpect($editor($c2planUrl,$c2emailTouch)['status']===302,'Email touchpoint associates with plan');
audienceHttpExpect($campaignStore->campaign($c2id)['draft']['tracking']['clicks'],'Plan tracking applies to explicitly opted-in draft');
$editor($c2planUrl,array_replace($c2touch,['name'=>'Outside period fixture','start_at'=>'2026-09-01T09:00','end_at'=>'2026-09-01T10:00']));
$c2period=$editor($c2planUrl.'&planner_layout=agenda&day=2026-10-16&scale=day');audienceHttpExpect(str_contains($c2period['body'],'October checklist task')&&!str_contains($c2period['body'],'Outside period fixture'),'Agenda filters the selected period on server');
for($i=0;$i<26;$i++)$campaignStore->saveCampaignPlan(['name'=>sprintf('Paging fixture %02d',$i),'goal'=>'Other','start'=>'2026-10-01','end'=>'2026-10-31'],0,0);
$c2paging=$editor($c2manager.'&planner_layout=list&plan_search=Paging&plan_sort=name&plan_direction=asc&plan_page=2');$c2pagingDoc=new DOMDocument();@$c2pagingDoc->loadHTML($c2paging['body']);$c2pagingNames=[];foreach((new DOMXPath($c2pagingDoc))->query('//table/tbody/tr/td[1]')as$cell)$c2pagingNames[]=trim($cell->textContent);audienceHttpExpect($c2pagingNames===['Paging fixture 25']&&str_contains($c2paging['body'],'26–26 of 26')&&str_contains($c2paging['body'],'2 / 2'),'Plan list search, sorting and pagination');
audienceHttpExpect($editor($c2planUrl,['csrf_token'=>$token,'action'=>'campaign_touchpoint_operation','id'=>$c2point['id'],'version'=>1,'operation'=>'replicate','plan_id'=>$c2planId])['status']===302,'Touchpoint replicates');
$c2copy=$campaignStore->campaignPlanOperation($c2planId,1,'replicate');audienceHttpExpect($campaignStore->campaignPlan($c2copy)['name']==='Completion plan (copy)','Plan replicates');
$c2reject(fn()=>$campaignStore->campaignPlanOperation($c2planId,99,'delete'),'Stale plan operation rejected');
foreach([$c2url,$c2review,$c2manager,$c2planUrl,$c2manager.'&planner_layout=list',$c2manager.'&planner_layout=agenda',$c2manager.'&scale=week',$c2manager.'&scale=day']as$route){$response=$editor($route);audienceHttpExpect($response['status']===200&&!preg_match('/(?:Warning|Deprecated|Fatal error):/',$response['body']),'Stage 2 screen renders cleanly '.$route);}
$c2version=(int)$campaignStore->campaign($c2id)['version'];
$c2reject(fn()=>$campaignStore->saveCampaignPublication($c2id,$c2version,['enabled'=>'1','publication_confirmed'=>'1'],$c2audience),'Draft cannot be published');
$conn->execute_query("UPDATE marketing_campaigns SET status='sent',sent_at=UTC_TIMESTAMP() WHERE id=?",[$c2id]);
$c2reject(fn()=>$campaignStore->saveCampaignPublication($c2id,$c2version,['enabled'=>'1'],$c2audience),'Publication needs explicit review confirmation');
$campaignStore->saveCampaignPublication($c2id,$c2version,['enabled'=>'1','archive_listed'=>'1','publication_confirmed'=>'1'],$c2audience);$c2publication=$campaignStore->campaignPublication($c2id);$c2public='audience_campaign_public.php?key='.$c2publication['public_key'];
$c2anon=static function(string $path):array{$ch=curl_init('http://127.0.0.1/'.$path);curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_HEADER=>true,CURLOPT_TIMEOUT=>20]);$raw=curl_exec($ch);$size=curl_getinfo($ch,CURLINFO_HEADER_SIZE);$out=['status'=>curl_getinfo($ch,CURLINFO_RESPONSE_CODE),'headers'=>substr($raw,0,$size),'body'=>substr($raw,$size)];return $out;};
$photoCampaign=$campaignStore->createCampaign(['name'=>'Thumbnail qualification','campaign_type'=>'regular']);
$photoDraft=$campaignStore->campaign($photoCampaign)['draft'];$photoDraft['design']=audienceDesignStarters('newsletter')['newsletter']['design'];$photoDraft['subject']='Thumbnail subject';$photoDraft['recipients_saved']=true;$photoDraft['include']=['tag:1'];
$campaignStore->write('UPDATE marketing_campaigns SET draft_json=? WHERE audience_id=? AND id=?',[json_encode($photoDraft,JSON_THROW_ON_ERROR),$campaignStore->audienceId,$photoCampaign]);
$cardPage=$reviewer('audience.php?view=campaigns&search=Thumbnail+qualification');
$thumbPath='audience.php?view=campaigns&api=campaign_thumbnail&id=';$thumb=$reviewer($thumbPath.$photoCampaign);$info=getimagesizefromstring($thumb['body']);
audienceHttpExpect($cardPage['status']===200&&str_contains($cardPage['body'],'Thumbnail subject')&&str_contains($cardPage['body'],'Selected Subscribers')&&!str_contains($cardPage['body'],'api=campaign_thumbnail')&&!str_contains($cardPage['body'],'data:image/jpeg;base64,'),'Campaign rows use type icons without loading email-image thumbnails');
audienceHttpExpect($thumb['status']===200&&$info&&[$info[0],$info[1],$info['mime']] === [88,128,'image/png']&&str_contains(strtolower($thumb['headers']),'cache-control: no-store'),'A signed-in reviewer can load just the small raster preview');
audienceHttpExpect($c2anon($thumbPath.$photoCampaign)['status']===302&&$reviewer($thumbPath.$foreignCampaign)['status']===404,'Campaign thumbnails require login and stay in the current audience');
$campaignStore->campaignOperation('archive',[$photoCampaign],[$photoCampaign=>1]);
foreach ([$c2id => 'search=Completion+regular+fixture', $photoCampaign => 'trash=1&search=Thumbnail+qualification'] as $reportId => $query) {
    $list=$reviewer('audience.php?view=campaigns&'.$query);
    $doc=new DOMDocument();
    @$doc->loadHTML($list['body']);
    $link=(new DOMXPath($doc))->query('//a[@data-campaign-action="report"]')->item(0);
    $target=[];
    if ($link instanceof DOMElement) {
        parse_str((string)parse_url($link->getAttribute('href'),PHP_URL_QUERY),$target);
    }
    audienceHttpExpect($list['status']===200&&($target['view']??'')==='campaign-delivery'&&(int)($target['id']??0)===$reportId,'The report action opens the delivery report for the matching sent or archived campaign');
}
audienceHttpExpect($reviewer($thumbPath.$photoCampaign)['status']===200,'The thumbnail endpoint remains available for archived campaigns');
$campaignStore->campaignOperation('delete',[$photoCampaign],[$photoCampaign=>2]);
audienceHttpExpect($reviewer($thumbPath.$photoCampaign)['status']===404,'Permanently removed campaigns cannot serve thumbnails');

$c2publicPage=$c2anon($c2public);audienceHttpExpect($c2publicPage['status']===200&&str_contains($c2publicPage['body'],'og:title')&&str_contains($c2publicPage['body'],'Public fixture title'),'Anonymous sent browser version and social metadata');
audienceHttpExpect(preg_match("/style-src [^;]*'nonce-/",$c2publicPage['headers'])===1&&str_contains($c2publicPage['body'],'sandbox=""'),'Public email retains nonce styles and script-disabled frame');
audienceHttpExpect(!str_contains($c2publication['html'],'*|UNSUB|*')&&!str_contains($c2publication['html'],'completion-subscriber@example.test'),'Public snapshot has no recipient identity or unsubscribe token');
$c2archive=$c2anon('audience_campaign_public.php?archive='.$c2publication['public_key'].'&per_page=10');
audienceHttpExpect($c2archive['status']===200&&str_contains($c2archive['body'],'data-mm-pagination')
    &&str_contains($c2archive['body'],'name="archive" value="'.$c2publication['public_key'].'"')
    &&str_contains($c2archive['body'],'<option value="10" selected>')
    &&str_contains($c2archive['body'],'audience-public.min.js'),'Public archive keeps the publication and selected page size in the shared pager');
audienceHttpExpect($c2anon('audience_campaign_public.php?key=invalid')['status']===404,'Invalid public key rejected');
$campaignStore->saveCampaignPublication($c2id,$c2version+1,['enabled'=>'0'],$c2audience);audienceHttpExpect($c2anon($c2public)['status']===404,'Revoking publication removes anonymous access');
$c2beforeVip=$campaignStore->person($c2person);$c2reject(fn()=>$campaignStore->mutatePerson($c2person,(int)$c2beforeVip['version'],'vip'),'VIP designation action removed');
audienceHttpExpect(!isset($campaignStore->catalog()['is_vip'])&&!isset($campaignStore->exportPerson($c2beforeVip,['fields'=>[],'tag_names'=>[],'group_names'=>[]])['VIP']),'VIP removed from segments and exports');
$c2screen=$editor('audience.php?view=contact&id='.$c2person);audienceHttpExpect(!preg_match('/(?:Add VIP|Remove VIP|VIP connection|<dt>VIP<\/dt>)/',$c2screen['body']),'VIP removed from profile and editing controls');
$c2bare=$editor('audience.php');audienceHttpExpect(!str_contains($c2bare['body'],'data-column="is_vip"')&&!str_contains($c2bare['body'],'value="vip"'),'VIP removed from columns and bulk menu');
$c2export=$campaignStore->queueSelection('export','History completion test',$campaignStore->where(audienceListFilters([])));while($campaignStore->job($c2export)['state']!=='complete')$campaignStore->processJob($c2export);
$c2delete=['csrf_token'=>$token,'action'=>'delete_export_history','export_ids'=>[$c2export]];
audienceHttpExpect($editor('audience.php?view=jobs&kind=export',$c2delete)['status']===403,'Only administrator can delete export history');
// This destructive history fixture explicitly unlocks its synthetic administrator.
foreach(file($cookies[0],FILE_IGNORE_NEW_LINES)as$line){$parts=explode("\t",$line);if(count($parts)===7&&($parts[5]===session_name()||str_starts_with($parts[5],'MOED_'))){session_name($parts[5]);session_id($parts[6]);startSecureSession();$_SESSION['_admin_elevated_at']=time();unset($_SESSION['_admin_elevation_expires_at']);session_write_close();break;}}
$c2delete['csrf_token']=$csrf;audienceHttpExpect($admin('audience.php?view=jobs&kind=export',$c2delete)['status']===302,'Admin can delete selected export history');
audienceHttpExpect($editor('audience.php?api=job&id='.$c2export)['status']===404&&$editor('audience.php?download=csv&id='.$c2export)['status']===404,'Deleted export cannot be polled or downloaded');
audienceHttpExpect($campaignStore->person($c2person)['email_status']===$c2beforeVip['email_status'],'History deletion preserves connection status');
$c2foreignExport=$otherStore->queueSelection('export','Foreign history fixture',$otherStore->where(audienceListFilters([])));$otherStore->processJob($c2foreignExport);
audienceHttpExpect($admin('audience.php?view=jobs&kind=export',['csrf_token'=>$csrf,'action'=>'delete_export_history','export_ids'=>[$c2foreignExport]])['status']===200&&$otherStore->job($c2foreignExport)['state']==='complete','Admin deletion cannot cross audience scope');
$c2active=$campaignStore->queueSelection('export','Active history fixture',$campaignStore->where(audienceListFilters([])));
$c2allDelete=['csrf_token'=>$csrf,'action'=>'delete_export_history','delete_all'=>'1'];$c2blocked=$admin('audience.php?view=jobs&kind=export',$c2allDelete);audienceHttpExpect(str_contains($c2blocked['body'],'Cancel active exports')&&$campaignStore->job($c2active)['state']==='queued','Delete all rejects active exports atomically');
$campaignStore->cancelJob($c2active);foreach($campaignStore->all("SELECT id FROM marketing_jobs WHERE audience_id=1 AND job_type='export' AND state IN ('queued','processing')")as$activeExport)$campaignStore->cancelJob((int)$activeExport['id']);audienceHttpExpect($admin('audience.php?view=jobs&kind=export',$c2allDelete)['status']===302,'Admin deletes all finished export history');
$c2visible=$campaignStore->one("SELECT COUNT(*) n FROM marketing_jobs WHERE audience_id=1 AND job_type='export' AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(params_json,'$.history_deleted')),'0') NOT IN ('1','true')");audienceHttpExpect((int)$c2visible['n']===0&&$otherStore->job($c2foreignExport)['state']==='complete','Boolean deletion flags hide all selected entries and preserve foreign history');
$c2dateField=$campaignStore->saveField(['label'=>'Completion Date of Entry','merge_tag'=>'COMPLETION_ENTRY','field_type'=>'date'],0,0);
$c2datedA=$campaignStore->savePerson(['email'=>'dated-a@example.test','email_status'=>'non-subscribed','custom'=>[$c2dateField=>'2024-03-01']]);$c2datedB=$campaignStore->savePerson(['email'=>'dated-b@example.test','email_status'=>'non-subscribed','custom'=>[$c2dateField=>'2025-04-01']]);$c2datedEmpty=$campaignStore->savePerson(['email'=>'dated-empty@example.test','email_status'=>'non-subscribed']);
foreach(['asc'=>[$c2datedA,$c2datedB,$c2datedEmpty],'desc'=>[$c2datedB,$c2datedA,$c2datedEmpty]]as$direction=>$expected){$order=audienceConnectionOrder('custom:'.$c2dateField,$direction,$campaignStore->fields());$actual=$campaignStore->all("SELECT c.id FROM marketing_contacts c WHERE c.audience_id=1 AND c.id IN (?,?,?) ORDER BY $order",[$c2datedA,$c2datedB,$c2datedEmpty]);audienceHttpExpect(array_map('intval',array_column($actual,'id'))===$expected,'Date of Entry sorts chronologically with blanks last '.$direction);}
$c2tags=[$c2tag];for($i=1;$i<=6;$i++)$c2tags[]=$campaignStore->ensureTag('Overflow fixture '.$i);$c2personData=$campaignStore->person($c2person);$c2personData['tag_ids']=$c2tags;$campaignStore->savePerson($c2personData,$c2person,(int)$c2personData['version']);
$c2tagsScreen=$editor('audience.php?q=completion-subscriber');$c2tagsDoc=new DOMDocument();@$c2tagsDoc->loadHTML($c2tagsScreen['body']);$c2tagLinks=(new DOMXPath($c2tagsDoc))->query('//tbody/tr/td[@data-column="tags"]/a');audienceHttpExpect($c2tagLinks->length===4&&trim($c2tagLinks->item(3)->textContent)==='+ '.(count($c2tags)-3)&&str_contains($c2tagLinks->item(3)->getAttribute('href'),'view=contact'),'Connections display three tags and the exact hidden-tag count with a profile link');
$c2three=$campaignStore->person($c2suppressed);$c2three['tag_ids']=array_slice($c2tags,0,3);$campaignStore->savePerson($c2three,$c2suppressed,(int)$c2three['version']);$c2threeScreen=$editor('audience.php?q=completion-suppressed');$c2threeDoc=new DOMDocument();@$c2threeDoc->loadHTML($c2threeScreen['body']);$c2threeLinks=(new DOMXPath($c2threeDoc))->query('//tbody/tr/td[@data-column="tags"]/a');audienceHttpExpect($c2threeLinks->length===3&&!str_contains($c2threeScreen['body'],'View all 3 tags'),'Three tags do not add an overflow link');
echo 'Campaign completion HTTP: '.($checks-$c2start)." additional checks passed.\n";
