<?php
declare(strict_types=1);
require_once __DIR__.'/audience_ses.php';
require_once __DIR__.'/audience_ses_batch.php';
require_once __DIR__.'/email_helpers.php';
require_once __DIR__.'/account_mail_helpers.php';

/** Safe, actionable delivery errors; never expose the provider's raw diagnostic. */
final class AudienceSesMessageException extends DomainException
{
    public function __construct(string $reason)
    {
        parent::__construct(match($reason){
            'permission'=>'AWS denied permission to send this email. Review the SES IAM policy, including recipient, sender and configuration-set restrictions.',
            default=>'SES rejected this email. Check the sender, recipient and message content.',
        });
    }
}

/** Only documented rejections are safe to retry; network/5xx outcomes remain uncertain. */
function audienceSesFailure(Throwable $e):string
{
    if(!$e instanceof \Aws\Exception\AwsException)return 'uncertain';
    $code=$e->getAwsErrorCode();$status=$e->getStatusCode();
    if($status===429||in_array($code,['TooManyRequestsException','Throttling','ThrottlingException','LimitExceededException'],true))return 'throttled';
    if(in_array($code,['AccessDeniedException','AccessDenied'],true))return 'permission';
    if(in_array($code,['AccountSuspendedException','SendingPausedException','MailFromDomainNotVerifiedException','NotFoundException','UnrecognizedClientException','ExpiredTokenException','ExpiredToken','InvalidClientTokenId','SignatureDoesNotMatch','InvalidSignatureException'],true))return 'setup';
    return $status!==null&&$status>=400&&$status<500?'rejected':'uncertain';
}
function audienceSesWorkerReady(mysqli $db,int $audience,string $from,?array $binding=null,?callable $factory=null,?callable $resolve=null):array
{
    if(!audienceSesInstalled($db))throw new DomainException('Install and configure SES before sending audience email.');
    $s=$db->execute_query('SELECT * FROM marketing_ses_settings WHERE audience_id=?',[$audience])->fetch_assoc();
    if(!$s||!$s['enabled']||!$s['access_key_tail']||($binding!==null&&audienceSesBinding($s)!==audienceSesBinding($binding)))throw new DomainException('Review the SES sender, connection and delivery events before sending.');
    if(in_array($s['check_state'],['queued','checking'],true))audienceSesDeferred('Waiting for email delivery verification. Sending will continue automatically after a successful connection check.');
    if($s['check_state']==='ready'&&strtotime(($s['checked_at']??'1970-01-01').' UTC')<time()-900){
        try{audienceSesCheck($db,$audience,$factory,$resolve);}
        catch(Throwable $error){
            // Leave unexpected failures to the caller; only known temporary verification failures can recover automatically.
            if(!audienceSesVerificationTemporary($error))throw $error;
            audienceSesRecordVerificationFailure($db,$s,$error);
            audienceSesDeferred('Waiting for email delivery verification. Sending will continue automatically after a successful connection check.');
        }
        $s=$db->execute_query('SELECT * FROM marketing_ses_settings WHERE audience_id=?',[$audience])->fetch_assoc();
    }
    if(!$s||audienceSesReasons($s,$from)||($binding!==null&&audienceSesBinding($s)!==audienceSesBinding($binding)))throw new DomainException('Review the SES sender, connection and delivery events before sending.');
    return $s;
}
function audienceSesDeferred(string $reason,int $seconds=60):never{throw new MailBudgetDeferredException(gmdate('Y-m-d H:i:s',time()+$seconds),$reason);}

/** Only tracked public-address deliveries get a reference that the Proton rule recognizes. */
function audienceSesHeaders(array $message, string $lane): array
{
    $headers = empty($message['unsubscribe']) ? [] : [
        'List-Unsubscribe'=>'<'.$message['unsubscribe'].'>', 'List-Unsubscribe-Post'=>'List-Unsubscribe=One-Click',
    ];
    if (!empty($message['in_reply_to'])) $headers['In-Reply-To'] = $message['in_reply_to'];
    $references = $message['references'] ?? [];
    if (in_array($lane, ['inbox','campaign'], true) && str_starts_with($message['message_id'], '<mm-reply-')
        && !empty($message['reply_to']) && $message['reply_to'] === $message['from_email']) {
        // Keep the real parent last. Leave room for the marker within the MIME limits.
        $marker = audienceInboxReplyReference($message['message_id']);
        while (count($references) >= 20 || strlen(implode(' ', $references)) + strlen($marker) + 1 > 900) {
            array_shift($references);
        }
        array_splice($references, max(0, count($references) - 1), 0, [$marker]);
    }
    if ($references) $headers['References'] = implode(' ', $references);
    return $headers;
}

