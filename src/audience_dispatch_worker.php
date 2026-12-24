<?php
declare(strict_types=1);
require_once __DIR__.'/email_helpers.php';
require_once __DIR__.'/audience_design.php';
require_once __DIR__.'/audience_delivery_setup.php';
require_once __DIR__.'/audience_dispatch.php';
require_once __DIR__.'/audience_delivery_runtime.php';
require_once __DIR__.'/audience_delivery_lifecycle.php';

require_once __DIR__.'/audience_ses_worker.php';
require_once __DIR__.'/audience_flow_runtime.php';

// Use the queue index even when estimates favor the accepted-at index late in
// a delivery. InnoDB appends the primary key for FIFO order at equal due times.
const AUDIENCE_CAMPAIGN_CLAIM_SQL = "SELECT id,contact_id,context_ciphertext,message_id,variant_key,phase,email_hash,attempts
    FROM marketing_campaign_recipients FORCE INDEX (audience_id)
    WHERE audience_id=1 AND delivery_id=? AND state='queued' AND phase<>'hold' AND next_attempt_at<=UTC_TIMESTAMP()
    ORDER BY next_attempt_at,id LIMIT 1 FOR UPDATE SKIP LOCKED";

/** Dispatch-time authorization is independent of the web application's review receipt. */
function audienceDispatchWorkerReady(mysqli $db,int $audience,array $snapshot,?callable $resolver=null,bool $testOnly=false,?callable $sesFactory=null):void
{
    if(!empty($snapshot['draft']['experiment'])||!empty($snapshot['draft']['design_variants']))throw new DomainException('A/B testing is not available in MessageMonkey.');
    $settings = audienceSesWorkerReady($db,$audience,$snapshot['draft']['from_email'],$snapshot['ses']??[],$sesFactory,$resolver);
    if (!$testOnly && $settings['blocked_until'] && strtotime($settings['blocked_until'].' UTC') > time()) {
        throw new MailBudgetDeferredException($settings['blocked_until'], 'Waiting for the SES sending allowance.');
    }
    if(trim((string)($snapshot['identity']['LIST:ADDRESS']??''))==='')throw new DomainException('The mailing address is missing.');
    audienceDispatchBase($snapshot['base']);
}

