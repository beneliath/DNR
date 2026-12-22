<?php
declare(strict_types=1);
if(getenv('DNR_INTEGRATION_TEST')!=='1'||getenv('DNR_INTEGRATION_TARGET')!=='disposable')exit("Disposable suite required.\n");
require_once $source.'/audience_delivery_lifecycle.php';

(function () use ($ib,$editor,$reviewer,$inboxPath,$inboxCsrf,$suffix,$png) {
    $sender='forward-contact-'.$suffix.'@example.test';
    $person=$ib->savePerson(['email'=>$sender,'email_status'=>'unsubscribed','first_name'=>'Taylor','last_name'=>'Rivera']);
    $expectedTitle = 'Reply to Email from Audience Connection: Taylor Rivera';
    $thread=$ib->inboxReceive('email',0,$sender,'Original sender','First subject','Message to forward',hash('sha256',$sender),true,
        [],0,[audienceInboxAttachment('Small image.png',$png,false)]);
    $original=(int)$ib->inboxThread($thread)['last_inbound_id'];
    $ib->inboxReceive('email',0,$sender,'Original sender','Different subject','Other email body',hash('sha256',$sender.'-2'),true,[],$thread);
    $note=$ib->inboxComment($thread,'<p>Private team discussion</p>');
    for($i=1;$i<10;$i++)$ib->inboxComment($thread,'<p>Follow-up note</p>');
    $notesPage=$editor($inboxPath.'&thread='.$thread.'&message_size=10');
    audienceHttpExpect(str_contains($notesPage['body'],'data-open-dialog="inbox-forward-dialog"')&&str_contains($notesPage['body'],'<strong>Different subject</strong>'),'A page of internal notes can still forward the most recent incoming email');

    $ids=[];$addresses=[];
    foreach(['editor','reviewer','unverified'] as $kind){
        $addresses[]=$address="forward-$kind-$suffix@example.test";
        $ib->write('INSERT INTO users(username,password,role,email,email_verified_at,task_digest_enabled) VALUES (?,?,?,?,?,0)',
            ["forward-$kind-$suffix",'!', $kind==='reviewer'?'reviewer':'editor',$address,$kind==='unverified'?null:gmdate('Y-m-d H:i:s')]);
        $ids[]=(int)$ib->db->insert_id;
    }
    $page=$editor($inboxPath.'&thread='.$thread);
    preg_match('/name="forward_key" value="([a-f0-9]{32})"/',$page['body'],$key);
    audienceHttpExpect(isset($key[1])&&str_contains($page['body'],$addresses[1])&&!str_contains($page['body'],$addresses[2]),'Forward dialog lists only verified current MOED mailboxes');
    $forwardNote="Please check <details> & follow up.\r\nThank you!";
    $form=['action'=>'inbox_forward','csrf_token'=>$inboxCsrf,'format'=>'json','forward_key'=>$key[1],'forward_note'=>$forwardNote,
        'thread_id'=>$thread,'message_id'=>$original,'recipient_ids'=>[$ids[0],$ids[1],$ids[0]]];
    $post=static fn(array $changes=[])=>$editor($inboxPath,array_replace($form,$changes));
    audienceHttpExpect($reviewer($inboxPath,$form)['status']===403&&$post(['csrf_token'=>'bad'])['status']===400,'Forward requires Inbox permission and CSRF');
    foreach([['recipient_ids'=>[]],['recipient_ids'=>[$ids[0],$ids[2]]],['recipient_ids'=>['external@example.test']],['message_id'=>$note],
        ['forward_note'=>['invalid']],['forward_note'=>str_repeat('x',AUDIENCE_INBOX_INTERNAL_NOTE_MAX+1)]] as $invalid){
        audienceHttpExpect($post($invalid)['status']===422,'Invalid recipient sets and private notes cannot be forwarded');
    }
    $retry=$post(['format'=>'','recipient_ids'=>[]]);
    audienceHttpExpect(str_contains($retry['body'],'data-reopen-dialog')&&str_contains($retry['body'],'Please check &lt;details&gt; &amp; follow up.'),'The dialog safely restores the forwarding note after validation');
    audienceHttpExpect(!$ib->one('SELECT service_mail_id FROM marketing_inbox_forwards WHERE message_id=?',[$original]),'Invalid requests enqueue no partial copies');
    $priorMode=getenv('DNR_MAIL_TRANSPORT');
    $first=$post();
    if($priorMode==='smtp'){
        audienceHttpExpect($first['status']===200&&$post()['status']===200,'Submitting the same SMTP forward twice succeeds idempotently');
    }else{
        audienceHttpExpect($first['status']===422&&str_contains($first['body'],'MOED SMTP'),'Log or disabled mail cannot be submitted as a forward');
    }
    putenv('DNR_MAIL_TRANSPORT=smtp');
    try {
        $queue=static fn(string $key,array $users,string $memo='')=>$ib->queueInboxForward($thread,$original,$users,$key,$memo);
        $queue($key[1],$form['recipient_ids'],$forwardNote);$queue($key[1],$form['recipient_ids'],$forwardNote);
        $jobs=$ib->all('SELECT s.* FROM marketing_service_mail s JOIN marketing_inbox_forwards f ON f.service_mail_id=s.id WHERE f.message_id=? ORDER BY s.id',[$original]);
        audienceHttpExpect(count($jobs)===2&&$ib->inboxForwardStates([$thread])[$thread]==='pending','Two distinct recipients have independent pending receipts');
        $conversation=$inboxPath.'&thread='.$thread.'&message_size=25';
        audienceHttpExpect(!str_contains($editor($conversation)['body'],'class="inbox-message-forwards"'),'Queued forwards have no sent entries in the conversation');
        $profile='audience.php?view=contact&id='.$person.'&activity_type=inbox_forward';
        $pending=$editor($profile);
        audienceHttpExpect(str_contains($pending['body'],'Queued For:')&&!str_contains($pending['body'],'<h3>Email Forwarded</h3>'),'Queued mail is not shown as forwarded');

        $frozen=json_decode(\Dnr\Security\ApplicationKey::open($jobs[0]['payload_ciphertext']),true)['message'];
        foreach($jobs as $job){
            $copy=json_decode(\Dnr\Security\ApplicationKey::open($job['payload_ciphertext']),true)['message'];
            audienceHttpExpect(str_contains($copy['text'],"\n\nPlease check <details> & follow up.\nThank you!\n\n---------- Forwarded email ----------"),'Each copy includes the multiline note above the original');
        }
        $ib->write('UPDATE users SET email_verified_at=NULL WHERE email=?',[$frozen['email']]);
        $denied=false;
        try{audienceInboxServiceReady($ib->db,$jobs[0],$frozen);}catch(DomainException){$denied=true;}
        audienceHttpExpect($denied,'Dispatch rechecks a recipient whose mailbox is no longer verified');
        $ib->write('UPDATE users SET email_verified_at=UTC_TIMESTAMP() WHERE email=?',[$frozen['email']]);

        audienceHttpExpect(!isset($frozen['ses_binding'])&&!isset($frozen['from_email'])&&$frozen['subject']==='Fwd: First subject'
            &&str_contains($frozen['text'],'Message to forward')&&!str_contains($frozen['text'],'Other email body')&&!str_contains($frozen['text'],'Private team discussion'),
            'The encrypted copy retains only the selected message and leaves sender configuration to the SMTP worker');
        // Here we exercise the HTTP views against accepted receipts. The separate
        // dispatch-role test below uses a real loopback SMTP exchange for its receipts.
        $forwardTimes=['2026-11-16 15:42:03','2026-11-16 15:44:18'];
        foreach($jobs as $index=>$job)$ib->write("UPDATE marketing_service_mail SET state='accepted',delivery_started_at=? WHERE id=?",[$forwardTimes[$index],$job['id']]);
        $sent=array_slice($addresses,0,2);
        $detail=$editor($conversation);
        audienceHttpExpect(!str_contains($detail['body'],'Please check')&&!str_contains($editor($profile)['body'],'Please check'),'Forwarding notes are private to the recipients');
        $dom=new DOMDocument();
        $dom->loadHTML($detail['body'], LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath=new DOMXPath($dom);
        $allForwards=$xpath->query('//ul[@class="inbox-message-forwards"]/li');
        $originalForwards=$xpath->query('//article[@id="message-'.$original.'"]/ul[@class="inbox-message-forwards"]/li');
        audienceHttpExpect($allForwards->length===2&&$originalForwards->length===2,'Only the original email displays the accepted forwards');
        foreach($originalForwards as $index=>$row){
            audienceHttpExpect($xpath->evaluate('string(strong)',$row)===$sent[$index]
                &&$xpath->evaluate('string(time/@datetime)',$row)===str_replace(' ','T',$forwardTimes[$index]).'Z',
                'Each recipient is paired with its own send time');
        }
        $accepted=$editor($profile);
        audienceHttpExpect(substr_count($accepted['body'],'<h3>Email Forwarded</h3>')===1&&str_contains($accepted['body'],implode(', ',$sent))&&str_contains($accepted['body'],'First subject'),'One connection activity entry lists both forwarded addresses and the selected subject');
        audienceHttpExpect(!str_contains($reviewer($profile)['body'],$addresses[0]),'Inbox recipient history stays private to Inbox staff');
        audienceHttpExpect(str_contains($editor($inboxPath)['body'],'data-forward-state="forwarded" data-forward-thread="'.$thread.'"'),'The Conversations row retains its forwarded icon');

        $queue(bin2hex(random_bytes(16)),[$ids[0]]);
        $plain=$ib->one("SELECT s.payload_ciphertext FROM marketing_service_mail s JOIN marketing_inbox_forwards f ON f.service_mail_id=s.id WHERE f.message_id=? AND s.state='queued'",[$original]);
        $plainText=json_decode(\Dnr\Security\ApplicationKey::open($plain['payload_ciphertext']),true)['message']['text'];
        audienceHttpExpect(str_starts_with($plainText,"Forwarded by $ib->actorLabel\n\n---------- Forwarded email ----------"),'Forwarding without a note keeps the original layout');
        $ib->inboxThreadOperation($thread,(int)$ib->inboxThread($thread)['version'],'trash');
        $states=$ib->all('SELECT s.state FROM marketing_service_mail s JOIN marketing_inbox_forwards f ON f.service_mail_id=s.id WHERE f.message_id=? ORDER BY s.id',[$original]);
        audienceHttpExpect(array_column($states,'state')===['accepted','accepted','cancelled'],'Trash cancels only unsent forwards');
        $ib->inboxThreadOperation($thread,(int)$ib->inboxThread($thread)['version'],'purge');
        audienceHttpExpect(!$ib->one('SELECT service_mail_id FROM marketing_inbox_forwards WHERE message_id=?',[$original])
            &&$ib->one('SELECT payload_ciphertext FROM marketing_service_mail WHERE id=?',[$jobs[0]['id']])['payload_ciphertext']==='','Purge erases forwarded content and recipient associations');
        $workerThread=$ib->inboxReceive('email',0,$sender,'SMTP fixture','SMTP forwarding fixture','Original SMTP fixture body',hash('sha256','smtp-'.$suffix),true,
            [],0,[audienceInboxAttachment('Small image.png',$png,false)]);
        $workerMessage=(int)$ib->inboxThread($workerThread)['last_inbound_id'];
        $ib->queueInboxForward($workerThread,$workerMessage,[$ids[0],$ids[1]],bin2hex(random_bytes(16)),"Please review.\nThanks!");
        $ib->write('UPDATE marketing_service_mail s JOIN marketing_inbox_forwards f ON f.service_mail_id=s.id SET s.next_attempt_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 DAY) WHERE f.audience_id=1 AND f.message_id=?',[$workerMessage]);
        require __DIR__.'/audience_inbox_reply_task_http.php';
        require __DIR__.'/audience_inbox_conversation_actions_http.php';
    }finally{putenv($priorMode===false?'DNR_MAIL_TRANSPORT':'DNR_MAIL_TRANSPORT='.$priorMode);}
})();
