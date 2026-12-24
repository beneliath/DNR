<?php
if(getenv('DNR_INTEGRATION_TEST')!=='1'||getenv('DNR_INTEGRATION_TARGET')!=='disposable')exit("Disposable suite required.\n");
restore_exception_handler(); // Show the failing assertion in the disposable CLI suite.
require_once $source.'/audience_inbox_runtime.php';require_once $source.'/audience_inbox_public.php';require_once $source.'/inbound_email_helpers.php';
$inboxStart=$checks;$inboxPath='audience.php?view=inbox';$inboxPage=$editor($inboxPath);$inboxCsrf=audienceHttpCsrf($inboxPage);
audienceHttpExpect($inboxPage['status']===200&&str_contains($inboxPage['body'],'Choose a Conversation'),'Standalone Inbox renders without selecting a conversation');
foreach(['','&panel=sources','&panel=labels','&panel=templates','&panel=compose','&panel=notifications','&inbox_api=notifications','&inbox_api=recipients&q=fixture']as$tail)audienceHttpExpect($reviewer($inboxPath.$tail)['status']===403,'Reviewer cannot access Inbox private surfaces '.$tail);
foreach(['sources','labels','templates','compose','notifications','drafts']as$panel){$page=$editor($inboxPath.'&panel='.$panel);audienceHttpExpect($page['status']===200&&!preg_match('/(?:Warning|Deprecated|Fatal error):/',$page['body']),'Inbox panel renders '.$panel);}
$sourcePanel=$editor($inboxPath.'&panel=sources');
audienceHttpExpect(!str_contains($sourcePanel['body'],'MOED Correspondence'),'Only source administrators see the Bridge setup');
audienceHttpExpect(!str_contains($sourcePanel['body'],'aria-label="Conversations"')&&str_contains($sourcePanel['body'],'inbox-has-panel'),'Settings use the full work area without a conversation-list column');
audienceHttpExpect($editor($inboxPath,['csrf_token'=>$inboxCsrf,'format'=>'json','action'=>'inbox_prepare_route'])['status']===403,'Editors cannot prepare receiving addresses');
$settingsInput=['version'=>1,'title'=>'Contact us','intro'=>'Get in touch','button'=>'Send Message','success'=>'Message received','contact_enabled'=>'1','survey_replies'=>'1'];
audienceHttpExpect($editor($inboxPath,['csrf_token'=>$inboxCsrf,'format'=>'json','action'=>'inbox_sources']+$settingsInput)['status']===403,'Only administrator configures sources');
audienceHttpExpect($admin($inboxPath,['csrf_token'=>'invalid','action'=>'inbox_sources']+$settingsInput)['status']===400,'Inbox writes require CSRF');
$adminInbox=$admin($inboxPath);$adminInboxCsrf=audienceHttpCsrf($adminInbox);$saved=$admin($inboxPath,['csrf_token'=>$adminInboxCsrf,'action'=>'inbox_sources']+$settingsInput);audienceHttpExpect($saved['status']===302,'Administrator connects native contact and survey sources');
$beforeRouteSettings=$conn->query('SELECT gateway_confirmed,campaign_replies,survey_replies FROM marketing_inbox_settings WHERE audience_id=1')->fetch_assoc();
audienceHttpExpect($admin($inboxPath,['csrf_token'=>$adminInboxCsrf,'action'=>'inbox_prepare_route'])['status']===302,'Administrator prepares an account receiving address');
audienceHttpExpect($conn->query('SELECT gateway_confirmed,campaign_replies,survey_replies FROM marketing_inbox_settings WHERE audience_id=1')->fetch_assoc()===$beforeRouteSettings,'Preparing a route does not connect sources');
$sourcePanel=$admin($inboxPath.'&panel=sources');
audienceHttpExpect(str_contains($sourcePanel['body'],'MOED Correspondence') && str_contains($sourcePanel['body'],'Confirm Email Routing below'),
    'The administrator sees how to label messages and that import requires confirmed routing');
$sieve=preg_replace('/\s+/',' ',html_entity_decode($sourcePanel['body'],ENT_QUOTES|ENT_HTML5,'UTF-8'));
audienceHttpExpect(str_contains($sieve,'fileinto "MessageMonkey Replies"')
    && str_contains($sieve,'anyof ( header :contains "In-Reply-To" [".amazonses.com>", "@amazonses.com>"], '
        .'allof ( not exists "In-Reply-To", header :contains "References" "@replies.message-monkey.invalid>", '
        .'header :contains "References" [".amazonses.com>", "@amazonses.com>"]')
    && substr_count($sieve,'@replies.message-monkey.invalid>')===1,
    'The Proton filter admits direct SES replies and requires a tracking reference for ancestor-only matches');
audienceHttpExpect(str_contains($sourcePanel['body'],'+mm.')&&str_contains($sourcePanel['body'],'Waiting for a receiving test'),'Sources displays the account-bound test address and honest receiving status');
try{$conn->query("UPDATE marketing_inbox_route_receipts SET sender_verified=1 WHERE 1=0");throw new RuntimeException('Web identity rewrote receiving evidence');}catch(mysqli_sql_exception $e){audienceHttpExpect($e->getCode()===1142,'Web identity cannot rewrite existing receiving evidence');}
require_once $source.'/inbound_ingestion_helpers.php';require_once $source.'/audience_inbox_runtime.php';
$probeStore=new AudienceStore($conn,1,0,'Receiving test');$probeAddress=$probeStore->inboxRoutingStatus()['address'];
audienceHttpExpect(!protonCorrespondenceEnabled($conn),'Label import waits for an administrator to confirm routing');
$probeThreads=(int)$conn->query('SELECT COUNT(*) n FROM marketing_inbox_threads WHERE audience_id=1')->fetch_assoc()['n'];
$priorAuthServers=getenv('DNR_INBOUND_TRUSTED_AUTH_SERVERS');putenv('DNR_INBOUND_TRUSTED_AUTH_SERVERS=mx.qualification.test');
try{
    $probeRaw="From: qualification@example.test\r\nTo: $probeAddress\r\nMessage-ID: <receiving-before-connect@example.test>\r\nSubject: Receiving test\r\nAuthentication-Results: mx.qualification.test; dmarc=pass header.from=example.test\r\n\r\nReceiving test";
    $probe=storeInboundEmailMessage($conn,'file','receiving-before-connect',parseInboundEmail($probeRaw),inboundEmailGatewayAddress());
    audienceHttpExpect(processAudienceInboxInbound($conn,(int)$probe['id'])==='review','A receiving test stays in review until an administrator connects its source');
    audienceHttpExpect($probeStore->inboxRoutingStatus()['verified_at']!==null,'Authenticated receiving evidence is available before a source is connected');
    audienceHttpExpect((int)$conn->query('SELECT COUNT(*) n FROM marketing_inbox_threads WHERE audience_id=1')->fetch_assoc()['n']===$probeThreads&&!(int)$conn->query('SELECT gateway_confirmed FROM marketing_inbox_settings WHERE audience_id=1')->fetch_assoc()['gateway_confirmed'],'Receiving verification creates no conversation and cannot activate a source');
}finally{putenv($priorAuthServers===false?'DNR_INBOUND_TRUSTED_AUTH_SERVERS':'DNR_INBOUND_TRUSTED_AUTH_SERVERS='.$priorAuthServers);}
$actor=(int)$conn->execute_query('SELECT id FROM users WHERE username=?',['audience-editor-'.$suffix])->fetch_assoc()['id'];$ib=new AudienceStore($conn,1,$actor,'Inbox editor');
$conn->query("INSERT INTO marketing_contacts(audience_id,email,first_name,email_status,notes) VALUES (1,'inbox-person@example.test','Inbox','subscribed','')");$inboxPerson=(int)$conn->insert_id;$inboxAudience=$ib->one('SELECT * FROM marketing_audiences WHERE id=1');
$profilePath='audience.php?view=contact&id='.$inboxPerson;
audienceHttpExpect(str_contains($editor($profilePath)['body'],'>Correspondence <span class="list-count-badge">0</span>'),
    'Overview shows a zero correspondence count for a new connection');
$key=hash('sha256','inbox-fixture');$tid=$ib->inboxReceive('direct',0,'inbox-person@example.test','Inbox sender','Thread subject','Original message',$key,true,[],0,[],false,'<inbox-original@example.test>');
audienceHttpExpect($ib->inboxReceive('direct',0,'inbox-person@example.test','','Changed duplicate','Duplicate',$key,true)===$tid&&count($ib->inboxMessages($tid))===1,'Replay does not append or modify inbound message');
$seen=(int)$ib->inboxThread($tid)['last_message_id'];
$beforeReply=$editor($inboxPath.'&thread='.$tid);
audienceHttpExpect(str_contains($beforeReply['body'],'class="inbox-message-count">1 message</span>'),'The first message has a singular count');
audienceHttpExpect(str_contains($beforeReply['body'],'"lastMessage":'.$seen.','),'Automatic read uses the newest visible item');
$reply=$ib->inboxReceive('email',0,'inbox-person@example.test','','Re: subject','Thread reply',hash('sha256','reply'),true,['<inbox-original@example.test>']);audienceHttpExpect($reply===$tid,'Reference and exact sender join existing conversation');
$later=(int)$ib->inboxThread($tid)['last_message_id'];
$ib->write("INSERT IGNORE INTO marketing_inbox_notifications(audience_id,user_id,thread_id,message_id,kind) VALUES(1,?,?,?,'inbound')",[$actor,$tid,$later]);
$readAction=['csrf_token'=>$inboxCsrf,'format'=>'json','action'=>'inbox_read','thread_id'=>$tid,'read'=>1,'through'=>$seen];
$readResponse=$editor($inboxPath,$readAction);
$readState=fn()=>(int)$ib->one('SELECT last_read_id FROM marketing_inbox_read_state WHERE thread_id=? AND user_id=?',[$tid,$actor])['last_read_id'];
audienceHttpExpect($readResponse['status']===200 && $readState()===$seen
    && $ib->one('SELECT id FROM marketing_inbox_notifications WHERE user_id=? AND message_id=? AND read_at IS NULL',[$actor,$later]),
    'An unseen message arriving before auto-read retains its notification');
$ib->inboxMarkRead($tid,true,$later);
$editor($inboxPath,$readAction);
audienceHttpExpect($readState()===$later,'Delayed reads cannot move the cursor backwards');
$history=$editor($inboxPath.'&thread='.$tid.'&before='.$later);
audienceHttpExpect(str_contains($history['body'],'"lastMessage":0,'),'History pages do not mark newer messages read');
$unknown=$ib->inboxReceive('contact',0,'inbox-person@example.test','Claimed sender','Unverified contact','Claimed identity',hash('sha256','unverified'),false);audienceHttpExpect($ib->inboxThread($unknown)['contact']===null,'Anonymous form does not inherit an existing contact identity');
$comment=$ib->inboxComment($tid,'<p>Private team note</p>');$ib->inboxComment($tid,'<p>Private reply</p>',$comment);
$label=$ib->saveInboxNamed('label',['name'=>'Stage6 label']);$thread=$ib->inboxThread($tid);$ib->inboxThreadOperation($tid,(int)$thread['version'],'labels',['labels'=>[$label]]);
audienceHttpExpect((int)$ib->inboxList(['label'=>$label])['total']===1,'Label filter uses native assignments');
$filteredInbox=$inboxPath.'&source=direct&label='.$label;
$workspace=$editor($filteredInbox);
audienceHttpExpect($workspace['status']===200&&str_contains($workspace['body'],'"thread":0')&&!str_contains($workspace['body'],'data-inbox-inline')&&str_contains($workspace['body'],'Choose a Conversation'),'Filtered Inbox leaves conversations unselected until the user chooses one');
$openedWorkspace=$editor($filteredInbox.'&thread='.$tid);audienceHttpExpect(str_contains($openedWorkspace['body'],'data-inbox-inline')&&str_contains($openedWorkspace['body'],'Mark as Unread'),'An explicitly chosen conversation opens with reply and unread controls');
audienceHttpExpect(str_contains($workspace['body'],'class="inbox-message-count">4 messages</span>')
    && str_contains($openedWorkspace['body'],'data-inbox-history-count>4 messages</span>')
    && str_contains($openedWorkspace['body'],'id="inbox-notes-count">2</span>')
    && str_contains($openedWorkspace['body'],'id="inbox-email-count">2</span>')
    && str_contains($openedWorkspace['body'],'href="#inbox-reply"')
    && str_contains($openedWorkspace['body'],'id="inbox-reply"'),
    'Conversation cards count the full history including notes and the toolbar links to the reply editor');
