<?php
declare(strict_types=1);
require_once __DIR__.'/audience_store.php';
require_once __DIR__.'/audience_inbox_email.php';

/** Return null for ordinary Chron mail, a review reason for an invalid Inbox route, or its connected source. */
function audienceInboxInboundTarget(mysqli $db, array $m): ?array
{
    if(!audienceInboxInstalled($db))return null;
    $route=localAccountMailRoute($m);$targets=array_values(array_filter($route['targets'],static fn($t)=>$t['type']==='M'));
    $shaped=str_contains(strtolower((string)$m['to_addresses'].(string)$m['cc_addresses']),'+mm.')||preg_match('/\[MOED@[^\]]{1,100}#M/',$m['subject']."\n".$m['body_text']);
    if(!$targets&&!$shaped)return null;
    if($route['account_key']!==currentAccountKey()||count($targets)!==1||count($route['targets'])!==1) {
        return ['reason'=>'Inbox routing must identify exactly one valid Account and reply source.'];
    }
    $source = $db->execute_query('SELECT r.*,s.gateway_confirmed FROM marketing_inbox_routes r
        JOIN marketing_inbox_settings s ON s.audience_id=r.audience_id WHERE r.audience_id=1 AND r.id=? AND r.enabled=1',
        [$targets[0]['id']])->fetch_assoc();
    return $source ? ['source'=>$source] : ['reason'=>'The Inbox email source is not connected.'];
}

function audienceInboxHasCampaignRecipient(array $message, array $source): bool
{
    if ($source['source'] !== 'email' || (int)$source['reference_id'] !== 0 || !$source['gateway_confirmed']) return false;
    $address = audienceInboxAddress($message['gateway_address'], currentAccountKey(), (int)$source['id'], accountMailSigningKey());
    return in_array($address, inboundEmailDecodeAddressList($message['to_addresses']), true)
        || in_array($address, inboundEmailDecodeAddressList($message['cc_addresses']), true);
}

/** Apply the same content, size and scanner checks to queued mail and Bridge label imports. */
function audienceInboxInboundContent(string $text, array $names, array $parts): array
{
    $attachments = [];
    foreach ($parts as $part) {
        try {
            $attachments[] = audienceInboxAttachment($part['filename'], $part['content']);
        } catch (InvalidArgumentException) {
            // Keep a missing-file notice in place of an unsafe download.
        }
    }
    $missing = array_diff($names, array_column($attachments, 'filename'));
    if ($missing) $text .= "\n\nAttachments not retained (unsupported type or size): ".implode(', ', $missing);
    return [$text, $attachments];
}

