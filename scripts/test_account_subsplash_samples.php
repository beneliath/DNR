<?php
/** Fictional, published donations only. No Subsplash credentials, sync state or API calls. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Forbidden.'); }
$options = getopt('', ['apply', 'as-of:', 'chart-only']);
$zone = new DateTimeZone('America/Chicago');
$now = new DateTimeImmutable('now', $zone);
$anchor = $options['as-of'] ?? $now->format('Y-m-d');
$today = DateTimeImmutable::createFromFormat('!Y-m-d', $anchor, $zone);
if (!$today || $today->format('Y-m-d') !== $anchor) throw new InvalidArgumentException('Invalid Chicago date.');

// Key the pattern to calendar dates so completed days stay the same across nightly runs.
// The early gifts are visible when the 02:00 refresh runs. Later gifts belong to past days only.
$utc = new DateTimeZone('UTC');
$dollars = [15,20,25,25,35,40,50,50,50,60,75,100,100,100,125,150,200,250,300,500];
$rows = $bins = $cents = [];
$fundIds = array_map(static fn($n)=>sprintf('de000002-0000-4000-8000-%012d',$n), range(1,5));
$fundNames = ['General Giving','Outreach','Food Pantry','Community Events','Education'];
$historyCents = $fees = $recurring = $splits = 0;
$donors = 180;
$terms = ['FREQ=WEEKLY','FREQ=WEEKLY;INTERVAL=2','FREQ=MONTHLY;BYMONTHDAY=1','FREQ=MONTHLY;BYMONTHDAY=1,15'];
$schedules = [];
for ($n=0;$n<18;++$n) {
    $status = match(true) { $n<12=>'active',$n<14=>'paused',$n<16=>'canceled',default=>'failed' };
    // Yesterday's presentation has both a new weekly gift and an established biweekly gift.
    $began = $today->modify('-'.(match ($n) {0=>1, 1=>57, default=>80+41*$n}).' days');
    $next = $today->modify('+1 day');
    $due = static fn($day)=>$n<2
        ? $began->diff($day)->days % ($n===0 ? 7 : 14) === 0
        : match($n%4) {
        0=>$day->format('w')==='0',
        1=>$day->format('w')==='0' && (int)$day->format('W')%2===0,
        2=>$day->format('j')==='1',
        3=>in_array($day->format('j'),['1','15'],true),
    };
    while (!$due($next)) $next=$next->modify('+1 day');
    $schedules[] = ['status'=>$status,'began'=>$began,'next'=>$status==='active'?$next:null,'rule'=>$terms[$n%4],
        'amount'=>[2500,5000,15000,7500,10000][$n%5],'previous'=>match($n){4=>7500,5=>5000,default=>null},'due'=>$due];
}
for ($ago = 730; $ago >= 0; --$ago) {
    $day = $today->modify("-$ago days");
    $date = $day->format('Y-m-d');
    $seed = hash('sha256', 'test-account-subsplash:'.$date, true);
    $count = 4 + ord($seed[0]) % 9;
    if ($day->format('N') === '7') $count += 5 + ord($seed[1]) % 9;
    if ($day->format('j') === '1') $count += 20 + ord($seed[2]) % 12;
    if ($day->format('j') === '15') $count += 9;
    if ($day->format('j') === '23' && (int)$day->format('n') % 2 === 0) $count = 0;
    $early = 1 + ord($seed[3]) % 4;
    if ($ago === 0) $count = min($count, $early);
    $sum = 0;
    // Reserve two fixed amounts on every giving day so moving the presentation
    // across the calendar never changes a completed day's chart totals.
    $scheduled = [0,1];
    foreach ($schedules as $n=>$term) {
        if ($n>=2 && $term['due']($day)) $scheduled[]=$n;
    }
    for ($i = 0; $i < $count; ++$i) {
        $gift = hash('sha256', $seed.':'.$i, true);
        $minute = $i < $early ? 10 + 13*$i : 420 + 15*($i-$early) + ord($gift[0]) % 15;
        if ($ago===1 && $i<4) $minute = 11*60 + 10 + 30*$i;
        $at = $day->setTime(intdiv($minute,60), $minute%60, ord($gift[1])%60)->setTimezone($utc);
        $amount = $dollars[ord($gift[2]) % count($dollars)] * 100;
        if (ord($gift[3]) < 7) $amount += 100000;
        // Recurring examples follow explicit schedules. Rotate a portion of one-time
        // donors each quarter so comparisons include first-time and lapsed donors.
        $slot = $scheduled[$i] ?? null;
        $repeat = $slot!==null && $schedules[$slot]['due']($day) && $day >= $schedules[$slot]['began'] && ($schedules[$slot]['status']==='active' || $ago>30);
        // A slot keeps its dollar amount even when a rolling scenario assigns
        // it to a one-time donor instead of a newly started or paused schedule.
        if ($slot!==null) $amount = $schedules[$slot]['amount'];
        $quarter = intdiv((int)$day->format('U'),90*86400)%8;
        $donor = $repeat ? $scheduled[$i] : (ord($gift[6])%3 ? 18+ord($gift[7])%66 : 84+$quarter*12+ord($gift[8])%12);
        $fund = $repeat ? $donor%5 : ord($gift[5])%5;
        if ($repeat) ++$recurring;
        $gross = $amount;
        $fee = ord($gift[4])%3===0 ? intdiv($amount*29,1000)+30 : 0;
        $amount -= $fee;
        $fees += $fee;
        $historyCents += $amount;
        $parts = [$fundIds[$fund]=>$gross];
        if (!$repeat && $i===2) {
            ++$splits;
            $parts[$fundIds[$fund]] -= intdiv($gross,4);
            $parts[$fundIds[($fund+1)%5]] = intdiv($gross,4);
        }
        $sum += $amount;
        $id = sprintf('de000001-0000-4000-8000-%s%04d', $day->format('Ymd'), $i);
        $rows[] = [$id, $at->format('Y-m-d H:i:s'), sprintf('%d.%02d', intdiv($amount,100), $amount%100),
            $donor,$gross,$fee,$repeat?'recurring':'one_time',json_encode($parts,JSON_THROW_ON_ERROR)];
    }
    if ($ago<90) { $bins[] = $count; $cents[] = $sum; }
}
$plan = ['account'=>'test-account','anchor'=>$anchor,'donations'=>array_sum($bins),
    'history_donations'=>count($rows),'history_cents'=>$historyCents,'fee_cents'=>$fees,
    'donors'=>$donors,'schedules'=>count($schedules),'funds'=>count($fundIds),'recurring_gifts'=>$recurring,'split_gifts'=>$splits,
    'total_cents'=>array_sum($cents),'active_days'=>count(array_filter($bins)),
    'peak'=>max($bins),'today'=>$bins[89],'today_cents'=>$cents[89]];
if (!isset($options['apply'])) {
    echo json_encode($plan + ['bins'=>$bins,'cents'=>$cents], JSON_THROW_ON_ERROR),"\n";
    exit;
}

require_once '/var/www/html/bootstrap.php';
require_once '/var/www/html/audience_store.php';
if (!accountsEnabled() || accountIsPrimary() || currentAccountKey() !== 'test-account'
    || currentAccountProfile()['account_key'] !== 'test-account' || accountSecurityAccessAllowed()
    || getenv('DNR_MAIL_TRANSPORT') !== 'log') throw new RuntimeException('Restricted Test Account required.');
if (isset($options['chart-only'])) {
    // One-time additive installation, after an isolated rehearsal and verified backup.
    if (getenv('DNR_TEST_ACCOUNT_SUBSPLASH_IMPORT') !== '1' || $anchor !== $now->format('Y-m-d')
        || (int)$now->format('G') < 2) throw new RuntimeException('Guarded current-day chart import required.');
} elseif (getenv('DNR_TEST_ACCOUNT_SAMPLE_STAGE') !== '1' || getenv('DB_HOST') !== '127.0.0.1' || getenv('MYSQL_USER') !== 'root') {
    throw new RuntimeException('Isolated Test Account staging required.');
}
$user = $conn->query("SELECT * FROM users WHERE username='TestEditor'")->fetch_assoc();
if (!$user || $user['role'] !== 'editor' || !demoPasswordOnlyAuthenticationAllowed($user)) throw new RuntimeException('Pinned TestEditor required.');
$store = new AudienceStore($conn, 1, (int)$user['id'], 'Fictional Subsplash sample');
$store->transaction(function () use ($store, $rows, $bins, $cents, $today, $zone, $utc, $donors, $fundIds, $fundNames, $schedules): void {
    if ($store->one("SELECT id FROM marketing_donations WHERE source='Subsplash' OR subsplash_id IS NOT NULL LIMIT 1")
        || $store->one('SELECT audience_id FROM marketing_subsplash_settings WHERE enabled=1')
        || $store->one('SELECT audience_id FROM marketing_subsplash_state WHERE managed=1')) {
        throw new RuntimeException('Existing Subsplash records or sync configuration. No samples added.');
    }
    if ($store->one('SELECT remote_id FROM marketing_giving_schedules LIMIT 1') || $store->one('SELECT remote_id FROM marketing_giving_funds LIMIT 1')) {
        throw new RuntimeException('Existing giving details cannot be replaced by samples.');
    }
    $run = str_repeat('d',32);
    foreach ($fundIds as $index=>$id) {
        $store->write('INSERT INTO marketing_giving_funds (audience_id,run_key,remote_id,label,parent_id,published) VALUES (1,?,?,?,?,1)',
            [$run,$id,$fundNames[$index],in_array($index,[2,3],true)?$fundIds[1]:null]);
    }
    // Archived, non-subscribed contacts leave the original active demo segments intact.
    $store->write("INSERT INTO marketing_fields (audience_id,label,merge_tag,field_type,default_value,options_json)
        VALUES (1,'Sample Mailing Address','DEMO_ADDRESS','address','','[]')");
    $address = (int)$store->db->insert_id;
    $first = ['Ruth','Lewis','Bria','Miles','Dani','Harper','Isaac','Lena','Joel','Liam','Vera','Rafael','Amara','Eden','Lily'];
    $last = ['Nelson','Becker','Chan','Ruiz','Levy','Ibrahim','Davies','Patel','Carter','Garcia','King','Park'];
    $regions = ['IL','IL','IL','WI','WI','TX','FL','OH','NY','WA','CA','TN'];
    $contacts = [];
    for ($n=0;$n<$donors;++$n) {
        $custom = $n%11===0 ? [] : [$address=>"100 Sample Lane\n\nExample City\n".$regions[$n%count($regions)]."\n\nUS"];
        $store->write("INSERT INTO marketing_contacts
            (audience_id,email,first_name,last_name,email_status,source,notes,is_archived,language,timezone,custom_json,created_at,updated_at)
            VALUES (1,?,?,?,'non-subscribed','Test Account chart','Fictional giving example. No live integration.',1,'en','America/Chicago',?,?,?)",
            ['giving-'.$n.'@example.invalid',$first[$n%15],$last[intdiv($n,15)],json_encode((object)$custom,JSON_THROW_ON_ERROR),$rows[0][1],$rows[0][1]]);
        $contacts[] = (int)$store->db->insert_id;
    }
    foreach ($schedules as $n=>$term) {
        $store->write('INSERT INTO marketing_giving_schedules
            (audience_id,run_key,remote_id,contact_id,status,amount_cents,previous_cents,changed_at,cadence,started_at,next_at,designations,published)
            VALUES (1,?,?,?,?,?,?,?,?,?,?,?,1)',[$run,sprintf('de000003-0000-4000-8000-%012d',$n),$contacts[$n],$term['status'],
            $term['amount'],$term['previous'],$term['previous']?$today->modify('-8 days')->setTimezone($utc)->format('Y-m-d H:i:s'):null,
            $term['rule'],$term['began']->setTimezone($utc)->format('Y-m-d H:i:s'),$term['next']?->setTimezone($utc)->format('Y-m-d H:i:s'),
            json_encode([$fundIds[$n%5]=>$term['amount']],JSON_THROW_ON_ERROR)]);
    }
    foreach (array_chunk($rows,200) as $chunk) {
        $params = [];
        foreach ($chunk as [$id,$at,$amount,$donor,$gross,$fee,$frequency,$parts]) {
            $recurringId = $frequency === 'recurring' ? sprintf('de000003-0000-4000-8000-%012d',$donor) : null;
            array_push($params,$contacts[$donor],$at,$amount,$store->actorLabel,$id,$at,$at,$gross,$fee,$frequency,$parts,$recurringId);
        }
        $store->write('INSERT INTO marketing_donations
            (contact_id,donated_at,amount,source,actor_label,subsplash_id,created_at,updated_at,gross_cents,fee_cents,frequency,designations,recurring_id) VALUES '.
            implode(',',array_fill(0,count($chunk),"(?,?,?,'Subsplash',?,?,?,?,?,?,?,?,?)")),$params);
    }
    $chart = subsplashDonationChart($store, $today->setTime(2,0)->getTimestamp(), $zone);
    if ($chart['bins'] !== $bins || $chart['cents'] !== $cents) throw new RuntimeException('Daily chart counts or amounts differ.');
});
echo json_encode($plan, JSON_THROW_ON_ERROR),"\n";
