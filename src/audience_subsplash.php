<?php
declare(strict_types=1);
require_once __DIR__.'/audience_subsplash_client.php';
require_once __DIR__.'/audience_subsplash_details.php';
use Dnr\Security\ApplicationKey;

// Re-read historical gifts once so previously discarded donor identities can be matched.
const SUBSPLASH_SNAPSHOT_VERSION = 7;
const SUBSPLASH_AWAITING_PEOPLE = 'Awaiting People verification.';
const SUBSPLASH_LEGACY_GDPR_REASON = 'The donor deleted their Subsplash account.';

// The provider status alone does not establish why a profile is unavailable.
const SUBSPLASH_PROFILE_ISSUES = [
    'merged'=>'Subsplash merged this profile but has not confirmed a new owner for this gift.',
    'gdpr'=>'Subsplash Profile Unavailable',
    'restricted'=>'Subsplash has restricted or disabled this profile.',
    'deleted'=>'This connection was deleted; automatic recreation is blocked.',
    'erased'=>'This email was permanently deleted; automatic recreation is blocked.',
    'conflict'=>'Another linked donor supplied this new email. Verify the profiles in Subsplash before matching.',
    'incomplete'=>'The donor could not be added. Check required audience fields or deleted-email restrictions.',
];

function subsplashInstalled(mysqli $db): bool
{
    static $ready;
    $ready ??= new WeakMap();
    if (isset($ready[$db])) return true;
    $count = (int)$db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()
        AND table_name IN ('marketing_subsplash_settings','marketing_subsplash_state','marketing_subsplash_profiles','marketing_subsplash_gifts')")->fetch_row()[0];
    if ($count !== 4) return false;
    $ready[$db] = true; return true;
}