/** Consume a signed Inbox route before the ordinary Engagement/Inquiry filing path. */
function processAudienceInboxInbound(mysqli $db,int $id):?string
{
    $m=$db->execute_query('SELECT * FROM inbound_email_messages WHERE id=?',[$id])->fetch_assoc();
    $target=$m ? audienceInboxInboundTarget($db,$m) : null;
    if ($target === null) return null;
    if (!in_array($m['status'],['pending','processing','review'],true)) return $m['status'];
    $review=static function(string $reason)use($db,$id):string{
        $db->execute_query("UPDATE inbound_email_messages SET status='review',review_reason=?,processing_started_at=NULL,last_error=NULL WHERE id=? AND status IN ('pending','processing','review')",[$reason,$id]);
        return 'review';
    };
    if (isset($target['reason'])) return $review($target['reason']);
    $source = $target['source'];
    $authentication=inboundEmailSenderAuthentication($m,true);
    $verified = !empty($authentication['trusted']);
    if(audienceInboxRouteReceiptsInstalled($db))$db->execute_query('INSERT IGNORE INTO marketing_inbox_route_receipts(audience_id,inbound_id,route_id,sender_verified,authentication_method,received_at) VALUES (1,?,?,?,?,?)',[$id,$source['id'],(int)$verified,$authentication['method']??'unverified',$m['received_at']]);
    if (!$verified && !audienceInboxHasCampaignRecipient($m,$source)) return $review('Inbox requires a sender authenticated by the trusted receiving gateway.');
    if(!$source['gateway_confirmed'])return $review('The receiving test passed. An administrator must connect Inbox email routing in Sources before this message can be filed.');
    if(audienceInboxAutoReply($m['raw_headers'])){$db->execute_query("UPDATE inbound_email_messages SET status='rejected',review_reason='Automatic reply filtered from MessageMonkey Inbox.',processing_started_at=NULL WHERE id=? AND status IN ('pending','processing','review')",[$id]);return 'rejected';}
    $thread=$source['source']==='thread'?(int)$source['reference_id']:0;
    $parts = $db->execute_query('SELECT filename,content FROM marketing_inbox_inbound_parts WHERE inbound_id=? ORDER BY part_number',[$id])->fetch_all(MYSQLI_ASSOC);
    [$text, $attachments] = audienceInboxInboundContent($m['body_text'], inboundEmailDecodeStringList($m['attachment_names']), $parts);
    if (!$verified && strlen($text) > AUDIENCE_INBOX_TEXT_BYTES) {
        $notice = "\n\n[Long reply shortened here. The full text is retained in inbound message #".$id.'.]';
        $text = mb_strcut($text, 0, AUDIENCE_INBOX_TEXT_BYTES - strlen($notice), 'UTF-8').$notice;
    }
    $rfc=trim((string)$m['rfc_message_id'],'<>');$rfc=$rfc!==''?'<'.$rfc.'>':'';
    $store=new AudienceStore($db,1,0,'Inbox gateway');
    return $store->transaction(function()use($db,$store,$m,$id,$thread,$source,$attachments,$text,$rfc,$verified):string{
        $locked=$db->execute_query('SELECT status FROM inbound_email_messages WHERE id=? FOR UPDATE',[$id])->fetch_assoc();
        if (!$locked) throw new InvalidArgumentException('This inbound message is no longer available.');
        if (!in_array($locked['status'], ['pending','processing','review'], true)) return $locked['status'];
        // Unverified headers must neither select a conversation nor provide references for a future reply.
        $conversation = $store->inboxReceive(
            $source['source']==='thread'?'email':$source['source'], (int)$source['reference_id'],
            $m['sender_address'], $m['sender_name']??'', $m['subject'], $text, bin2hex($m['deduplication_hash']),
            $verified, $verified ? audienceInboxReferences($m['raw_headers']) : [], $thread, $attachments, true,
            $verified ? $rfc : '', $verified ? null : $m['received_at']
        );
        $details=json_encode(['message_monkey_inbox'=>$conversation,'account'=>currentAccountKey()],JSON_THROW_ON_ERROR);
        $db->execute_query("UPDATE inbound_email_messages SET status='processed',routing_details=?,review_reason=NULL,processing_started_at=NULL,last_error=NULL,processed_at=UTC_TIMESTAMP() WHERE id=?",[$details,$id]);return 'processed';
    });
}

function audienceInboxAlertUrl(int $threadId): string
{
    return currentAccountPublicUrl() . '/audience.php?view=inbox&thread=' . $threadId;
}

