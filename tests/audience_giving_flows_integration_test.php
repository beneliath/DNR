<?php
declare(strict_types=1);
if (getenv('DNR_INTEGRATION_TEST')!=='1'||getenv('DNR_INTEGRATION_TARGET')!=='disposable') exit("Disposable database required.\n");
$source=getenv('DNR_TEST_SOURCE_DIR') ?: __DIR__.'/../src';
require_once $source.'/bootstrap.php';
require_once $source.'/audience_flow_runtime.php';
require_once $source.'/audience_campaign_giving.php';
require_once $source.'/audience_dispatch_worker.php';
restore_exception_handler(); // Let the disposable suite report its failing assertion to CI.

$check=static function(bool $ok,string $why):void { if (!$ok) throw new RuntimeException($why); };
$label='giving-'.bin2hex(random_bytes(6));
$conn->execute_query("INSERT INTO users(username,password,role) VALUES (?,?,'editor')",[$label,password_hash(bin2hex(random_bytes(24)),PASSWORD_DEFAULT)]);
$uid=(int)$conn->insert_id;
$s=new AudienceStore($conn,1,$uid,$label);
$person=$s->savePerson(['email'=>$label.'@example.invalid','email_status'=>'unsubscribed']);
$worker=$conn;
if (is_readable('/run/secrets/test_dispatch_password')) {
    $worker=new mysqli(getenv('DB_HOST'),'dnrmaildispatch',trim(file_get_contents('/run/secrets/test_dispatch_password')),getenv('MYSQL_DATABASE'));
}
$held=$s->all("SELECT id FROM marketing_flows WHERE state='running'");
$doc=audienceFlowDefault('donor-large');
$doc['nodes'][0]['assignee']=$uid;
$doc['additional_triggers']=[['type'=>'gift_first'],['type'=>'gift_milestone','value'=>'1000']];
$doc['settings']['repeat']=true;
$doc['settings']['cooldown']=0;
$id=$s->saveFlow($label,$doc);
$taskCount=static fn()=>(int)$s->one('SELECT COUNT(*) n FROM follow_up_tasks WHERE created_by=?',[$uid])['n'];
try {
    foreach ($held as $row) $s->write("UPDATE marketing_flows SET state='paused' WHERE id=?",[$row['id']]);
    $check($s->flow($id)['state']==='draft' && !$s->flow($id)['published_revision'],'New flows must be unpublished drafts.');
    $now=time();
    $save=static function(int $contact,int $time,string $amt,bool $import=false) use($s):int {
        $s->saveDonation($contact,['amount'=>$amt,'donated_at'=>gmdate('Y-m-d H:i:s',$time)],0,0,$import);
        return (int)$s->one('SELECT MAX(id) id FROM marketing_donations WHERE contact_id=?',[$contact])['id'];
    };
    $save($person,$now-3600,'1500');
    processAudienceFlows($worker,10,$now);
    $check(!$taskCount(),'Draft ran before activation');
    $s->flowOperation($id,1,'activate');
    // Anchor simulated gifts to activation even when the draft checks take several seconds.
    $now=time();
    $save($person,$now-7200,'2000');
    $save($person,$now+1,'2100',true);
    processAudienceFlows($worker,10,$now+2);
    $check(!$taskCount(),'An imported or historical donation entered a flow');
    $gift=$save($person,$now+3,'1100');
    processAudienceFlows($worker,10,$now+4);
    $s->event($person,'donation_added',['donation_id'=>$gift]);
    processAudienceFlows($worker,10,$now+5);
    $check($taskCount()===1,'One new donation should produce exactly one task, including retries');
    $task=$s->one('SELECT assigned_to,details FROM follow_up_tasks WHERE created_by=?',[$uid]);
    $check((int)$task['assigned_to']===$uid && str_contains($task['details'],'view=contact&id='.$person),'Task owner and connection');
    $check($s->person($person)['email_status']==='unsubscribed','A gift changed email consent.');
    $s->flowOperation($id,2,'pause');
    $save($person,$now+6,'1700');
    $s->flowOperation($id,3,'activate');
    processAudienceFlows($worker,10,$now+8);
    $check($taskCount()===1,'Paused events were replayed');
    $s->flowOperation($id,4,'pause');

    $zone=new DateTimeZone('America/Chicago');
    $dateGift=['gift_at'=>'2024-02-29 18:00:00','gift_recorded'=>'2024-03-01 12:00:00'];
    $anniversary=['type'=>'gift_anniversary','time'=>'09:00'];
    $lapse=['type'=>'gift_lapsed','value'=>'365','time'=>'09:00'];
    $due=strtotime('2025-02-28 15:00:00 UTC');
    foreach ([$anniversary,$lapse] as $trigger) {
        $check(audienceGivingFlowDay($dateGift,$trigger,$zone,'2024-10-01 00:00:00',$due-60,$due)==='2025-02-28','A scheduled giving date was missed');
        $check(audienceGivingFlowDay($dateGift,$trigger,$zone,'2025-02-28 15:01:00',$due-60,$due+120)===null,'Activation replayed a past giving date');
        $imported=array_replace($dateGift,['gift_recorded'=>'2025-02-28 15:02:00']);
        $check(audienceGivingFlowDay($imported,$trigger,$zone,'2024-10-01 00:00:00',$due-60,$due+180)===null,'Import replayed a past giving date');
    }

    $campaign=$s->createCampaign(['name'=>$label,'campaign_type'=>'regular']);
    $url='https://example.invalid/give?fund=teaching&amount=50';
    $design=audienceDesign(['schema'=>1,'rows'=>[['columns'=>[[['type'=>'button','text'=>'Give','donate'=>true,'url'=>$url]]]]]]);
    $snapshot=['draft'=>['design'=>$design,'tracking'=>['clicks'=>true]],'tracking_key'=>bin2hex(random_bytes(32)),'base'=>'https://mail.example.invalid'];
    $check(isset(audienceGivingLinks($design)[hash('sha256',$url)]),'The saved design lost its giving link.');
    [$html]=audienceTrackMessage($snapshot,audienceDesignHtml($design),'','fixture-token');
    $check(str_contains($html,'audience_track.php') && str_contains($html,rtrim(strtr(base64_encode($url),'+/','-_'),'=')),'Tracked destination changed');
    $s->write("INSERT INTO marketing_campaign_deliveries(audience_id,campaign_id,confirmed_version,state,due_at,timezone,snapshot_ciphertext,asset_key,recipient_count,actor_id,actor_label)
        VALUES (1,?,1,'completed',UTC_TIMESTAMP(),'America/Chicago',?,?,1,?,?)",[$campaign,\Dnr\Security\ApplicationKey::seal(json_encode($snapshot,JSON_THROW_ON_ERROR)),hash('sha256',$label),$uid,$label]);
    $delivery=(int)$conn->insert_id;
    $who=$s->savePerson(['email'=>'report-'.$label.'@example.invalid','email_status'=>'non-subscribed']);
    $sent=$now-10*86400;
    $s->write("INSERT INTO marketing_campaign_recipients(audience_id,delivery_id,contact_id,email_hash,context_ciphertext,token_hash,message_id,state,next_attempt_at,accepted_at)
        VALUES (1,?,?,?,?,?,?,'accepted',UTC_TIMESTAMP(),?)",[$delivery,$who,hash('sha256',$label),\Dnr\Security\ApplicationKey::seal('{}'),hash('sha256',$label),$label,gmdate('Y-m-d H:i:s',$sent)]);
    $recipient=(int)$conn->insert_id;
    $event=static function(string $type,int $delay,bool $bot=false) use($s,$recipient,$url,$sent):void {
        $s->write('INSERT INTO marketing_message_events(audience_id,recipient_id,event_type,event_key,source,event_at,details_json) VALUES (1,?,?,?,?,?,?)',
            [$recipient,$type,bin2hex(random_bytes(32)),$type==='click'?'browser':'provider',gmdate('Y-m-d H:i:s',$sent+$delay),
             json_encode(['link_hash'=>hash('sha256',$url),'bot'=>$bot],JSON_THROW_ON_ERROR)]);
    };
    $event('delivered',1); $event('click',2,true); $event('click',100); $event('click',150);
    $first=$save($who,$sent+50,'12.34');
    $second=$save($who,$sent+300,'30.01');
    $matches=static fn(int $gift,string $type,string $value='')=>audienceFlowGivingKey($s,[['type'=>$type,'value'=>$value]],
        ['type'=>'donation_added','id'=>2,'source'=>'contact','contact'=>$who,'details'=>['donation_id'=>$gift]],
        ['at'=>gmdate('Y-m-d H:i:s',$sent),'contact'=>1],$now)!==null;
    $check($matches($first,'gift_first') && !$matches($second,'gift_first'),'First gift must belong to this donor');
    $check(!$matches($first,'gift_milestone','42.35') && $matches($second,'gift_milestone','42.35'),'Lifetime threshold must include the crossing gift');
    $check(!$matches($second,'gift_large','30.01') && $matches($second,'gift_large','30.00'),'Large gift is strictly over the threshold');
    $save($who,$sent+86400+150,'50.00');
    $report=audienceCampaignGiving($s,$delivery,$snapshot,1);
    $check($report['delivery']['cents']===4235 && $report['delivery']['first']===1,'24-hour delivery total');
    $check($report['donate']['cents']===3001 && $report['donate']['first']===0 && $report['click']['gifts']===1,'Repeated clicks, bots and window boundary');
    $check($report['donate']['conversion']===100.0 && $report['donate']['audience']===1,'Unique clicker denominator');
    $check(audienceCampaignGiving($s,$delivery,$snapshot,7)['click']['cents']===8001,'Longer response window');
    $event('hard-bounce',600);
    $check(!audienceCampaignGiving($s,$delivery,$snapshot,7)['click']['donors'],'Bounced recipient counted');
    echo "Giving flow and campaign attribution checks passed.\n";
} finally {
    $s->write("UPDATE marketing_flows SET state='paused' WHERE id=?",[$id]);
    foreach ($held as $row) $s->write("UPDATE marketing_flows SET state='running' WHERE id=?",[$row['id']]);
}
