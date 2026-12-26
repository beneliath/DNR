<?php
declare(strict_types=1);
require __DIR__.'/../../src/functions.php';
require __DIR__.'/../../src/audience_store.php';
function audienceNavIcon(string $name): void { echo '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="m7 10 5 5 5-5"/></svg>'; }
$_SESSION=['user_id'=>11,'username'=>'qa-editor','role'=>'editor','_csrf_token'=>'fixture-token'];
$csrf=csrfInput();
$h=static fn($value)=>htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8');
$url=static fn(array $params=[])=>'audience.php?'.http_build_query($params);
$campaignForm=static function(string $action,array $extra=[])use($h):void {
    echo csrfInput();
    foreach(['action'=>$action]+$extra as$key=>$value)echo '<input type="hidden" name="'.$h($key).'" value="'.$h($value).'">';
};
$id=13;$canManage=true;$canDelete=true;$canSend=false;$campaignRecovery=[];$error='';
$recipientCount=null;$targetError='';$senderReadiness=[];$publication=[];
$campaign=['id'=>$id,'version'=>1,'name'=>'Campaign checklist fixture','status'=>'draft','campaign_type'=>'regular','draft'=>['include'=>['segment:1'],'exclude'=>['tag:2'],'from_name'=>'Fixture sender','from_email'=>'sender@example.test']];
$tags=[['id'=>1,'name'=>'Members & friends'],['id'=>2,'name'=>'Staff <internal>']];
for($i=3;$i<=12;$i++)$tags[]=['id'=>$i,'name'=>'Fixture tag '.$i];
$segments=[['id'=>1,'name'=>'testSegment'],['id'=>2,'name'=>str_repeat('A long segment name ',15)]];
$campaignMergeTags=['FNAME'=>'First Name','LNAME'=>'Last Name','EMAIL'=>'Email Address','FULLNAME'=>'Full Name','ENTRYDATE'=>'Date of Entry','FUND'=>'Fund'];
$fixtureMode=$argv[1]??'';
if(in_array($fixtureMode,['sent','sent-notice'],true)){$campaign['status']='sent';$campaign['draft']['design']=audienceDesignStarters()['blank']['design'];$previewIdentity=[];}
if($fixtureMode==='plain-notice'){$campaign['campaign_type']='plain-text';$campaign['draft']['text']='Plain-text fixture';}
if(in_array($fixtureMode,['sent-notice','plain-notice'],true))$reopenDesignerUnavailable=true;
if($fixtureMode==='enabled'){$campaign['draft']['resend']=['enabled'=>true];$publication=['enabled'=>true,'archive_listed'=>true,'public_key'=>'fixture-key'];}
if($fixtureMode==='archive-only')$publication=['enabled'=>false,'archive_listed'=>true];
if($fixtureMode==='delivery'){
    $view='campaign-delivery';$canSend=true;$audience=['name'=>'Fixture audience'];
    $campaign['deleted_at']=null;$campaign['status']='sending';
    $delivery=['version'=>1,'recipient_count'=>7270,'state'=>'sending','due_at'=>'2026-12-24 12:00:00','timezone'=>'America/Chicago','error_message'=>''];
    $deliveryCounts=['accepted'=>3654,'queued'=>3614,'processing'=>1,'uncertain'=>1];
    $deliveryReviewedCount=1;$deliveryUncertainReviewIds=[];$deliveryRate=798/60;$deliveryRows=[];
    $awaitingAudience=$showEligibleNow=$runtimeInstalled=false;
    if (isset($argv[2])) {
        $runtimeInstalled=true;
        $delivery['id']=501;
        $store=new class { use AudienceAnalytics; };
        $deliveryReport=json_decode($argv[2],true,flags:JSON_THROW_ON_ERROR);
    }
}
if(str_starts_with($fixtureMode,'send-')){
    $view='campaign-send';$dispatchReview=['count'=>2,'recipients'=>[['id'=>1,'first_name'=>'Ada','last_name'=>'Example','email'=>'ada@example.test'],['id'=>2,'first_name'=>'<script>','last_name'=>'Recipient','email'=>'second@example.test']],'proof'=>'fixture-proof'];$dispatchError='';$audience=['name'=>'Fixture audience'];$campaign['deleted_at']=null;$previewIdentity=[];
    if(str_starts_with($fixtureMode,'send-html'))$campaign['draft']['design']=audienceDesignStarters()['newsletter']['design'];
    else{$campaign['campaign_type']='plain-text';$campaign['draft']['text']="Hello recipient,\n\n".str_repeat('Long preview text ',40)."\n<script>literal text</script>";}
    if($fixtureMode==='send-html-scheduled'){
        $campaign['draft']['send_time']=['mode'=>'schedule','local'=>'2026-11-15 06:00','timezone'=>'America/Chicago','utc'=>'2026-11-15 12:00:00'];
    }
    $dispatchReview['message_size']=audienceDispatchMessageSize(['html'=>$fixtureMode==='send-html-large'?str_repeat('x',120000):($campaign['campaign_type']==='plain-text'?null:'Small HTML'),'text'=>'Sample text']);
}
echo '<!doctype html><html lang="en">';
renderPageHead('Campaign checklist fixture',['styles'=>['assets/css/pages/audience.min.css'],'scripts'=>['assets/js/audience.min.js','assets/js/audience-designer.min.js']]);
if($fixtureMode==='sent'){
    echo '<body class="audience-app" data-mm-workspace="workspace"><header class="audience-topbar"></header><main class="audience-content">
        <div class="audience-page-heading audience-sticky-heading campaign-editor-heading"><h1>Campaign</h1></div>
        <div class="audience-page-body">';
}elseif($fixtureMode==='delivery')echo '<body class="audience-app" data-mm-workspace="workspace"><main class="audience-page-body">';
else echo '<body class="audience-app"><main style="padding:24px">';
require __DIR__.'/../../src/templates/audience/'.($fixtureMode==='delivery'||str_starts_with($fixtureMode,'send-')?'campaign-delivery.php':'campaign-checklist.php');
if($fixtureMode==='sent')echo '</div><footer class="app-footer"><p>Campaign fixture footer</p></footer>';
echo '</main><script id="audience-config" type="application/json">{"url":"audience.php"}</script></body></html>';