/** Finalize exactly the claimed row. A late response must never change campaign controls. */
function audienceRecordCampaignOutcome(mysqli $db, int $id, string $claim, int $attempts, bool $started, string|Throwable $outcome): void
{
    $error = '';
    $deferred = false;
    $retry = gmdate('Y-m-d H:i:s', time()+120);
    if ($outcome instanceof MailBudgetDeferredException) {
        $state = 'queued';
        $retry = $outcome->retryAt;
        $error = $outcome->getMessage();
        $deferred = true;
    } elseif ($outcome instanceof SmtpPreDataException) {
        $state = $attempts < 2 ? 'queued' : 'failed';
        $error = 'The SMTP connection failed before DATA. Safe retries are limited to three attempts.';
    } elseif ($outcome instanceof AudienceSesMessageException) {
        $state = 'failed';
        $error = $outcome->getMessage();
    } elseif ($outcome instanceof DomainException || $outcome instanceof InvalidArgumentException) {
        $state = 'failed';
        $error = 'The email was rejected or could not be rendered. Check the sender, content and recipient.';
    } elseif ($outcome instanceof Throwable) {
        $state = $started ? 'uncertain' : 'failed';
        $error = $started ? 'SES acceptance could not be confirmed. This recipient will not be retried automatically.'
            : 'Unable to prepare this recipient. No message was sent.';
        if ($started && $db->execute_query("SELECT 1 FROM marketing_message_events WHERE audience_id=1 AND recipient_id=?
            AND source='provider' AND JSON_UNQUOTE(JSON_EXTRACT(details_json,'$.provider'))='ses' LIMIT 1", [$id])->fetch_assoc()) {
            $state = 'accepted';
            $error = '';
        }
    } else {
        $state = $outcome;
        if ($state === 'suppressed') $error = 'No longer an eligible subscribed connection.';
    }
    $db->execute_query("UPDATE marketing_campaign_recipients SET state=?,error_message=?,
        accepted_at=IF(?='accepted',UTC_TIMESTAMP(),NULL),next_attempt_at=?,attempts=attempts-?,claim_token=NULL
        WHERE audience_id=1 AND id=? AND claim_token=? AND state='processing'",
        [$state,$error,$state,$retry,$deferred?1:0,$id,$claim]);
    if ($db->affected_rows !== 1) throw new RuntimeException('Unable to record campaign delivery receipt.');
}

/** Bounded, resumable pass. An ambiguous provider acceptance is never automatically replayed. */
function processAudienceCampaignDelivery(mysqli $db,int $limit=10,?callable $deliver=null,?callable $resolver=null,?callable $progress=null,?callable $sesFactory=null):int
{
    if(accountOutboundMailHeld())return 0;
    if(function_exists('accountSecurityAccessAllowed')&&!accountSecurityAccessAllowed())return 0;
    $exists=$db->query("SELECT COUNT(*) n FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='marketing_campaign_deliveries'")->fetch_assoc();if((int)$exists['n']!==1)return 0;
    if (!audienceMailPolicyAvailable($db)) return 0;
    processAudienceLifecycle($db,$progress);
    $processed = 0;
    $batch = $deliver === null ? new AudienceSesBatch() : null;
    $deadline = hrtime(true) + 8_000_000_000;
    $snapshotKey = null;
    $renderers = [];
    $db->query("UPDATE marketing_campaign_recipients SET state=IF(delivery_started_at IS NULL,IF(attempts<3,'queued','failed'),'uncertain'),error_message='The worker stopped before recording a final receipt.',claim_token=NULL WHERE audience_id=1 AND state='processing' AND started_at<DATE_SUB(UTC_TIMESTAMP(),INTERVAL 10 MINUTE)");
    $flowClause=audienceFlowsInstalled($db)?" AND (flow_run_id=0 OR EXISTS(SELECT 1 FROM marketing_flow_runs fr JOIN marketing_flows f ON f.id=fr.flow_id AND f.audience_id=fr.audience_id WHERE fr.id=flow_run_id AND fr.audience_id=1 AND fr.state='active' AND fr.node_key=flow_node AND f.state='running' AND f.deleted_at IS NULL AND NOT JSON_CONTAINS(f.paused_nodes_json,JSON_QUOTE(flow_node))))":'';
    $nextJob = "SELECT id,campaign_id FROM marketing_campaign_deliveries d
        WHERE d.audience_id=1 AND d.state IN ('scheduled','sending') AND d.due_at<=UTC_TIMESTAMP()
        AND (EXISTS(SELECT 1 FROM marketing_campaign_recipients r FORCE INDEX (audience_id) WHERE r.audience_id=1 AND r.delivery_id=d.id
                AND r.state='queued' AND r.phase<>'hold' AND r.next_attempt_at<=UTC_TIMESTAMP())
            OR (NOT EXISTS(SELECT 1 FROM marketing_campaign_recipients r WHERE r.audience_id=1
                    AND r.delivery_id=d.id AND r.state='queued')
                AND NOT EXISTS(SELECT 1 FROM marketing_campaign_recipients r WHERE r.audience_id=1
                    AND r.delivery_id=d.id AND r.state='processing')))
        $flowClause ORDER BY due_at,id LIMIT 1";
    try {
        for ($i=0; $i<max(1,min(100,$limit)); $i++) {
            if ($batch && (!$batch->collect() || hrtime(true) >= $deadline)) break;
            if ($i && $progress) $progress();
            $job = $db->query($nextJob)->fetch_assoc();
            if (!$job && $batch?->hasPending()) {
                // The last queued recipient can leave only in-flight work. Finish it
                // before deciding whether the delivery is ready to close.
                if (!$batch->collect(true)) break;
                $job = $db->query($nextJob)->fetch_assoc();
            }
            if (!$job) break;
            $flowLock=null;$lock=audienceDispatchLock($db,1,(int)$job['campaign_id']);
            try{
                $job=$db->execute_query("SELECT id,campaign_id,version,updated_at,state,due_at,completed_at,error_message,flow_run_id,flow_node
                    FROM marketing_campaign_deliveries WHERE audience_id=1 AND id=? AND state IN ('scheduled','sending')
                    AND due_at<=UTC_TIMESTAMP()",[$job['id']])->fetch_assoc();
                if(!$job)continue;
                if(!empty($job['flow_run_id'])){
                    $flowRun=$db->execute_query('SELECT flow_id FROM marketing_flow_runs WHERE audience_id=1 AND id=?',[$job['flow_run_id']])->fetch_assoc();if(!$flowRun)continue;
                    $flowLock='mm-flow-1-'.$flowRun['flow_id'];if((int)$db->execute_query('SELECT GET_LOCK(?,10) acquired',[$flowLock])->fetch_assoc()['acquired']!==1){$flowLock=null;continue;}
                    if(!audienceFlowDeliveryAllowed($db,$job))continue;
                }
                // Only immutable, reviewed content is reused within this pass. Re-read
                // lifecycle, consent, policy and provider eligibility for every request.
                $key = [$job['id'], $job['version'], $job['updated_at']];
                if ($key !== $snapshotKey) {
                    $renderers = [];
                    $sealedSnapshot = $db->execute_query('SELECT snapshot_ciphertext FROM marketing_campaign_deliveries
                        WHERE audience_id=1 AND id=?', [$job['id']])->fetch_assoc()['snapshot_ciphertext'];
                }
                $campaign=$db->execute_query('SELECT status,deleted_at FROM marketing_campaigns WHERE audience_id=1 AND id=?',[$job['campaign_id']])->fetch_assoc();
                try{
                    if(empty($job['flow_run_id'])&&(!$campaign||$campaign['deleted_at']||!in_array($campaign['status'],['scheduled','sending'],true)))throw new DomainException('Campaign delivery is no longer active.');
                    if ($key !== $snapshotKey) {
                        $snapshot = json_decode(\Dnr\Security\ApplicationKey::open($sealedSnapshot), true, 64, JSON_THROW_ON_ERROR);
                        unset($sealedSnapshot);
                        $snapshotKey = $key;
                    }
                    audienceDispatchWorkerReady($db,1,$snapshot,$resolver,false,$sesFactory);
                }catch(MailBudgetDeferredException $error){
                    // Keep the approved delivery active while verification retries; no recipient has been claimed.
                    $db->execute_query("UPDATE marketing_campaign_deliveries SET error_message=? WHERE id=?",[$error->getMessage(),$job['id']]);
                    break;
                }catch(Throwable){
                    $db->execute_query("UPDATE marketing_campaign_deliveries SET state='paused',error_message='Sender, domain or campaign readiness needs attention. Review Email delivery setup before resuming.',version=version+1 WHERE id=?",[$job['id']]);
                    if(empty($job['flow_run_id']))$db->execute_query("UPDATE marketing_campaigns SET status='paused',version=version+1 WHERE audience_id=1 AND id=?",[$job['campaign_id']]);else $db->execute_query("UPDATE marketing_flow_runs SET state='failed',error_message='Email delivery setup needs attention. Review the existing delivery receipt before restarting.' WHERE audience_id=1 AND id=?",[$job['flow_run_id']]);continue;
                }
                if($job['error_message']!=='')$db->execute_query("UPDATE marketing_campaign_deliveries SET error_message='' WHERE id=?",[$job['id']]);
                if(empty($job['flow_run_id'])&&!$job['completed_at']&&($snapshot['draft']['send_time']['mode']??'')==='schedule'&&empty($snapshot['recipients_resolved'])){
                    $store=new AudienceStore($db,1,0,'Campaign delivery');
                    try{
                        if(!$store->resolveScheduledRecipients($job,$snapshot,$progress))continue;
                        $snapshotKey = null; // Resolution writes the frozen membership into the snapshot.
                    }catch(Throwable $error){
                        // Allow transient database failures to retry with the entire audience transaction rolled back.
                        if($error instanceof mysqli_sql_exception&&in_array($error->getCode(),[1205,1213,2006,2013],true))throw $error;
                        $reason='Review the campaign filters and delivery setup before resuming.';
                        if($error instanceof InvalidArgumentException)$reason=$error->getMessage();
                        else applicationLog('error','Unable to prepare scheduled campaign recipients',['delivery_id'=>(int)$job['id'],'exception'=>get_class($error),'code'=>$error->getCode()]);
                        $store->transaction(function()use($store,$job,$reason){
                            $store->write("UPDATE marketing_campaign_deliveries SET state='paused',error_message=?,version=version+1 WHERE id=?",[mb_substr('Could not prepare the scheduled audience. '.$reason,0,300),$job['id']]);
                            $store->write("UPDATE marketing_campaigns SET status='paused',version=version+1 WHERE audience_id=1 AND id=?",[$job['campaign_id']]);
                        });
                        continue;
                    }
                }
                $db->begin_transaction();
                try{
                    $recipient = $db->execute_query(AUDIENCE_CAMPAIGN_CLAIM_SQL, [$job['id']])->fetch_assoc();
                    if($recipient){$claim=bin2hex(random_bytes(16));$db->execute_query("UPDATE marketing_campaign_recipients SET state='processing',claim_token=?,attempts=attempts+1,started_at=UTC_TIMESTAMP(),delivery_started_at=NULL WHERE id=?",[$claim,$recipient['id']]);}
                    $db->commit();
                }catch(Throwable $e){$db->rollback();throw $e;}
                if(!$recipient){
                    $remaining=(int)$db->execute_query("SELECT COUNT(*) n FROM marketing_campaign_recipients WHERE audience_id=1 AND delivery_id=? AND state IN ('queued','processing')",[$job['id']])->fetch_assoc()['n'];
                    if($remaining)break;
                    $db->begin_transaction();
                    try{
                        $development=(int)$db->execute_query("SELECT COUNT(*) n FROM marketing_campaign_recipients WHERE audience_id=1 AND delivery_id=? AND state='development'",[$job['id']])->fetch_assoc()['n'];
                        $db->execute_query("UPDATE marketing_campaign_deliveries SET state='completed',completed_at=UTC_TIMESTAMP(),version=version+1 WHERE id=?",[$job['id']]);
                        if(empty($job['flow_run_id']))$db->execute_query("UPDATE marketing_campaigns SET status=?,sent_at=IF(?=0,UTC_TIMESTAMP(),NULL),version=version+1 WHERE audience_id=1 AND id=?",[$development?'paused':'sent',$development,$job['campaign_id']]);$db->commit();
                    }catch(Throwable $e){$db->rollback();throw $e;}continue;
                }
                $started = false;
                $id = (int)$recipient['id'];
                $attempts = (int)$recipient['attempts'];
                try{
                    $sealed=json_decode(\Dnr\Security\ApplicationKey::open($recipient['context_ciphertext']),true,64,JSON_THROW_ON_ERROR);
                    $resend = $recipient['phase'] === 'resend';
                    $render = $renderers[(int)$resend] ??= audienceDispatchRenderer(
                        $resend ? ['is_resend'=>true] + $snapshot : $snapshot
                    );
                    $message = $render($sealed['context'], $sealed['token'], $recipient['message_id'], (string)$recipient['variant_key']);
                    $person=$db->execute_query('SELECT id,audience_id,email,email_status,is_archived,deleted_at FROM marketing_contacts WHERE id=? AND audience_id=1',[$recipient['contact_id']])->fetch_assoc();
                    $optout=$db->execute_query('SELECT email_hash FROM marketing_email_optouts WHERE audience_id=1 AND email_hash=?',[$recipient['email_hash']])->fetch_assoc()
                        || audienceDeletedEmailSuppressed($db,1,(int)$recipient['contact_id'],$recipient['email_hash']);
                    if(!$person||$person['deleted_at']||$person['is_archived']||$person['email_status']!=='subscribed'||!hash_equals($recipient['email_hash'],audienceDispatchEmailHash($person['email']))||$optout){$outcome='suppressed';}
                    else{
                        // Persist the ambiguity boundary before entering the external transport.
                        $db->execute_query('UPDATE marketing_campaign_recipients SET delivery_started_at=UTC_TIMESTAMP() WHERE id=? AND claim_token=? AND state=\'processing\'',[$recipient['id'],$claim]);if($db->affected_rows!==1)throw new RuntimeException('Delivery claim changed.');$started=true;
                        $message['native_recipient_id'] = $id;
                        $message['claim_token'] = $claim;
                        $message['ses_binding'] = $snapshot['ses'] ?? [];
                        // Flow transitions depend on their single receipt under the flow lock.
                        $outcome = $deliver ? $deliver($message)
                            : audienceSesDeliver($db,$message,'campaign',$sesFactory,$flowLock === null ? $batch : null);
                        if (!($outcome instanceof \GuzzleHttp\Promise\PromiseInterface && $batch)
                            && !in_array($outcome, ['accepted','development'], true)) {
                            throw new RuntimeException('Invalid transport receipt.');
                        }
                    }
                } catch (Throwable $error) {
                    $outcome = $error;
                }
                if ($outcome instanceof \GuzzleHttp\Promise\PromiseInterface) {
                    $batch->track($outcome, static fn($result) => audienceRecordCampaignOutcome($db,$id,$claim,$attempts,true,$result));
                } else {
                    audienceRecordCampaignOutcome($db,$id,$claim,$attempts,$started,$outcome);
                }
                if ($job['state'] === 'scheduled') {
                    $db->execute_query("UPDATE marketing_campaign_deliveries SET version=version+1,state='sending'
                        WHERE id=? AND state='scheduled'",[$job['id']]);
                }
                if (empty($job['flow_run_id']) && $campaign['status'] === 'scheduled') {
                    $db->execute_query("UPDATE marketing_campaigns SET status='sending' WHERE audience_id=1 AND id=? AND status='scheduled'",[$job['campaign_id']]);
                }
                $processed++;
                if ($batch && $outcome instanceof MailBudgetDeferredException) break;
            }finally{if($flowLock!==null)$db->execute_query('SELECT RELEASE_LOCK(?)',[$flowLock]);$db->execute_query('SELECT RELEASE_LOCK(?)',[$lock]);}
        }
    } finally {
        $batch?->collect(true);
    }
    return $processed;
}