function subsplashSettings(AudienceStore $store): array
{
    $store->write('INSERT IGNORE INTO marketing_subsplash_settings (audience_id) VALUES (?)', [$store->audienceId]);
    $store->write('INSERT IGNORE INTO marketing_subsplash_state (audience_id) VALUES (?)', [$store->audienceId]);
    return $store->one('SELECT s.*,p.managed,p.phase,p.started_at,p.next_run_at,p.last_success_at,p.last_test_at,p.last_error,p.stats_json,p.backup_json
        FROM marketing_subsplash_settings s JOIN marketing_subsplash_state p USING (audience_id) WHERE s.audience_id=?', [$store->audienceId]);
}

/** Today and the preceding 89 calendar days, from oldest to newest.
 * @return list<int>
 */
function subsplashDonationDayStarts(int $until, DateTimeZone $zone): array
{
    $today = (new DateTimeImmutable('@'.$until))->setTimezone($zone);
    $starts = [];
    for ($ago = 89; $ago >= 0; --$ago) {
        $starts[] = $today->modify("-$ago days")->setTime(0, 0)->getTimestamp();
    }
    return $starts;
}

/** @return array{days:list<int>,bins:list<int>,cents:list<int>,until:int,total_label:string} */
function subsplashDonationChart(AudienceStore $store, int $until, DateTimeZone $zone): array
{
    $days = subsplashDonationDayStarts($until, $zone);
    $bins = array_fill(0, count($days), 0);
    // INTERVAL counts the local midnights reached since the first day. Compare
    // the UTC gift timestamp to actual boundaries, including 23- and 25-hour days.
    $midnights = array_slice($days, 1);
    $marks = implode(',', array_fill(0, count($midnights), '?'));
    $rows = $store->all("SELECT INTERVAL(TIMESTAMPDIFF(SECOND, '1970-01-01', d.donated_at), $marks) AS bucket,
            COUNT(*) AS gifts, SUM(d.amount * 100) AS cents
        FROM marketing_donations d JOIN marketing_contacts c ON c.id=d.contact_id
        WHERE c.audience_id=? AND c.deleted_at IS NULL AND d.source='Subsplash' AND d.subsplash_id IS NOT NULL
        AND d.donated_at>=? AND d.donated_at<? GROUP BY bucket",
        [...$midnights, $store->audienceId, gmdate('Y-m-d H:i:s', $days[0]), gmdate('Y-m-d H:i:s', $until)]);
    $dailyCents = array_fill(0, count($days), 0);
    foreach ($rows as $row) {
        $bins[(int)$row['bucket']] = (int)$row['gifts'];
        $dailyCents[(int)$row['bucket']] = (int)$row['cents'];
    }
    $count = array_sum($bins);
    $cents = array_sum($dailyCents);
    $label = sprintf('%s %s totaling $%s.%02d', number_format($count), $count === 1 ? 'donation' : 'donations',
        number_format(intdiv($cents, 100)), $cents % 100);
    return ['days'=>$days, 'bins'=>$bins, 'cents'=>$dailyCents, 'until'=>$until, 'total_label'=>$label];
}

/** Safe live progress: counts and status only, with no credentials or donor details. */
function subsplashProgress(AudienceStore $store, string $chartRevision = ''): array
{
    $state = $store->one("SELECT s.enabled,p.phase,p.run_key,p.expected_total,p.first_total,p.last_error,p.last_success_at,p.last_test_at,p.next_run_at,p.managed,p.stats_json,
        p.next_run_at <= UTC_TIMESTAMP() AS due,
        (SELECT COUNT(*) FROM marketing_subsplash_gifts g WHERE g.audience_id=p.audience_id AND g.run_key=p.run_key) gifts,
        (SELECT COUNT(*) FROM marketing_subsplash_profiles d WHERE d.audience_id=p.audience_id AND d.run_key=p.run_key) profiles,
        (SELECT COUNT(*) FROM marketing_subsplash_profiles d WHERE d.audience_id=p.audience_id AND d.run_key=p.run_key AND d.reason<>? AND (d.profile_ciphertext IS NOT NULL OR d.reason<>'')) profiles_done
        FROM marketing_subsplash_state p JOIN marketing_subsplash_settings s USING (audience_id) WHERE p.audience_id=?", [SUBSPLASH_AWAITING_PEOPLE,$store->audienceId]);
    $phase = $state['phase'];
    $enabled = (bool)$state['enabled'];
    // The worker claims due, idle jobs. Show that wait without changing its persisted state machine.
    if ($phase === 'idle' && $enabled && $state['due'] && $state['last_error'] === '') $phase = 'queued';
    $active = ($enabled || $phase === 'test') && $state['last_error'] === '' && $phase !== 'idle';
    $downloading = $active && in_array($phase, ['donations','hidden','profiles'], true);
    $total = $phase === 'profiles' ? (int)$state['profiles'] : ($state['expected_total'] === null ? null : (int)$state['expected_total']);
    $done = $phase === 'profiles' ? (int)$state['profiles_done'] : max(0, (int)$state['gifts'] - ($phase === 'hidden' ? (int)$state['first_total'] : 0));
    $stats = audienceJson((string)($state['stats_json'] ?? '{}'));
    $counts = isset($stats['downloaded']) ? sprintf('History checked: %s donations · %s included · %s excluded.',
        ...array_map(static fn($key) => number_format((int)($stats[$key] ?? 0)), ['downloaded','included','excluded'])) : '';
    if (($stats['mode'] ?? '') === 'incremental') $counts = 'Last incremental sync: '.number_format((int)$stats['fetched']).' changed donations downloaded. '.$counts;
    // Avoid a history query on every progress poll. A publication refreshes the chart immediately.
    $until = time();
    $zone = userDisplayTimezone();
    $revision = intdiv($until, 60).'-'.$state['last_success_at'].'-'.$zone->getName();
    $donations = $revision === $chartRevision ? null : subsplashDonationChart($store, $until, $zone) + ['revision'=>$revision];
    return [
        'donations'=>$donations,
        'phase'=>$phase, 'generation'=>$state['run_key'], 'active'=>$active, 'downloading'=>$downloading,
        'poll_ms'=>$active ? ($phase === 'queued' ? 1000 : 2000) : (($enabled || $phase === 'test') ? 30000 : 0),
        'step'=>match($phase) {'donations'=>'Step 1 of 3 · Donations','hidden'=>'Step 1 of 3 · Hidden donations','funds','schedules'=>'Step 2 of 3 · Giving details','profiles'=>'Step 2 of 3 · Donor profiles','publish'=>'Step 3 of 3 · Validating and publishing',default=>''},
        'done'=>$downloading ? $done : 0, 'total'=>$downloading ? $total : null,
        'activity'=>match($phase) {'queued'=>'Sync queued','test'=>'Connection test only','donations','hidden'=>'Downloading donations','funds'=>'Downloading funds','schedules'=>'Downloading recurring gifts','profiles'=>'Downloading donor profiles','publish'=>'Validating and publishing',default=>$state['last_error'] ? 'Retry scheduled' : ($state['last_success_at'] ? 'No sync running' : 'Not started')},
        'completed_at'=>$state['last_success_at'],
        'verified_at'=>$state['last_test_at'] ? formatUserTimestamp($state['last_test_at']) : 'Not yet verified',
        'last_success'=>$state['last_success_at'] ? formatUserTimestamp($state['last_success_at']) : 'Not synced',
        'next_run'=>$state['next_run_at'] ? formatUserTimestamp($state['next_run_at']) : 'Not scheduled',
        'error'=>$state['last_error'], 'counts'=>$counts, 'skipped'=>(int)($stats['needs_attention'] ?? 0), 'managed'=>(bool)$state['managed'],
        'enabled'=>$enabled, 'schedule'=>$enabled ? 'Schedule enabled' : ($state['managed'] ? 'Schedule paused' : 'Schedule off'),
    ];
}

/** Return only display characters; never pass the secret or cached token to a template. */
function subsplashSecretMask(?string $ciphertext): string
{
    if (!$ciphertext) return '';
    try {
        $credentials = json_decode(ApplicationKey::open($ciphertext), true, 16, JSON_THROW_ON_ERROR);
        $secret = $credentials['secret'] ?? null;
        if (!is_string($secret) || !mb_check_encoding($secret, 'UTF-8')) return '';
        $length = mb_strlen($secret, 'UTF-8');
        return $length <= 4096 ? str_repeat('●', $length) : '';
    } catch (Throwable) {
        // Keep settings accessible so an unreadable credential can be replaced.
        return '';
    }
}

function subsplashGivingManaged(AudienceStore $store, bool $lock = false): bool
{
    if (!subsplashInstalled($store->db)) return false;
    return (bool)$store->one('SELECT s.audience_id FROM marketing_subsplash_settings s JOIN marketing_subsplash_state p USING (audience_id)
        WHERE s.audience_id=? AND (s.enabled=1 OR p.managed=1)'.($lock?' FOR UPDATE':''), [$store->audienceId]);
}

function subsplashRequireBackup(array $state): void
{
    if (!empty($state['managed'])) return;
    $backup = json_decode((string)($state['backup_json'] ?? ''), true);
    if (!is_array($backup) || ($backup['expires_at'] ?? 0) <= time() || !preg_match('/\A[a-f0-9]{64}\z/', (string)($backup['sha256'] ?? ''))
        || ($backup['account_key'] ?? '') !== currentAccountKey()) {
        throw new InvalidArgumentException('Create and download a verified database backup, then start the first sync within 24 hours.');
    }
}

/** The caller supplies only a receipt verified by the existing backup service, never POST data. */
function subsplashSaveSettings(AudienceStore $store, array $input, ?array $backup = null): void
{
    subsplashSettings($store);
    $store->transaction(function () use ($store, $input, $backup): void {
        $previous = $store->one('SELECT * FROM marketing_subsplash_settings WHERE audience_id=? FOR UPDATE', [$store->audienceId]);
        $state = $store->one('SELECT * FROM marketing_subsplash_state WHERE audience_id=? FOR UPDATE', [$store->audienceId]);
        if ((int)($input['version'] ?? 0) !== (int)$previous['version']) throw new InvalidArgumentException('These settings changed. Reload before saving.');
        $org = strtoupper(audienceText($input, 'org_key', 8));
        $client = strtolower(audienceText($input, 'client_id', 36));
        if (!preg_match('/\A[A-Z0-9]{8}\z/', $org)) throw new InvalidArgumentException('Enter the eight-character Subsplash organization key.');
        try { subsplashUuid($client); } catch (SubsplashException) { throw new InvalidArgumentException('Enter the Subsplash Client ID as a UUID.'); }
        if ($state['managed'] && $previous['org_key'] !== $org) throw new InvalidArgumentException('This audience is already linked to another Subsplash organization. Contact support before changing organizations.');
        $secret = audienceText($input, 'client_secret', 4096);
        if ($secret === '' && (!$previous['credential_ciphertext'] || $previous['client_id'] !== $client)) throw new InvalidArgumentException('Enter the Client Secret for this Client ID.');
        if (preg_match('/[\x00-\x1f\x7f]/', $secret)) throw new InvalidArgumentException('The Client Secret contains invalid characters.');
        $cipher = $secret === '' ? $previous['credential_ciphertext'] : ApplicationKey::seal(json_encode(['secret'=>$secret], JSON_THROW_ON_ERROR));
        $interval = (int)($input['interval_minutes'] ?? 60);
        if (!in_array($interval, [15,30,60,360,1440], true)) throw new InvalidArgumentException('Choose a supported sync schedule.');
        $enabled = !empty($input['enabled']);
        $credentialsChanged = $org !== $previous['org_key'] || $client !== $previous['client_id'] || $secret !== '';
        if ($backup !== null) $state['backup_json'] = json_encode($backup, JSON_THROW_ON_ERROR);
        if ($enabled && !$state['managed']) {
            if (($input['replace_history'] ?? '') !== '1') throw new InvalidArgumentException('Confirm replacement of existing MessageMonkey donation history.');
            subsplashRequireBackup($state);
        }
        $store->write('UPDATE marketing_subsplash_settings SET org_key=?,client_id=?,credential_ciphertext=?,enabled=?,interval_minutes=?,version=version+1 WHERE audience_id=?',
            [$org,$client,$cipher,(int)$enabled,$interval,$store->audienceId]);
        $store->write("UPDATE marketing_subsplash_state SET phase='idle',run_key=NULL,last_test_at=IF(?=1,NULL,last_test_at),next_run_at=IF(?=1,UTC_TIMESTAMP(),NULL),last_error='',failures=0,backup_json=? WHERE audience_id=?",
            [(int)$credentialsChanged,(int)$enabled,$state['backup_json'],$store->audienceId]);
    });
}

/** Return the settings version produced by this request, under the same lock as the queue update. */
function subsplashQueue(AudienceStore $store, bool $test): int
{
    return $store->transaction(function () use ($store, $test): int {
        $settings = $store->one('SELECT * FROM marketing_subsplash_settings WHERE audience_id=? FOR UPDATE', [$store->audienceId]);
        $state = $store->one('SELECT * FROM marketing_subsplash_state WHERE audience_id=? FOR UPDATE', [$store->audienceId]);
        if (!$settings || !$settings['credential_ciphertext']) throw new InvalidArgumentException('Save the credentials first.');
        if (!$test && !$settings['enabled']) throw new InvalidArgumentException('Enable scheduled sync before choosing Sync Now.');
        if (!$test) subsplashRequireBackup($state);
        // Invalidates an in-flight response as well as making the request immediately due.
        $store->write('UPDATE marketing_subsplash_settings SET version=version+1 WHERE audience_id=?', [$store->audienceId]);
        $store->write("UPDATE marketing_subsplash_state SET phase=?,run_key=NULL,last_test_at=IF(?=1,NULL,last_test_at),next_run_at=UTC_TIMESTAMP(),last_error='',failures=0 WHERE audience_id=?",
            [$test ? 'test' : 'idle',(int)$test,$store->audienceId]);
        return (int)$settings['version'] + 1;
    });
}

/** The web capability is session-bound; do not persist the capability or backup password. */
function subsplashVerifiedUiBackup(mysqli $db): array
{
    require_once __DIR__.'/database_backup_client.php';
    $id = $_SESSION['database_backup_last_job'] ?? '';
    $capability = $_SESSION['database_backup_jobs'][$id] ?? null;
    $actor = fetchAuthenticationUserById($db, (int)($_SESSION['user_id'] ?? 0));
    if (!is_array($capability) || !$actor) throw new InvalidArgumentException('Create and download a backup from Database Backup, then return here in the same session.');
    $backup = requestDatabaseBackupJob(['operation'=>'status','id'=>$id,'token'=>$capability['token'],
        'user_id'=>(int)$actor['id'],'auth_version'=>(int)$actor['auth_version'],'platform_identity'=>platformIdentityPayload()]);
    if ($backup['status'] !== 'ready' || ($backup['expires_at'] ?? 0) <= time()) throw new InvalidArgumentException('Wait for the database backup to be verified and ready, then download it.');
    return ['id'=>$id,'sha256'=>$backup['sha256'],'created_at'=>$backup['created_at'],
        'expires_at'=>min($backup['expires_at'],$backup['created_at']+86400),'account_key'=>currentAccountKey()];
}

/** Resolve each primary field once per publication. Leave secondary fields alone. */
function subsplashContactField(AudienceStore $store, string $type): array
{
    $tag = strtoupper($type);
    $label = $type === 'address' ? 'Mailing Address' : 'Phone Number';
    $fields = array_column($store->fields(),null,'merge_tag');
    $base = 'SUBSPLASH_'.$tag;
    $compatible = array_filter($fields,static fn($field) => $field['field_type'] === $type);
    foreach ([$tag,$base] as $key) {
        if (isset($compatible[$key])) return $compatible[$key];
    }
    // Older syncs used a single field of the right type. Reuse it only when
    // its label identifies the primary field, never e.g. an emergency phone.
    if (count($compatible) === 1) {
        $field = reset($compatible);
        if (in_array(strtolower(trim($field['label'])),[$type,strtolower($label)],true)) return $field;
    }
    $key = isset($fields[$tag]) ? $base : $tag;
    for ($suffix=2; isset($fields[$key]); $suffix++) {
        if (isset($compatible[$key])) return $compatible[$key];
        $key = $base.'_'.$suffix;
    }
    $id = $store->saveField(['label'=>$label,'merge_tag'=>$key,'field_type'=>$type],0,0);
    return array_column($store->fields(),null,'id')[$id];
}

/** Refresh a single resolved donor. Return whether the incoming email needs review. */
function subsplashSyncContactDetails(AudienceStore $store, int $contactId, array $data, array &$fields, bool $uniqueEmail): bool
{
    $person = $store->one('SELECT first_name,last_name,email,email_status,custom_json FROM marketing_contacts
        WHERE audience_id=? AND id=? AND deleted_at IS NULL FOR UPDATE', [$store->audienceId,$contactId]);
    if (!$person) return false;
    $values = [];
    foreach (['first_name','last_name'] as $key) {
        if (!empty($data['fill_only']) && $person[$key] !== '') continue;
        if ($data[$key] !== '' && $data[$key] !== $person[$key]) $values[$key] = $data[$key];
    }
    $changed = array_keys($values);
    $custom = audienceJson($person['custom_json']);
    $original = $custom;
    foreach (['address','phone'] as $type) {
        $value = $data[$type] ?? null;
        if ($value === null || $value === '') continue;
        $field = $fields[$type] ??= subsplashContactField($store,$type);
        $current = $custom[$field['id']] ?? '';
        $field['required'] = false;
        try { $value = audienceFieldValue($field,$value); } catch (InvalidArgumentException) { continue; }
        if ($value === '' || $value === $current) continue;
        if ($type === 'address' && $current !== '') {
            // Replace the address as a unit. Don't lose the locality to a partial
            // response or carry an old apartment number to a different street.
            $before = audienceAddressParts($current);
            $after = audienceAddressParts($value);
            foreach (['city','region','postal_code','country'] as $part) {
                if ($before[$part] !== '' && $after[$part] === '') continue 2;
            }
        }
        $custom[$field['id']] = $value; $changed[] = 'custom:'.$field['id'];
    }
    if ($custom !== $original) $values['custom_json'] = json_encode((object)$custom,JSON_THROW_ON_ERROR);

    // Consent belongs to the saved address. Only an unclaimed first address
    // may be added automatically, and it never inherits marketing consent.
    $email = $data['email'];
    $review = $email !== '' && strcasecmp((string)$person['email'],$email) !== 0;
    if ($review && $uniqueEmail && $person['email'] === null && $person['email_status'] === 'no_email_address'
        && !$store->one('SELECT id FROM marketing_contacts WHERE audience_id=? AND email=? FOR UPDATE', [$store->audienceId,$email])
        && !$store->one('SELECT email_hash FROM marketing_deleted_emails WHERE audience_id=? AND email_hash=? FOR SHARE', [$store->audienceId,hash('sha256',$email)])) {
        $values['email'] = $email;
        $values['email_status'] = 'non-subscribed';
        $changed[] = 'email';
        $review = false;
    }
    if ($changed) {
        $set = implode('=?,',array_keys($values)).'=?';
        $store->write("UPDATE marketing_contacts SET $set,version=version+1 WHERE audience_id=? AND id=?", [...array_values($values),$store->audienceId,$contactId]);
        $event = ['origin'=>'Subsplash','changed_fields'=>$changed];
        if (isset($values['email_status'])) $event['status'] = $values['email_status'];
        $store->event($contactId,'contact_updated',$event);
    }
    return $review;
}

/** Resolve stable identities before changing contact details, regardless of provider response order. */
function subsplashResolveProfiles(AudienceStore $store, string $run): array
{
    // Pending ACH alone can match an existing email for the dashboard. Only a
    // processed donation or an independent schedule can create or update a contact.
    $profiles = $store->all("SELECT p.*,
        EXISTS (SELECT 1 FROM marketing_subsplash_gifts g
            WHERE g.audience_id=p.audience_id AND g.run_key=p.run_key AND g.profile_id=p.remote_id AND g.amount>0 AND g.reason='') AS has_gift,
        EXISTS (SELECT 1 FROM marketing_giving_schedules r
            WHERE r.audience_id=p.audience_id AND r.run_key=p.run_key AND r.profile_id=p.remote_id) AS has_schedule
        FROM marketing_subsplash_profiles p WHERE p.audience_id=? AND p.run_key=? ORDER BY p.linked_at IS NULL DESC,p.id DESC FOR UPDATE", [$store->audienceId,$run]);
    $fields = $issues = $pending = $emailClaims = $review = [];
    // Process established links first. Release each encrypted row as we go.
    while ($profile = array_pop($profiles)) {
        $id = (int)$profile['id']; $reason = $profile['reason']; $contact = null;
        // A sync may have been staged by the previous release.
        if ($reason === SUBSPLASH_LEGACY_GDPR_REASON) $reason = SUBSPLASH_PROFILE_ISSUES['gdpr'];
        $data = $reason === '' ? json_decode(ApplicationKey::open($profile['profile_ciphertext']),true,16,JSON_THROW_ON_ERROR) : [];
        $publishContact = $profile['has_gift'] || $profile['has_schedule'];
        if (!empty($data['fill_only']) && !$profile['has_gift']) {
            $data = [];
            $reason = SUBSPLASH_PROFILE_ISSUES['gdpr'];
        }
        $email = $data['email'] ?? '';
        if ($profile['linked_at'] !== null) {
            if ($profile['contact_id'] !== null) $contact = $store->one('SELECT id,email FROM marketing_contacts WHERE audience_id=? AND id=? AND deleted_at IS NULL FOR UPDATE', [$store->audienceId,$profile['contact_id']]);
            if ($contact && $publishContact && $email !== '' && $contact['email'] !== $email) {
                $emailClaims[$email] = ($emailClaims[$email] ?? 0) + 1;
            }
        }
        $established = $contact !== null;
        if (!$established && $reason === '') {
            $hash = audienceDispatchEmailHash($email);
            $erased = $email !== '' && $store->one('SELECT email_hash FROM marketing_deleted_emails WHERE audience_id=? AND email_hash=?', [$store->audienceId,$hash]);
            // Only an existing Connection that confirmed this exact address after
            // deletion may reclaim gifts. Never create a replacement from sync.
            if ($email !== '' && ($profile['linked_at'] === null || $erased)) {
                $contact = $store->one('SELECT id,deleted_at FROM marketing_contacts WHERE audience_id=? AND email=? FOR UPDATE', [$store->audienceId,$email]);
            }
            if ($erased && (!$profile['has_gift'] || !$contact
                || audienceDeletedEmailSuppressed($store->db,$store->audienceId,(int)$contact['id'],$hash))) {
                $contact = null;
                $reason = SUBSPLASH_PROFILE_ISSUES['erased'];
            } elseif (($contact && $contact['deleted_at'] !== null) || (!$contact && $profile['linked_at'] !== null)) {
                $contact = null;
                $reason = SUBSPLASH_PROFILE_ISSUES['deleted'];
            } elseif (!$contact && isset($emailClaims[$email])) {
                // A changed email on another stable profile is not proof of a new identity.
                if ($publishContact) $emailClaims[$email]++;
                $reason = SUBSPLASH_PROFILE_ISSUES['conflict'];
            } elseif (!$contact && $publishContact) {
                try {
                    $contact = ['id'=>$store->savePerson(['email'=>$email,'first_name'=>$data['first_name'],'last_name'=>$data['last_name'],
                        'email_status'=>$email === '' ? 'no_email_address' : 'non-subscribed'],0,0,'Subsplash')];
                } catch (InvalidArgumentException) { $reason = SUBSPLASH_PROFILE_ISSUES['incomplete']; }
            }
        }
        $publish = $contact && $publishContact;
        if ($publish && !$established) {
            // Import Undo must not remove a newly linked donor, even one without posted gifts.
            $store->write('UPDATE marketing_contacts SET version=version+1 WHERE audience_id=? AND id=?', [$store->audienceId,$contact['id']]);
        }
        if ($contact && $reason === SUBSPLASH_PROFILE_ISSUES['gdpr']) {
            // Only an established link to a live Connection can reach this branch.
            // Keep its gift attribution, but never apply the redacted profile as a contact update.
            $reason = '';
        } elseif ($publish && $reason === '') {
            $contactId = (int)$contact['id'];
            if (isset($pending[$contactId]) && $pending[$contactId] !== $data) $review[$contactId] = 'shared';
            else $pending[$contactId] = $data;
        }
        // The next download reuses the profile row. Preserve only the local key
        // and a reason code alongside the published checkpoint for review.
        if ($reason !== '') $issues[$id] = array_search($reason,SUBSPLASH_PROFILE_ISSUES,true) ?: 'unknown';
        $store->write('UPDATE marketing_subsplash_profiles SET contact_id=?,linked_at=IF(?,COALESCE(linked_at,UTC_TIMESTAMP()),linked_at),reason=? WHERE id=?',
            [$contact['id'] ?? null,(int)$publish,$reason,$id]);
    }
    foreach ($pending as $contactId=>$data) {
        if (isset($review[$contactId])) continue;
        if (subsplashSyncContactDetails($store,$contactId,$data,$fields,($emailClaims[$data['email']] ?? 0) <= 1)) {
            $review[$contactId] = 'email';
        }
    }
    return [$issues,$review];
}

/** Complete the staged snapshot before resolving profiles; published history is untouched. */
function subsplashPrepareProfileDownload(AudienceStore $store, array $settings, int $fetched): void
{
    $stats = audienceJson((string)($settings['stats_json'] ?? '{}'));
    $active = $stats['active_run'] ?? ['mode'=>'full'];
    $stats['active_run'] = $active;
    if ($active['mode'] === 'incremental') {
        $baseline = $active['baseline'];
        $count = (int)$store->one('SELECT COUNT(*) n FROM marketing_subsplash_gifts WHERE audience_id=? AND run_key=?', [$store->audienceId,$baseline])['n'];
        if ($count !== (int)$stats['downloaded']) throw new SubsplashException('The previous sync snapshot is unavailable. A full refresh is required.');
        // A changed/refunded/deleted gift replaces the old row by remote ID. All
        // unchanged gifts remain available for the same atomic publication path.
        $store->write('INSERT INTO marketing_subsplash_gifts (audience_id,run_key,remote_id,profile_id,donated_at,amount,source_status,reason,gross_cents,fee_cents,frequency,designations,recurring_id,payment_method)
            SELECT old.audience_id,?,old.remote_id,old.profile_id,old.donated_at,old.amount,old.source_status,old.reason,old.gross_cents,old.fee_cents,old.frequency,old.designations,old.recurring_id,old.payment_method
            FROM marketing_subsplash_gifts old LEFT JOIN marketing_subsplash_gifts changed
                ON changed.audience_id=old.audience_id AND changed.remote_id=old.remote_id AND changed.run_key=?
            WHERE old.audience_id=? AND old.run_key=? AND changed.id IS NULL', [$settings['run_key'],$settings['run_key'],$store->audienceId,$baseline]);
    }
    $count = (int)$store->one('SELECT COUNT(*) n FROM marketing_subsplash_gifts WHERE audience_id=? AND run_key=?', [$store->audienceId,$settings['run_key']])['n'];
    if ($count > 100000) throw new SubsplashException('The Subsplash history exceeds the 100,000-record sync limit.');
    // Batched refreshes also pick up independent email, phone, address and profile
    // status changes, including donors whose gifts did not change this time.
    // Only carried-over gifts need resetting. This run's downloads may already
    // have encrypted Giving details waiting for their People lookup.
    $store->write("UPDATE marketing_subsplash_profiles p SET p.run_key=?,p.profile_ciphertext=NULL,p.reason=''
        WHERE p.audience_id=? AND p.run_key<>? AND EXISTS (SELECT 1 FROM marketing_subsplash_gifts g WHERE g.audience_id=p.audience_id AND g.profile_id=p.remote_id AND g.run_key=?)", [$settings['run_key'],$store->audienceId,$settings['run_key'],$settings['run_key']]);
    $stats['active_run']['fetched'] = $fetched;
    $store->write("UPDATE marketing_subsplash_state SET expected_total=?,phase='funds',page_number=1,stats_json=? WHERE audience_id=?", [$count,json_encode($stats,JSON_THROW_ON_ERROR),$store->audienceId]);
}

/** Called with settings/state locked. All financial replacement commits together. */
function subsplashPublish(AudienceStore $store, array $state): void
{
    subsplashRequireBackup($state);
    $run = $state['run_key'];
    $count = (int)$store->one('SELECT COUNT(*) n FROM marketing_subsplash_gifts WHERE audience_id=? AND run_key=?', [$store->audienceId,$run])['n'];
    if ($state['expected_total'] === null || $count !== (int)$state['expected_total']) throw new SubsplashException('The Subsplash download is incomplete. Existing history has been retained.');
    [$issues,$review] = subsplashResolveProfiles($store, $run);
    $eligible = "FROM marketing_subsplash_gifts g JOIN marketing_subsplash_profiles p ON p.audience_id=g.audience_id AND p.remote_id=g.profile_id AND p.run_key=g.run_key
        JOIN marketing_contacts c ON c.id=p.contact_id AND c.audience_id=p.audience_id AND c.deleted_at IS NULL
        WHERE g.audience_id=? AND g.run_key=? AND g.amount>0 AND g.reason='' AND p.reason=''";
    $posted = (int)$store->one('SELECT COUNT(*) n '.$eligible, [$store->audienceId,$run])['n'];
    $previousStats = audienceJson((string)($state['stats_json'] ?? '{}'));
    $checkpoint = $previousStats['checkpoint'] ?? [];
    // Only a refreshed donation with the same provider ID can establish a
    // different owner. Never transfer other gifts by association.
    $reconnected = 0;
    if ($state['managed'] && !empty($checkpoint['run'])) {
        $reconnected = (int)$store->one("SELECT COUNT(*) n $eligible
            AND EXISTS (SELECT 1 FROM marketing_subsplash_gifts old
                WHERE old.audience_id=g.audience_id AND old.run_key=? AND old.remote_id=g.remote_id
                AND old.amount>0 AND old.reason='' AND old.profile_id<>g.profile_id)",
            [$store->audienceId,$run,$checkpoint['run']])['n'];
    }
    $old = (int)$store->one('SELECT COUNT(*) n FROM marketing_donations d JOIN marketing_contacts c ON c.id=d.contact_id WHERE c.audience_id=?', [$store->audienceId])['n'];
    // An empty snapshot has no evidence of a refund, restriction or deletion.
    // Incremental runs already include unchanged gifts from the last snapshot.
    if ($state['managed'] && $old > 0 && $count === 0) {
        throw new SubsplashException('Subsplash returned an empty donation history. Existing giving history was retained. Check the organization and API permissions.');
    }
    if (!$state['managed'] && $old > 0 && $posted === 0) throw new SubsplashException('No donations could be assigned. Existing giving history was retained. Check the organization, donor emails, and API permissions.');
    // Match on provider identity and owner. Reassignments remove the old
    // link and insert the new one in this same publication transaction.
    $existing = "marketing_contacts c JOIN marketing_donations d ON d.contact_id=c.id
        LEFT JOIN marketing_subsplash_gifts g ON g.audience_id=c.audience_id AND g.run_key=? AND g.remote_id=d.subsplash_id AND g.amount>0 AND g.reason=''
        LEFT JOIN marketing_subsplash_profiles p ON p.audience_id=g.audience_id AND p.run_key=g.run_key AND p.remote_id=g.profile_id AND p.contact_id=c.id AND p.reason=''";
    $removed = "c.audience_id=? AND (c.deleted_at IS NOT NULL OR p.id IS NULL)";
    $store->write("UPDATE $existing SET c.version=c.version+1 WHERE $removed", [$run,$store->audienceId]);
    $store->write("DELETE d FROM $existing WHERE $removed", [$run,$store->audienceId]);
    $difference = "c.audience_id=? AND p.id IS NOT NULL AND (d.amount<>g.amount OR d.donated_at<>g.donated_at
        OR NOT (d.gross_cents<=>g.gross_cents AND d.fee_cents<=>g.fee_cents AND d.frequency<=>g.frequency AND d.designations<=>g.designations
            AND d.recurring_id<=>g.recurring_id AND d.payment_method<=>g.payment_method))";
    $updated = $store->one("SELECT COUNT(*) n FROM $existing WHERE $difference", [$run,$store->audienceId]);
    $store->write("UPDATE $existing SET c.version=c.version+1, d.version=d.version+1,
            d.amount=g.amount, d.donated_at=g.donated_at,d.gross_cents=g.gross_cents,d.fee_cents=g.fee_cents,
            d.frequency=g.frequency,d.designations=g.designations,d.recurring_id=g.recurring_id,d.payment_method=g.payment_method WHERE $difference", [$run,$store->audienceId]);
    $new = $eligible." AND NOT EXISTS (SELECT 1 FROM marketing_donations d WHERE d.contact_id=c.id AND d.subsplash_id=g.remote_id)";
    $store->write("UPDATE marketing_contacts target JOIN (SELECT DISTINCT c.id $new) added ON added.id=target.id
        SET target.version=target.version+1", [$store->audienceId,$run]);
    $store->write("INSERT INTO marketing_donations (contact_id,donated_at,amount,source,actor_label,subsplash_id,gross_cents,fee_cents,frequency,designations,recurring_id,payment_method)
        SELECT c.id,g.donated_at,g.amount,'Subsplash','Subsplash Sync',g.remote_id,g.gross_cents,g.fee_cents,g.frequency,g.designations,g.recurring_id,g.payment_method $new", [$store->audienceId,$run]);
    $added = $store->db->affected_rows;
    $unassigned = (int)$store->one("SELECT COUNT(*) n FROM marketing_subsplash_gifts g LEFT JOIN marketing_subsplash_profiles p ON p.audience_id=g.audience_id AND p.remote_id=g.profile_id AND p.run_key=g.run_key
        WHERE g.audience_id=? AND g.run_key=? AND (g.reason<>'' OR (g.amount>0 AND (p.contact_id IS NULL OR p.reason<>'')))", [$store->audienceId,$run])['n'];
    $active = $previousStats['active_run'] ?? ['mode'=>'full','fetched'=>$count];
    $refreshed = $store->one('SELECT COUNT(*) n FROM marketing_subsplash_profiles WHERE audience_id=? AND run_key=?', [$store->audienceId,$run]);
    $after=null;
    if ($state['managed'] && !empty($checkpoint['run']) && !empty($checkpoint['watermark'])) {
        $after=$store->one("SELECT MIN(JSON_UNQUOTE(JSON_EXTRACT(cursor_json,'$.giving_after.at'))) since_at
            FROM marketing_flows WHERE audience_id=? AND state='running' AND deleted_at IS NULL",[$store->audienceId])['since_at'];
    }
    // A pending payment becomes a new gift when processed. A pending transfer
    // already counted, so its later Paid status must not trigger a second event.
    if ($added && $after) {
        $store->write("INSERT INTO marketing_contact_events(contact_id,actor_label,actor_type,event_type,details_json)
            SELECT d.contact_id,'Subsplash Sync','system','donation_added',JSON_OBJECT('donation_id',d.id)
            FROM marketing_donations d JOIN marketing_contacts c ON c.id=d.contact_id
            WHERE c.audience_id=? AND d.source='Subsplash' AND d.created_at>=? AND d.donated_at>? AND d.donated_at<=UTC_TIMESTAMP(6)
            AND NOT EXISTS (SELECT 1 FROM marketing_subsplash_gifts old WHERE old.audience_id=c.audience_id AND old.run_key=?
                AND old.remote_id=d.subsplash_id AND old.source_status<>'pending')
            ORDER BY d.donated_at,d.id",[$store->audienceId,$state['started_at'],$after,$checkpoint['run']]);
    }
    subsplashPublishGiving($store,$run,$active,$state['started_at'],$after);
    // The checkpoint advances only in the same transaction as published history.
    $stats = json_encode(['downloaded'=>$count,'included'=>$posted,'excluded'=>$count-$posted,'needs_attention'=>$unassigned,
        'unmatched_profiles'=>$issues,'contact_review'=>$review,'reconnected'=>$reconnected,
        'added'=>$added,'updated'=>(int)$updated['n'],'profiles'=>(int)$refreshed['n'],
        'funds'=>$active['funds'] ?? false,'schedules'=>$active['schedules'] ?? false,
        'mode'=>$active['mode'],'fetched'=>$active['fetched'],
        'checkpoint'=>['version'=>$active['version']??null,'run'=>$run,'watermark'=>$state['started_at'],
            'full_at'=>$active['mode']==='full'?$state['started_at']:$active['full_at']]], JSON_THROW_ON_ERROR);
    $store->write("UPDATE marketing_subsplash_state SET managed=1,phase='idle',last_success_at=UTC_TIMESTAMP(),last_error='',failures=0,stats_json=?,
        next_run_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL (SELECT interval_minutes FROM marketing_subsplash_settings WHERE audience_id=?) MINUTE) WHERE audience_id=?", [$stats,$store->audienceId,$store->audienceId]);
    $store->write('DELETE FROM marketing_subsplash_gifts WHERE audience_id=? AND run_key<>?', [$store->audienceId,$run]);
}
