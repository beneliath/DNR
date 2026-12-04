<?php
/** A completed fictional campaign for testing uncertainty review on localhost. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || getenv('DNR_LOCAL_SAMPLE_DATA') !== 'localhost:8080') {
    exit("Explicit localhost sample-data opt-in required.\n");
}
if (!is_file('/usr/local/etc/php/conf.d/zz-dnr-development.ini')) {
    throw new RuntimeException('Development bind-mounted runtime required.');
}
require_once '/var/www/html/bootstrap.php';
require_once '/var/www/html/audience_store.php';
if (currentAccountKey() !== 'shalom-in-messiah') {
    throw new RuntimeException('Only the local primary account may be seeded.');
}

$db = applicationDatabaseConnection();
$actor = $db->query("SELECT id FROM users WHERE role='admin' AND account_status='active' ORDER BY id LIMIT 1")->fetch_assoc();
if (!$actor) throw new RuntimeException('An active local administrator is required.');
$store = new AudienceStore($db, 1, (int)$actor['id'], 'Fictional localhost uncertainty sample');
$dataset = 'localhost-campaign-uncertainty-review-v1';
$name = 'Sample · Uncertain Sends Review';
$json = static fn(array $data): string => json_encode($data, JSON_THROW_ON_ERROR);

$result = $store->transaction(function () use ($store, $dataset, $name, $json): array {
    $campaign = $store->one('SELECT id,draft_json FROM marketing_campaigns WHERE audience_id=1 AND name=? AND deleted_at IS NULL LIMIT 1 FOR UPDATE', [$name]);
    if ($campaign && (audienceJson($campaign['draft_json'])['sample_dataset'] ?? '') !== $dataset) {
        throw new RuntimeException('An unrelated campaign already uses the sample name.');
    }
    $created = !$campaign;
    if ($created) {
        $at = $store->one('SELECT UTC_TIMESTAMP() at')['at'];
        $draft = [
            'sample_dataset'=>$dataset, 'subject'=>'Fictional uncertain-send review example',
            'preview_text'=>'Six simulated unknown outcomes for testing the Admin review action.',
            'from_name'=>'Local Sample', 'from_email'=>'uncertainty-preview@example.invalid',
            'target'=>'all', 'recipients_saved'=>false,
            'text'=>'Fictional localhost sample. No messages were sent. Use Review Uncertain Sends on the delivery page to acknowledge these six simulated outcomes.',
            'tracking'=>audienceCampaignDefaultTracking(),
            'send_time'=>['mode'=>'now', 'delivery'=>'specific', 'timezone'=>'America/Chicago'],
        ];
        $store->write("INSERT INTO marketing_campaigns(audience_id,name,campaign_type,status,draft_json,actor_label,sent_at) VALUES (1,?,'plain-text','sent',?,?,?)", [$name,$json($draft),$store->actorLabel,$at]);
        $campaignId = (int)$store->db->insert_id;
        $assetKey = bin2hex(random_bytes(32));
        $snapshot = [
            'sample'=>true, 'sample_dataset'=>$dataset, 'recipients_resolved'=>true,
            'draft'=>$draft, 'type'=>'plain-text', 'base'=>'https://example.invalid',
            'identity'=>['LIST:ADDRESS'=>'Fictional local sample address'],
            'asset_key'=>$assetKey, 'tracking_key'=>bin2hex(random_bytes(32)),
        ];
        // A completed delivery and terminal uncertain recipients cannot dispatch.
        $store->write("INSERT INTO marketing_campaign_deliveries(audience_id,campaign_id,confirmed_version,state,due_at,timezone,snapshot_ciphertext,asset_key,recipient_count,actor_id,actor_label,completed_at) VALUES (1,?,1,'completed',?,'America/Chicago',?,?,6,?,?,?)",
            [$campaignId,$at,\Dnr\Security\ApplicationKey::seal($json($snapshot)),$assetKey,$store->actorId,$store->actorLabel,$at]);
        $deliveryId = (int)$store->db->insert_id;
        for ($i=1; $i<=6; ++$i) {
            $email = 'uncertain-review-'.$campaignId.'-'.$i.'@example.invalid';
            $store->write("INSERT INTO marketing_contacts(audience_id,email,first_name,last_name,email_status,source,notes) VALUES (1,?,?,'Uncertainty Sample','non-subscribed','Local uncertainty review sample',?)",
                [$email,'Sample '.$i,'Fictional local review fixture. No message was sent; this connection is not subscribed.']);
            $person = (int)$store->db->insert_id;
            $token = bin2hex(random_bytes(32));
            $context = ['email'=>$email,'first_name'=>'Sample '.$i,'last_name'=>'Uncertainty Sample','token'=>$token,'sample_dataset'=>$dataset];
            $store->write("INSERT INTO marketing_campaign_recipients(audience_id,delivery_id,contact_id,email_hash,context_ciphertext,token_hash,message_id,state,attempts,next_attempt_at,started_at,delivery_started_at,error_message) VALUES (1,?,?,?,?,?,?,'uncertain',1,?,?,?,?)",
                [$deliveryId,$person,hash('sha256',$email),\Dnr\Security\ApplicationKey::seal($json($context)),hash('sha256',$token),
                    '<local-uncertainty-'.bin2hex(random_bytes(20)).'@example.invalid>',$at,$at,$at,
                    'Simulated unknown SES outcome for localhost review testing. No message was sent.']);
        }
    } else {
        $campaignId = (int)$campaign['id'];
        $deliveryId = (int)$store->campaignDelivery($campaignId)['id'];
    }
    $delivery = $store->campaignDelivery($campaignId);
    $counts = $store->campaignDeliveryCounts($deliveryId);
    if (!$delivery || $delivery['state'] !== 'completed' || array_sum($counts) !== 6
        || !empty($counts['queued']) || !empty($counts['processing'])) {
        throw new RuntimeException('Sample must remain completed with six terminal recipient records.');
    }
    // Bring this sample to the top of the default Date Edited (newest first) list
    // without resetting any reviews the user has already performed.
    $store->write('UPDATE marketing_campaigns SET updated_at=UTC_TIMESTAMP(6) WHERE audience_id=1 AND id=?', [$campaignId]);
    $top = $store->one('SELECT id FROM marketing_campaigns WHERE audience_id=1 AND deleted_at IS NULL ORDER BY updated_at DESC,id DESC LIMIT 1');
    if ((int)$top['id'] !== $campaignId) throw new RuntimeException('The sample is not first in the default campaign order.');
    $unreviewed = (int)$store->one("SELECT COUNT(*) n FROM marketing_campaign_recipients WHERE audience_id=1 AND delivery_id=? AND state='uncertain' AND uncertainty_reviewed_at IS NULL", [$deliveryId])['n'];
    return ['created'=>$created,'campaign_id'=>$campaignId,'delivery_id'=>$deliveryId,'name'=>$name,
        'unreviewed_uncertain'=>$unreviewed,'counts'=>$counts,'first_in_default_list'=>true,
        'delivery_url'=>'http://localhost:8080/a/shalom-in-messiah/audience.php?view=campaign-delivery&id='.$campaignId,
        'external_messages_sent'=>0];
});
echo $json($result), "\n";