/** Recheck consent, identity and staff authorization before preparing a message for delivery. */
function audienceInboxServiceReady(mysqli $db, array $job, array $message, ?DateTimeImmutable $sentAt = null): array
{
    if (!audienceInboxInstalled($db)) throw new DomainException('Inbox is unavailable.');
    if ($job['kind'] === 'inbox-alert' && isset($message['inbox_reply_task_id'])) {
        // An explicit assignment is independent of the recipient's optional Inbox activity digest.
        $task = $db->execute_query(
            "SELECT f.due_date,f.priority,u.email,u.display_timezone,m.direction,m.email_subject
             FROM follow_up_tasks f JOIN users u ON u.id=f.assigned_to
             JOIN marketing_inbox_threads t ON t.id=? AND t.audience_id=1 AND t.status<>'trash'
             ".AudienceStore::INBOX_ACTION_CONTACT_JOIN."
             JOIN marketing_inbox_messages m ON m.audience_id=t.audience_id AND m.thread_id=t.id
             JOIN users creator ON creator.id=? AND creator.account_status='active' AND creator.role IN ('admin','editor')
             WHERE f.id=? AND f.is_archived=0 AND f.status IN ('open','in_progress','waiting')
               AND m.id=? AND m.direction IN ('inbound','outbound')
               AND u.id=? AND u.account_status='active' AND u.role IN ('admin','editor') AND u.email_verified_at IS NOT NULL",
            [$message['inbox_thread_id'], $job['actor_id'], $message['inbox_reply_task_id'],
                $message['inbox_email_id'], $message['inbox_notification_user']]
        )->fetch_assoc();
        if (!$task || strtolower($task['email']) !== $message['email']) {
            throw new DomainException('This reply task or its assigned recipient is no longer eligible.');
        }
        return array_replace($message, audienceInboxReplyTaskEmail(
            $message['inbox_reply_task_id'], $job['actor_label'], $task['due_date'], $task['priority'],
            $task['display_timezone'], $sentAt, $message['inbox_reply_task_note'] ?? '',
            $task['direction'] === 'inbound' && isset($task['email_subject'])
        ));
    }
    if ($job['kind'] === 'inbox-alert') {
        $notification = $db->execute_query(
            "SELECT u.email, u.display_timezone, n.thread_id, n.kind
             FROM marketing_inbox_notifications n
             JOIN users u ON u.id=n.user_id
             JOIN marketing_inbox_threads t ON t.audience_id=n.audience_id AND t.id=n.thread_id
             JOIN marketing_inbox_user_settings p ON p.audience_id=n.audience_id AND p.user_id=n.user_id
             WHERE n.audience_id=1 AND n.id=? AND n.user_id=? AND n.read_at IS NULL AND t.status<>'trash'
               AND u.role IN ('admin','editor') AND u.account_status='active' AND u.email_verified_at IS NOT NULL
               AND p.email_alerts=1 AND n.created_at>=p.updated_at",
            [$message['inbox_notification_id'] ?? 0, $message['inbox_notification_user'] ?? 0]
        )->fetch_assoc();
        if (!$notification || strtolower($notification['email']) !== strtolower($message['email'])) {
            throw new DomainException('The Inbox notification is no longer eligible.');
        }
        // A deferred send can cross 6 PM or follow a change in the recipient's preference.
        $url = audienceInboxAlertUrl((int) $notification['thread_id']);
        return array_replace($message, audienceInboxAlertEmail(
            $url, false, $notification['kind'], $notification['display_timezone'], $sentAt
        ));
    }
    $actor=$db->execute_query("SELECT id FROM users WHERE id=? AND role IN ('admin','editor') AND account_status='active'",[$job['actor_id']])->fetch_assoc();if(!$actor)throw new DomainException('The sender no longer has Inbox access.');
    $store=new AudienceStore($db,1,(int)$job['actor_id'],'Inbox worker');
    if ($job['kind'] === 'inbox-forward') {
        if (!$store->inboxForwardDeliveryAllowed((int)$job['id'], (int)$message['inbox_thread_id'], $message['email'])) {
            throw new DomainException('This forwarded email or its MOED recipient is no longer available.');
        }
        return $message;
    }
    $eligible=$store->inboxRecipientEligibility(['contact_id'=>$job['contact_id'],'thread_id'=>$message['inbox_thread_id']??0]);
    if($eligible['reasons']||!$eligible['person']||strtolower($eligible['person']['email'])!==strtolower($message['email'])||empty($store->inboxSettings()['gateway_confirmed']))throw new DomainException('Inbox recipient, source, or permissions changed.');
    return $message;
}
function audienceInboxDeliveryMessage(array $message):array
{
    $files=[];$total=0;
    foreach($message['attachments']??[]as$file){
        $bytes=base64_decode($file['data_base64']??'',true);
        if($bytes===false)throw new DomainException('Invalid frozen attachment.');
        $attachment=audienceInboxAttachment($file['filename']??'',$bytes,false);
        $total+=$attachment['size'];
        if($total>AUDIENCE_INBOX_ATTACHMENTS_BYTES||count($files)>=10)throw new DomainException('Inbox attachments exceed the delivery limit.');
        // The MIME writer requires an ASCII filename even when the Inbox kept a display name.
        $attachment['filename']=preg_replace('/[^A-Za-z0-9._-]+/', '_', $attachment['filename']);
        $files[]=$attachment;
    }
    $message['attachments']=[...$files,...audienceInboxAlertInlineImages($message['inline_images']??[])];return $message;
}

