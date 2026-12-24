<?php
declare(strict_types=1);
require_once __DIR__.'/audience_inbox_tasks.php';

function renderAudienceInbox(AudienceStore $store,array $audience,string $message,string $error,bool $canManage,bool $canDelete,string $displayName,int $actor):void
{
    if(!$canManage){http_response_code(403);exit('Inbox requires an editor or administrator.');}
    $h=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');
    $filters=array_intersect_key($_GET,array_flip(['status','source','label','q','unread','sort','page','per_page']));
    $url=static fn(array $p=[])=>'audience.php?'.http_build_query(['view'=>'inbox']+array_replace($filters,$p));
    $json=($_POST['format']??'')==='json'||isset($_GET['inbox_api']);
    $respond=static function(array $data,int $status=200):void{http_response_code($status);header('Content-Type: application/json; charset=UTF-8');header('Cache-Control: no-store');echo json_encode($data,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_THROW_ON_ERROR);};
    $available=$store->inboxAvailable();$canSend=!isRestrictedDemoSession()&&accountSecurityAccessAllowed();$canSources=$canDelete&&$canSend;
    $threadId=max(0,(int)($_GET['thread']??$_POST['thread_id']??0));$draftId=max(0,(int)($_GET['draft']??$_POST['draft_id']??0));
    $panel=in_array($_GET['panel']??'',['sources','labels','templates','notifications','compose','drafts'],true)?$_GET['panel']:'';
    $draftWorkspace=$panel==='drafts'||($panel==='compose'&&$draftId>0);
    $draftQuery=$draftWorkspace?audienceText($_GET,'draft_q',100):'';
    $draftUrl=static fn(array $p=[])=>'audience.php?'.http_build_query(array_replace(['view'=>'inbox','panel'=>'drafts']+($draftQuery!==''?['draft_q'=>$draftQuery]:[]),$p));
    $templateArchived=($_GET['template_status']??'')==='archived';
    $templateView=['panel'=>'templates','template_status'=>$templateArchived?'archived':'active'];
    try{
        if(!$available)throw new InvalidArgumentException('Inbox requires the qualified database update.');
        if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['reply_email'])) {
            $emailId = \Dnr\Http\RequestInput::positiveInt($_GET, 'reply_email') ?? 0;
            header('Location: '.inboxReplyEmailLocation($store, $emailId, audiencePageSize($_GET, 'message_size', 100), audiencePageSize($_GET)));
            return;
        }
        if($_SERVER['REQUEST_METHOD']==='POST'){
            requireValidCsrfToken();$action=audienceText($_POST,'action',40);$id=max(0,(int)($_POST['id']??0));$version=max(0,(int)($_POST['version']??0));$redirect=$url($threadId?['thread'=>$threadId]:[]);$payload=[];
            switch($action){
                case 'inbox_prepare_route':if(!$canSources){http_response_code(403);throw new InvalidArgumentException('Only an unrestricted administrator can prepare Inbox routing.');}$store->prepareInboxRoutingTest();$redirect=$url(['panel'=>'sources']);$message='Receiving address prepared. Send a test message from an authenticated external mailbox, then refresh this page. No email was sent.';break;
                case 'inbox_sources':if(!$canSources){http_response_code(403);throw new InvalidArgumentException('Only an unrestricted administrator can configure Inbox sources.');}$store->saveInboxSettings($version,$_POST);$redirect=$url(['panel'=>'sources']);$message='Inbox sources saved.';break;
                case 'inbox_named_save':$kind=audienceText($_POST,'kind',10);$saved=$store->saveInboxNamed($kind,$_POST,$id,$version);$redirect=$url(['panel'=>$kind==='label'?'labels':'templates']);$message='Changes saved.';break;
                case 'inbox_named_remove':
                    $kind=audienceText($_POST,'kind',10);
                    $redirect=$url(match($kind){
                        'label'=>['panel'=>'labels'], 'template'=>$templateView,
                        default=>throw new InvalidArgumentException('Invalid Inbox item.'),
                    });
                    if(!$canDelete){
                        http_response_code(403);
                        throw new InvalidArgumentException($kind==='label'?'Deleting labels requires an administrator.':'Deleting message templates requires an administrator.');
                    }
                    requireRecentAdminElevation($redirect);
                    $store->removeInboxNamed($kind,$id,$version);
                    $message=$kind==='template'?'Template permanently deleted. Conversation history was kept.':'Label deleted. Conversation history was kept.';
                    break;
                case 'inbox_template_operation':$operation=audienceText($_POST,'operation',20);if($operation==='delete'){if(!$canDelete){http_response_code(403);throw new InvalidArgumentException('Deleting message templates requires an administrator.');}requireRecentAdminElevation($url($templateView));}$store->inboxTemplateOperation($id,$version,$operation);$redirect=$url($templateView);$message=match($operation){'archive'=>'Template archived. It is no longer available when composing a message.','restore'=>'Template restored and ready to use.',default=>'Template permanently deleted. Conversation history was kept.'};break;
                case 'inbox_thread':$operation=audienceText($_POST,'operation',20);if($operation==='purge'){if(!$canDelete){http_response_code(403);throw new InvalidArgumentException('Permanently deleting a conversation requires an administrator.');}requireRecentAdminElevation($url(['status'=>'trash','thread'=>$threadId]));}$store->inboxThreadOperation($threadId,$version,$operation,$_POST);if($operation!=='labels')$redirect=$url();$message=$operation==='purge'?'Conversation permanently deleted.':'Conversation updated.';break;
                case 'inbox_thread_bulk_restore':
                case 'inbox_thread_bulk_reopen':
                case 'inbox_thread_bulk_purge':
                    [$operation,$folder,$result]=match($action){
                        'inbox_thread_bulk_restore'=>['restore','trash','restored'],
                        'inbox_thread_bulk_reopen'=>['todo','done','reopened'],
                        'inbox_thread_bulk_purge'=>['purge','trash','permanently deleted'],
                    };
                    $redirect=$url(['status'=>$folder]);
                    if($operation==='purge'){
                        if(!$canDelete){http_response_code(403);throw new InvalidArgumentException('Permanently deleting conversations requires an administrator.');}
                        requireRecentAdminElevation($redirect);
                    }
                    $count=$store->inboxBulkThreadOperation($_POST['threads']??[],$operation);
                    $message=$count.($count===1?' conversation ':' conversations ').$result.'.';
                    break;
                case 'inbox_read':$store->inboxMarkRead($threadId,($_POST['read']??'')==='1',
                    (int)($_POST['through']??0),(int)($_POST['observed']??-1));if(($_POST['read']??'')!=='1')$redirect=$url(['selection'=>'none']);$message='Read status updated.';break;
                case 'inbox_forward':
                    if(!$canSend){http_response_code(403);throw new InvalidArgumentException('Forwarding is unavailable in this access mode.');}
                    $store->queueInboxForward($threadId, \Dnr\Http\RequestInput::positiveInt($_POST,'message_id') ?? 0, $_POST['recipient_ids']??[],
                        audienceText($_POST,'forward_key',32), $_POST['forward_note']??'');
                    $message='Email queued for forwarding.';
                    break;
                case 'inbox_assign_reply':
                    if (!$canSend) { http_response_code(403); throw new InvalidArgumentException('Reply assignment is unavailable in this access mode.'); }
                    $taskId = assignInboxReplyTask($store, $threadId, $_POST);
                    $payload = ['task_id'=>$taskId];
                    $message = 'Reply task assigned. Email notification queued.';
                    break;
                case 'inbox_comment':$store->inboxComment($threadId,audienceText($_POST,'body_html',30000),max(0,(int)($_POST['parent_id']??0)));$message='Internal comment added.';break;
                case 'inbox_comment_edit':
                case 'inbox_comment_delete':
                    $noteId = \Dnr\Http\RequestInput::positiveInt($_POST, 'message_id') ?? 0;
                    $history = array_intersect_key($_GET, array_flip(['message_page','message_size','before']));
                    $redirect = $url(['thread'=>$threadId] + $history);
                    if ($action === 'inbox_comment_edit') {
                        $store->editInboxComment($threadId, $noteId, $version, audienceText($_POST, 'body_html', 30000), $canDelete);
                        $message = 'Internal note updated.';
                        $redirect .= '#message-'.$noteId;
                    } else {
                        $store->deleteInboxComment($threadId, $noteId, $version, $canDelete);
                        $message = 'Internal note deleted.';
                    }
                    break;
                case 'inbox_confirm_campaign_reply':
                    if (\Dnr\Http\RequestInput::positiveInt($_POST, 'thread_id') !== $threadId) {
                        throw new InvalidArgumentException('Reload the conversation to review the sender.');
                    }
                    $store->linkInboxSender($threadId, $version, false, [
                        'contact'=>\Dnr\Http\RequestInput::positiveInt($_POST, 'contact_id'),
                        'recipient'=>\Dnr\Http\RequestInput::positiveInt($_POST, 'recipient_id'),
                    ]);
                    $redirect = $url(['status'=>'todo', 'thread'=>$threadId, 'page'=>1, 'unread'=>null]);
                    $message = 'Reply linked to the connection and moved to To Do. Email preferences are unchanged.';
                    break;
                case 'inbox_link':
                case 'inbox_add_sender':
                    $create = $action === 'inbox_add_sender';
                    $profile = $store->linkInboxSender($threadId, $version, $create);
                    if ($profile) {
                        $redirect = 'audience.php?view=contact&id='.$profile.'&tab=correspondence&letter='.$threadId;
                        $message = $create ? 'Non-subscribed connection added. The message is in Correspondence.'
                            : 'Donor message linked to this profile.';
                    } elseif ($create) {
                        $redirect = $url(['status'=>'todo', 'thread'=>$threadId, 'page'=>1, 'unread'=>null]);
                        $message = 'Sender added to the audience as Non-Subscribed. This conversation is now in To Do.';
                    } else {
                        $message = 'Connection linked. Sending still checks its email consent.';
                    }
                    break;
                case 'inbox_draft_save':$draftId=$store->saveInboxDraft($_POST,$draftId,$version);$redirect=$draftUrl(['draft'=>$draftId]);$payload=['draft'=>$store->inboxDraft($draftId),'redirect'=>$redirect];$message='Draft saved.';break;
                case 'inbox_draft_discard':$store->discardInboxDraft($draftId,$version);$redirect=$draftUrl();$message='Draft discarded.';break;
                case 'inbox_attachment':$store->inboxDraftAttachment($draftId,$version,$_FILES['attachment']??[],max(0,(int)($_POST['remove']??0)));$payload=['draft'=>$store->inboxDraft($draftId)];$redirect=$draftUrl(['draft'=>$draftId]);$message='Attachments updated.';break;
                case 'inbox_send':if(!$canSend){http_response_code(403);throw new InvalidArgumentException('Sending is unavailable in this access mode.');}$result=$store->queueInboxDraft($draftId,$version,$audience);$redirect=$url(['thread'=>$result['thread_id']]);$payload=['redirect'=>$redirect];$message='Message queued. Delivery status will appear in the conversation.';break;
                case 'inbox_notifications':$store->saveInboxNotificationSettings($version,$_POST);$redirect=$url(['panel'=>'notifications']);$message='Your notification settings were saved.';break;
                case 'inbox_presence':$payload=['presence'=>$store->inboxPresence($threadId,($_POST['typing']??'')==='1')];break;
                default:throw new InvalidArgumentException('Unknown Inbox action.');
            }
            if($json){$respond(['message'=>$message]+$payload);return;}
            $_SESSION['audience_message']=$message;header('Location: '.$redirect);return;
        }
        if(isset($_GET['inbox_api'])){
            $data=match($_GET['inbox_api']){
                'recipients'=>['items'=>$store->inboxRecipients(audienceText($_GET,'q',100))],
                'notifications'=>['items'=>$store->inboxNotifications(max(0,(int)($_GET['after']??0))),'settings'=>$store->inboxNotificationSettings()],
                'thread'=>['thread'=>$store->inboxThread($threadId),'messages'=>$store->inboxMessages($threadId,max(0,(int)($_GET['before']??0)))],
                default=>throw new InvalidArgumentException('Unknown Inbox request.')};
            if($_GET['inbox_api']==='notifications'&&isset($_GET['forward_threads'])){
                $pending=audienceIds(explode(',',audienceText($_GET,'forward_threads',2100)));
                if(count($pending)>100)throw new InvalidArgumentException('Too many conversations.');
                $data['forward_states']=$store->inboxForwardStates($pending);
            }
            releaseApplicationSessionLock();$respond($data);return;
        }
        if(isset($_GET['attachment'])){
            $a=$store->one('SELECT * FROM marketing_inbox_attachments WHERE audience_id=? AND id=?',[$store->audienceId,max(0,(int)$_GET['attachment'])]);if(!$a)throw new InvalidArgumentException('This attachment is unavailable.');
            if ($a['message_id']) {
                $m = $store->one('SELECT thread_id FROM marketing_inbox_messages WHERE audience_id=? AND id=?', [$store->audienceId,$a['message_id']]);
                if (audienceIsDonorMail($store->inboxThread((int)($m['thread_id'] ?? 0)))) {
                    throw new InvalidArgumentException('This attachment is unavailable.');
                }
            } else {
                $store->inboxDraft((int)$a['draft_id']);
            }
            audienceDownloadMailAttachment($a);
            return;
        }
    }catch(InvalidArgumentException|DomainException $e){$error=$e->getMessage();if($json){$respond(['error'=>$error],http_response_code()===403?403:422);return;}}
    catch(Throwable $e){applicationLog('error','Inbox operation failed',['error'=>$e->getMessage()]);$error='Unable to complete this Inbox request. Reload and try again.';if($json){$respond(['error'=>$error],500);return;}}
    $settings=$available?$store->inboxSettings():[];$list=$available?$store->inboxList($_GET,true):['items'=>[],'counts'=>[],'sources'=>[],'total'=>0,'page'=>1,'status'=>'todo'];
    $labels=$available?$store->inboxLabels():[];$templates=$available?$store->inboxTemplates():[];$thread=null;$messages=[];$draft=null;$recipient=null;
    $archivedTemplates=$available&&$panel==='templates'?$store->inboxTemplates(true):[];
    $drafts=$available?$store->inboxDrafts():[];
    $draftItems=$available&&$draftQuery!==''?$store->inboxDrafts($draftQuery):$drafts;
    try{if(!$available){$threadId=0;$draftId=0;}if($threadId&&!$draftWorkspace){$thread=$store->inboxThread($threadId);$messageSize=audiencePageSize($_GET,'message_size',100);$before=max(0,(int)($_GET['before']??0));
            $historyCounts = $store->one("SELECT COUNT(*) AS total, COUNT(CASE WHEN direction='comment' THEN 1 END) AS notes
                FROM marketing_inbox_messages WHERE audience_id=? AND thread_id=?".($before?' AND id<?':''),
                $before?[$store->audienceId,$threadId,$before]:[$store->audienceId,$threadId]);
            $messageTotal = (int)$historyCounts['total'];
            $noteTotal = (int)$historyCounts['notes'];
            $messagePage=max(1,min(max(1,(int)ceil($messageTotal/$messageSize)),(int)($_GET['message_page']??1)));
            $messages=$store->inboxMessages($threadId,$before,$messagePage,$messageSize);
        }
        if ($draftId) {
            $draft=$store->inboxDraft($draftId);
            $threadId=(int)$draft['thread_id'];
            if ($threadId) $thread=$store->inboxThread($threadId);
            if ($draft['contact_id']) $recipient=$store->person((int)$draft['contact_id']);
        } elseif ($panel==='compose' && $thread) {
            $recipient=$thread['contact'];
        } elseif ($panel==='compose' && !empty($_GET['contact'])) {
            $recipient=$store->person((int)$_GET['contact']);
        }
    } catch (InvalidArgumentException $e) { $error=$e->getMessage(); }
    $preferences=$available?$store->inboxNotificationSettings():['version'=>0,'email_alerts'=>0,'browser_alerts'=>0];$readiness=$available?$store->inboxSendReadiness():['ready'=>false,'reasons'=>[]];
    $senderReview = $thread && $thread['folder'] === 'review' ? $store->inboxSenderReview($thread['sender_email']) : null;
    if (($senderReview['state'] ?? '') === 'match') {
        $senderReview['campaign'] = $store->inboxCampaignSuggestion($thread, $senderReview['id']);
    }
    $teamQuotes = !empty($thread['contact']) && $messages ? $store->inboxTeamQuotes($messages) : [];
    $forwardMessages = $canSend && $thread && $panel === '' ? $store->inboxActionMessages($thread, $messages) : [];
    $forwardUsers=$forwardMessages?$store->inboxForwardUsers():[];
    $replyTaskUsers=array_filter($forwardUsers, static fn(array $user):bool=>canManageFollowUpTasks($user['role']));
    $forwardRequirement=audienceInboxSmtpRequirement();
    $notificationRecipient=$panel==='notifications'?$store->one('SELECT email,email_verified_at FROM users WHERE id=?',[$actor]):null;
    $routing=$available&&$panel==='sources'&&$canSources?$store->inboxRoutingStatus():['configured'=>false,'address'=>'','latest'=>null,'verified_at'=>null];
    $replyReasons = ($draft || $thread || $recipient) ? $store->inboxRecipientEligibility($draft ?? [
        'contact_id'=>$thread['contact']['id'] ?? $recipient['id'] ?? 0, 'thread_id'=>$threadId,
    ])['reasons'] : [];
    $csrf=csrfInput();$themeKey=currentAccountKey().':'.$actor.':'.$store->audienceId;
    $visibleMessage = $thread && $panel==='' && $messages && !$before && $messagePage===1
        ? (int)max(array_column($messages, 'id')) : 0;
    $observedRead = $visibleMessage ? $store->one('SELECT last_read_id FROM marketing_inbox_read_state
        WHERE audience_id=? AND thread_id=? AND user_id=?',[$store->audienceId,$threadId,$actor]) : null;
    $config=['endpoint'=>$draftWorkspace?$draftUrl():$url(),'thread'=>$threadId,'draftWorkspace'=>$draftWorkspace,'lastMessage'=>$visibleMessage,'observedRead'=>(int)($observedRead['last_read_id']??-1),'draft'=>$draftId,'draftVersion'=>(int)($draft['version']??0),'browserAlerts'=>(bool)$preferences['browser_alerts'],'notifications'=>$available?$store->inboxNotifications():[]];
    releaseApplicationSessionLock();
    $workspacePageTitle = applicationPageTitle('Inbox');
    $workspaceHeadOptions = ['styles'=>['assets/css/pages/audience.min.css','assets/css/pages/audience-inbox.min.css'],'scripts'=>['assets/js/audience.min.js','assets/js/audience-inbox.min.js']];
    $workspaceBodyTemplate = 'inbox';
    require __DIR__ . '/templates/audience/page.php';
}
