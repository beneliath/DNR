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
for ($ago = 89; $ago >= 0; --$ago) {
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
    for ($i = 0; $i < $count; ++$i) {
        $gift = hash('sha256', $seed.':'.$i, true);
        $minute = $i < $early ? 10 + 13*$i : 420 + 15*($i-$early) + ord($gift[0]) % 15;
        $at = $day->setTime(intdiv($minute,60), $minute%60, ord($gift[1])%60)->setTimezone($utc);
        $amount = $dollars[ord($gift[2]) % count($dollars)] * 100;
        if (ord($gift[3]) < 7) $amount += 100000;
        if (ord($gift[4]) % 3 === 0) $amount -= intdiv($amount*29,1000) + 30;
        $sum += $amount;
        $id = sprintf('de000001-0000-4000-8000-%s%04d', $day->format('Ymd'), $i);
        $rows[] = [$id, $at->format('Y-m-d H:i:s'), sprintf('%d.%02d', intdiv($amount,100), $amount%100)];
    }
    $bins[] = $count;
    $cents[] = $sum;
}
$plan = ['account'=>'test-account','anchor'=>$anchor,'donations'=>count($rows),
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
$store->transaction(function () use ($store, $rows, $bins, $cents, $today, $zone): void {
    if ($store->one("SELECT id FROM marketing_donations WHERE source='Subsplash' OR subsplash_id IS NOT NULL LIMIT 1")
        || $store->one('SELECT audience_id FROM marketing_subsplash_settings WHERE enabled=1')
        || $store->one('SELECT audience_id FROM marketing_subsplash_state WHERE managed=1')) {
        throw new RuntimeException('Existing Subsplash records or sync configuration. No samples added.');
    }
    // A dedicated archived contact keeps anonymous examples out of the active donor segments.
    $store->write("INSERT INTO marketing_contacts
        (audience_id,email,first_name,last_name,email_status,source,notes,is_archived,language,timezone,custom_json,created_at,updated_at)
        VALUES (1,'subsplash-gifts@example.invalid','Anonymous','Subsplash Gifts','non-subscribed','Test Account chart',
        'Fictional gifts grouped for the 90-day Subsplash chart. No donor or live integration.',1,'en','America/Chicago',JSON_OBJECT(),?,?)",
        [$rows[0][1],$rows[0][1]]);
    $contact = (int)$store->db->insert_id;
    foreach ($rows as [$id,$at,$amount]) {
        $store->write("INSERT INTO marketing_donations
            (contact_id,donated_at,amount,source,actor_label,subsplash_id,created_at,updated_at)
            VALUES (?,?,?,'Subsplash',?,?,?,?)", [$contact,$at,$amount,$store->actorLabel,$id,$at,$at]);
    }
    $chart = subsplashDonationChart($store, $today->setTime(2,0)->getTimestamp(), $zone);
    if ($chart['bins'] !== $bins || $chart['cents'] !== $cents) throw new RuntimeException('Daily chart counts or amounts differ.');
});
echo json_encode($plan, JSON_THROW_ON_ERROR),"\n";