audienceHttpExpect(str_contains($workspace['body'],'inbox-label-tag">Stage6 label')&&preg_match('/<span class="inbox-date">\d{4}-\d{2}-\d{2}<\/span> <span class="inbox-clock"><svg .*?<\/svg><span>\d{1,2}:\d\d [AP]M /',$workspace['body']),'Conversation list shows assigned labels and full year-first timestamps with a clock');
$thread=$ib->inboxThread($tid);$completed=$editor($filteredInbox,['csrf_token'=>$inboxCsrf,'action'=>'inbox_thread','thread_id'=>$tid,'version'=>$thread['version'],'operation'=>'done']);
audienceHttpExpect($completed['status']===302&&str_contains($completed['headers'],'source=direct')&&str_contains($completed['headers'],'label='.$label)&&!str_contains($completed['headers'],'thread='),'Completing a conversation returns to its filtered queue');
$thread=$ib->inboxThread($tid);$ib->inboxThreadOperation($tid,(int)$thread['version'],'todo');
$unreadResult=$editor($filteredInbox,['csrf_token'=>$inboxCsrf,'action'=>'inbox_read','thread_id'=>$tid,'read'=>'0']);
audienceHttpExpect($unreadResult['status']===302&&str_contains($unreadResult['headers'],'selection=none'),'Mark unread clears the reader selection');
$unselected=$editor($filteredInbox.'&selection=none');
audienceHttpExpect(str_contains($unselected['body'],'"thread":0')&&str_contains($unselected['body'],'Choose a Conversation'),'An explicitly cleared selection does not reopen and reread the conversation');
$thread=$ib->inboxThread($tid);$stale=false;try{$ib->inboxThreadOperation($tid,1,'done');}catch(InvalidArgumentException){$stale=true;}audienceHttpExpect($stale,'Stale status updates are rejected');
$ib->inboxMarkRead($tid,true);audienceHttpExpect((int)$ib->inboxList(['label'=>$label,'unread'=>'1'])['total']===0,'Read state belongs to current user');$ib->inboxMarkRead($tid,false);
$owner=new AudienceStore($conn,1,$actor+1,'Other user');$privateDraft=$ib->saveInboxDraft(['contact_id'=>$inboxPerson,'subject'=>'Hello *|FNAME|*','body_html'=>'<p>Personal message</p>','include_optout'=>'1']);$denied=false;try{$owner->inboxDraft($privateDraft);}catch(InvalidArgumentException){$denied=true;}audienceHttpExpect($denied,'Draft privacy applies across users in same account');
$unknownDraft=$ib->saveInboxDraft(['thread_id'=>$unknown,'subject'=>'Reply to claimed sender','body_html'=>'<p>Unsent</p>']);$unknownPage=$editor($inboxPath.'&panel=compose&draft='.$unknownDraft);audienceHttpExpect($unknownPage['status']===200&&str_contains($unknownPage['body'],'<strong>inbox-person@example.test</strong>'),'Saved draft retains unlinked thread recipient display');
$draftPage=$editor($inboxPath.'&panel=drafts');$draftDoc=new DOMDocument();@$draftDoc->loadHTML($draftPage['body']);$draftXPath=new DOMXPath($draftDoc);
audienceHttpExpect(str_contains($draftPage['body'],'aria-label="Conversations"')&&str_contains($draftPage['body'],'inbox-draft-workspace')&&!str_contains($draftPage['body'],'inbox-has-panel'),'Drafts use the shared conversation list and content panes');
audienceHttpExpect($draftXPath->query('//form[@data-inbox-compose]')->length===0&&str_contains($draftPage['body'],'Choose a Draft'),'Drafts wait for an explicit selection and display guidance');
audienceHttpExpect(!in_array($privateDraft,array_map('intval',array_column($owner->inboxDrafts(),'id')),true),'The draft list excludes another user’s private drafts');
$searchedDrafts=$editor($inboxPath.'&panel=drafts&draft_q=Hello');$searchDoc=new DOMDocument();@$searchDoc->loadHTML($searchedDrafts['body']);$searchXPath=new DOMXPath($searchDoc);
audienceHttpExpect($searchXPath->query('//a[@data-inbox-draft-id]')->length===1&&(int)$searchXPath->query('//a[@data-inbox-draft-id]')->item(0)->getAttribute('data-inbox-draft-id')===$privateDraft&&$searchXPath->query('//form[@data-inbox-compose]')->length===0,'Draft search filters the list without selecting a draft');
$emptyDrafts=$editor($inboxPath.'&panel=drafts&draft_q=no-such-draft-fixture');audienceHttpExpect(str_contains($emptyDrafts['body'],'No Matching Drafts')&&!str_contains($emptyDrafts['body'],'data-inbox-compose'),'Draft search has a safe empty state without opening unrelated content');
$savedDraft=$editor($inboxPath.'&panel=drafts&draft='.$unknownDraft,['csrf_token'=>$inboxCsrf,'format'=>'json','action'=>'inbox_draft_save','draft_id'=>$unknownDraft,'version'=>1,'subject'=>'Reply to claimed sender','body_html'=>'<p>Unsent</p>']);$savedDraftData=json_decode($savedDraft['body'],true);
audienceHttpExpect($savedDraft['status']===200&&str_contains($savedDraftData['redirect']??'','panel=drafts')&&(int)($savedDraftData['draft']['version']??0)===2,'Saving a selected draft keeps the shared Drafts workspace and advances its version');
$discardDraft=$ib->saveInboxDraft(['contact_id'=>$inboxPerson,'subject'=>'Disposable layout draft','body_html'=>'<p>Unsent draft to discard.</p>']);
$discarded=$editor($inboxPath.'&panel=drafts&draft='.$discardDraft,['csrf_token'=>$inboxCsrf,'action'=>'inbox_draft_discard','draft_id'=>$discardDraft,'version'=>1]);
audienceHttpExpect($discarded['status']===302&&str_contains($discarded['headers'],'panel=drafts')&&!in_array($discardDraft,array_map('intval',array_column($ib->inboxDrafts(),'id')),true),'Discarding a draft returns to the remaining private drafts');
$conn->query('UPDATE marketing_ses_settings SET production_access=0 WHERE audience_id=1');$beforeMail=(int)$ib->one('SELECT COUNT(*) n FROM marketing_service_mail')['n'];$gated=false;try{$ib->queueInboxDraft($privateDraft,1,$inboxAudience);}catch(InvalidArgumentException){$gated=true;}audienceHttpExpect($gated&&(int)$ib->one('SELECT COUNT(*) n FROM marketing_service_mail')['n']===$beforeMail,'AWS gate prevents queue creation');
$conn->query("UPDATE marketing_ses_settings SET enabled=1,production_access=1,sending_enabled=1,max_daily=100000,max_rate=10,check_state='ready',checked_at=UTC_TIMESTAMP(),subscription_arn='arn:fixture-confirmed' WHERE audience_id=1");$conn->query('UPDATE marketing_inbox_settings SET gateway_confirmed=1 WHERE audience_id=1');
$queued=$ib->queueInboxDraft($privateDraft,1,$inboxAudience);$again=$ib->queueInboxDraft($privateDraft,1,$inboxAudience);audienceHttpExpect($queued===$again,'Double submission yields one encrypted queue item');
require __DIR__.'/audience_inbox_notes_http.php';
$correspondencePath=$profilePath.'&tab=correspondence';
$pendingHistory=$editor($correspondencePath);
audienceHttpExpect(str_contains($pendingHistory['body'],'panel=compose&amp;contact='.$inboxPerson.'" target="_blank" rel="noopener"'),
    'Send an Inbox Message opens the selected connection’s composer in a separate tab');
audienceHttpExpect($pendingHistory['status']===200 && str_contains($pendingHistory['body'],'aria-current="page">Correspondence <span class="list-count-badge">1</span>')
    && str_contains($pendingHistory['body'],'Thread subject') && str_contains($pendingHistory['body'],'Received from')
    && !str_contains($pendingHistory['body'],'Original message') && !str_contains($pendingHistory['body'],'Hello Inbox'),
    'Correspondence links an incoming conversation before a reply and hides bodies and unsent mail');
$job=$ib->one('SELECT * FROM marketing_service_mail WHERE id=?',[$queued['service_mail_id']]);$frozen=json_decode(\Dnr\Security\ApplicationKey::open($job['payload_ciphertext']),true)['message'];audienceHttpExpect(str_contains($frozen['text'],'Personal message')&&$frozen['subject']==='Hello Inbox'&&str_contains($frozen['reply_to'],'+mm.'),'Queue freezes resolved personalization and signed thread route');
$ready=false;audienceInboxServiceReady($conn,$job,$frozen);$ready=true;audienceHttpExpect($ready,'Worker revalidates eligible recipient and staff');
$conn->execute_query("UPDATE marketing_contacts SET email_status='non-subscribed' WHERE id=?",[$inboxPerson]);
$denied=false;
try { audienceInboxServiceReady($conn,$job,$frozen); } catch (DomainException) { $denied=true; }
audienceHttpExpect($denied,'An outbound-only thread is not a reply, even after the queue has assigned a thread ID');
$conn->execute_query("UPDATE marketing_contacts SET email_status='unsubscribed' WHERE id=?",[$inboxPerson]);$denied=false;try{audienceInboxServiceReady($conn,$job,$frozen);}catch(DomainException){$denied=true;}audienceHttpExpect($denied,'Worker blocks consent revoked after queue creation');$conn->execute_query("UPDATE marketing_contacts SET email_status='subscribed' WHERE id=?",[$inboxPerson]);
$thread=$ib->inboxThread($queued['thread_id']);$ib->inboxThreadOperation((int)$thread['id'],(int)$thread['version'],'trash');audienceHttpExpect($ib->one('SELECT state FROM marketing_service_mail WHERE id=?',[$job['id']])['state']==='cancelled','Moving thread to Trash cancels unsent queue entries');$thread=$ib->inboxThread((int)$thread['id']);$ib->inboxThreadOperation((int)$thread['id'],(int)$thread['version'],'restore');
audienceHttpExpect(!in_array((int)$queued['thread_id'],array_map('intval',array_column($ib->personCorrespondence($inboxPerson,1,25)['rows'],'thread_id')),true),'A cancelled send stays out of Correspondence after restore');
$replyDraft=$ib->saveInboxDraft(['thread_id'=>$queued['thread_id'],'subject'=>'Re: Hello Inbox',
    'from_name'=>'Reply sender','body_html'=>'<p>Private follow-up</p>']);
