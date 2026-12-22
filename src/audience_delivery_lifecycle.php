<?php
declare(strict_types=1);

/** Released hold-outs reuse the confirmed snapshot and are never selected from the live audience. */
function audienceChooseWinner(mysqli $db,int $delivery,string $winner):void
{
    throw new InvalidArgumentException('A/B testing is not available in MessageMonkey.');
}

function processAudienceLifecycle(mysqli $db,?callable $progress=null):void
{
    $jobs=$db->query("SELECT id,campaign_id FROM marketing_campaign_deliveries WHERE audience_id=1 AND state NOT IN ('paused','cancelled') AND ((experiment_due_at<=UTC_TIMESTAMP() AND winner_key IS NULL) OR (state='completed' AND resend_due_at<=UTC_TIMESTAMP() AND resend_created_at IS NULL)) ORDER BY id LIMIT 20")->fetch_all(MYSQLI_ASSOC);
    foreach($jobs as$job){$lock=audienceDispatchLock($db,1,(int)$job['campaign_id']);try{
        $job=$db->execute_query('SELECT * FROM marketing_campaign_deliveries WHERE id=?',[$job['id']])->fetch_assoc();if(in_array($job['state'],['paused','cancelled'],true))continue;
        $snapshot=json_decode(\Dnr\Security\ApplicationKey::open($job['snapshot_ciphertext']),true,64,JSON_THROW_ON_ERROR);$draft=$snapshot['draft'];if(!empty($draft['experiment'])||!empty($draft['design_variants']))continue;
        if($job['experiment_due_at']&&$job['winner_key']===null&&strtotime($job['experiment_due_at'].' UTC')<=time()){
            if(($draft['experiment']['winner']??'manual')==='manual')continue;
            $pending=(int)$db->execute_query("SELECT COUNT(*) n FROM marketing_campaign_recipients WHERE delivery_id=? AND phase='test' AND state IN ('queued','processing')",[$job['id']])->fetch_assoc()['n'];if($pending)continue;
            $type=$draft['experiment']['winner']==='opens'?'open':'click';$scores=$db->execute_query("SELECT r.variant_key,COUNT(DISTINCT CASE WHEN e.event_type=? AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(e.details_json,'$.bot')),'false')<>'true' THEN r.contact_id END) engaged,COUNT(DISTINCT CASE WHEN r.state='accepted' THEN r.contact_id END) sent FROM marketing_campaign_recipients r LEFT JOIN marketing_message_events e ON e.recipient_id=r.id WHERE r.delivery_id=? AND r.phase='test' GROUP BY r.variant_key",[$type,$job['id']])->fetch_all(MYSQLI_ASSOC);
            usort($scores,static fn($a,$b)=>(($b['sent']?(float)$b['engaged']/$b['sent']:0)<=>($a['sent']?(float)$a['engaged']/$a['sent']:0))?:((int)$a['variant_key']<=>(int)$b['variant_key']));
            audienceChooseWinner($db,(int)$job['id'],(string)($scores[0]['variant_key']??'0'));
        }
        if($job['state']==='completed'&&$job['resend_due_at']&&!$job['resend_created_at']&&strtotime($job['resend_due_at'].' UTC')<=time()){
            $db->begin_transaction();try{
                $locked=$db->execute_query('SELECT resend_created_at FROM marketing_campaign_deliveries WHERE id=? FOR UPDATE',[$job['id']])->fetch_assoc();if($locked['resend_created_at']){$db->commit();continue;}
                $kind=($draft['resend']['segment']??'non-openers')==='non-clickers'?'click':'open';$ignore=!empty($draft['resend']['ignore_bots']);$membershipOnly=isset($snapshot['resend_allowed_ids'])||!empty($snapshot['resend_membership_frozen']);$filter=$ignore?" AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(e.details_json,'$.bot')),'false')<>'true'":'';
                $engagementWhere=$membershipOnly?'':" AND NOT EXISTS(SELECT 1 FROM marketing_message_events e WHERE e.recipient_id=r.id AND e.event_type=? $filter)";
                $n=0;$last=0;
                do{
                if($progress)$progress();
                $rows=$db->execute_query("SELECT r.* FROM marketing_campaign_recipients r WHERE r.delivery_id=? AND r.state='accepted' AND r.phase<>'resend' $engagementWhere AND r.id>? ORDER BY r.id LIMIT 200",[...($membershipOnly?[$job['id']]:[$job['id'],$kind]),$last])->fetch_all(MYSQLI_ASSOC);
                foreach($rows as$r){$last=(int)$r['id'];if(isset($snapshot['resend_allowed_ids'])&&!in_array((int)$r['contact_id'],$snapshot['resend_allowed_ids'],true))continue;$sealed=json_decode(\Dnr\Security\ApplicationKey::open($r['context_ciphertext']),true,64,JSON_THROW_ON_ERROR);
                    if(!empty($snapshot['resend_membership_frozen'])&&empty($sealed['resend_allowed']))continue;
                    $sealed['token']=bin2hex(random_bytes(32));$mid=audienceCampaignMessageId($snapshot,'resend');
                    $db->execute_query("INSERT IGNORE INTO marketing_campaign_recipients(audience_id,delivery_id,contact_id,email_hash,context_ciphertext,token_hash,message_id,next_attempt_at,variant_key,phase,original_recipient_id) VALUES (1,?,?,?,?,?,?,UTC_TIMESTAMP(),?,'resend',?)",[$job['id'],$r['contact_id'],$r['email_hash'],\Dnr\Security\ApplicationKey::seal(json_encode($sealed,JSON_THROW_ON_ERROR)),hash('sha256',$sealed['token']),$mid,$r['variant_key'],$r['id']]);$n+=$db->affected_rows;
                }
                }while(count($rows)===200);
                $db->execute_query("UPDATE marketing_campaign_deliveries SET resend_created_at=UTC_TIMESTAMP(),state=IF(?,'sending',state),version=version+1 WHERE id=?",[$n,$job['id']]);if($n)$db->execute_query("UPDATE marketing_campaigns SET status='sending' WHERE audience_id=1 AND id=?",[$job['campaign_id']]);$db->commit();
            }catch(Throwable $e){$db->rollback();throw $e;}
        }
    }finally{$db->execute_query('SELECT RELEASE_LOCK(?)',[$lock]);}}
}
function processAudienceServiceMail(mysqli $db,int $limit=5,?callable $deliver=null):int
{
    if(accountOutboundMailHeld())return 0;
    if(function_exists('accountSecurityAccessAllowed')&&!accountSecurityAccessAllowed())return 0;
    if(!audienceMailPolicyAvailable($db))return 0;
    require_once __DIR__.'/audience_ses_worker.php';
    $deliver??=static fn(array $message,string $kind):string=>audienceSesDeliver($db,$message,$kind);
    $db->query("UPDATE marketing_service_mail SET state=IF(delivery_started_at IS NULL,'failed','uncertain'),payload_ciphertext=IF(kind IN ('confirmation','subscription-notice'),'',payload_ciphertext),error_message='The worker stopped before a final receipt.' WHERE audience_id=1 AND state='processing' AND started_at<DATE_SUB(UTC_TIMESTAMP(),INTERVAL 10 MINUTE)");
    $db->query("UPDATE marketing_service_mail SET state='failed',payload_ciphertext=IF(kind IN ('confirmation','subscription-notice'),'',payload_ciphertext),error_message='This request expired.' WHERE audience_id=1 AND state='queued' AND expires_at<=UTC_TIMESTAMP()");
    $count=0;
    for($i=0;$i<min(20,max(1,$limit));$i++){
        $db->begin_transaction();try{$job=$db->query("SELECT * FROM marketing_service_mail WHERE audience_id=1 AND state='queued' AND next_attempt_at<=UTC_TIMESTAMP() AND expires_at>UTC_TIMESTAMP() ORDER BY id LIMIT 1 FOR UPDATE SKIP LOCKED")->fetch_assoc();if(!$job){$db->commit();break;}$claim=bin2hex(random_bytes(16));$db->execute_query("UPDATE marketing_service_mail SET state='processing',attempts=attempts+1,claim_token=?,started_at=UTC_TIMESTAMP(),delivery_started_at=NULL WHERE id=?",[$claim,$job['id']]);$db->commit();}catch(Throwable $e){$db->rollback();throw $e;}
        $state='failed';$error='';$retry=gmdate('Y-m-d H:i:s',time()+120);$deferred=false;$started=false;$inboxLock=null;
        $internal=$job['kind']==='inbox-forward';
        try{$payload=json_decode(\Dnr\Security\ApplicationKey::open($job['payload_ciphertext']),true,64,JSON_THROW_ON_ERROR);$message=$payload['message'];
            $internal=$internal||($job['kind']==='inbox-alert'&&isset($message['inbox_reply_task_id']));
            if($job['kind']==='test')audienceDispatchWorkerReady($db,1,$payload['snapshot'],null,true);
            elseif(!$internal)audienceSesWorkerReady($db,1,$message['from_email'],$message['ses_binding']??[]);
            if($job['kind']==='confirmation'){$person=$db->execute_query('SELECT id,email,email_status,is_archived,deleted_at FROM marketing_contacts WHERE audience_id=1 AND id=?',[$job['contact_id']])->fetch_assoc();$challenge=$db->execute_query('SELECT id FROM marketing_consent_challenges WHERE service_mail_id=? AND used_at IS NULL AND expires_at>UTC_TIMESTAMP()',[$job['id']])->fetch_assoc();if(!$person||!$challenge||$person['deleted_at']||!audienceConfirmationArchiveAllowed($db,1,$person,(int)$challenge['id'])||$person['email_status']==='cleaned'||strtolower($person['email'])!==strtolower($message['email']))throw new DomainException('Confirmation is no longer eligible.');}
            if($job['kind']==='subscription-notice'){
                $person=$db->execute_query("SELECT id FROM marketing_contacts WHERE audience_id=1 AND id=? AND email=? AND email_status='subscribed' AND is_archived=0 AND deleted_at IS NULL",[$job['contact_id'],$message['email']])->fetch_assoc();
                $hash=audienceDispatchEmailHash($message['email']);
                $blocked=$db->execute_query('SELECT email_hash FROM marketing_email_optouts WHERE audience_id=1 AND email_hash=?',[$hash])->fetch_assoc()
                    || audienceDeletedEmailSuppressed($db,1,(int)$job['contact_id'],$hash);
                if(!$person||$blocked)throw new DomainException('Subscription notice is no longer eligible.');
            }
            if($job['kind']==='audience-alert'){require_once __DIR__.'/audience_notification_runtime.php';$message=audienceChangeAlertReady($db,$message);}
            if(in_array($job['kind'],['inbox','inbox-alert','inbox-forward'],true)){
                require_once __DIR__.'/audience_inbox_runtime.php';
                if($job['kind']!=='inbox-alert'||$internal){$candidate='mm-inbox-1-'.(int)($message['inbox_thread_id']??0);if((int)$db->execute_query('SELECT GET_LOCK(?,0) acquired',[$candidate])->fetch_assoc()['acquired']!==1)throw new MailBudgetDeferredException(gmdate('Y-m-d H:i:s',time()+5),'This Inbox conversation is busy.');$inboxLock=$candidate;}
                $message=audienceInboxServiceReady($db,$job,$message);
                $message=audienceInboxDeliveryMessage($message);
            }
            $db->execute_query("UPDATE marketing_service_mail SET delivery_started_at=UTC_TIMESTAMP() WHERE id=? AND claim_token=? AND state='processing' AND delivery_started_at IS NULL",[$job['id'],$claim]);
            if($db->affected_rows!==1)throw new DomainException('The service delivery claim changed.');
            $started=true;$message['native_service_id']=(int)$job['id'];$message['claim_token']=$claim;if($job['kind']==='test')$message['ses_binding']=$payload['snapshot']['ses']??[];
            $state=$internal?audienceInboxInternalViaSmtp($db,$message):$deliver($message,$job['kind']);
            if(!in_array($state,['accepted','development'],true))throw new RuntimeException('Invalid mail receipt.');
        }catch(MailBudgetDeferredException $e){$state='queued';$retry=$e->retryAt;$error=$e->getMessage();$deferred=true;}
        catch(SmtpPreDataException $e){$state=(int)$job['attempts']<2?'queued':'failed';$error='SMTP connection failed before DATA.';}
        catch(SmtpResponseException $e){$state=$e->statusCode()<500&&(int)$job['attempts']<2?'queued':'failed';$error='The SMTP relay declined the request.';}
        catch(AudienceSesMessageException $e){$state='failed';$error=$e->getMessage();}
        catch(DomainException|InvalidArgumentException $e){$state='failed';$error=$internal?'The internal email is no longer eligible or the SMTP relay rejected it.':'The request is no longer eligible or SES rejected it.';}
        catch(Throwable $e){$state=$started?'uncertain':'failed';$error=$started?($internal?'SMTP':'SES').' acceptance is uncertain. This message will not be replayed automatically.':'Unable to prepare this message.';}
        finally{if($inboxLock!==null)$db->execute_query('SELECT RELEASE_LOCK(?)',[$inboxLock]);}
        // A callback may arrive before a timed-out send returns. Its verified receipt
        // resolves acceptance just as a callback arriving after this pass would.
        if(!$internal&&$state==='uncertain'&&audienceInboxInstalled($db)&&(int)$db->execute_query('SELECT COUNT(*) n FROM marketing_inbox_delivery_events WHERE audience_id=1 AND service_mail_id=?',[$job['id']])->fetch_assoc()['n']>0){$state='accepted';$error='';}
        $db->execute_query("UPDATE marketing_service_mail SET state=?,error_message=?,next_attempt_at=?,attempts=attempts-?,payload_ciphertext=IF(kind IN ('confirmation','subscription-notice') AND ?<>'queued','',payload_ciphertext),claim_token=NULL WHERE id=? AND claim_token=? AND state='processing'",[$state,$error,$retry,$deferred?1:0,$state,$job['id'],$claim]);$count++;
    }return $count;
}
