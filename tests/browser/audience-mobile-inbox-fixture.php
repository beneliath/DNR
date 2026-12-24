<?php
declare(strict_types=1);
// Actual Inbox templates with fictional conversations, no database or mail.
require __DIR__.'/../../src/functions.php';
require __DIR__.'/../../src/audience_store.php';
require_once __DIR__.'/../../src/audience_inbox_tasks.php';
$_SESSION=['user_id'=>11,'username'=>'fixture-admin','role'=>'admin','_csrf_token'=>'fixture-token'];
$actor = $_SESSION['user_id'];
$h=static fn($value)=>htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8');
$url=static fn(array $params=[])=>'audience.php?'.http_build_query(['view'=>'inbox']+$params);
$view='inbox';$themeKey='mobile-inbox-fixture';$displayName='Example User';
$canManage=$canDelete=$canSources=$canSend=$available=true;
$message=$error=$panel='';$csrf=csrfInput();$draftWorkspace=false;$draft=$recipient=null;
$labels=$templates=$archivedTemplates=$drafts=$draftItems=[];
if (($argv[1]??'')==='labels') {
    $panel='labels';
    $labels=[['id'=>1,'version'=>1,'name'=>'Events','message_count'=>2]];
}
$draftId=0;$draftQuery='';$draftUrl=$url;
$threadId=in_array($argv[1]??'',['thread','send-ready','saved','draft','linked-notes'],true)?1:0;
$items=[];
foreach(['Alexandria Montgomery','Jordan Lee']as$i=>$name)$items[]=['id'=>$i+1,'version'=>1,'sender_name'=>$name,'sender_email'=>'connection'.($i+1).'@example.test','subject'=>'A question about the community newsletter','source'=>'email','status'=>'todo','unread'=>true,'direction'=>'inbound','last_activity_at'=>'2026-10-28 14:00:00','preview'=>'Thank you for the update. Where can I find the event details?','labels'=>[],'sender_verified'=>true,'contact'=>['id'=>$i+1]];
$items[0]['labels']=['Events'];
$items[0]['message_count']=2;
$items[1]['message_count']=1;
$items[1]['source']='direct';
$list=['items'=>$items,'total'=>2,'page'=>1,'per_page'=>25,'status'=>'todo','q'=>'','source'=>'','label'=>'','unread'=>0,'counts'=>['todo'=>2],'sources'=>['email'=>1,'direct'=>1]];
if (preg_match('/^window-([1-5])$/', $argv[1]??'', $match)) {
    $page=(int)$match[1];
    $_GET=['q'=>'newsletter','sort'=>'oldest'];
    $list=array_replace($list,['items'=>[],'total'=>50,'page'=>$page,'sort'=>'oldest','q'=>'newsletter','per_page'=>10]);
    for ($id=($page-1)*10+1;$id<=$page*10;$id++) {
        $list['items'][]=['id'=>$id,'subject'=>'Newsletter '.$id]+$items[0];
    }
}
$thread=$threadId?$items[0]:null;
$senderReview=null;
if (($argv[1]??'')==='campaign-review') {
    $threadId=1;
    $_GET['status']=$list['status']='review';
    $thread=$items[0]=[
        'sender_name'=>'Jamie Rivera', 'sender_email'=>'jamie.rivera@example.test',
        'subject'=>'Re: A winter thank-you from our team', 'source_ref'=>42, 'folder'=>'review',
        'sender_verified'=>false, 'contact'=>null, 'labels'=>[], 'unread'=>false, 'message_count'=>1,
        'last_activity_at'=>'2026-12-24 14:12:00',
        'preview'=>'Thank you for the holiday update! We loved the illustration on this year’s card.',
    ]+$items[0];
    $list['items']=[$thread];
    $list['counts']=['review'=>1,'todo'=>3,'done'=>12];
    $list['total']=1;
    $list['sources']=['email'=>1];
    $senderReview=['state'=>'match','id'=>17,'campaign'=>['name'=>'Jamie Rivera','campaign'=>'December Newsletter']];
}
if (in_array($argv[1]??'',['saved','draft'],true)) {
    $drafts=$draftItems=[['id'=>7,'version'=>1,'thread_id'=>1,'state'=>'draft','subject'=>'Reply to the newsletter',
        'recipient_name'=>$thread['sender_name'],'recipient_email'=>$thread['sender_email'],'updated_at'=>'2026-10-28 14:35:00',
        'preview_html'=>'Saved reply','body_html'=>'<p>Saved reply</p>','include_optout'=>1,'attachments'=>[]]];
    if ($argv[1]==='draft') {
        $panel='compose';$draftWorkspace=true;$draft=$drafts[0];$draftId=$draft['id'];
    }
}
if(in_array($argv[2]??'',['done','trash'],true)){
    $folder=$argv[2];
    $_GET['status']=$list['status']=$folder;
    $list['counts']=[$folder=>$list['total']];
    foreach($list['items'] as$i=>$row)$list['items'][$i]['status']=$folder;
    if($thread)$thread['status']=$folder;
}
$messages=$threadId?[['id'=>1,'parent_id'=>0,'direction'=>'inbound','sender_name'=>$items[0]['sender_name'],'sender_email'=>$items[0]['sender_email'],'occurred_at'=>'2026-10-28 14:00:00','body_text'=>$items[0]['preview'],'body_html'=>'<p>'.$items[0]['preview'].'</p>','attachments'=>[],'delivery_state'=>'received','delivery_error'=>'','delivery_events'=>[]]]:[];
if ($threadId) {
    $mailbox='team@correspondence.example.test';
    $messages[0]['body_text'].="\n\nOn Dec 19, 2026, at 10:30 AM, $mailbox wrote:\n\nSample quoted reply and signature.";
    $teamQuotes=[1=>audienceInboxTeamQuote($messages[0]['body_text'],$mailbox)];
    $messages[0]['proton_reply']=false;
    $messages[0]['forwards']=[['email'=>'sam@example.test','forwarded_at'=>'2026-10-28 14:30:00']];
    $messages[]=['id'=>2,'direction'=>'comment','actor_id'=>$actor,'sender_name'=>'Sample team','body_html'=>'<p>Please confirm the entrance is accessible before replying.</p>','forwards'=>[]]+$messages[0];
    if ($argv[1] === 'linked-notes') {
        // Two overlapping threads, including a nested reply and two replies to note 2.
        foreach ([3=>0,4=>2,5=>4,6=>3,7=>2] as $id=>$parent) {
            $messages[] = ['id'=>$id, 'parent_id'=>$parent, 'occurred_at'=>"2026-10-28 14:0$id:00",
                'parent_note'=>$parent ? ['page'=>1, 'occurred_at'=>$messages[$parent-1]['occurred_at']] : null,
                'body_html'=>"<p>Fixture note $id</p>"] + $messages[1];
        }
        // Only the longer thread spans this exchange. Message 1 is outside both.
        $markedReply = "Thank you!\n\n> On Dec 18, 2026, at 1:03 PM, $mailbox wrote:\n>\n> Sample team message\n\nOne more question";
        array_splice($messages, 2, 0, [
            ['id'=>8, 'occurred_at'=>'2026-10-28 14:01:00', 'body_text'=>$markedReply] + $messages[0],
            ['id'=>9, 'occurred_at'=>'2026-10-28 14:02:00', 'direction'=>'outbound',
                'sender_name'=>'Sample team', 'body_html'=>'<p>We will check.</p>', 'forwards'=>[]] + $messages[0],
        ]);
        $teamQuotes[8] = audienceInboxTeamQuote($markedReply,$mailbox);
        $list['items'][0]['message_count'] = count($messages);
    }
}
if (($argv[1]??'')==='campaign-review') {
    $messages=[['occurred_at'=>$thread['last_activity_at'],'forwards'=>[], 'body_text'=>$thread['preview']]+$messages[0]];
    $teamQuotes=[];
}
$messageTotal=count($messages);$messagePage=1;$messageSize=25;$before=0;
$noteTotal=count(array_filter($messages, static fn($m) => $m['direction']==='comment'));
$forwardMessages=$threadId?[$messages[0]+['email_subject'=>$items[0]['subject']]]:[];
$forwardUsers=[['id'=>11,'username'=>'Alex','email'=>'alex@example.test'],['id'=>12,'username'=>'Sam','email'=>'sam@example.test']];
$replyTaskUsers=$forwardUsers;
$forwardRequirement=null;$settings=[];$readiness=['ready'=>false,'reasons'=>['Replies are disabled in this fixture']];$replyReasons=[];
if (($argv[1]??'')==='send-ready') $readiness=['ready'=>true,'reasons'=>[]];
$config=['endpoint'=>$url(),'thread'=>$threadId,'draftWorkspace'=>$draftWorkspace,'lastMessage'=>$messageTotal,'draft'=>$draftId,'draftVersion'=>$draft['version']??0,'browserAlerts'=>false,'notifications'=>[]];
echo '<!doctype html><html lang="en">';
renderPageHead('Mobile Inbox fixture',['styles'=>['assets/css/pages/audience.min.css','assets/css/pages/audience-inbox.min.css'],'scripts'=>['assets/js/audience.min.js','assets/js/audience-inbox.min.js']]);
require __DIR__.'/../../src/templates/audience/inbox.php';
echo '</html>';