$queuedReply=$ib->queueInboxDraft($replyDraft,1,$inboxAudience);
$token=bin2hex(random_bytes(32));$conn->execute_query('INSERT INTO marketing_inbox_optout_tokens(token_hash,audience_id,email_hash,expires_at) VALUES (?,1,?,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 DAY))',[hash('sha256',$token),hash('sha256','inbox-person@example.test')]);audienceHttpExpect(audienceInboxOptout($conn,$token,false)&&!$ib->one('SELECT optout_at FROM marketing_inbox_preferences WHERE audience_id=1 AND email_hash=?',[hash('sha256','inbox-person@example.test')])['optout_at'],'GET opt-out confirmation is read only');audienceInboxOptout($conn,$token,true);audienceHttpExpect(count($ib->inboxRecipientEligibility(['contact_id'=>$inboxPerson,'thread_id'=>0])['reasons'])===1&&$ib->person($inboxPerson)['email_status']==='subscribed','Inbox opt-out is independent from newsletter consent');
// The receiving gateway authenticates the sender; test fixtures never contact a provider.
putenv('DNR_INBOUND_TRUSTED_AUTH_SERVERS=mx.inbox.test');$gateway=$ib->inboxReplyRoute('direct');
$raw="Authentication-Results: mx.inbox.test; dmarc=pass header.from=example.test\r\nFrom: Inbox sender <inbox-person@example.test>\r\nTo: $gateway\r\nSubject: Native gateway reply\r\nMessage-ID: <gateway-inbox@example.test>\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\nAuthenticated gateway message";
$parsed=parseInboundEmail($raw);$stored=storeInboundEmailMessage($conn,'file','inbox-fixture',$parsed,inboundEmailGatewayAddress());audienceHttpExpect(processInboundEmailMessage($conn,$stored['id'])==='processed','Signed authenticated message routes to Inbox');audienceHttpExpect(processInboundEmailMessage($conn,$stored['id'])==='processed','Gateway processing replay is idempotent');
$spoof=parseInboundEmail(str_replace(['gateway-inbox@example.test','dmarc=pass'],['gateway-spoof@example.test','dmarc=fail'],$raw));$stored=storeInboundEmailMessage($conn,'file','inbox-spoof',$spoof,inboundEmailGatewayAddress());audienceHttpExpect(processInboundEmailMessage($conn,$stored['id'])==='review','Untrusted sender is quarantined for review');
// A previously held campaign reply has the subscriber's address and can quote a real conversation.
$campaignAddress = $ib->inboxReplyRoute('email');
$campaignRouteId = (int)$ib->one("SELECT id FROM marketing_inbox_routes WHERE audience_id=1 AND source='email' AND reference_id=0")['id'];
$campaignRaw = "From: inbox-person@example.test\r\nTo: $campaignAddress\r\nSubject: Held campaign reply\r\n"
    ."Message-ID: <held-campaign@example.test>\r\nReferences: <inbox-original@example.test>\r\n"
    ."Authentication-Results: mx.inbox.test; dmarc=none header.from=example.test\r\n\r\nCampaign reply for review";
$held = storeInboundEmailMessage($conn,'file','held-campaign',parseInboundEmail($campaignRaw,'2026-10-01T12:30:00Z'),inboundEmailGatewayAddress());
$ib->write("UPDATE inbound_email_messages SET status='review' WHERE id=?",[$held['id']]);
$ib->write("INSERT INTO marketing_inbox_route_receipts(audience_id,inbound_id,route_id,sender_verified,authentication_method,received_at) VALUES (1,?,?,0,'unverified','2026-10-01 12:30:00')",[$held['id'],$campaignRouteId]);
$preferencesBefore = $ib->one('SELECT * FROM marketing_inbox_preferences WHERE audience_id=1 AND email_hash=?',[audienceDispatchEmailHash('inbox-person@example.test')]);
try {
    processInboundEmailMessage($conn,$held['id'],[],[],$actor);
    throw new RuntimeException('Manual Chron filing accepted a campaign reply for MessageMonkey review');
} catch (InvalidArgumentException $e) {
    audienceHttpExpect(str_contains($e->getMessage(),'belongs in MessageMonkey'),'An old Chron form cannot claim a held campaign reply');
}
audienceHttpExpect(processInboundEmailMessage($conn,$held['id'])==='processed' && processInboundEmailMessage($conn,$held['id'])==='processed','A held campaign reply can be rerouted and retried');
$reviews = $ib->inboxList(['status'=>'review','q'=>'Held campaign reply']);
audienceHttpExpect($reviews['total']===1 && $ib->inboxList(['status'=>'todo','q'=>'Held campaign reply'])['total']===0,'Campaign reply appears once in Needs Review, separate from To do');
$reviewThread = $ib->inboxThread((int)$reviews['items'][0]['id']);
$reviewMessages = $ib->inboxMessages((int)$reviewThread['id']);
audienceHttpExpect($reviewThread['folder']==='review' && !(int)$reviewThread['sender_verified'] && $reviewThread['contact_id']===null
    && count($reviewMessages)===1 && str_starts_with($reviewMessages[0]['occurred_at'],'2026-10-01 12:30:00')
    && $reviewMessages[0]['body_text']==='Campaign reply for review','Review isolates the original reply with its received time and no claimed connection');
audienceHttpExpect($preferencesBefore===$ib->one('SELECT * FROM marketing_inbox_preferences WHERE audience_id=1 AND email_hash=?',[audienceDispatchEmailHash('inbox-person@example.test')])
    && !$ib->one('SELECT id FROM marketing_inbox_notifications WHERE audience_id=1 AND thread_id=?',[$reviewThread['id']]),'A held reply cannot change consent or trigger a new-mail alert');
$reviewJump = $editor($inboxPath.'&reply_email='.$reviewMessages[0]['id']);
audienceHttpExpect($reviewJump['status']===302 && str_contains($reviewJump['headers'],'status=all&'),
    'Reply links keep held mail out of To Do even when its stored status is todo');
$reviewPage = $editor($inboxPath.'&status=review&thread='.$reviewThread['id']);
audienceHttpExpect($reviewPage['status']===200 && str_contains($reviewPage['body'],'Needs Review') && str_contains($reviewPage['body'],'Unverified sender.')
    && str_contains($reviewPage['body'],'Campaign reply for review'),'Editor can read the flagged reply in the Needs Review folder');
$originalPage = $editor('inbound_mail.php?status=all&id='.$held['id']);
audienceHttpExpect(str_contains($originalPage['body'],'Open in Audience Inbox') && !str_contains($originalPage['body'],'Saved to Chron'),'Original source identifies its MessageMonkey destination');
foreach ([
    'wrong-domain'=>preg_replace('/@[^@]+$/','@elsewhere.example',$campaignAddress),
    'wrong-mailbox'=>'other'.substr($campaignAddress,strpos($campaignAddress,'+')),
    'body-only'=>inboundEmailGatewayAddress(),
] as $case=>$to) {
    $rawCase = str_replace([$campaignAddress,'held-campaign@example.test'],[$to,$case.'@example.test'],$campaignRaw)."\r\n".accountMailMarker('M',$campaignRouteId);
    $heldCase = storeInboundEmailMessage($conn,'file','campaign-'.$case,parseInboundEmail($rawCase),inboundEmailGatewayAddress());
    audienceHttpExpect(processInboundEmailMessage($conn,$heldCase['id'])==='review','Only the full campaign recipient address admits unverified mail: '.$case);
}
$ib->inboxThreadOperation((int)$reviewThread['id'],(int)$reviewThread['version'],'done');
audienceHttpExpect($ib->inboxList(['status'=>'review','q'=>'Held campaign reply'])['total']===0 && !(int)$ib->inboxThread((int)$reviewThread['id'])['sender_verified'],'Completing review keeps the sender unverified');
// Existing newsletter replies follow their linked connection through folder changes.
$newsletterThread=$ib->inboxReceive('email',0,'inbox-person@example.test','Newsletter reader',
    'Re: Monthly newsletter','Private reader response',hash('sha256','newsletter-response'),true,
    rfcMessageId:'<newsletter-response@example.test>');
$newsletterHistory=$editor($correspondencePath)['body'];
audienceHttpExpect(str_contains($newsletterHistory,'Re: Monthly newsletter') && str_contains($newsletterHistory,'Email Reply')
    && !str_contains($newsletterHistory,'Private reader response') && !str_contains($newsletterHistory,'Held campaign reply'),
    'Only linked newsletter replies appear in Correspondence, without exposing bodies or matching on address alone');
$ib->inboxReceive('email',0,'inbox-person@example.test','Newsletter reader',
    'Re: Monthly newsletter','Another reply',hash('sha256','newsletter-follow-up'),true,['<newsletter-response@example.test>']);
// The same newsletter conversation can receive replies through different addresses.
$quoteCases = [
    'campaign' => $campaignAddress,
    'campaign-cc' => inboundEmailGatewayAddress()."\r\nCc: ".$campaignAddress,
    'direct' => $gateway,
    'marker-only' => inboundEmailGatewayAddress(),
];
foreach ($quoteCases as $case => $to) {
    $quoteBody = "Reply via $case\r\n\r\nOn Dec 15, 2026, at 1:43\u{202F}PM, team@correspondence.example.test wrote:\r\n\r\nOriginal <newsletter>";
    if ($case === 'marker-only') $quoteBody .= "\r\n".accountMailMarker('M',$campaignRouteId);
    $wire = "In-Reply-To: <newsletter-response@example.test>\r\n".str_replace(
        [$gateway, 'gateway-inbox@example.test', 'Authenticated gateway message'],
        [$to, "quote-$case@example.test", $quoteBody], $raw);
    $receipt = storeInboundEmailMessage($conn,'file','quote-'.$case,parseInboundEmail($wire),inboundEmailGatewayAddress());
    audienceHttpExpect(processInboundEmailMessage($conn,$receipt['id'])==='processed', 'Authenticated quote reaches the Inbox via '.$case);
}
$quoteHistory = strstr($editor($inboxPath.'&status=todo&thread='.$newsletterThread)['body'], '<div class="inbox-messages"');
audienceHttpExpect($quoteHistory && substr_count($quoteHistory,'Original &lt;newsletter&gt;')===4
    && substr_count($quoteHistory,'<details class="inbox-team-quote">')===2
    && str_contains($quoteHistory,'class="inbox-message-text">Reply via campaign</div>')
    && str_contains($quoteHistory,'class="inbox-message-text">Reply via campaign-cc</div>'),
    'Only the exact campaign address in To or Cc folds the team quote and all four originals remain readable');
