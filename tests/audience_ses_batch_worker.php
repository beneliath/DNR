<?php
declare(strict_types=1);

// Included by the disposable restricted-role suite. Only an empty GET reaches
// the isolated web container. All signed SES requests terminate in this mock.
if (getenv('DNR_INTEGRATION_TEST') !== '1' || getenv('DNR_INTEGRATION_TARGET') !== 'disposable') {
    throw new RuntimeException('Disposable suite required.');
}

(function (mysqli $db): void {
    $job = $db->query("SELECT d.id,d.campaign_id FROM marketing_campaign_deliveries d JOIN marketing_campaigns c
        ON c.id=d.campaign_id AND c.audience_id=d.audience_id WHERE c.name='Large confirmation no-send fixture'
        AND d.audience_id=1 AND d.state='cancelled'")->fetch_assoc();
    if (!$job) throw new RuntimeException('Missing newsletter fixture.');
    $delivery = (int)$job['id'];
    $passes = max(1, min(8, (int)getenv('DNR_SES_BENCHMARK_PASSES')));
    $count = $passes * 100 + 28;
    $db->query("UPDATE marketing_campaign_deliveries SET state='paused' WHERE state IN ('scheduled','sending')");
    $db->execute_query("UPDATE marketing_campaign_deliveries SET state='sending' WHERE id=?", [$delivery]);
    $db->execute_query("UPDATE marketing_campaigns SET status='sending' WHERE id=?", [$job['campaign_id']]);
    $db->execute_query("UPDATE marketing_campaign_recipients SET state='queued',attempts=0,started_at=NULL,
        delivery_started_at=NULL,accepted_at=NULL,error_message='',next_attempt_at=UTC_TIMESTAMP()
        WHERE delivery_id=? ORDER BY id DESC LIMIT $count", [$delivery]);
    $db->query("UPDATE marketing_ses_settings SET max_rate=14,max_daily=50000,sent_last_day=0,blocked_until=NULL,
        last_permit_at=NULL,check_state='ready',checked_at=UTC_TIMESTAMP(),quota_checked_at=UTC_TIMESTAMP(6) WHERE audience_id=1");
    $starts = $receipts = [];
    $peak = $active = $clients = 0;
    $mode = 'normal';
    $factory = static function ($service,$settings,$credentials,$multi) use (&$starts,&$receipts,&$active,&$peak,&$clients,&$mode) {
        if ($service !== 'ses') throw new RuntimeException('Unexpected client.');
        $clients++;
        $client = audienceSesClient($service,$settings,$credentials,$multi);
        $local = new \GuzzleHttp\Client(['handler'=>\GuzzleHttp\HandlerStack::create($multi),'proxy'=>'','timeout'=>3,'allow_redirects'=>false]);
        $client->getHandlerList()->setHandler(static function ($command, $request) use ($local,&$starts,&$receipts,&$active,&$peak,&$mode) {
            if ($command->getName() === 'GetAccount') {
                return new \GuzzleHttp\Promise\FulfilledPromise(new \Aws\Result([
                    'SendingEnabled'=>true, 'ProductionAccessEnabled'=>true,
                    'SendQuota'=>['Max24HourSend'=>50000,'MaxSendRate'=>14,'SentLast24Hours'=>count($starts)],
                ]));
            }
            $to = $command['Destination']['ToAddresses'];
            $key = $command['EmailTags'][0]['Value'];
            if ($command->getName() !== 'SendEmail' || count($to)!==1 || !str_ends_with($to[0],'@example.invalid')
                || mb_decode_mimeheader($command['FromEmailAddress']) !== 'Fixture team <sender@dispatch.example>'
                || !str_starts_with($command['Content']['Raw']['Data'], 'From: '.$command['FromEmailAddress']."\r\n")
                || !str_contains($command['Content']['Raw']['Data'], 'List-Unsubscribe-Post:')
                || !$request->hasHeader('Authorization') || isset($receipts[$key])) {
                throw new RuntimeException('Invalid synthetic request.');
            }
            $starts[] = hrtime(true);
            $peak = max($peak, ++$active);
            $seq = count($starts);
            $receipts[$key] = 'local-'.$seq;
            // A slow first response forces later recipients to settle out of order.
            $delay = $mode === 'normal' ? ($seq === 1 ? 580 : 276) : 20;
            return $local->getAsync('http://web/health.php',['delay'=>$delay])->then(
                static function () use (&$active,$seq,$mode,$command,$request) {
                    $active--;
                    if ($mode === 'throttle') throw new \Aws\Exception\AwsException('fixture',$command,
                        ['code'=>'TooManyRequestsException','response'=>new \GuzzleHttp\Psr7\Response(429)]);
                    if ($mode === 'ambiguous') {
                        throw new \Aws\Exception\AwsException('SECRET lost response',$command,[
                            'request'=>$request, 'connection_error'=>true,
                            // The SDK timer supplies total_time from the actual asynchronous request.
                            'transfer_stats'=>['appconnect_time'=>0.005, 'size_upload'=>4096, 'size_download'=>0,
                                'starttransfer_time'=>0],
                        ],new \GuzzleHttp\Exception\NetworkTimeoutException('cURL error 28: SECRET',$request));
                    }
                    return new \Aws\Result(['MessageId'=>'local-'.$seq]);
                }
            );
        });
        return $client;
    };
    $send = static fn(int $count) => processAudienceCampaignDelivery($db, $count, sesFactory:$factory);
    $before = hrtime(true);
    $processed = 0;
    for ($pass=0; $pass<$passes; $pass++) $processed += $send(100);
    $elapsed = (hrtime(true)-$before)/1e9;
    $total = count($starts);
    if ($total < 15*$passes || $processed !== $total || $active !== 0 || $peak < 2 || $peak > 8 || $clients !== $passes) {
        throw new RuntimeException("Expected bounded concurrent delivery, got $processed processed, $total starts, $clients clients, peak $peak and $active outstanding.");
    }
    for ($i=14; $i<$total; $i++) {
        if ($starts[$i]-$starts[$i-14] < 1_000_000_000) throw new RuntimeException('Exceeded 14 starts in a rolling second.');
    }
    for ($i=1; $i<$total; $i++) {
        if ($starts[$i]-$starts[$i-1] < 71_428_571) throw new RuntimeException('Two requests started too close together.');
    }
    $rows = $db->execute_query("SELECT ses_correlation,provider_message_id,state,attempts FROM marketing_campaign_recipients
        WHERE delivery_id=? AND ses_correlation IS NOT NULL", [$delivery])->fetch_all(MYSQLI_ASSOC);
    if (count($rows) !== $total) throw new RuntimeException('Lost or duplicated a campaign receipt.');
    foreach ($rows as $r) {
        if ($r['state'] !== 'accepted' || (int)$r['attempts'] !== 1 || $receipts[$r['ses_correlation']] !== $r['provider_message_id']) {
            throw new RuntimeException('Asynchronous receipt attached to the wrong claim.');
        }
    }
    printf("SES local benchmark: %d accepted in %.3fs, %.1f/min including drain, %.1f starts/min, peak %d in flight.\n",
        $total,$elapsed,60*$total/$elapsed,60e9*($total-1)/($starts[$total-1]-$starts[0]),$peak);

    $mode = 'throttle';
    $send(10);
    $last = $db->execute_query("SELECT state,attempts FROM marketing_campaign_recipients WHERE delivery_id=?
        AND error_message LIKE 'SES throttled%'",[$delivery])->fetch_assoc();
    if (count($starts) !== $total+1 || !$last || $last['state']!=='queued' || (int)$last['attempts']!==0 || $send(10)!==0) {
        throw new RuntimeException('Throttle did not halt new starts and preserve the attempt budget.');
    }
    $db->query("UPDATE marketing_ses_settings SET blocked_until=NULL,quota_checked_at=UTC_TIMESTAMP(6),
        max_daily=1,sent_last_day=0 WHERE audience_id=1");
    $send(3);
    if (count($starts)!==$total+1) throw new RuntimeException('A stale provider count discarded local reservations.');
    $db->query("UPDATE marketing_ses_settings SET max_daily=50000,blocked_until=NULL WHERE audience_id=1");
    $mode = 'ambiguous';
    $failure = captureSesFailure(static fn()=>$send(1));
    $mode = 'normal';
    $send(2);
    $uncertain = $db->execute_query("SELECT id,ses_correlation FROM marketing_campaign_recipients
        WHERE delivery_id=? AND state='uncertain' AND attempts=1",[$delivery])->fetch_all(MYSQLI_ASSOC);
    if (count($uncertain)!==1 || count($starts)!==$total+4) throw new RuntimeException('Ambiguous acceptance replayed or lost.');
    if ($failure['outcome'] !== 'uncertain' || $failure['recipient_id'] !== (int)$uncertain[0]['id']
        || $failure['attempt_fingerprint'] !== substr(hash('sha256',$uncertain[0]['ses_correlation']),0,24)
        || $failure['transport_exception'] !== 'NetworkTimeoutException' || $failure['curl_errno'] !== 28
        || $failure['connection_error'] !== true || $failure['appconnect_time'] !== 0.005
        || $failure['size_upload'] !== 4096 || $failure['size_download'] !== 0 || $failure['total_time'] <= 0
        || str_contains(json_encode($failure), '@example.invalid')) {
        throw new RuntimeException('The batch sender lost the evidence of a timeout after upload.');
    }
    // Change controls between two request starts, before the first response arrives.
    $pause = static function () use ($db,$delivery,$job): void {
        $db->execute_query("UPDATE marketing_campaign_deliveries SET state='paused',version=version+1 WHERE id=?",[$delivery]);
        $db->execute_query("UPDATE marketing_campaigns SET status='paused' WHERE id=?",[$job['campaign_id']]);
    };
    $sent = processAudienceCampaignDelivery($db,10,progress:$pause,sesFactory:$factory);
    $state = $db->execute_query("SELECT state FROM marketing_campaign_deliveries WHERE id=?",[$delivery])->fetch_assoc()['state'];
    $inFlight = $db->execute_query("SELECT COUNT(*) n FROM marketing_campaign_recipients WHERE delivery_id=?
        AND state='processing'",[$delivery])->fetch_assoc()['n'];
    if ($sent!==1 || $state!=='paused' || (int)$inFlight!==0 || count($starts)!==$total+5) {
        throw new RuntimeException('A pending receipt overrode a pause or another recipient started after it.');
    }
    echo "Asynchronous quota, throttle, ambiguous receipt, pause and per-recipient correlation checks passed.\n";
})($db);