/** Send internal forwards and task assignments using MOED's operational relay and budget. */
function audienceInboxInternalViaSmtp(mysqli $db, array $message): string
{
    $requirement = audienceInboxSmtpRequirement();
    if ($requirement !== null) throw new DomainException($requirement);
    try {
        $smtp = new SmtpSession($db);
    } catch (MailBudgetDeferredException|SmtpResponseException $e) {
        throw $e;
    } catch (RuntimeException $e) {
        // No envelope or message bytes were sent while opening the connection.
        throw new SmtpPreDataException('Unable to connect to the MOED SMTP relay.', 0, $e);
    }
    try {
        $smtp->send($message['email'], $message['subject'], $message['text'], htmlBody: $message['html'] ?? null,
            messageId: $message['message_id'], attachments: $message['attachments'],
            progress: smtpDeliveryProgress($db, 'marketing_service_mail', (int) $message['native_service_id'], $message['claim_token']));
        return 'accepted';
    } finally {
        $smtp->close();
    }
}

/** Retain signed service receipts without replaying mail or changing test-recipient consent. */
function audienceServiceMailProviderEvent(AudienceStore $store,array $settings,array $envelope,array $mail,string $correlation,string $providerId,string $type,string $at,array $details=[]):string
{
    if(!$store->inboxAvailable())return 'ignored';
    $job=$store->one("SELECT * FROM marketing_service_mail WHERE audience_id=? AND kind IN ('test','inbox','inbox-alert','subscription-notice') AND ses_correlation=? AND provider_account_id=? AND provider_region=? AND delivery_started_at IS NOT NULL FOR UPDATE",[$store->audienceId,$correlation,$settings['aws_account_id'],$settings['region']]);
    if(!$job||count($mail['destination']??[])!==1||!hash_equals($job['recipient_hash'],audienceDispatchEmailHash((string)$mail['destination'][0]))||($job['provider_message_id']!==null&&$job['provider_message_id']!==$providerId))return 'ignored';
    $store->write('INSERT IGNORE INTO marketing_ses_notifications(audience_id,notification_id,event_type) VALUES (?,?,?)',[$store->audienceId,$envelope['MessageId'],$type]);if($store->db->affected_rows!==1)return 'duplicate';
    $person=null;
    if(in_array($job['kind'],['inbox','subscription-notice'],true)&&in_array($type,AUDIENCE_DELIVERY_OUTCOMES,true)){
        $person=$store->one('SELECT id,email,email_status FROM marketing_contacts WHERE audience_id=? AND id=? AND deleted_at IS NULL FOR UPDATE',[$store->audienceId,$job['contact_id']]);
    }
    $store->write('INSERT INTO marketing_inbox_delivery_events(audience_id,service_mail_id,event_type,event_at) VALUES (?,?,?,?)',[$store->audienceId,$job['id'],$type,$at]);
    $store->write("UPDATE marketing_service_mail SET provider_message_id=?,error_message=IF(state='uncertain','',error_message),state=IF(state='uncertain','accepted',state) WHERE audience_id=? AND id=?",[$providerId,$store->audienceId,$job['id']]);
    if($person&&$type==='complaint'){
        $store->write("INSERT INTO marketing_contact_events(contact_id,actor_user_id,actor_label,actor_type,event_type,details_json,created_at)
            VALUES (?,NULL,'Authenticated event source','provider','email_complaint',JSON_OBJECT(),?)",[$person['id'],$at]);
    }
    $store->applyDeliverySuppression($person,$job['recipient_hash'],$job['delivery_started_at'],$type,$at,$details+['inbox_service_mail_id'=>(int)$job['id']]);
    $store->write('UPDATE marketing_ses_settings SET last_event_at=UTC_TIMESTAMP() WHERE audience_id=? AND generation=?',[$store->audienceId,$settings['generation']]);return 'accepted';
}

/** Opt-in staff alerts use the same encrypted, quota-limited SES queue. No message body leaves Inbox. */
function queueAudienceInboxAlerts(mysqli $db,int $limit=10):int
{
    if(!audienceInboxInstalled($db)||!accountSecurityAccessAllowed())return 0;
    $s=$db->query('SELECT * FROM marketing_ses_settings WHERE audience_id=1')->fetch_assoc();if(!$s||audienceSesReasons($s,$s['from_email']))return 0;
    $count=0;$store=new AudienceStore($db,1,0,'Inbox notifications');
    foreach($store->all("SELECT n.id FROM marketing_inbox_notifications n JOIN marketing_inbox_threads t ON t.audience_id=n.audience_id AND t.id=n.thread_id AND t.status<>'trash' JOIN marketing_inbox_user_settings p ON p.user_id=n.user_id AND p.audience_id=n.audience_id AND p.email_alerts=1 JOIN users u ON u.id=n.user_id AND u.role IN ('admin','editor') AND u.account_status='active' AND u.email_verified_at IS NOT NULL WHERE n.audience_id=1 AND n.email_checked_at IS NULL AND n.read_at IS NULL AND n.created_at>=p.updated_at AND n.created_at>DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 DAY) ORDER BY n.id LIMIT ".min(20,max(1,$limit)))as$row){
        $count+=$store->transaction(function()use($store,$row,$s){$n=$store->one('SELECT * FROM marketing_inbox_notifications WHERE id=? AND audience_id=1 FOR UPDATE',[$row['id']]);if(!$n||$n['read_at']||$n['email_checked_at'])return 0;
            $u=$store->one("SELECT u.id,u.email FROM users u JOIN marketing_inbox_user_settings p ON p.user_id=u.id AND p.audience_id=1 AND p.email_alerts=1 WHERE u.id=? AND u.role IN ('admin','editor') AND u.account_status='active' AND u.email_verified_at IS NOT NULL",[$n['user_id']]);if(!$u)return 0;
            $url=audienceInboxAlertUrl((int)$n['thread_id']);$messageId='<inbox-alert-'.bin2hex(random_bytes(24)).'@message-monkey.invalid>';
            $message=['email'=>audienceInboxEmail($u['email'])]+audienceInboxAlertCopy($url,false,$n['kind'])+['from_email'=>$s['from_email'],'from_name'=>'MessageMonkey Inbox','message_id'=>$messageId,'ses_binding'=>audienceSesBinding($s),'inbox_notification_user'=>(int)$u['id'],'inbox_notification_id'=>(int)$n['id']];
            $sealed=\Dnr\Security\ApplicationKey::seal(json_encode(['message'=>$message],JSON_THROW_ON_ERROR));
            $store->write("INSERT INTO marketing_service_mail(audience_id,kind,actor_id,actor_label,operation_key,payload_ciphertext,message_id,next_attempt_at,expires_at) VALUES (1,'inbox-alert',?,'Inbox notifications',?,?,?,UTC_TIMESTAMP(),DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 DAY))",[$u['id'],hash('sha256','inbox-alert:'.$n['id']),$sealed,$messageId]);$mail=(int)$store->db->insert_id;
            $store->write('UPDATE marketing_inbox_notifications SET email_mail_id=?,email_checked_at=UTC_TIMESTAMP() WHERE id=? AND audience_id=1',[$mail,$n['id']]);return 1;
        });
    }return $count;
}