foreach (['done'=>'done','trash'=>'trash','restore'=>'done'] as $operation=>$folder) {
    $ib->inboxThreadOperation($newsletterThread,(int)$ib->inboxThread($newsletterThread)['version'],$operation);
    $newsletterHistory=$editor($correspondencePath)['body'];
    $newsletterHref='href="'.htmlspecialchars($inboxPath.'&status='.$folder.'&thread='.$newsletterThread).'">';
    audienceHttpExpect(substr_count($newsletterHistory,'Re: Monthly newsletter')===1 && str_contains($newsletterHistory,$newsletterHref),
        'One newsletter link opens the correct Inbox folder in the same tab after '.$operation);
    audienceHttpExpect(str_contains($newsletterHistory,'>Correspondence <span class="list-count-badge">3</span>'),
        'The newsletter thread and two direct threads each count once after '.$operation);
}
// The label cannot associate an unverified From, even when that email is in the audience.
$labelThread=$ib->inboxReceive('direct',AUDIENCE_INBOX_PROTON_LABEL,'inbox-person@example.test','Sender',
    'Review labeled mail','Unverified text',hash('sha256','review-proton-sender'),false);
$heldLabel=$ib->inboxThread($labelThread);
$labelPage=$editor($inboxPath.'&status=review&thread='.$labelThread);
audienceHttpExpect($heldLabel['folder']==='review' && str_contains($labelPage['body'],'MOED Correspondence')
    && str_contains($labelPage['body'],'Unverified sender.') && !str_contains($editor($correspondencePath)['body'],'Review labeled mail'),
    'Needs Review shows the source and holds an unverified message off the profile');
$addSender=['action'=>'inbox_add_sender','csrf_token'=>$inboxCsrf];
audienceHttpExpect(str_contains($labelPage['body'],'Link Matching Connection') && !str_contains($labelPage['body'],'inbox_add_sender')
    && $editor($inboxPath,$addSender+['thread_id'=>$labelThread,'version'=>$heldLabel['version'],'format'=>'json'])['status']===422
    && $ib->person($inboxPerson)['email_status']==='subscribed' && !$ib->inboxThread($labelThread)['contact_id'],
    'An existing connection must be linked explicitly and cannot be overwritten by Add to Audience');
$linkedLabel=$editor($inboxPath.'&status=review&thread='.$labelThread,['action'=>'inbox_link','csrf_token'=>$inboxCsrf,
    'thread_id'=>$labelThread,'version'=>$heldLabel['version']]);
$resolved=$ib->inboxThread($labelThread);
audienceHttpExpect($linkedLabel['status']===302 && $resolved['folder']==='todo' && !(int)$resolved['sender_verified']
    && (int)$resolved['contact_id']===$inboxPerson && str_contains($editor($correspondencePath)['body'],'Review labeled mail'),
    'Linking the reviewed sender adds the thread to Correspondence without asserting verification');
// The sender address, status and source come from the reviewed message and the server, never the form.
$newSenderEmail='first-inquiry@example.test';
$newSenderThread=$ib->inboxReceive('direct',AUDIENCE_INBOX_PROTON_LABEL,$newSenderEmail,'Taylor Reed',
    'First inquiry','Please send details',hash('sha256','new-review-sender'),true);
$newSenderPath=$inboxPath.'&status=review&thread='.$newSenderThread;
$newSenderForm=$addSender+['thread_id'=>$newSenderThread,'version'=>$ib->inboxThread($newSenderThread)['version'],
    'email'=>'forged@example.test','email_status'=>'subscribed','source'=>'Manual Entry','first_name'=>'Forged'];
$newSenderPage=$editor($newSenderPath);
audienceHttpExpect(str_contains($newSenderPage['body'],'Add to Audience as Non-Subscribed')
    && !str_contains($newSenderPage['body'],'Link Matching Connection'), 'Needs Review offers to add a new sender without subscribing');
$reviewDraft=$ib->saveInboxDraft(['thread_id'=>$newSenderThread,'subject'=>'Re: First inquiry','body_html'=>'<p>Here are the details.</p>']);
audienceHttpExpect($ib->inboxRecipientEligibility($ib->inboxDraft($reviewDraft))['reasons']!==[],
    'An unlinked sender cannot receive a draft reply');
audienceHttpExpect($reviewer($newSenderPath,$newSenderForm)['status']===403
    && $editor($newSenderPath,['csrf_token'=>'invalid']+$newSenderForm)['status']===400
    && $editor($newSenderPath,['version'=>0,'format'=>'json']+$newSenderForm)['status']===422
    && $ib->inboxSenderReview($newSenderEmail)['state']==='new','Denied and stale submissions create no audience records');
$newSenderResult=$editor($newSenderPath,$newSenderForm);
$addedThread=$ib->inboxThread($newSenderThread);
audienceHttpExpect($newSenderResult['status']===302 && str_contains($newSenderResult['headers'],'status=todo&thread='.$newSenderThread)
    && $addedThread['folder']==='todo' && $addedThread['contact_id'], 'Adding the sender links the reviewed conversation and opens it in To Do');
$addedSender=$ib->person((int)$addedThread['contact_id']);
audienceHttpExpect($addedSender['email']===$newSenderEmail && $addedSender['first_name']==='Taylor' && $addedSender['last_name']==='Reed'
    && $addedSender['email_status']==='non-subscribed' && !$addedSender['is_archived'] && $addedSender['source']==='sent message to info@'
    && !$ib->inboxRecipients($newSenderEmail),
    'Adding a sender preserves the source and keeps them out of the new-message picker');
audienceHttpExpect($editor($newSenderPath,$newSenderForm+['format'=>'json'])['status']===422
    && (int)$ib->one("SELECT COUNT(*) n FROM marketing_contact_events WHERE contact_id=? AND actor_user_id=? AND event_type='contact_added'",
        [$addedSender['id'],$actor])['n']===1, 'A repeated submission cannot add the reviewed sender twice');
$replyTarget=['contact_id'=>$addedSender['id'],'thread_id'=>$newSenderThread];
audienceHttpExpect(!$ib->inboxRecipientEligibility($replyTarget)['reasons']
    && str_contains($admin($inboxPath.'&thread='.$newSenderThread)['body'],'data-inbox-send>Send Reply')
    && str_contains($editor($inboxPath.'&panel=compose&draft='.$reviewDraft)['body'],'data-inbox-send>'),
    'A linked non-subscribed sender can receive an inline reply or a draft started before review');
$sendDraft=['action'=>'inbox_send','format'=>'json','csrf_token'=>$inboxCsrf,'version'=>1];
$coldDraft=$ib->saveInboxDraft(['contact_id'=>$addedSender['id'],'subject'=>'New message','body_html'=>'<p>New message</p>']);
audienceHttpExpect($editor($inboxPath,$sendDraft+['draft_id'=>$coldDraft,'thread_id'=>$newSenderThread])['status']===422
    && !$ib->inboxDraft($coldDraft)['service_mail_id'],'A posted thread cannot turn a new message into a reply');
$ib->discardInboxDraft($coldDraft,1);
$sentReply=$editor($inboxPath,$sendDraft+['draft_id'=>$reviewDraft]);
$reviewJob=$ib->one('SELECT * FROM marketing_service_mail WHERE id=?',[$ib->inboxDraft($reviewDraft)['service_mail_id']]);
audienceHttpExpect($sentReply['status']===200 && $reviewJob && (int)$reviewJob['contact_id']===(int)$addedSender['id'],
    'The reviewed reply queues for the linked sender');
$reviewMessage=json_decode(\Dnr\Security\ApplicationKey::open($reviewJob['payload_ciphertext']),true)['message'];
audienceHttpExpect(audienceInboxServiceReady($conn,$reviewJob,$reviewMessage)['email']===$newSenderEmail
    && $ib->person((int)$addedSender['id'])['email_status']==='non-subscribed',
    'The worker accepts a direct reply without granting marketing consent');
foreach (['unsubscribed','pending','cleaned'] as $blockedStatus) {
    $ib->write('UPDATE marketing_contacts SET email_status=? WHERE id=?',[$blockedStatus,$addedSender['id']]);
    $denied=false;
    try { audienceInboxServiceReady($conn,$reviewJob,$reviewMessage); } catch (DomainException) { $denied=true; }
    audienceHttpExpect($denied,'A change to '.$blockedStatus.' before delivery blocks the reply');
}
$ib->write("UPDATE marketing_contacts SET email_status='non-subscribed' WHERE id=?",[$addedSender['id']]);
$ib->inboxThreadOperation($newSenderThread,(int)$ib->inboxThread($newSenderThread)['version'],'trash');
// Already-sent Proton text is inert and the profile keeps a single link to the whole conversation.
$protonUiThread = $ib->inboxReceive('direct', AUDIENCE_INBOX_PROTON_LABEL, 'inbox-person@example.test', 'Original sender',
    'Proton conversation title', "Original labeled email\n\nOn Dec 15, 2026, at 1:43 PM, team@correspondence.example.test wrote:\n\nQuoted <newsletter>",
    hash('sha256','proton-ui-parent'), true,
    ['<proton-ui-parent@example.test>'], rfcMessageId: '<proton-ui-parent@example.test>', receivedAt: '2024-01-01 10:00:00');
$protonCopy = parseInboundEmail("From: Sent Identity <team@correspondence.example.test>\r\nTo: inbox-person@example.test\r\n"
    ."Message-ID: <proton-ui-copy@example.test>\r\nIn-Reply-To: <proton-ui-parent@example.test>\r\nSubject: Re: Proton conversation title\r\n\r\nArchived <b>plain text</b>");
$ib->transaction(fn()=>$ib->inboxRecordProtonReply($protonUiThread, $protonCopy, ['<proton-ui-parent@example.test>'],
    $protonCopy['body_text'], [], '2024-01-03 10:00:00'));
$ib->inboxReceive('direct', AUDIENCE_INBOX_PROTON_LABEL, 'inbox-person@example.test', 'Original sender',
    'Proton conversation title', 'Earlier message labeled later', hash('sha256','proton-ui-older'), true,
    ['<proton-ui-parent@example.test>'], receivedAt: '2024-01-02 10:00:00');
$protonPreview = $ib->inboxList(['q'=>'Proton conversation title'])['items'][0];
audienceHttpExpect($protonPreview['direction']==='outbound' && $protonPreview['preview']===$protonCopy['body_text'],
    'An older message labeled later cannot displace a newer sent reply in the Inbox preview');
$protonConversation = strstr($editor($inboxPath.'&status=todo&thread='.$protonUiThread)['body'], '<div class="inbox-messages"');
audienceHttpExpect(substr_count($protonConversation,'<details class="inbox-team-quote">')===1
    && str_contains($protonConversation,'class="inbox-message-text">Original labeled email</div>')
    && str_contains($protonConversation,'Quoted &lt;newsletter&gt;')
    && !str_contains($protonConversation,'include_optout') && !str_contains($protonConversation,'Includes an opt-out link'),
    'The incoming reply stays visible above a closed, escaped team quote and the reply form has no opt-out field');
audienceHttpExpect($protonConversation !== false && str_contains($protonConversation,'Sent via Proton Mail')
    && str_contains($protonConversation,'Archived &lt;b&gt;plain text&lt;/b&gt;')
    && !str_contains($protonConversation,'Not queued')
    && str_contains($protonConversation,'Earlier message labeled later')
    && strpos($protonConversation,'Archived &lt;b&gt;') < strpos($protonConversation,'Earlier message labeled later')
    && strpos($protonConversation,'Earlier message labeled later') < strpos($protonConversation,'Original labeled email'),
    'Externally sent mail shows safe text, correct provenance and newest-first history even after a late import');
$profileCopies = $editor($correspondencePath)['body'];
audienceHttpExpect(substr_count($profileCopies,'Proton conversation title')===1
    && str_contains($profileCopies,'Last sent by Sent Identity') && !str_contains($profileCopies,'Archived &lt;b&gt;'),
    'The profile reports the last Proton reply without copying its body or duplicating the conversation');
