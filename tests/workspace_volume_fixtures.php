<?php
declare(strict_types=1);

/** Use the 5,000 synthetic connections and authenticated client from the disposable performance run. */
function workspaceVolumeChecks(mysqli $db, callable $client, int $actor, string $suffix): array
{
    if (getenv('DNR_INTEGRATION_TEST') !== '1' || getenv('DNR_INTEGRATION_TARGET') !== 'disposable') {
        throw new LogicException('A disposable performance database is required');
    }
    $metrics = [];
    $sample = static function(string $url,string $marker) use ($client): array {
        $times = [];
        for ($i=0; $i<6; $i++) {
            $response = $client($url);
            if ($response['status'] !== 200 || !str_contains($response['body'],$marker)) {
                throw new RuntimeException("Missing $marker on $url (HTTP ".$response['status'].')');
            }
            if ($i) $times[] = $response['ms'];
        }
        sort($times);
        return ['median_ms'=>round($times[2],2),'max_ms'=>round($times[4],2),
            'bytes'=>strlen($response['body']),'rows'=>substr_count($response['body'],$marker)];
    };
    foreach (['dashboard','tasks','organizations'] as $page) {
        $metrics['small'][$page] = $sample($page.'.php','<main');
    }

    // Bounded month and thread results, with enough ties to exercise the ID tiebreaker.
    $db->execute_query("INSERT INTO marketing_inbox_threads(audience_id,source,subject,sender_email,sender_name)
        SELECT 1,'direct',CONCAT('Performance thread ',id),email,first_name FROM marketing_contacts
        WHERE audience_id=1 AND first_name=?", ['Performance '.$suffix]);
    if ($db->affected_rows!==5000) throw new RuntimeException('Expected 5,000 fixture threads');
    $first = (int)$db->insert_id;
    $db->execute_query("INSERT INTO marketing_inbox_messages (audience_id,thread_id,direction,source_key,references_json,body_text,body_html)
        SELECT 1,id,'inbound',SHA2(CONCAT('performance-',id),256),JSON_ARRAY(),'Example',''
        FROM marketing_inbox_threads WHERE audience_id=1 AND id>=?",[$first]);
    $db->execute_query("UPDATE marketing_inbox_threads t JOIN marketing_inbox_messages m ON m.thread_id=t.id AND m.audience_id=t.audience_id
        SET t.last_message_id=m.id,t.last_inbound_id=m.id WHERE t.audience_id=1 AND t.id>=?",[$first]);
    $inbox = $metrics['inbox'] = $sample('audience.php?view=inbox&per_page=100','class="inbox-thread-item');
    if ($inbox['rows']!==100) throw new RuntimeException('Expected the first 100 of 5,000 threads');

    $today = applicationBusinessDate();
    // HTTP fixtures need committed rows. Give this run a unique name so that
    // later suites never inherit its 10,000 events and 10,000 due tasks.
    $prefix = 'Performance '.$suffix.'-';
    $match = $prefix.'%';
    $subscription = null;
    try {
        $db->execute_query("INSERT INTO organizations (organization_name)
            SELECT CONCAT(?,c.id,'-',n.i) FROM marketing_contacts c CROSS JOIN (SELECT 1 i UNION ALL SELECT 2) n
            WHERE c.audience_id=1 AND c.first_name=?",[$prefix,'Performance '.$suffix]);
        if ($db->affected_rows!==10000) throw new RuntimeException('Expected 10,000 fixture organizations');
        $db->execute_query("INSERT INTO engagements (organization_id,event_title,event_start_date,event_end_date,event_type,confirmation_status)
            SELECT id,organization_name,DATE_ADD(?,INTERVAL (CAST(MOD(id,60) AS SIGNED)-30) DAY),
            DATE_ADD(?,INTERVAL (CAST(MOD(id,60) AS SIGNED)-30) DAY),'conference','confirmed'
            FROM organizations WHERE organization_name LIKE ?",[$today,$today,$match]);
        $db->execute_query("INSERT INTO follow_up_tasks (title,subject_type,engagement_id,created_by,assigned_to,due_date)
            SELECT CONCAT('Task ',event_title),'engagement',id,?,?,event_start_date FROM engagements WHERE event_title LIKE ?",[$actor,$actor,$match]);
        if ($db->affected_rows!==10000) throw new RuntimeException('Expected 10,000 fixture tasks');
        $month = $metrics['month'] = $sample('view_calendar.php?fragment=calendar','class="calendar-item ');
        $day = $metrics['day'] = $sample('view_calendar.php?fragment=agenda&day='.$today,'class="calendar-item ');
        $expected = $db->execute_query('SELECT COUNT(*) FROM engagements WHERE event_start_date=? AND event_title LIKE ?',[$today,$match])->fetch_row()[0]*2;
        if ($month['rows']>42*3 || $day['rows']<$expected || $expected<330) {
            throw new RuntimeException('Month preview or full agenda size incorrect '.json_encode([$month,$day,$expected]));
        }
        foreach (['dashboard','tasks','organizations'] as $page) {
            $metrics['large'][$page] = $sample($page.'.php','<main');
        }

        // Subscription feeds must still carry the full window, including all
        // work omitted by the month preview. Do not emit the private token.
        $subscription = createCalendarSubscription($db,$actor,'Performance',['events','all_work']);
        $feed = $client('calendar.php?token='.$subscription['token']);
        $from = applicationBusinessDateOffset(-applicationWorkflowSetting('calendar_past_days'));
        $to = applicationBusinessDateOffset(applicationWorkflowSetting('calendar_future_days'));
        $inWindow = (int)$db->execute_query('SELECT COUNT(*) FROM engagements WHERE event_title LIKE ? AND event_start_date BETWEEN ? AND ?',
            [$match,$from,$to])->fetch_row()[0];
        $events = substr_count($feed['body'],'SUMMARY:Confirmed-'.$prefix);
        $work = substr_count($feed['body'],'SUMMARY:Work: Task '.$prefix);
        if ($feed['status']!==200 || $inWindow===0 || $events!==$inWindow || $work!==$inWindow) {
            throw new RuntimeException("Subscription expected $inWindow events and tasks, got $events events and $work tasks");
        }
        $metrics['subscription'] = ['ms'=>round($feed['ms'],2),'bytes'=>strlen($feed['body']),'rows'=>$events+$work];
        unset($feed);
    } finally {
        if ($subscription) $db->execute_query('DELETE FROM calendar_subscriptions WHERE id=? AND user_id=?',[$subscription['id'],$actor]);
        $db->execute_query('DELETE FROM follow_up_tasks WHERE created_by=? AND title LIKE ?',[$actor,'Task '.$match]);
        $db->execute_query('DELETE FROM engagements WHERE event_title LIKE ?',[$match]);
        $db->execute_query('DELETE FROM organizations WHERE organization_name LIKE ?',[$match]);
    }

    $store = new AudienceStore($db,1,$actor,'Performance fixture');
    $reads = static fn(): int => (int)$db->query("SHOW SESSION STATUS LIKE 'Handler_read_next'")->fetch_row()[1];
    // Completed historical deliveries only. These synthetic recipients can never be queued.
    foreach ([2,10] as $days) {
        $at = (new DateTimeImmutable($today))->modify("-$days days")->format('Y-m-d 12:00:00');
        $db->execute_query("INSERT INTO marketing_campaigns(audience_id,name,campaign_type,status,draft_json,actor_label,sent_at)
            VALUES (1,?,'plain-text','sent',JSON_OBJECT(),'Performance',?)",['Performance '.$days,$at]);
        $campaign = (int)$db->insert_id;
        $db->execute_query("INSERT INTO marketing_campaign_deliveries
            (audience_id,campaign_id,confirmed_version,state,due_at,timezone,snapshot_ciphertext,asset_key,recipient_count,actor_id,actor_label,completed_at)
            VALUES (1,?,1,'completed',?,'UTC','',?,5000,?,'Performance',?)",[$campaign,$at,bin2hex(random_bytes(32)),$actor,$at]);
        $delivery = (int)$db->insert_id;
        $db->execute_query("INSERT INTO marketing_campaign_recipients
            (audience_id,delivery_id,contact_id,email_hash,context_ciphertext,token_hash,message_id,state,next_attempt_at,accepted_at,phase)
            SELECT 1,?,id,SHA2(email,256),'',SHA2(CONCAT(?,email),256),CONCAT(?,email),'accepted',?,?,'main'
            FROM marketing_contacts WHERE audience_id=1 AND first_name=?",[$delivery,$delivery,$delivery,$at,$at,'Performance '.$suffix]);
    }
    foreach (['none','previous'] as $comparison) {
        $before = $reads();
        $start = hrtime(true);
        $memory = memory_get_usage();
        $overview = $store->analyticsOverview(audienceAnalyticsWindow(['start'=>applicationBusinessDateOffset(-6),'end'=>$today,'compare'=>$comparison]));
        $prior = $overview['previous']['accepted'];
        $metrics['analytics'][$comparison] = ['ms'=>round((hrtime(true)-$start)/1e6,2),'bytes'=>memory_get_usage()-$memory,
            'reads'=>$reads()-$before,'current'=>$overview['totals']['accepted'],'prior'=>$prior];
        if ($overview['totals']['accepted']<5000 || ($comparison==='none' ? $prior!==0 : $prior<5000)) {
            throw new RuntimeException('Unexpected cohorts '.json_encode($metrics['analytics']));
        }
        unset($overview);
    }
    // Empty email cells exercise the normal skip path without modifying a connection.
    $job = $store->createImport(['headers'=>['email'],'rows'=>array_fill(0,50000,[''])],'Performance');
    $store->configureImport($job,['mapping'=>['email'],'import_status'=>'non-subscribed'],true);
    for ($i=1; $i<=3; $i++) {
        $before = $reads();
        $start = hrtime(true);
        $progress = $store->processJob($job,40);
        $scanned = $reads()-$before;
        $metrics['job'][] = ['ms'=>round((hrtime(true)-$start)/1e6,2),'reads'=>$scanned];
        if ((int)$progress['skipped']!==40*$i || $scanned>=50000) throw new RuntimeException('Job batch is inaccurate or scans the whole job');
    }
    return $metrics;
}