/** Build the same SES request for synchronous and batched deliveries. */
function audienceSesSendRequest(array $m, string $lane, string $configurationSet, string $correlation): array
{
    $raw = smtpMessageData(
        $m['from_email'], $m['from_name'], $m['email'], $m['subject'], $m['text'],
        $m['reply_to'] ?? '', $m['html'] ?? null, null, $m['message_id'], $m['attachments'] ?? [],
        audienceSesHeaders($m, $lane), $m['to_name'] ?? ''
    );
    // Keep the verified address bare for policy checks and replies. At the SES
    // boundary, carry the campaign's saved display name in both sender fields.
    $from = in_array($lane, ['campaign', 'test'], true)
        ? smtpFromMailbox($m['from_email'], $m['from_name'])
        : $m['from_email'];
    return [
        'FromEmailAddress' => $from,
        'Destination' => ['ToAddresses' => [$m['email']]],
        'ConfigurationSetName' => $configurationSet,
        'Content' => ['Raw' => ['Data' => $raw]],
        'EmailTags' => [['Name'=>'moed-receipt','Value'=>$correlation],['Name'=>'moed-account','Value'=>hash('sha256',currentAccountKey())]],
        // MessageMonkey signs and measures its own links/pixel, avoiding duplicate rewrites.
        'ConfigurationOverrides' => ['Tracking'=>['OpenTrackingEnabled'=>'DISABLED','ClickTrackingEnabled'=>'DISABLED']],
    ];
}

function audienceSesEarlierUsage(mysqli $db, array $settings): int
{
    return (int)$db->execute_query('SELECT COUNT(*) n FROM marketing_ses_usage
        WHERE audience_id=1 AND aws_account_id=? AND region=?
        AND created_at>=DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 24 HOUR) AND created_at<?',
        [$settings['aws_account_id'],$settings['region'],$settings['quota_checked_at']])->fetch_assoc()['n'];
}