foreach (['trash','purge'] as $operation) {
    $ib->inboxThreadOperation($protonUiThread, (int)$ib->inboxThread($protonUiThread)['version'], $operation);
    audienceHttpExpect(str_contains($editor($correspondencePath)['body'],'Proton conversation title')===($operation==='trash'),
        'Proton history follows the existing Trash and permanent removal behavior');
}
// MIME bytes survive ingestion only through the private, validated attachment path.
$png=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/l9sAAAAASUVORK5CYII=');
$multipart=str_replace(['gateway-inbox@example.test',"Content-Type: text/plain; charset=UTF-8\r\n\r\nAuthenticated gateway message"],['gateway-attachment@example.test',"MIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=stage6\r\n\r\n--stage6\r\nContent-Type: text/plain\r\n\r\nAttachment message\r\n--stage6\r\nContent-Type: image/png\r\nContent-Disposition: attachment; filename=pixel.png\r\nContent-Transfer-Encoding: base64\r\n\r\n".base64_encode($png)."\r\n--stage6--\r\n"],$raw);
$parsed=parseInboundEmail($multipart);
$attachmentSource=storeInboundEmailMessage($conn,'file','inbox-attachment',$parsed,inboundEmailGatewayAddress());
audienceHttpExpect(processInboundEmailMessage($conn,$attachmentSource['id'])==='processed','Multipart Inbox message routes normally');
$attachment=$ib->one("SELECT a.id,a.content,m.thread_id FROM marketing_inbox_attachments a JOIN marketing_inbox_messages m ON m.id=a.message_id WHERE m.rfc_message_id='<gateway-attachment@example.test>'");audienceHttpExpect($attachment&&hash_equals($png,$attachment['content']),'Validated attachment retains exact bytes');
audienceHttpExpect($reviewer($inboxPath.'&attachment='.$attachment['id'])['status']===403,'Attachment download checks Inbox role');$download=$editor($inboxPath.'&attachment='.$attachment['id']);audienceHttpExpect($download['status']===200&&str_contains($download['headers'],'Content-Disposition: attachment;')&&hash_equals($png,$download['body']),'Authorized attachment download is forced as a file');
// Hosted forms never create newsletter consent or match a typed identity.
$settings=$ib->inboxSettings();$proof=\Dnr\Security\ApplicationKey::seal(json_encode(['account'=>currentAccountKey(),'version'=>(int)$settings['version'],'issued'=>time()-5,'nonce'=>str_repeat('d',64)],JSON_THROW_ON_ERROR));
$input=['proof'=>$proof,'email'=>'inbox-person@example.test','message'=>'Hosted form fixture','name'=>'Claimed name'];$contactsBefore=(int)$ib->one('SELECT COUNT(*) n FROM marketing_contacts')['n'];audienceInboxSubmitContact($ib,$settings,$input,'192.0.2.1');audienceInboxSubmitContact($ib,$settings,$input,'192.0.2.1');
$formThread=$ib->one("SELECT t.* FROM marketing_inbox_threads t JOIN marketing_inbox_messages m ON m.thread_id=t.id WHERE m.body_text='Hosted form fixture'");audienceHttpExpect($formThread&&$formThread['contact_id']===null&&(int)$ib->one('SELECT COUNT(*) n FROM marketing_contacts')['n']===$contactsBefore,'Public form is idempotent and does not grant newsletter consent or identity');
$priorActorAddress=$ib->one('SELECT email,email_verified_at,display_timezone FROM users WHERE id=?',[$actor]);
try {
$ib->saveInboxNotificationSettings(0,['email_alerts'=>'1']);$conn->execute_query("UPDATE users SET email='inbox-staff@example.test',email_verified_at=UTC_TIMESTAMP() WHERE id=?",[$actor]);$gatewayStore=new AudienceStore($conn,1,0,'Gateway');$alertThread=$gatewayStore->inboxReceive('direct',0,'alert-sender@example.test','','New alert fixture','Private alert body',hash('sha256','alert-fixture'),true);
$alerts=queueAudienceInboxAlerts($conn);audienceHttpExpect($alerts>=1,'Opted-in authorized staff can receive a queued notification');$alert=$ib->one("SELECT * FROM marketing_service_mail WHERE kind='inbox-alert' AND actor_id=? ORDER BY id DESC LIMIT 1",[$actor]);$alertMessage=json_decode(\Dnr\Security\ApplicationKey::open($alert['payload_ciphertext']),true)['message'];audienceHttpExpect(!str_contains($alertMessage['text'],'Private alert body')&&str_contains($alertMessage['text'],'view=inbox'),'Email alert has a scoped link without private message content');
// The same queued alert must follow the user's current preference and the actual retry time.
$instant = new DateTimeImmutable('2026-12-13T00:00:00Z');
foreach (['America/Los_Angeles'=>'daily-email-landscape-light.png', 'America/Chicago'=>'daily-email-landscape.png'] as $zone=>$asset) {
    $conn->execute_query('UPDATE users SET display_timezone=? WHERE id=?', [$zone,$actor]);
    $prepared = audienceInboxServiceReady($conn, $alert, $alertMessage, $instant);
    audienceHttpExpect(str_contains($prepared['html'], '/assets/'.$asset.'?') && !str_contains($prepared['html'], 'Private alert body')
        && $prepared['message_id']===$alertMessage['message_id'], 'Delivery refreshes only the eligible notification for '.$zone);
}
$morning = audienceInboxServiceReady($conn, $alert, $alertMessage, $instant->modify('+6 hours'));
audienceHttpExpect(str_contains($morning['html'], '/assets/daily-email-landscape-light.png?'), 'A retry after local midnight uses daylight');
$ib->inboxMarkRead($alertThread,true);$denied=false;try{audienceInboxServiceReady($conn,$alert,$alertMessage);}catch(DomainException){$denied=true;}audienceHttpExpect($denied,'Read notifications are checked again before delivery');
$conn->execute_query('UPDATE marketing_inbox_notifications SET read_at=NULL WHERE id=?',[$alertMessage['inbox_notification_id']]);audienceInboxServiceReady($conn,$alert,$alertMessage);$alertConversation=$ib->inboxThread($alertThread);$ib->inboxThreadOperation($alertThread,(int)$alertConversation['version'],'trash');$denied=false;try{audienceInboxServiceReady($conn,$alert,$alertMessage);}catch(DomainException){$denied=true;}audienceHttpExpect($denied,'Trash blocks an unread email alert at worker dispatch');audienceHttpExpect(!array_filter($ib->inboxNotifications(),static fn($n)=>(int)$n['thread_id']===$alertThread),'Trash removes the conversation from active notification lists');
} finally {
    $conn->execute_query('UPDATE users SET email=?,email_verified_at=?,display_timezone=? WHERE id=?',[$priorActorAddress['email'],$priorActorAddress['email_verified_at'],$priorActorAddress['display_timezone'],$actor]);
}
// A provider event is accepted only for the frozen account, region, correlation and destination.
$conn->execute_query("UPDATE marketing_service_mail SET delivery_started_at=UTC_TIMESTAMP(),state='uncertain',ses_correlation=?,provider_account_id=?,provider_region=?,recipient_hash=? WHERE id=?",[str_repeat('a',64),$ib->sesSettings()['aws_account_id'],$ib->sesSettings()['region'],hash('sha256','inbox-person@example.test'),$job['id']]);
$mail=['destination'=>['inbox-person@example.test']];$event=fn($destination,$receipt)=>$ib->transaction(fn()=>audienceServiceMailProviderEvent($ib,$ib->sesSettings(),['MessageId'=>$receipt],['destination'=>[$destination]],str_repeat('a',64),'inbox-provider-receipt','delivered',gmdate('Y-m-d H:i:s')));
audienceHttpExpect($event('wrong@example.test','inbox-wrong')==='ignored','Provider event rejects wrong recipient');audienceHttpExpect($event('inbox-person@example.test','inbox-delivered')==='accepted'&&$ib->one('SELECT state FROM marketing_service_mail WHERE id=?',[$job['id']])['state']==='accepted','Signed delivery receipt resolves uncertainty without replay');audienceHttpExpect($event('inbox-person@example.test','inbox-delivered')==='duplicate','Provider event replay is idempotent');
$ib->write("UPDATE marketing_service_mail SET state='accepted',delivery_started_at=UTC_TIMESTAMP() WHERE id=?",[$queuedReply['service_mail_id']]);
$sentHistory=$editor($correspondencePath);
$sentHref='href="'.htmlspecialchars($inboxPath.'&status=todo&thread='.$queued['thread_id']).'"';
audienceHttpExpect($sentHistory['status']===200 && substr_count($sentHistory['body'],$sentHref)===1
    && str_contains($sentHistory['body'],'Hello Inbox') && str_contains($sentHistory['body'],'Last sent by Reply sender')
    && !str_contains($sentHistory['body'],'Personal message') && !str_contains($sentHistory['body'],'audience_inbox_optout.php')
    && !str_contains($sentHistory['body'],'Private follow-up'),'Two accepted sends share one link with the latest sender and no message bodies');
audienceHttpExpect(str_contains($sentHistory['body'],$sentHref.'>'),
    'Opening an Inbox conversation uses the current tab');
$reviewHistory=$reviewer($correspondencePath);
audienceHttpExpect(!str_contains($reviewHistory['body'],'tab=correspondence') && !str_contains($reviewHistory['body'],'Hello Inbox')
    && !str_contains($reviewHistory['body'],'Re: Monthly newsletter')
    && !str_contains($reviewHistory['body'],$sentHref),'Reviewers cannot read Inbox history via the profile URL');
