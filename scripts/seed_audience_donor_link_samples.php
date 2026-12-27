<?php
/** Two fictional, unapproved pairs for the localhost duplicate review. No dispatch or provider sync. */
declare(strict_types=1);

$url = parse_url(getenv('DNR_PUBLIC_BASE_URL') ?: '');
if (PHP_SAPI !== 'cli' || getenv('DNR_LOCAL_SAMPLE_DATA') !== 'localhost:8080'
    || !is_file('/usr/local/etc/php/conf.d/zz-dnr-development.ini') || getenv('DNR_REQUIRE_HTTPS') !== '0'
    || !in_array($url['host'] ?? '', ['localhost','127.0.0.1'],true) || ($url['port'] ?? 0) !== 8080) {
    throw new RuntimeException('Only the localhost:8080 development app can add these examples.');
}
require_once '/var/www/html/bootstrap.php';
require_once '/var/www/html/audience_store.php';
require_once '/var/www/html/audience_donor_links.php';
$db = applicationDatabaseConnection();
if (currentAccountKey() !== 'shalom-in-messiah'
    || $db->query('SELECT account_key FROM account_profile WHERE id=1')->fetch_column() !== currentAccountKey()) {
    throw new RuntimeException('Only the local primary account may be seeded.');
}

$s = new AudienceStore($db,1,0,'Fictional donor link sample');
$created = $s->transaction(static function () use ($s): array {
    $marker = 'localhost-donor-link-examples-v1';
    $today = new DateTimeImmutable('today 11:00',new DateTimeZone('America/Chicago'));
    $at = static fn(int $days): string => $today->modify("-$days days")->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    $phone = $s->one("SELECT id FROM marketing_fields WHERE audience_id=1 AND field_type='phone' ORDER BY id LIMIT 1");
    $created = [];
    foreach ([
        ['Avery','Rowan',[35=>25,7=>40],2],
        ['Morgan','Ellis',[18=>15,2=>10],1],
    ] as [$first,$last,$gifts,$expected]) {
        $key = 'donor-link-'.strtolower($last);
        $old = $key.'-old@example.invalid';
        $new = $key.'-current@example.invalid';
        $name = $last.' (Local Sample)';
        $previous = $s->all('SELECT notes FROM marketing_contacts WHERE audience_id=1
            AND (email IN (?,?) OR (first_name=? AND last_name=?)) FOR UPDATE',[$old,$new,$first,$name]);
        if ($previous) {
            foreach ($previous as $row) {
                if ($row['notes'] !== $marker) throw new RuntimeException('A different connection already uses the requested sample identity.');
            }
            continue; // Never reset decisions or edits on an existing sample.
        }
        $fields = $phone && $first==='Morgan' ? [$phone['id']=>'+1 202 555 0146'] : [];
        $ids = [];
        foreach ([$old,$new] as $i=>$email) {
            $s->write("INSERT INTO marketing_contacts
                (audience_id,email,first_name,last_name,email_status,is_archived,source,notes,custom_json,created_at)
                VALUES (1,?,?,?,'unsubscribed',?,'Local Sample',?,?,?)",
                [$email,$first,$name,1-$i,$marker,json_encode((object)$fields,JSON_THROW_ON_ERROR),$at($i?45:120)]);
            $ids[] = (int)$s->db->insert_id;
        }
        foreach ($gifts as $days=>$amount) {
            $s->write("INSERT INTO marketing_donations
                (contact_id,donated_at,amount,source,actor_label,gross_cents,fee_cents,frequency,payment_method)
                VALUES (?,?,?,'Local Sample',?,?,0,'one_time','check')",[$ids[1],$at($days),$amount,$s->actorLabel,100*$amount]);
            if (!$fields) {
                // Simulate an old import record without duplicating money in the posted ledger.
                $s->event($ids[0],'donation_added',['donated_at'=>$at($days),'amount'=>$amount,'sample'=>true]);
            }
        }
        $s->recordDonorCorrespondence(['contact'=>$ids[0],'email'=>$old,'verified'=>true,
            'id'=>"<$key@example.invalid>",'key'=>random_bytes(32)],
            ['subject'=>'Local sample · Thank you for your gift','sender_name'=>'Sample Team','sender_address'=>'team@example.invalid'],
            false,'Fictional correspondence for donor link review. No email was sent.',$at(5));
        $preview = donorLinkPreview($s,...$ids);
        if ($preview['linked'] || count($preview['changes']) !== $expected) throw new RuntimeException('Unexpected sample coverage.');
        $created[] = ['name'=>$first.' '.$name,'ids'=>$ids,'gifts'=>count($gifts),'would_change'=>$expected];
    }
    return $created;
});
echo json_encode(['created'=>$created],JSON_THROW_ON_ERROR), PHP_EOL;
