<?php
declare(strict_types=1);
$givingManaged=false;
// Render Tag actions using a synthetic session and records only.
require __DIR__.'/../../src/functions.php';
require __DIR__.'/../../src/audience_store.php';
$view=$argv[7]??'tags';$role=$argv[1]??'admin';$tab=$argv[2]??'active';$unlocked=($argv[3]??'locked')==='unlocked';
parse_str($argv[5]??'',$_GET);
$definitionArchiveAvailable=isset($_GET['definition_status']);
$_SESSION=['user_id'=>11,'username'=>'fixture-'.$role,'role'=>$role,'_csrf_token'=>'fixture-token'];
if(isset($_GET['fixture_timezone']))$_SESSION['display_timezone']=$_GET['fixture_timezone'];
if($unlocked)$_SESSION['_admin_elevated_at']=time();
$h=static fn($value)=>htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8');
$url=static fn(array $params=[])=>'audience.php?'.http_build_query($params);
$_SERVER['PHP_SELF']='audience.php';$_SERVER['QUERY_STRING']=http_build_query(['view'=>$view,'tab'=>$tab]);
$themeKey='template-lifecycle-fixture';$displayName='Example User';$pageTitle=ucwords(str_replace('-',' ',$view));
$canManage=in_array($role,['admin','editor'],true);$canDelete=$role==='admin';$canExport=$canManage;
$message=$error='';$csrf=csrfInput();$audienceId=1;
$audience=['name'=>'Example audience','settings_json'=>'{}','version'=>1];
$groups=$fields=$catalog=$query=$recentDesigns=[];$tags=[['id'=>7,'version'=>3,'name'=>'Newsletter subscribers','contact_count'=>128,'archived_contact_count'=>15,'created_at'=>'2026-10-22 12:00:00'],['id'=>8,'version'=>5,'name'=>'Community friends & volunteers with a longer tag name','contact_count'=>24,'archived_contact_count'=>0,'created_at'=>'2026-10-21 12:00:00']];
foreach(array_slice(['Prayer team','Recent donors','Devotions','Israel tour interest','Fundraising volunteers','Monthly donors','Community updates','Welcome team','Prayer letter','SMS','Event attendees','Ministry partners','New connections','Youth group','Christmas outreach','2025 donors','Launch donors','Website signup','Newsletter archive','Spring event','Summer event','Fall event','Winter event','Regional partners','International partners'],0,max(0,min(25,(int)($argv[4]??2)-2)))as$index=>$name)$tags[]=['id'=>9+$index,'version'=>1,'name'=>$name,'contact_count'=>$index*7,'created_at'=>null];
if(($argv[6]??'')==='unknown-dates')foreach($tags as&$tag)$tag['created_at']=null;
if(($_GET['definition_status']??'')==='archived')foreach($tags as&$tag)$tag['archived_at']='2026-10-23 12:00:00';
unset($tag);
if($view==='contact'){
    $pageTitle='Connection Profile';
    $id=7;$tab=($_GET['tab']??'')==='giving'?'giving':'overview';$events=$notes=$activityYears=[];$eventTotal=$activityYear=0;$eventFilter=[];
    if($canManage && isset($_GET['fixture_badge'])) $connectionBadges=[$id=>$_GET['fixture_badge']];
    $days=(int)($_GET['activity_range']??90);
    $activityDirection=($_GET['activity_direction']??'')==='asc'?'asc':'desc';
    if(isset($_GET['fixture_activity'])){
        $campaign=['campaign_id'=>57,'campaign'=>'December newsletter'];
        $activity=[
            ['email_delivered','Email activity',$campaign],
            ['email_accepted','Email Delivery',$campaign],
            ['tags_changed','Example User',[]],
            ['email_hard-bounce','Email activity',['bounce'=>['status'=>'5.1.1','feedback_id'=>str_repeat('abc123',35)]]],
            ['inbox_forward','Example User',['thread_id'=>31,'subject'=>'A question','recipients'=>[['state'=>'accepted','email'=>'team@example.test']]]],
            ['donation_added','Example User',['donation_id'=>2,'amount'=>'50.00']],
            ['thank_you_sent','Example User',['subject'=>'With gratitude','letter_id'=>32]],
            ['contact_updated','Example User',[]],
            ['contact_added','Example User',['consent_note'=>'Newsletter signup']],
        ];
        foreach($activity as $index=>[$type,$actor,$detail]){
            $events[]=['event_type'=>$type,'actor_label'=>$actor,'details_json'=>json_encode($detail),
                'created_at'=>sprintf('2026-12-15 16:%02d:00',57-$index)];
        }
        if($activityDirection==='asc')$events=array_reverse($events);
        $eventTotal=count($events);
        $profileActivity=['types'=>[...array_column($events,'event_type'),'dates_restored']];
    }
    $givingRows=[['id'=>2,'version'=>1,'donated_at'=>'2026-11-30 12:00:00','amount'=>'50.00','running_total'=>'75.00','source'=>'Import'],['id'=>1,'version'=>1,'donated_at'=>'2026-11-01 12:00:00','amount'=>'25.00','running_total'=>'25.00','source'=>'Manual']];
    $givingSummary=['total'=>2,'amount'=>'75.00'];$givingSize=25;$givingPage=1;$givingDirection=($_GET['giving_direction']??'')==='asc'?'asc':'desc';
    $highlightedDonations=isset($_GET['donation'])?[(int)$_GET['donation']]:[];
    if($givingDirection==='asc')$givingRows=array_reverse($givingRows);
    if($tab==='giving' && isset($_GET['fixture_schedules'])){
        require_once __DIR__.'/../../src/audience_giving_dashboard.php';
        $givingFunds=[];
        $schedules=['rows'=>array_fill(0,min(26,max(0,(int)$_GET['fixture_schedules'])),[
            'status'=>'active','annual'=>12000,'amount_cents'=>1000,'previous_cents'=>null,
            'frequency'=>'Monthly','designations'=>null,'started_at'=>null,'next_at'=>null,
        ])];
    }
    $contact=['id'=>$id,'version'=>1,'email'=>'subscribed@example.test','first_name'=>'Example','last_name'=>'Subscriber','email_status'=>'subscribed','is_archived'=>0,'deleted_at'=>null,'custom'=>[],'tag_ids'=>[],'group_ids'=>[],'language'=>'en','timezone'=>'America/Chicago','source'=>'Signup Form','notes'=>'','consent_note'=>'','created_at'=>'2026-10-25 12:00:00','updated_at'=>'2026-10-25 12:01:00'];
    if(isset($_GET['fixture_search'])){
        $archived=($_GET['id']??'')==='8';
        $contact['id']=$id=$archived?8:7;
        $contact['is_archived']=(int)$archived;
        $contact['first_name']=$archived?'Sam':'Nora';
        $contact['last_name']='Bennett';
        $contact['email']=strtolower($contact['first_name']).'.bennett@example.org';
        if($archived){
            $notes=[['id'=>3]];
            $correspondence=['total'=>1];
            array_unshift($events,['event_type'=>'contact_archived','actor_label'=>'Example User','details_json'=>'{}','created_at'=>'2026-12-17 15:30:00']);
            $eventTotal=count($events);
        }
    }
    if(isset($_GET['fixture_no_name'])){
        $contact['first_name']=$contact['last_name']='';
        $contact['email']='long-address-for-a-connection-without-a-name@example.test';
    }
    if($canManage && isset($_GET['fixture_review'])){
        $contact['id']=$id=22;
        $contact['email']='person-22@example.test';
        $contact['email_status']='cleaned';
        $cleanedReview=['cleaning_id'=>115,'reviewed'=>false,'delivered_title'=>'December newsletter','delivered_at'=>'2026-12-15 21:24:00',
            'bounced_title'=>'Holiday greetings','bounced_at'=>'2026-12-24 13:27:00','smtp_status'=>'5.1.1',
            'diagnostic'=>'550 5.1.1 <Unknown user>'];
    }
    $marketingDetails=audienceMarketingDetails($contact,null,null);
    $activeTags=$tags;
}
$rules=['match'=>'all','rules'=>[]];$filters=['q'=>'','status'=>[],'source'=>[],'tags'=>[],'archived'=>'0'];$segment=$job=null;