audienceHttpExpect($otherStore->personCorrespondence($inboxPerson,1,25)['total']===0,'Correspondence is scoped to the current audience');
require __DIR__.'/audience_donor_mail_http.php';
// Exercise the actual signature-validation-to-Inbox boundary, rather than only
// calling the Inbox helper with a hand-built array.
$inboxSes=$ib->sesSettings();$inboxSigningKey=openssl_pkey_new(['private_key_bits'=>2048,'private_key_type'=>OPENSSL_KEYTYPE_RSA]);$inboxCsr=openssl_csr_new(['commonName'=>'Inbox SNS boundary fixture'],$inboxSigningKey);$inboxX509=openssl_csr_sign($inboxCsr,null,$inboxSigningKey,1);openssl_x509_export($inboxX509,$inboxCertificate);
$signedInboxEvent=static function(string $notification,string $correlation,string $kind='Delivery')use($inboxSes,$inboxSigningKey):array{
    $payload=['eventType'=>$kind,'mail'=>['sendingAccountId'=>$inboxSes['aws_account_id'],'messageId'=>'inbox-provider-receipt','destination'=>['inbox-person@example.test'],'timestamp'=>gmdate('c'),'tags'=>['moed-receipt'=>[$correlation],'moed-account'=>[hash('sha256',currentAccountKey())]]]];
    $envelope=['Type'=>'Notification','MessageId'=>$notification,'TopicArn'=>$inboxSes['topic_arn'],'Timestamp'=>gmdate('c'),'Message'=>json_encode($payload),'SignatureVersion'=>'2','SigningCertURL'=>'https://'.audienceSnsHost($inboxSes).'/SimpleNotificationService-inbox-fixture.pem','Signature'=>'pending'];
    openssl_sign((new \Aws\Sns\MessageValidator())->getStringToSign(new \Aws\Sns\Message($envelope)),$signature,$inboxSigningKey,OPENSSL_ALGO_SHA256);$envelope['Signature']=base64_encode($signature);return $envelope;
};
$inboxEnvelope=$signedInboxEvent('signed-inbox-delivery',str_repeat('a',64));$inboxCertificateFetch=static fn()=>$inboxCertificate;
audienceHttpExpect(audienceSnsReceive($ib,$inboxEnvelope,$inboxCertificateFetch)==='accepted'&&audienceSnsReceive($ib,$inboxEnvelope,$inboxCertificateFetch)==='duplicate','Verified SNS envelope reaches Inbox delivery recording and deduplicates');
$inboxEventsBefore=(int)$ib->one('SELECT COUNT(*) n FROM marketing_inbox_delivery_events WHERE service_mail_id=?',[$job['id']])['n'];
audienceHttpExpect(audienceSnsReceive($ib,$signedInboxEvent('signed-unmapped-test',str_repeat('e',64)),$inboxCertificateFetch)==='ignored'&&(int)$ib->one('SELECT COUNT(*) n FROM marketing_inbox_delivery_events WHERE service_mail_id=?',[$job['id']])['n']===$inboxEventsBefore,'Verified unmatched receipt is ignored without throwing or creating delivery evidence');
foreach(['&thread='.$tid,'&panel=compose&draft='.$privateDraft]as$tail){$page=$editor($inboxPath.$tail);audienceHttpExpect($page['status']===200&&!preg_match('/(?:Warning|Deprecated|Fatal error):/',$page['body']),'Conversation and draft render without errors');}
$foreignThread=$otherStore->inboxReceive('direct',0,'foreign@example.test','','Foreign subject','Foreign body',hash('sha256','foreign-inbox'),false);$denied=$editor($inboxPath.'&inbox_api=thread&thread='.$foreignThread);audienceHttpExpect($denied['status']===422&&!str_contains($denied['body'],'Foreign body'),'Cross-audience thread lookup fails closed');
$conn->query('UPDATE marketing_ses_settings SET production_access=0 WHERE audience_id=1');
$allConversations=$ib->inboxList(['status'=>'all'],true);audienceHttpExpect($allConversations['counts']['all']===$allConversations['total']&&!in_array('trash',array_column($allConversations['items'],'status'),true),'All conversations and its total exclude conversations held in Trash');
$scrollIds=[];
for($scrollIndex=0;$scrollIndex<26;$scrollIndex++){
    // The first inserted conversation is newest. The remaining dates tie.
    $scrollIds[]=$ib->inboxReceive('direct',0,'scroll-'.$scrollIndex.'@example.test','Scroll fixture '.$scrollIndex,'Scroll queue '.$scrollIndex,'Continuous scrolling fixture',hash('sha256','inbox-scroll-'.$scrollIndex),false,
        receivedAt:$scrollIndex===0?'2026-10-02 12:00:00':'2026-10-01 12:00:00');
}
$window=$ib->inboxList(['per_page'=>10,'page'=>99],true);
audienceHttpExpect(count($window['items'])<=10 && $window['page']===(int)ceil($window['total']/10),'Inbox bounds the last page');
$scrollPage=$editor($inboxPath.'&per_page=10&page=99');
audienceHttpExpect(substr_count($scrollPage['body'],'class="inbox-thread-item')===count($window['items'])
    && str_contains($scrollPage['body'],'aria-label="Conversation Pages"'),'Inbox returns one bounded window with accessible pagination');
$secondPageThread = $ib->inboxList(['status'=>'todo','per_page'=>10,'page'=>2])['items'][0];
$pageJump = $editor($inboxPath.'&per_page=10&reply_email='.$secondPageThread['last_inbound_id']);
audienceHttpExpect($pageJump['status']===302
    && str_contains($pageJump['headers'],'status=todo&per_page=10&page=2&thread='.$secondPageThread['id'].'&'),
    'A reply link selects the correct To Do page with tied activity times');
$oldestIds=[...array_slice($scrollIds,1),$scrollIds[0]];
$sortFilters=['source'=>'direct','q'=>'Scroll queue'];
$firstPage=$ib->inboxList($sortFilters+['per_page'=>10],true);
$edge=$firstPage['items'][9];
$nextPage=$ib->inboxList($sortFilters+['per_page'=>10,'page'=>2,'inbox_edge'=>'after:'.$edge['last_activity_at'].':'.$edge['id']],true);
audienceHttpExpect(array_map('intval',array_column($nextPage['items'],'id'))===array_slice(array_reverse($oldestIds),10,10)
    && (int)$firstPage['nextId']===(int)$nextPage['items'][0]['id'],'Scrolling resumes after a stable activity and ID boundary');
$sortFilters['per_page']=50;
foreach(['oldest'=>$oldestIds,'newest'=>array_reverse($oldestIds)] as $sort=>$expectedIds){
    $sorted=$ib->inboxList($sortFilters+['sort'=>$sort],true);
    audienceHttpExpect(array_map('intval',array_column($sorted['items'],'id'))===$expectedIds,
        'Conversation sort uses activity date and stable ordering for equal dates: '.$sort);
    $sortedPage=$ib->inboxList(['sort'=>$sort,'per_page'=>10,'page'=>2]+$sortFilters);
    audienceHttpExpect(array_map('intval',array_column($sortedPage['items'],'id'))===array_slice($expectedIds,10,10),
        'Pagination uses the chosen conversation order: '.$sort);
    $sortPath=$inboxPath.'&'.http_build_query($sortFilters+['sort'=>$sort]);
    $sortResponse=$editor($sortPath.'&thread='.$expectedIds[1]);
    $sortDom=new DOMDocument();
    $sortDom->loadHTML($sortResponse['body'],LIBXML_NOERROR|LIBXML_NOWARNING);
    $sortXpath=new DOMXPath($sortDom);
    $renderedIds=[];
    foreach($sortXpath->query('//a[starts-with(@class,"inbox-thread-item")]/@href') as $href){
        parse_str(parse_url($href->value,PHP_URL_QUERY),$params);
        audienceHttpExpect(($params['sort']??'')===$sort,'Opening a conversation retains the sort order');
        $renderedIds[]=(int)$params['thread'];
    }
    audienceHttpExpect($renderedIds===$expectedIds
        &&$sortXpath->evaluate('string(//select[@id="inbox-sort"]/option[@selected]/@value)')===$sort,
        'The Inbox renders the selected conversation order: '.$sort);
    foreach(['Older'=>$sort==='oldest'?$expectedIds[0]:$expectedIds[2],
             'Newer'=>$sort==='oldest'?$expectedIds[2]:$expectedIds[0]] as $direction=>$expectedId){
        $href=$sortXpath->evaluate('string(//a[@aria-label="'.$direction.' Conversation"]/@href)');
        parse_str(parse_url($href,PHP_URL_QUERY),$params);
        audienceHttpExpect((int)($params['thread']??0)===$expectedId&&($params['sort']??'')===$sort,
            $direction.' navigation respects the selected order');
    }
    audienceHttpExpect($sortXpath->evaluate('string(//form[contains(@class,"inbox-unread-form")]/input[@name="sort"]/@value)')===$sort
        &&$sortXpath->evaluate('string(//form[contains(@class,"inbox-search")]/input[@name="sort"]/@value)')===$sort,
        'Unread and search controls retain the sort order');
}
$defaultOrder=$ib->inboxList($sortFilters,true);
$invalidOrder=$ib->inboxList($sortFilters+['sort'=>'invalid'],true);
audienceHttpExpect(array_map('intval',array_column($defaultOrder['items'],'id'))===array_reverse($oldestIds)
    &&array_column($defaultOrder['items'],'id')===array_column($invalidOrder['items'],'id'),
    'Default and invalid sort options use newest first');
// A reply reorders the first window while the next one is in flight.
$ib->inboxReceive('direct',0,'scroll-25@example.test','Scroll fixture 25','Scroll queue 25','New reply',
    hash('sha256','inbox-scroll-late-reply'),true,thread:$scrollIds[25],receivedAt:'2026-10-03 12:00:00');
$more=$ib->inboxList(['per_page'=>10,'page'=>2,'inbox_edge'=>'after:'.$edge['last_activity_at'].':'.$edge['id']]+$sortFilters,true);
audienceHttpExpect(array_column($more['items'],'id')===array_column($nextPage['items'],'id'),'Reply reordering above the cursor cannot skip or duplicate later threads');
$top=$more['items'][0];
$back=$ib->inboxList(['per_page'=>10,'inbox_edge'=>'before:'.$top['last_activity_at'].':'.$top['id']]+$sortFilters,true);
audienceHttpExpect((int)$back['items'][0]['id']===$scrollIds[25] && count($back['items'])===10,'Scrolling back includes the new reply in current order');
$invalid=$ib->inboxList(['per_page'=>10,'inbox_edge'=>'after:2026-02-31 12:00:00:1']+$sortFilters,true);
audienceHttpExpect(array_column($invalid['items'],'id')===array_column($back['items'],'id'),'Invalid scroll timestamps return a regular page');
$sortThread=$ib->inboxThread($scrollIds[0]);
$sortedTrash=$editor($inboxPath.'&sort=oldest',['csrf_token'=>$inboxCsrf,'action'=>'inbox_thread',
    'thread_id'=>$sortThread['id'],'version'=>$sortThread['version'],'operation'=>'trash']);
audienceHttpExpect($sortedTrash['status']===302&&str_contains($sortedTrash['headers'],'sort=oldest'),
    'Conversation actions retain the chosen sort order');
$trashOrder=$ib->inboxList($sortFilters+['status'=>'trash','sort'=>'oldest'],true);
audienceHttpExpect(array_map('intval',array_column($trashOrder['items'],'id'))===[$scrollIds[0]],
    'Sorting respects the Trash folder');
$trashJump = $editor($inboxPath.'&reply_email='.$sortThread['last_inbound_id']);
audienceHttpExpect($trashJump['status']===302 && str_contains($trashJump['headers'],'status=trash&'),
    'Reply links to trashed conversations remain in Trash');