/** All lanes share the same permit clock, including service mail between campaign passes. */
function audienceSesPace(mysqli $db, array $settings, ?AudienceSesBatch $batch): int
{
    $interval = (int)ceil(1_000_000 / (float)$settings['max_rate']);
    $elapsed = $db->query('SELECT TIMESTAMPDIFF(MICROSECOND,last_permit_at,UTC_TIMESTAMP(6)) elapsed
        FROM marketing_ses_settings WHERE audience_id=1')->fetch_assoc()['elapsed'];
    $wait = max(0, $interval - (int)($elapsed ?? $interval));
    if ($wait > 1_000_000) audienceSesDeferred('Waiting for the SES sending rate.', (int)ceil($wait / 1_000_000));
    if ($batch) $batch->pace($wait);
    elseif ($wait) usleep($wait);
    return $interval;
}

/** The worker request ID spans many sends. Identify this attempt without exposing its receipt tag. */
function audienceSesLogSendFailure(array $attempt, string $outcome, ?Throwable $error = null): void
{
    if (!function_exists('applicationLog')) return;
    applicationLog('error', 'SES email request failed', [
        'operation'=>'SendEmail', 'region'=>$attempt['region'], 'lane'=>$attempt['lane'],
        ($attempt['lane'] === 'campaign' ? 'recipient_id' : 'service_mail_id')=>$attempt['id'],
        'attempt_fingerprint'=>substr(hash('sha256', $attempt['correlation']), 0, 24),
        'duration_ms'=>intdiv(hrtime(true) - $attempt['started_ns'], 1_000_000),
        'outcome'=>$outcome,
    ] + ($error ? audienceSesErrorDiagnostics($error) : []));
}

/** Classify synchronous failures and asynchronous rejections identically. */
function audienceSesSendFailed(mysqli $db, array $settings, array $attempt, Throwable $error): never
{
    $failure = audienceSesFailure($error);
    audienceSesLogSendFailure($attempt, $failure, $error);
    if ($failure === 'throttled') {
        $db->execute_query('UPDATE marketing_ses_settings SET blocked_until=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 60 SECOND),
            quota_checked_at=NULL WHERE audience_id=1 AND generation=?', [$settings['generation']]);
        audienceSesDeferred('SES throttled this request. Waiting before retrying.');
    }
    if ($failure === 'setup') {
        $db->execute_query("UPDATE marketing_ses_settings SET check_state='attention',
            error_message='SES rejected the connection or sender. Check the connection before resuming.'
            WHERE audience_id=1 AND generation=?", [$settings['generation']]);
        audienceSesDeferred('SES connection needs attention.', 300);
    }
    if (in_array($failure, ['permission','rejected'], true)) throw new AudienceSesMessageException($failure);
    throw new RuntimeException('SES acceptance could not be confirmed.');
}

function audienceSesReceipt(mysqli $db, array $attempt, string $claim, mixed $result): string
{
    $id = (string)($result['MessageId'] ?? '');
    if ($id === '' || strlen($id) > 256) {
        audienceSesLogSendFailure($attempt, 'invalid_receipt');
        throw new RuntimeException('SES returned no usable receipt.');
    }
    $table = $attempt['lane'] === 'campaign' ? 'marketing_campaign_recipients' : 'marketing_service_mail';
    $native = $attempt['id'];
    try {
        $db->execute_query("UPDATE $table SET provider_message_id=? WHERE audience_id=1 AND id=?
            AND claim_token=? AND (provider_message_id IS NULL OR provider_message_id=?)", [$id,$native,$claim,$id]);
        if ($db->affected_rows !== 1) {
            // A signed provider callback may have recorded this exact receipt first.
            $stored = $db->execute_query("SELECT provider_message_id FROM $table WHERE audience_id=1 AND id=?", [$native])->fetch_assoc();
            if (($stored['provider_message_id'] ?? null) !== $id) throw new RuntimeException('Unable to retain the SES receipt.');
        }
    } catch (Throwable $error) {
        audienceSesLogSendFailure($attempt, 'receipt_storage_failed');
        throw $error;
    }
    return 'accepted';
}

/** Serialize reservations and request starts. Only campaign responses may remain in flight. */
function audienceSesDeliver(mysqli $db,array $m,string $lane='campaign',?callable $factory=null,?AudienceSesBatch $batch=null):string|\GuzzleHttp\Promise\PromiseInterface
{
    requireAccountOutboundMailAllowed();
    // Validate the recipient before inspecting sender fields. A policy-pinned reply address wins.
    $m['reply_to'] = requireOutboundEmailRecipients($m['email'], null, $db) ?? ($m['reply_to'] ?? '');
    // An untracked newsletter still presents the public address. Its receipt stays ineligible.
    if ($lane === 'campaign' && empty($m['reply_to'])) {
        $m['reply_to'] = audienceInboxReplyAddress($m['from_email'], '');
    }
    $lock='mm-ses-1';if((int)$db->execute_query('SELECT GET_LOCK(?,0) acquired',[$lock])->fetch_assoc()['acquired']!==1)audienceSesDeferred('SES delivery is busy.',2);
    try{
        $s=audienceSesWorkerReady($db,1,$m['from_email'],$m['ses_binding']??null,$factory);$factory??='audienceSesClient';try{$credentials=audienceSesCredentials($db,1);}catch(Throwable){$db->query("UPDATE marketing_ses_settings SET check_state='attention',error_message='The saved SES credentials are unavailable. Save the account credentials again.' WHERE audience_id=1");audienceSesDeferred('SES credentials need attention.',300);}
        $client = $batch ? $batch->client($s, $credentials, $factory) : $factory('ses', $s, $credentials);
        if($s['blocked_until']&&strtotime($s['blocked_until'].' UTC')>time())throw new MailBudgetDeferredException($s['blocked_until'],'Waiting for the SES sending allowance.');
        if(!$s['quota_checked_at']||strtotime($s['quota_checked_at'].' UTC')<time()-60){
            $generation = $s['generation'];
            try{$a=$client->getAccount([]);}catch(Throwable){audienceSesDeferred('Unable to refresh the SES quota. No send attempted.');}
            $q=$a['SendQuota']??[];
            $db->execute_query('UPDATE marketing_ses_settings SET sending_enabled=?,production_access=?,max_daily=?,max_rate=?,sent_last_day=?,quota_checked_at=UTC_TIMESTAMP(6) WHERE audience_id=1 AND generation=?',[!empty($a['SendingEnabled'])?1:0,!empty($a['ProductionAccessEnabled'])?1:0,(float)($q['Max24HourSend']??0),(float)($q['MaxSendRate']??0),(float)($q['SentLast24Hours']??0),$s['generation']]);
            $s=$db->query('SELECT * FROM marketing_ses_settings WHERE audience_id=1')->fetch_assoc();
            if (!$s || $generation !== $s['generation']) audienceSesDeferred('The SES connection changed. Review delivery setup.', 300);
            if(audienceSesReasons($s,$m['from_email'])){$db->query("UPDATE marketing_ses_settings SET check_state='attention',error_message='SES sending is disabled or its sending quota is unavailable. Review the AWS account.' WHERE audience_id=1");audienceSesDeferred('SES sending is unavailable. Review Email delivery.',300);}
        }
        // Provider totals can lag. Include local reservations even across a quota
        // refresh, including pending and ambiguous requests and all service lanes.
        $earlier = $batch?->earlierUsage($db, $s) ?? audienceSesEarlierUsage($db, $s);
        $recent = (int)$db->execute_query('SELECT COUNT(*) n FROM marketing_ses_usage
            WHERE audience_id=1 AND aws_account_id=? AND region=? AND created_at>=?',
            [$s['aws_account_id'],$s['region'],$s['quota_checked_at']])->fetch_assoc()['n'];
        if (max($earlier, $s['sent_last_day']) + $recent + 1 > $s['max_daily']) {
            $db->execute_query('UPDATE marketing_ses_settings SET blocked_until=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 60 SECOND)
                WHERE audience_id=1 AND generation=?', [$s['generation']]);
            audienceSesDeferred('Waiting for the SES rolling 24-hour recipient allowance.');
        }
        $correlation=bin2hex(random_bytes(32));
        // smtpMessageData enforces the encoded-message limit, including MIME overhead.
        // A lower raw limit would reject content accepted by the 10 MB design limit.
        $request = audienceSesSendRequest($m, $lane, $s['configuration_set'], $correlation);
        if($lane==='campaign'){
            $db->execute_query("UPDATE marketing_campaign_recipients SET provider='ses',provider_account_id=?,provider_region=?,ses_correlation=? WHERE audience_id=1 AND id=? AND claim_token=? AND state='processing'",[$s['aws_account_id'],$s['region'],$correlation,$m['native_recipient_id'],$m['claim_token']]);if($db->affected_rows!==1)throw new DomainException('The delivery claim changed.');
        }
        if(in_array($lane,['test','inbox','inbox-alert','audience-alert','subscription-notice'],true))$db->execute_query('UPDATE marketing_service_mail SET ses_correlation=?,provider_account_id=?,provider_region=?,recipient_hash=? WHERE audience_id=1 AND id=? AND claim_token=?',[$correlation,$s['aws_account_id'],$s['region'],audienceDispatchEmailHash($m['email']),$m['native_service_id'],$m['claim_token']]);
        if($lane!=='campaign'){$claim=$db->execute_query("SELECT id FROM marketing_service_mail WHERE audience_id=1 AND id=? AND claim_token=? AND state='processing'",[$m['native_service_id'],$m['claim_token']])->fetch_assoc();if(!$claim)throw new DomainException('The service delivery claim changed.');}
        $interval = audienceSesPace($db, $s, $batch);
        requireAccountOutboundMailAllowed();
        $pinnedReply = requireOutboundEmailRecipients($m['email'], null, $db);
        if ($pinnedReply !== null && $pinnedReply !== $m['reply_to']) {
            throw new DomainException('Recipient policy changed during delivery.');
        }
        // Recheck after pacing: another request may have returned a throttle or
        // the administrator may have rotated the connection during that wait.
        $db->execute_query("UPDATE marketing_ses_settings SET last_permit_at=UTC_TIMESTAMP(6)
            WHERE audience_id=1 AND generation=? AND enabled=1 AND sending_enabled=1 AND production_access=1
            AND check_state='ready' AND (blocked_until IS NULL OR blocked_until<=UTC_TIMESTAMP())
            AND max_rate=? AND max_daily=?",
            [$s['generation'],$s['max_rate'],$s['max_daily']]);
        if ($db->affected_rows !== 1) audienceSesDeferred('Waiting for the current SES sending allowance.');
        $db->execute_query('INSERT INTO marketing_ses_usage(audience_id,aws_account_id,region,lane) VALUES (1,?,?,?)',[$s['aws_account_id'],$s['region'],$lane]);
        $native = (int)($lane === 'campaign' ? $m['native_recipient_id'] : $m['native_service_id']);
        $claim = $m['claim_token'];
        // Snapshot only this send's metadata. Batch callbacks can finish out of order.
        $attempt = ['lane'=>$lane, 'id'=>$native, 'region'=>$s['region'],
            'correlation'=>$correlation, 'started_ns'=>hrtime(true)];
        $failed = static fn(Throwable $error) => audienceSesSendFailed($db, $s, $attempt, $error);
        try {
            // Avoid buffering multiple very large MIME bodies and SDK encodings at once.
            if ($batch && $lane === 'campaign' && strlen($request['Content']['Raw']['Data']) <= 1_048_576) {
                return $batch->start($client, $request, $interval)->then(
                    static fn($result) => audienceSesReceipt($db, $attempt, $claim, $result),
                    $failed
                );
            }
            $result = $client->sendEmail($request);
        } catch (Throwable $error) {
            $failed($error);
        }
        return audienceSesReceipt($db, $attempt, $claim, $result);
    }finally{$db->execute_query('SELECT RELEASE_LOCK(?)',[$lock]);}
}