if($view==='add-person'){
    $activeTags=$tags;
    $view='tags';ob_start();require __DIR__.'/../../src/templates/audience/workspace.php';ob_end_clean();$view='add-person';
    $contact=['id'=>0,'version'=>0,'first_name'=>'','last_name'=>'','email'=>'','custom'=>[],'email_status'=>'non-subscribed','consent_note'=>'','tag_ids'=>[],'group_ids'=>[],'language'=>'en','timezone'=>'America/Chicago','source'=>'Manual'];$groups=$fields=[];$baseForm=[];$id=0;$personModal=true;
    echo '<!doctype html><html>';renderPageHead('Add a connection fixture',['styles'=>['assets/css/pages/audience.min.css']]);echo '<body class="audience-app"><dialog id="add-person" class="audience-wide-dialog"><h2>Add a connection</h2>';require __DIR__.'/../../src/templates/audience/person-form.php';echo '</dialog></body></html>';exit;
}
if($view==='brand'){
    $svg=static fn($body)=>'data:image/svg+xml;base64,'.base64_encode('<svg xmlns="http://www.w3.org/2000/svg" width="240" height="160" viewBox="0 0 240 160">'.$body.'</svg>');
    $brand=['logo'=>$svg('<rect x="20" y="55" width="200" height="60" fill="#007c89"/>'),'secondary_logo'=>$svg('<rect x="102" y="15" width="36" height="130" fill="#315ea8"/>'),'organization_name'=>'Example organization','mailing_address'=>'123 Example Street','styles'=>[]];
    $contentContext=['version'=>1,'settings'=>['brand'=>$brand]];$brandTemplates=[];$brandPreview=audienceDesignStarters()['blank']['design'];$campaignRecovery=null;
}
if($view==='content'){
    $contentContext=['version'=>1,'settings'=>['content_folders'=>['SiMM photos','Community updates']]];$contentItem=$campaignRecovery=null;
    $contentLibrary=['items'=>[],'total'=>0,'page'=>1,'per_page'=>100,'trash'=>false,'search'=>'','folder'=>'','type'=>'','sort'=>'updated_at','direction'=>'desc','layout'=>'grid'];
    $contentUrl=static fn(array $changes=[])=>$url(['view'=>'content']+$changes);
}
if($view==='groups')foreach(['Daily updates','Community news','Subscriber interests']as$i=>$name)$groups[]=['id'=>7+$i,'version'=>1,'name'=>$name,'display_type'=>'checkboxes','options'=>[['id'=>30+$i,'name'=>'Newsletter updates','contact_count'=>4714],['id'=>40+$i,'name'=>'Events and reminders','contact_count'=>128]]];
if($view==='fields')$fields=[['id'=>17,'version'=>1,'label'=>'Interest','field_type'=>'text','merge_tag'=>'INTEREST','default_value'=>'','options_json'=>'[]','required'=>0,'is_public'=>1,'position'=>0]];
if(in_array($view,['jobs','job'],true)){
    $_GET['kind']='export';$job=$view==='job'?['id'=>8,'job_type'=>'import','state'=>'complete','name'=>'Example import','actor_label'=>'Example User','created_at'=>'2026-10-24 12:00:00','error_message'=>'','total'=>1,'processed'=>1,'added'=>1,'updated'=>0,'skipped'=>0,'errors'=>0]:null;
    $store=new class {
        public function one(string $sql,array $params=[]):array{return ['n'=>1];}
        public function all(string $sql,array $params=[]):array{return str_contains($sql,'FROM marketing_jobs')?[['id'=>9,'job_type'=>'export','state'=>'complete','name'=>'Connections export','created_at'=>'2026-10-24 12:00:00','total'=>4,'errors'=>0]]:[];}
    };
}
echo '<!doctype html><html>';renderPageHead('Tag actions fixture',['styles'=>['assets/css/pages/audience.min.css'],'scripts'=>['assets/js/audience.min.js']]);require __DIR__.'/../../src/templates/audience/workspace.php';echo '</html>';