// Exercise a non-subscribed reply through the actual restricted worker and its simulated delivery adapter.
$conn->query("INSERT INTO marketing_contacts(audience_id,email,first_name,email_status,notes) VALUES (1,'inbox-worker-ready@example.test','Worker','non-subscribed','')");$workerPerson=(int)$conn->insert_id;
$workerThread=$ib->inboxReceive('direct',0,'inbox-worker-ready@example.test','Worker','Restricted worker fixture','Synthetic inbound',hash('sha256','restricted-worker-ready'),true);
$workerThreadRow=$ib->inboxThread($workerThread);$ib->inboxThreadOperation($workerThread,(int)$workerThreadRow['version'],'labels',['labels'=>[$label]]);
// Forwarding has no SES production access or ready-sender requirement.
require __DIR__.'/audience_inbox_forward_http.php';
$workerDraft=$ib->saveInboxDraft(['thread_id'=>$workerThread,'subject'=>'Restricted worker reply','body_html'=>'<p>Disposable delivery fixture</p>']);
$conn->query("UPDATE marketing_ses_settings SET production_access=1,check_state='ready',checked_at=UTC_TIMESTAMP() WHERE audience_id=1");
$workerQueued=$ib->queueInboxDraft($workerDraft,1,$inboxAudience);
audienceHttpExpect(array_map('intval',array_column($ib->personCorrespondence($workerPerson,1,25)['rows'],'thread_id'))===[$workerThread],'A separate connection only sees its own direct conversations');
$conn->execute_query("UPDATE marketing_service_mail SET next_attempt_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 DAY) WHERE id=?",[$workerQueued['service_mail_id']]);
$conn->query('UPDATE marketing_ses_settings SET production_access=0 WHERE audience_id=1');
$purgeAttachment=audienceInboxAttachment('purge.png',$png,false);
$purgeOne=$ib->inboxReceive('direct',0,'inbox-person@example.test','Inbox sender','Bulk purge one','Remove this message',hash('sha256','inbox-bulk-purge-one'),true,[],0,[$purgeAttachment]);
$purgeTwo=$ib->inboxReceive('direct',0,'inbox-person@example.test','Inbox sender','Bulk purge two','Remove this message too',hash('sha256','inbox-bulk-purge-two'),true);
$purgeAttachmentId=(int)$ib->one('SELECT id FROM marketing_inbox_attachments WHERE audience_id=1 AND message_id IN (SELECT id FROM marketing_inbox_messages WHERE audience_id=1 AND thread_id=?)',[$purgeOne])['id'];
$purgeDraft=$ib->saveInboxDraft(['thread_id'=>$purgeOne,'subject'=>'Unsent purge draft','body_html'=>'<p>Remove this draft</p>']);
$ib->inboxReplyRoute('thread',$purgeOne);
$ib->inboxMarkRead($purgeOne,true);
$bulkPair=static fn()=>[$purgeOne.':'.$ib->inboxThread($purgeOne)['version'],$purgeTwo.':'.$ib->inboxThread($purgeTwo)['version']];
$ib->inboxThreadOperation($purgeOne,(int)$ib->inboxThread($purgeOne)['version'],'done');
foreach([$purgeOne,$purgeTwo]as$purgeId)$ib->inboxThreadOperation($purgeId,(int)$ib->inboxThread($purgeId)['version'],'trash');
$restore=['csrf_token'=>$inboxCsrf,'action'=>'inbox_thread_bulk_restore','threads'=>$bulkPair()];
$staleRestore=$restore;
$staleRestore['threads'][1]=$purgeTwo.':'.((int)$ib->inboxThread($purgeTwo)['version']-1);
audienceHttpExpect($editor($inboxPath.'&status=trash',$staleRestore+['format'=>'json'])['status']===422
    &&$ib->inboxThread($purgeOne)['status']==='trash','A stale selection rolls back the entire restore');
$restored=$editor($inboxPath.'&status=trash&source=direct&thread='.$purgeOne,$restore);
audienceHttpExpect($restored['status']===302&&str_contains($restored['headers'],'status=trash')&&str_contains($restored['headers'],'source=direct')
    &&!str_contains($restored['headers'],'thread=')&&$ib->inboxThread($purgeOne)['status']==='done'&&$ib->inboxThread($purgeTwo)['status']==='todo',
    'Editors can restore each conversation to its original folder and keep the Trash filters');
$donePath=$inboxPath.'&status=done&sort=oldest';
$editorDone=$editor($donePath)['body'];
audienceHttpExpect(str_contains($editorDone,'inbox_thread_bulk_reopen')&&!str_contains($editorDone,'inbox_thread_bulk_restore')
    &&!str_contains($editorDone,'inbox_thread_bulk_purge'),'Done offers only Reopen Selected');
foreach(['inbox_thread_bulk_restore','inbox_thread_bulk_reopen']as$bulkAction){
    $wrongFolder=$editor($donePath,['csrf_token'=>$inboxCsrf,'action'=>$bulkAction,'threads'=>$bulkPair(),'format'=>'json']);
    audienceHttpExpect($wrongFolder['status']===422&&$ib->inboxThread($purgeOne)['status']==='done','Wrong-folder selections cannot change conversations via '.$bulkAction);
}
$ib->inboxThreadOperation($purgeTwo,(int)$ib->inboxThread($purgeTwo)['version'],'done');
$reopened=$editor($donePath,['csrf_token'=>$inboxCsrf,'action'=>'inbox_thread_bulk_reopen','threads'=>$bulkPair()]);
audienceHttpExpect($reopened['status']===302&&str_contains($reopened['headers'],'status=done')&&str_contains($reopened['headers'],'sort=oldest')
    &&$ib->inboxThread($purgeOne)['status']==='todo'&&$ib->inboxThread($purgeTwo)['status']==='todo','Editors can reopen multiple Done conversations');
foreach([$purgeOne,$purgeTwo]as$purgeId){$row=$ib->inboxThread($purgeId);$ib->inboxThreadOperation($purgeId,(int)$row['version'],'trash');}
$purgeOneVersion=(int)$ib->inboxThread($purgeOne)['version'];$purgeTwoVersion=(int)$ib->inboxThread($purgeTwo)['version'];
$editorTrash=$editor($inboxPath.'&status=trash&thread='.$purgeOne);$adminTrash=$admin($inboxPath.'&status=trash&thread='.$purgeOne);
audienceHttpExpect(str_contains($editorTrash['body'],'inbox_thread_bulk_restore')&&str_contains($adminTrash['body'],'inbox_thread_bulk_restore')
    &&!str_contains($editorTrash['body'],'inbox_thread_bulk_reopen'),'Both roles can restore selected conversations in Trash');
audienceHttpExpect(!str_contains($editorTrash['body'],'inbox_thread_bulk_purge')&&!str_contains($editorTrash['body'],'inbox-purge-button')&&str_contains($adminTrash['body'],'inbox_thread_bulk_purge')&&str_contains($adminTrash['body'],'inbox-purge-button'),'Only administrators see Trash purge controls');
$bulkPurge=['csrf_token'=>$adminInboxCsrf,'action'=>'inbox_thread_bulk_purge','threads'=>[$purgeOne.':'.$purgeOneVersion,$purgeTwo.':'.$purgeTwoVersion]];
audienceHttpExpect($editor($inboxPath.'&status=trash',array_replace($bulkPurge,['csrf_token'=>$inboxCsrf]))['status']===403&&$ib->inboxThread($purgeOne),'Editors cannot purge Trash by direct request');
$lockedPurge=$admin($inboxPath.'&status=trash',$bulkPurge);
audienceHttpExpect($lockedPurge['status']===302&&str_contains($lockedPurge['headers'],'admin_elevation.php')&&$ib->inboxThread($purgeOne),'Bulk purge requires a fresh Admin Unlock');
$labelsPath=$inboxPath.'&panel=labels';
$editorLabels=$editor($labelsPath)['body'];
$adminLabels=$admin($labelsPath)['body'];
audienceHttpExpect(str_contains($editorLabels,'aria-label="Edit Label Stage6 label"')&&!str_contains($editorLabels,'aria-label="Delete Label Stage6 label"')
    &&str_contains($adminLabels,'data-admin-unlock-required aria-label="Delete Label Stage6 label" data-tooltip="Delete"'),
    'Editors can edit labels and administrators see a protected remove action');
$removeLabel=['csrf_token'=>$adminInboxCsrf,'action'=>'inbox_named_remove','kind'=>'label','id'=>$label,
    'version'=>$ib->one('SELECT version FROM marketing_inbox_labels WHERE audience_id=1 AND id=?',[$label])['version']];
audienceHttpExpect($editor($labelsPath,array_replace($removeLabel,['csrf_token'=>$inboxCsrf,'format'=>'json']))['status']===403,
    'Editors cannot remove labels by direct request');
$lockedLabel=$admin($labelsPath,$removeLabel);
audienceHttpExpect($lockedLabel['status']===302&&str_contains($lockedLabel['headers'],'admin_elevation.php')
    &&$ib->one('SELECT id FROM marketing_inbox_labels WHERE audience_id=1 AND id=? AND deleted_at IS NULL',[$label]),
    'Removing a label requires a fresh Admin Unlock');
session_name($adminSessionName);session_id($adminSessionId);startSecureSession();$_SESSION['_admin_elevated_at']=time();unset($_SESSION['_admin_elevation_expires_at']);session_write_close();
$labeledMessageIds=array_column($ib->inboxMessages($tid),'id');
$removedLabel=$admin($labelsPath,$removeLabel);
audienceHttpExpect($removedLabel['status']===302&&str_contains($removedLabel['headers'],'panel=labels')
    &&!$ib->one('SELECT id FROM marketing_inbox_labels WHERE audience_id=1 AND id=? AND deleted_at IS NULL',[$label])
    &&array_column($ib->inboxMessages($tid),'id')===$labeledMessageIds,
    'An unlocked administrator can remove a label while preserving conversation history');
$sourceId = $attachmentSource['id'];
$sourcePart = $ib->one('SELECT content FROM marketing_inbox_inbound_parts WHERE inbound_id=?', [$sourceId]);
audienceHttpExpect($sourcePart && hash_equals($png, $sourcePart['content']), 'Retained source has its own copy of the PNG before purge');
$sourcePurge = $admin('inbound_mail.php', [
    'csrf_token' => $adminInboxCsrf, 'action' => 'purge', 'message_id' => $sourceId, 'status' => 'all',
]);
audienceHttpExpect($sourcePurge['status'] === 302
    && str_contains($admin('inbound_mail.php?status=all')['body'], 'The inbound mail entry was purged.')
    && !$ib->one('SELECT id FROM inbound_email_messages WHERE id=?', [$sourceId])
    && !$ib->one('SELECT part_number FROM marketing_inbox_inbound_parts WHERE inbound_id=?', [$sourceId]),
    'Unlocked Inbox purge removes the retained email and its stored parts');
$filedDownload = $editor($inboxPath.'&attachment='.$attachment['id']);
audienceHttpExpect($filedDownload['status'] === 200 && hash_equals($png, $filedDownload['body']),
    'The filed MessageMonkey attachment remains downloadable after purging its source');
$activePurge=$admin($inboxPath.'&status=trash',['csrf_token'=>$adminInboxCsrf,'format'=>'json','action'=>'inbox_thread','thread_id'=>$tid,'version'=>$ib->inboxThread($tid)['version'],'operation'=>'purge']);
audienceHttpExpect($activePurge['status']===422&&$ib->inboxThread($tid),'Purge rejects conversations outside Trash');
$staleBulk=$admin($inboxPath.'&status=trash',array_replace($bulkPurge,['format'=>'json','threads'=>[$purgeOne.':'.$purgeOneVersion,$purgeTwo.':'.($purgeTwoVersion-1)]]));
audienceHttpExpect($staleBulk['status']===422&&$ib->inboxThread($purgeOne)&&$ib->inboxThread($purgeTwo),'Stale bulk selection rolls back every deletion');
$bulkDeleted=$admin($inboxPath.'&status=trash',$bulkPurge);
audienceHttpExpect($bulkDeleted['status']===302&&str_contains($bulkDeleted['headers'],'status=trash')&&!$ib->one('SELECT id FROM marketing_inbox_threads WHERE audience_id=1 AND id IN (?,?)',[$purgeOne,$purgeTwo]),'Unlocked bulk purge removes selected Trash conversations');
audienceHttpExpect(!$ib->one('SELECT id FROM marketing_inbox_messages WHERE audience_id=1 AND thread_id IN (?,?)',[$purgeOne,$purgeTwo])&&!$ib->one('SELECT id FROM marketing_inbox_drafts WHERE audience_id=1 AND id=?',[$purgeDraft])&&!$ib->one('SELECT id FROM marketing_inbox_attachments WHERE audience_id=1 AND id=?',[$purgeAttachmentId]),'Bulk purge removes messages, linked drafts, and attachments');
audienceHttpExpect(!$ib->one('SELECT thread_id FROM marketing_inbox_read_state WHERE audience_id=1 AND thread_id=?',[$purgeOne])&&!$ib->one('SELECT thread_id FROM marketing_inbox_notifications WHERE audience_id=1 AND thread_id=?',[$purgeOne])&&(int)$ib->one("SELECT enabled FROM marketing_inbox_routes WHERE audience_id=1 AND source='thread' AND reference_id=?",[$purgeOne])['enabled']===0,'Bulk purge clears state and disables reply routing');
$queuedThread=$ib->inboxThread((int)$queued['thread_id']);$ib->inboxThreadOperation((int)$queuedThread['id'],(int)$queuedThread['version'],'trash');$queuedThread=$ib->inboxThread((int)$queued['thread_id']);
$trashHistory=$admin($correspondencePath);
$trashLink=$inboxPath.'&status=trash&thread='.$queuedThread['id'];
audienceHttpExpect($trashHistory['status']===200 && substr_count($trashHistory['body'],'href="'.htmlspecialchars($trashLink).'"')===1
    && str_contains($trashHistory['body'],'Hello Inbox') && str_contains($trashHistory['body'],'>Trash</span>'),
    'The profile keeps a single link to the conversation in Trash');
