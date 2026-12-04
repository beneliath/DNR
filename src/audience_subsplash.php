<?php
declare(strict_types=1);
require_once __DIR__.'/audience_subsplash_client.php';
use Dnr\Security\ApplicationKey;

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
        if ($backup !== null) $state['backup_json'] = json_encode($backup, JSON_THROW_ON_ERROR);
        if ($enabled && !$state['managed']) {
            if (($input['replace_history'] ?? '') !== '1') throw new InvalidArgumentException('Confirm replacement of existing MessageMonkey donation history.');
            subsplashRequireBackup($state);
        }
        $store->write('UPDATE marketing_subsplash_settings SET org_key=?,client_id=?,credential_ciphertext=?,enabled=?,interval_minutes=?,version=version+1 WHERE audience_id=?',
            [$org,$client,$cipher,(int)$enabled,$interval,$store->audienceId]);
        $store->write("UPDATE marketing_subsplash_state SET phase='idle',run_key=NULL,last_test_at=NULL,next_run_at=IF(?=1,UTC_TIMESTAMP(),NULL),last_error='',failures=0,backup_json=? WHERE audience_id=?",
            [(int)$enabled,$state['backup_json'],$store->audienceId]);
    });
}

function subsplashQueue(AudienceStore $store, bool $test): void
{
    $store->transaction(function () use ($store, $test): void {
        $settings = $store->one('SELECT * FROM marketing_subsplash_settings WHERE audience_id=? FOR UPDATE', [$store->audienceId]);
        $state = $store->one('SELECT * FROM marketing_subsplash_state WHERE audience_id=? FOR UPDATE', [$store->audienceId]);
        if (!$settings || !$settings['credential_ciphertext']) throw new InvalidArgumentException('Save the credentials first.');
        if (!$test && !$settings['enabled']) throw new InvalidArgumentException('Enable scheduled sync before choosing Sync Now.');
        if (!$test) subsplashRequireBackup($state);
        // Invalidates an in-flight response as well as making the request immediately due.
        $store->write('UPDATE marketing_subsplash_settings SET version=version+1 WHERE audience_id=?', [$store->audienceId]);
        $store->write("UPDATE marketing_subsplash_state SET phase=?,run_key=NULL,next_run_at=UTC_TIMESTAMP(),last_error='',failures=0 WHERE audience_id=?",
            [$test ? 'test' : 'idle',$store->audienceId]);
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

/** Resolve stable donor identities without updating existing contact fields or consent. */
function subsplashResolveProfiles(AudienceStore $store, string $run): void
{
    $profiles = $store->all('SELECT * FROM marketing_subsplash_profiles WHERE audience_id=? AND run_key=? ORDER BY id FOR UPDATE', [$store->audienceId,$run]);
    foreach ($profiles as $profile) {
        $id = (int)$profile['id']; $reason = $profile['reason']; $contact = null;
        if ($profile['linked_at'] !== null) {
            if ($profile['contact_id'] !== null) $contact = $store->one('SELECT id FROM marketing_contacts WHERE audience_id=? AND id=? AND deleted_at IS NULL FOR UPDATE', [$store->audienceId,$profile['contact_id']]);
            if (!$contact) $reason = 'This connection was deleted; automatic recreation is blocked.';
        } elseif ($reason === '') {
            $data = json_decode(ApplicationKey::open($profile['profile_ciphertext']), true, 16, JSON_THROW_ON_ERROR);
            $email = $data['email'];
            if ($store->one('SELECT email_hash FROM marketing_deleted_emails WHERE audience_id=? AND email_hash=?', [$store->audienceId,hash('sha256',$email)])) {
                $reason = 'This email was permanently deleted; automatic recreation is blocked.';
            } else {
                $contact = $store->one('SELECT id,deleted_at FROM marketing_contacts WHERE audience_id=? AND email=? FOR UPDATE', [$store->audienceId,$email]);
                if ($contact && $contact['deleted_at'] !== null) { $contact = null; $reason = 'This connection was deleted; automatic recreation is blocked.'; }
                if (!$contact && $reason === '') {
                    try {
                        $contact = ['id'=>$store->savePerson(['email'=>$email,'first_name'=>$data['first_name'],'last_name'=>$data['last_name'],'email_status'=>'non-subscribed'],0,0,'Subsplash')];
                    } catch (InvalidArgumentException) { $reason = 'The donor could not be added. Check required audience fields or deleted-email restrictions.'; }
                }
            }
        }
        $store->write('UPDATE marketing_subsplash_profiles SET contact_id=?,linked_at=IF(? IS NOT NULL,COALESCE(linked_at,UTC_TIMESTAMP()),linked_at),reason=? WHERE id=?',
            [$contact['id'] ?? null,$contact['id'] ?? null,$reason,$id]);
    }
}

/** Called with settings/state locked. All financial replacement commits together. */
function subsplashPublish(AudienceStore $store, array $state): void
{
    subsplashRequireBackup($state);
    $run = $state['run_key'];
    $count = (int)$store->one('SELECT COUNT(*) n FROM marketing_subsplash_gifts WHERE audience_id=? AND run_key=?', [$store->audienceId,$run])['n'];
    if ($state['expected_total'] === null || $count !== (int)$state['expected_total']) throw new SubsplashException('The Subsplash download is incomplete. Existing history has been retained.');
    subsplashResolveProfiles($store, $run);
    $eligible = "FROM marketing_subsplash_gifts g JOIN marketing_subsplash_profiles p ON p.audience_id=g.audience_id AND p.remote_id=g.profile_id AND p.run_key=g.run_key
        JOIN marketing_contacts c ON c.id=p.contact_id AND c.audience_id=p.audience_id AND c.deleted_at IS NULL
        WHERE g.audience_id=? AND g.run_key=? AND g.amount>0 AND g.reason='' AND p.reason=''";
    $posted = (int)$store->one('SELECT COUNT(*) n '.$eligible, [$store->audienceId,$run])['n'];
    $old = (int)$store->one('SELECT COUNT(*) n FROM marketing_donations d JOIN marketing_contacts c ON c.id=d.contact_id WHERE c.audience_id=?', [$store->audienceId])['n'];
    if (!$state['managed'] && $old > 0 && $posted === 0) throw new SubsplashException('No donations could be assigned. Existing giving history was retained. Check the organization, donor emails, and API permissions.');
    // A version change also protects an old import Undo from deleting an API-linked connection.
    $store->write('UPDATE marketing_contacts c SET version=version+1 WHERE c.audience_id=? AND (EXISTS (SELECT 1 FROM marketing_donations d WHERE d.contact_id=c.id)
        OR EXISTS (SELECT 1 FROM marketing_subsplash_profiles p WHERE p.audience_id=c.audience_id AND p.contact_id=c.id AND p.run_key=?))', [$store->audienceId,$run]);
    $store->write('DELETE d FROM marketing_donations d JOIN marketing_contacts c ON c.id=d.contact_id WHERE c.audience_id=?', [$store->audienceId]);
    $store->write("INSERT INTO marketing_donations (contact_id,donated_at,amount,source,actor_label,subsplash_id)
        SELECT c.id,g.donated_at,g.amount,'Subsplash','Subsplash Sync',g.remote_id ".$eligible, [$store->audienceId,$run]);
    $unassigned = (int)$store->one("SELECT COUNT(*) n FROM marketing_subsplash_gifts g LEFT JOIN marketing_subsplash_profiles p ON p.audience_id=g.audience_id AND p.remote_id=g.profile_id AND p.run_key=g.run_key
        WHERE g.audience_id=? AND g.run_key=? AND (g.reason<>'' OR (g.amount>0 AND (p.contact_id IS NULL OR p.reason<>'')))", [$store->audienceId,$run])['n'];
    $stats = json_encode(['downloaded'=>$count,'included'=>$posted,'excluded'=>$count-$posted,'needs_attention'=>$unassigned], JSON_THROW_ON_ERROR);
    $store->write("UPDATE marketing_subsplash_state SET managed=1,phase='idle',last_success_at=UTC_TIMESTAMP(),last_error='',failures=0,stats_json=?,
        next_run_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL (SELECT interval_minutes FROM marketing_subsplash_settings WHERE audience_id=?) MINUTE) WHERE audience_id=?", [$stats,$store->audienceId,$store->audienceId]);
    $store->write('DELETE FROM marketing_subsplash_gifts WHERE audience_id=? AND run_key<>?', [$store->audienceId,$run]);
}