$openedFromProfile=$admin($trashLink);
audienceHttpExpect($openedFromProfile['status']===200 && str_contains($openedFromProfile['body'],'Personal message')
    && str_contains($openedFromProfile['body'],'Restore Conversation'),'The Trash link opens the original message in Inbox');
$singleDeleted=$admin($inboxPath.'&status=trash&thread='.$queuedThread['id'],['csrf_token'=>$adminInboxCsrf,'action'=>'inbox_thread','thread_id'=>$queuedThread['id'],'version'=>$queuedThread['version'],'operation'=>'purge']);
audienceHttpExpect($singleDeleted['status']===302&&!$ib->one('SELECT id FROM marketing_inbox_threads WHERE audience_id=1 AND id=?',[$queuedThread['id']])&&$ib->one('SELECT id FROM marketing_inbox_delivery_events WHERE service_mail_id=?',[$job['id']])&&$ib->one('SELECT payload_ciphertext FROM marketing_service_mail WHERE id=?',[$job['id']])['payload_ciphertext']==='','Single purge keeps delivery receipts but erases frozen mail content');
audienceHttpExpect(!str_contains($editor($correspondencePath)['body'],'Hello Inbox'),
    'Permanent deletion removes the conversation link even though delivery receipts remain');
// The later restricted-ingest suite needs an active route for this sender.
$ib->inboxReplyRoute('thread',$tid);
$inboxComplaintRules=['match'=>'all','rules'=>[['field'=>'email_complaint','operator'=>'ever','value'=>'']]];
$ib->mutatePerson($inboxPerson,(int)$ib->person($inboxPerson)['version'],'unsubscribe');
audienceHttpExpect(!$ib->flowMatches($inboxPerson,$inboxComplaintRules),'An ordinary unsubscribe does not match the complaint segment');
$inboxComplaintTag=$ib->ensureTag('Inbox spam complaint');
$inboxComplaintFlow=audienceFlowDefault();
$inboxComplaintFlow['trigger']=['type'=>'complaint'];
$inboxComplaintFlow['start']='tag';
$inboxComplaintFlow['nodes']=[['id'=>'tag','type'=>'tag','tag_id'=>$inboxComplaintTag]];
$inboxComplaintFlowId=$ib->saveFlow('Inbox complaint tagging fixture',$inboxComplaintFlow);
$ib->flowOperation($inboxComplaintFlowId,1,'activate');
$inboxComplaint=$signedInboxEvent('signed-inbox-complaint',str_repeat('a',64),'Complaint');
audienceHttpExpect(audienceSnsReceive($ib,$inboxComplaint,$inboxCertificateFetch)==='accepted'
    &&audienceSnsReceive($ib,$inboxComplaint,$inboxCertificateFetch)==='duplicate','Verified Inbox complaint is recorded once');
processAudienceFlows($conn,20);
audienceHttpExpect($ib->flowMatches($inboxPerson,$inboxComplaintRules)
    &&in_array($inboxComplaintTag,$ib->person($inboxPerson)['tag_ids'],true)
    &&(int)$ib->one('SELECT COUNT(*) n FROM marketing_flow_runs WHERE flow_id=?',[$inboxComplaintFlowId])['n']===1,
    'A complaint matches the segment and tags an already-unsubscribed Inbox contact once');
$ib->flowOperation($inboxComplaintFlowId,(int)$ib->flow($inboxComplaintFlowId)['version'],'pause');
// Prepare accepted SES deliveries for the restricted IMAP worker. No network send is involved.
require_once $source.'/audience_ses_worker.php';
$publicAddress=protonCorrespondenceRecipient();
$priorSes=$ib->sesSettings();
$conn->execute_query("UPDATE marketing_ses_settings SET from_email=?,production_access=1,check_state='ready',checked_at=UTC_TIMESTAMP() WHERE audience_id=1",[$publicAddress]);
try {
    $reader='reply-reader@example.test';
    $conn->execute_query("INSERT INTO marketing_contacts(audience_id,email,first_name,email_status,notes) VALUES (1,?,'Reply reader','subscribed','')",[$reader]);
    $readerId=(int)$conn->insert_id;
    $newThread=0;
    foreach (['personal','followup','separate'] as $sample) {
        $draftId=$ib->saveInboxDraft(['thread_id'=>$sample==='followup' ? $newThread : 0,'contact_id'=>$readerId,
            'subject'=>'Public reply address','body_html'=>'<p>Personal note</p>']);
        if ($sample === 'followup') $ib->write('UPDATE marketing_inbox_drafts SET include_optout=1 WHERE id=?',[$draftId]);
        $prepared=$ib->queueInboxDraft($draftId,1,$inboxAudience);
        $fixtureJob=$ib->one('SELECT payload_ciphertext FROM marketing_service_mail WHERE id=?',[$prepared['service_mail_id']]);
        $outgoing=json_decode(\Dnr\Security\ApplicationKey::open($fixtureJob['payload_ciphertext']),true,64,JSON_THROW_ON_ERROR)['message'];
        $headers=audienceSesHeaders($outgoing,'inbox');
        audienceHttpExpect(!isset($headers['List-Unsubscribe'], $headers['List-Unsubscribe-Post'])
            && !isset($outgoing['unsubscribe']) && !str_contains($outgoing['text'].$outgoing['html'],'audience_inbox_optout.php'),
            'Personal messages and replies omit opt-out links and headers even for older saved drafts');
        $mime=smtpMessageData($outgoing['from_email'],$outgoing['from_name'],$reader,$outgoing['subject'],$outgoing['text'],$outgoing['reply_to'],listHeaders:$headers);
        audienceHttpExpect(str_contains($mime,'References: '.audienceInboxReplyReference($outgoing['message_id']))
            && str_ends_with($headers['References'],$outgoing['in_reply_to']), 'Tracked email carries a per-delivery reference and preserves the parent');
        audienceHttpExpect($publicAddress==='team@correspondence.example.test' && $outgoing['from_email']===$publicAddress
            && $outgoing['reply_to']===$publicAddress && str_contains($mime,'Reply-To: <'.$publicAddress.'>') && !str_contains($mime,'+mm.'),
            'A new Inbox message and subsequent replies present the same public sender and reply address');
        if ($sample==='personal') $newThread=$prepared['thread_id'];
        if ($sample==='followup') audienceHttpExpect($outgoing['in_reply_to']==='<receipt-personal@us-east-1.amazonses.com>',
            'Follow-up references the actual SES message delivered to the reader');
        $conn->execute_query("UPDATE marketing_service_mail SET state='accepted',provider_message_id=?,provider_region='us-east-1',
            recipient_hash=?,delivery_started_at=UTC_TIMESTAMP() WHERE id=?",['receipt-'.$sample,audienceDispatchEmailHash($reader),$prepared['service_mail_id']]);
    }
    $conn->execute_query("UPDATE marketing_inbox_threads SET status='done' WHERE audience_id=1 AND contact_id=?",[$readerId]);
    $campaignDraft=['from_email'=>$publicAddress,'tracking'=>['inbox'=>true]];
    $replySnapshot=['draft'=>$campaignDraft,'base'=>'https://inbox.example.test','reply_to'=>$ib->inboxCampaignReplyTo($campaignDraft)];
    audienceHttpExpect($replySnapshot['reply_to']===$publicAddress
        && str_starts_with(audienceCampaignMessageId($replySnapshot,'flow'),'<mm-reply-')
        && str_starts_with(audienceCampaignMessageId($replySnapshot,'resend'),'<mm-reply-'),
        'Newsletters, flow sends and resends preserve the public reply choice');
    $fixtureDelivery=(int)$conn->query("SELECT d.id FROM marketing_campaign_deliveries d JOIN marketing_campaigns p
        ON d.campaign_id=p.id AND d.audience_id=p.audience_id WHERE d.audience_id=1 AND d.state='completed' AND p.deleted_at IS NULL LIMIT 1")->fetch_column();
    foreach (['main'=>'tracked','resend'=>'disabled'] as $phase=>$tracking) {
        if ($tracking==='disabled') $replySnapshot['reply_to']='';
        $campaignMid=audienceCampaignMessageId($replySnapshot,'mm');
        $envelope=['message_id'=>$campaignMid,'from_email'=>$publicAddress,'reply_to'=>$publicAddress];
        audienceHttpExpect((audienceSesHeaders($envelope,'campaign')['References']??null)===
            ($tracking==='tracked' ? audienceInboxReplyReference($campaignMid) : null)
            && !isset(audienceSesHeaders($envelope,'test')['References']), 'Only tracked campaign sends request the Proton label');
        $conn->execute_query("INSERT INTO marketing_campaign_recipients
            (audience_id,delivery_id,contact_id,email_hash,context_ciphertext,token_hash,message_id,state,next_attempt_at,phase,provider,provider_region,provider_message_id)
            VALUES (1,?,?,?,'',?,?,'accepted',UTC_TIMESTAMP(),?,'ses','us-east-1',?)",
            [$fixtureDelivery,$readerId,audienceDispatchEmailHash($reader),hash('sha256','reply-'.$tracking),$campaignMid,$phase,'newsletter-'.$tracking]);
        if ($tracking==='tracked') {
            $reviewRecipient=(int)$conn->insert_id;
            $reviewRefs=[audienceSesReplyId('newsletter-tracked','us-east-1'),audienceInboxReplyReference($campaignMid)];
        }
    }
    require __DIR__.'/audience_campaign_reply_review_http.php';
} finally {
    $conn->execute_query('UPDATE marketing_ses_settings SET from_email=?,production_access=?,check_state=?,checked_at=? WHERE audience_id=1',
        [$priorSes['from_email'],$priorSes['production_access'],$priorSes['check_state'],$priorSes['checked_at']]);
}
session_id($adminSessionId);startSecureSession();unset($_SESSION['_admin_elevated_at'],$_SESSION['_admin_elevation_expires_at']);session_write_close();
echo 'Inbox HTTP/storage qualification passed ('.($checks-$inboxStart)." checks); no external messages sent.\n";
