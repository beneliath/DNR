<?php
declare(strict_types=1);
require_once __DIR__.'/audience_store.php';
require_once __DIR__.'/audience_subsplash.php';
use Dnr\Security\ApplicationKey;

/** Never choose between conflicting donors by gift order, including across pages. */
function subsplashCombineIdentities(array $a, array $b): array
{
    if (!$a || !$b) return $a ?: $b;
    if (isset($a['conflict']) || isset($b['conflict']) || $a['email'] !== $b['email']) return ['conflict'=>true];
    foreach (['first_name','last_name'] as $key) {
        if ($a[$key]==='') $a[$key]=$b[$key];
        elseif ($b[$key]!=='' && mb_strtolower($a[$key])!==mb_strtolower($b[$key])) return ['conflict'=>true];
    }
    return $a;
}

/** Keep only the encrypted identity needed to complete this run's People lookup. */
function subsplashStageGiftProfiles(AudienceStore $store, string $run, array $donors): void
{
    if (!$donors) return;
    $ids = array_keys($donors);
    $marks = implode(',',array_fill(0,count($ids),'?'));
    $previous = $store->all("SELECT remote_id,profile_ciphertext FROM marketing_subsplash_profiles
        WHERE audience_id=? AND run_key=? AND reason=? AND remote_id IN ($marks) FOR UPDATE",
        [$store->audienceId,$run,SUBSPLASH_AWAITING_PEOPLE,...$ids]);
    foreach ($previous as $row) {
        $id = $row['remote_id'];
        $prior = json_decode(ApplicationKey::open($row['profile_ciphertext']),true,16,JSON_THROW_ON_ERROR);
        $donors[$id] = subsplashCombineIdentities($prior,$donors[$id]);
    }
    foreach ($donors as $id=>$data) {
        $ciphertext = $data ? ApplicationKey::seal(json_encode($data,JSON_THROW_ON_ERROR)) : null;
        $store->write('INSERT INTO marketing_subsplash_profiles (audience_id,remote_id,run_key,profile_ciphertext,reason)
            VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE profile_ciphertext=VALUES(profile_ciphertext),reason=VALUES(reason),run_key=VALUES(run_key)',
            [$store->audienceId,$id,$run,$ciphertext,$data ? SUBSPLASH_AWAITING_PEOPLE : '']);
    }
}

/** Giving can identify a donor even when the People status is gdpr. */
function subsplashResolveIdentity(array $row, array $gift): array
{
    $status = $row['status'];
    if ($status==='merged') return [[],SUBSPLASH_PROFILE_ISSUES['merged']];
    if (!in_array($status,['active','archived','gdpr'],true)) return [[],SUBSPLASH_PROFILE_ISSUES['restricted']];
    $data = $status==='gdpr' ? subsplashDonorIdentity($row) : subsplashProfileData($row);
    if ($gift && !isset($gift['conflict']) && ($data['email']==='' || $data['email']===$gift['email'])) {
        foreach ($gift as $key=>$value) if ($data[$key]==='') $data[$key]=$value;
    }
    if ($status==='gdpr') {
        // Only donor identity is relevant here. Never replace saved details with redacted data.
        if ($data['email']==='' || ($data['first_name']==='' && $data['last_name']==='')
            || isset(subsplashCombineIdentities($data,$gift)['conflict'])) {
            return [[],SUBSPLASH_PROFILE_ISSUES['gdpr']];
        }
        return [$data+['fill_only'=>true],''];
    }
    return [$data,''];
}

/** One bounded request per tick; no transaction spans an HTTP request. */
function processSubsplashSync(mysqli $db, mixed $transport = null): int
{
    if (!accountSecurityAccessAllowed() || !subsplashInstalled($db) || !audienceGivingAnalyticsInstalled($db)
        || !audienceGivingPaymentMethodsInstalled($db)) return 0;
    if ((int)$db->query("SELECT GET_LOCK('marketing_subsplash_sync',0)")->fetch_row()[0] !== 1) return 0;
    $settings = null; $store = null;
    try {
        $settings = $db->query("SELECT s.*,p.phase,p.failures,p.run_key,p.page_number,p.expected_total,p.first_total,p.started_at,p.managed,p.backup_json,p.stats_json
            FROM marketing_subsplash_settings s JOIN marketing_subsplash_state p USING (audience_id)
            WHERE (s.enabled=1 OR p.phase='test') AND p.next_run_at<=UTC_TIMESTAMP() ORDER BY p.next_run_at LIMIT 1")->fetch_assoc();
        if (!$settings) return 0;
        $store = new AudienceStore($db, (int)$settings['audience_id'], 0, 'Subsplash Sync');
        if ($settings['phase'] !== 'test') subsplashRequireBackup($settings);
        if ($settings['phase'] === 'idle') {
            $store->transaction(function () use ($store, &$settings): void {
                $state = subsplashCurrentRun($store,$settings);
                if (!$state) return;
                subsplashBeginDownload($store,$settings,$state);
            });
            if ($settings['phase'] === 'idle') return 0;
        }
        if ($settings['phase'] === 'publish') {
            $store->transaction(function () use ($store,$settings): void {
                $state = subsplashCurrentRun($store,$settings);
                if (!$state) return;
                // A People merge need not update the donation timestamps. Re-read
                // both gift partitions once before publishing a newly seen merge.
                // Only Giving can confirm the surviving owner of each gift.
                $stats = audienceJson($state['stats_json'] ?? '{}');
                if (($stats['active_run']['mode'] ?? '') === 'incremental') {
                    $merged = $store->all("SELECT p.id FROM marketing_subsplash_profiles p
                        WHERE p.audience_id=? AND p.run_key=? AND p.reason=?
                        AND EXISTS (SELECT 1 FROM marketing_subsplash_gifts g WHERE g.audience_id=p.audience_id
                            AND g.run_key=p.run_key AND g.profile_id=p.remote_id AND g.amount>0 AND g.reason='')",
                        [$store->audienceId,$state['run_key'],SUBSPLASH_PROFILE_ISSUES['merged']]);
                    foreach ($merged as $profile) {
                        if (($stats['unmatched_profiles'][$profile['id']] ?? null) !== 'merged') {
                            subsplashBeginDownload($store,$settings,$state,true);
                            return;
                        }
                    }
                }
                subsplashPublish($store,$state);
            });
            return 1;
        }
        $credentials = json_decode(ApplicationKey::open($settings['credential_ciphertext']),true,16,JSON_THROW_ON_ERROR);
        $retrying = (int)$settings['failures'] > 0;
        $client = new SubsplashClient($settings['client_id'],$credentials,$transport,
            static function (string $resource,int $status,int $duration,bool $retry) use ($store,&$retrying): void {
                $store->write('INSERT INTO marketing_subsplash_requests (audience_id,requested_at,resource,status_code,duration_ms,retry) VALUES (?,UTC_TIMESTAMP(),?,?,?,?)',
                    [$store->audienceId,$resource,$status,$duration,(int)($retry || $retrying)]);
                $retrying = false;
                $store->write('DELETE FROM marketing_subsplash_requests WHERE audience_id=? AND requested_at<UTC_TIMESTAMP()-INTERVAL 30 DAY LIMIT 500',[$store->audienceId]);
            });
        $profiles = null; $testProfile = false;
        $query = ['filter[org_key]'=>$settings['org_key'],'page[size]'=>100,'page[number]'=>1];
        $path = '/donations/v1/donations';
        if (in_array($settings['phase'],['funds','schedules'],true)) {
            subsplashReadDetails($store,$settings,$client,$query);
            return 1;
        }
        if ($settings['phase'] === 'profiles') {
            $profiles = $store->all("SELECT p.* FROM marketing_subsplash_profiles p WHERE p.audience_id=? AND p.run_key=?
                AND ((p.profile_ciphertext IS NULL AND p.reason='') OR p.reason=?) ORDER BY p.id LIMIT 100",
                [$store->audienceId,$settings['run_key'],SUBSPLASH_AWAITING_PEOPLE]);
            if (!$profiles) {
                $store->transaction(function () use ($store,$settings): void {
                    if (subsplashCurrentRun($store,$settings)) $store->write("UPDATE marketing_subsplash_state SET phase='publish' WHERE audience_id=?", [$store->audienceId]);
                });
                return 1;
            }
            $path = '/people/v1/profiles'; $query['filter[id]'] = implode(',',array_column($profiles,'remote_id')); $query['filter[status]'] = '*'; $query['include'] = 'address';
        } elseif ($settings['phase'] === 'test') {
            // Check both Giving and People read access before reporting success.
            $testProfile = !empty($settings['run_key']);
            $path = $testProfile ? '/people/v1/profiles' : $path;
            $query['page[size]'] = 1;
        } else {
            $activeRun = audienceJson((string)($settings['stats_json'] ?? '{}'))['active_run'] ?? ['mode'=>'full'];
            // The specification defines hidden as a boolean. Fetch both partitions
            // explicitly instead of relying on its ambiguous comma-list example.
            $query += ['sort'=>'id','include'=>'profile,refunds','filter[hidden]'=>$settings['phase']==='hidden'?'true':'false'];
            if ($activeRun['mode'] === 'incremental') {
                $query['filter[updated_at.min]'] = str_replace(' ','T',$activeRun['since']).'Z';
                $query['filter[updated_at.max]'] = str_replace(' ','T',$settings['started_at']).'Z';
            } else $query['filter[auth_date.max]'] = str_replace(' ','T',$settings['started_at']).'Z';
            $query['page[number]'] = (int)$settings['page_number'];
        }
        $response = $client->get($path,$query);
        [$rows,$total] = subsplashCollection($response,$path === '/people/v1/profiles' ? 'profiles' : 'donations');
        $store->transaction(function () use ($store,$settings,$rows,$total,$client,$profiles,$testProfile): void {
            if (!subsplashCurrentRun($store,$settings)) return;
            $store->write('UPDATE marketing_subsplash_settings SET credential_ciphertext=? WHERE audience_id=?', [ApplicationKey::seal(json_encode($client->credentials,JSON_THROW_ON_ERROR)),$store->audienceId]);
            if ($settings['phase'] === 'test') {
                foreach ($rows as $row) if (($row['org_key'] ?? null) !== $settings['org_key']) throw new SubsplashException('Subsplash returned data for a different organization.');
                $store->write($testProfile
                    ? "UPDATE marketing_subsplash_state SET phase='idle',run_key=NULL,last_test_at=UTC_TIMESTAMP(),last_error='',failures=0,next_run_at=IF(?=1,UTC_TIMESTAMP(),NULL) WHERE audience_id=?"
                    : "UPDATE marketing_subsplash_state SET run_key=?,last_error='',failures=0 WHERE audience_id=?",
                    [$testProfile ? (int)$settings['enabled'] : bin2hex(random_bytes(16)), $store->audienceId]);
                return;
            }
            if ($profiles !== null) {
                if ($total !== count($rows) || $total > count($profiles)) throw new SubsplashException('Subsplash returned an incomplete donor profile batch.');
                $requested = array_fill_keys(array_column($profiles,'remote_id'), true); $byId = [];
                foreach ($rows as $row) {
                    $remoteId = subsplashUuid($row['id'] ?? null);
                    if (!isset($requested[$remoteId]) || isset($byId[$remoteId]) || ($row['org_key'] ?? null) !== $settings['org_key']) throw new SubsplashException('Subsplash returned an unexpected donor profile.');
                    if (!is_string($row['status'] ?? null) || trim($row['status'])==='') {
                        throw new SubsplashException('Subsplash omitted a donor status. Giving history was retained. Retry the sync or check People access.');
                    }
                    $byId[$remoteId] = $row;
                }
                // A self-consistent response can still omit donors. Retry from the
                // published checkpoint instead of treating absence as a removal.
                $missing = count(array_diff_key($requested, $byId));
                if ($missing) {
                    throw new SubsplashException("Subsplash omitted {$missing} of ".count($profiles)." requested donor profiles. Giving history was retained. Retry the sync or check People access.");
                }
                foreach ($profiles as $profile) {
                    $row = $byId[$profile['remote_id']];
                    $identity = $profile['reason'] === SUBSPLASH_AWAITING_PEOPLE
                        ? json_decode(ApplicationKey::open($profile['profile_ciphertext']),true,16,JSON_THROW_ON_ERROR) : [];
                    [$data,$reason] = subsplashResolveIdentity($row,$identity);
                    $store->write('UPDATE marketing_subsplash_profiles SET profile_ciphertext=?,reason=? WHERE id=?', [ApplicationKey::seal(json_encode($data,JSON_THROW_ON_ERROR)),$reason,$profile['id']]);
                }
            } else {
                if ($total + (int)$settings['first_total'] > 100000) throw new SubsplashException('The Subsplash download exceeds the 100,000-record sync limit. Existing history is unchanged.');
                if ($settings['expected_total'] !== null && $total !== (int)$settings['expected_total']) throw new SubsplashException('Subsplash changed during the download. A fresh download will retry; existing history is unchanged.');
                $donors = [];
                foreach ($rows as $row) {
                    $gift = subsplashGift($row,$settings['org_key']);
                    if ($store->one('SELECT id FROM marketing_subsplash_gifts WHERE audience_id=? AND run_key=? AND remote_id=?', [$store->audienceId,$settings['run_key'],$gift['id']])) throw new SubsplashException('Subsplash returned a repeated page. Existing history is unchanged.');
                    $store->write('INSERT INTO marketing_subsplash_gifts (audience_id,run_key,remote_id,profile_id,donated_at,amount,source_status,reason,gross_cents,fee_cents,frequency,designations,recurring_id,payment_method) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
                        [$store->audienceId,$settings['run_key'],$gift['id'],$gift['profile_id'],$gift['donated_at'],$gift['amount'],$gift['status'],$gift['reason'],$gift['gross_cents']??null,$gift['fee_cents']??null,$gift['frequency']??null,$gift['designations']??null,$gift['recurring_id']??null,$gift['payment_method']??null]);
                    if ($gift['profile_id'] !== null) {
                        $id = $gift['profile_id'];
                        $donors[$id] ??= [];
                        $owner = $row['_embedded']['profile'];
                        if ($gift['amount']===null || !in_array($owner['status']??'active',['active','archived','gdpr'],true)) continue;
                        $identity = subsplashDonorIdentity($owner);
                        if ($identity['email']!=='') $donors[$id] = subsplashCombineIdentities($donors[$id],$identity);
                    }
                }
                subsplashStageGiftProfiles($store,$settings['run_key'],$donors);
                $seen = (int)$store->one('SELECT COUNT(*) n FROM marketing_subsplash_gifts WHERE audience_id=? AND run_key=?', [$store->audienceId,$settings['run_key']])['n'] - (int)$settings['first_total'];
                if ($seen > $total || (!$rows && $seen < $total) || (count($rows)<100 && $seen<$total)) throw new SubsplashException('Subsplash returned an incomplete page. Existing history is unchanged.');
                if ($seen===$total && $settings['phase']==='donations') {
                    $store->write("UPDATE marketing_subsplash_state SET first_total=?,expected_total=NULL,page_number=1,phase='hidden' WHERE audience_id=?", [$total,$store->audienceId]);
                } elseif ($seen===$total) {
                    subsplashPrepareProfileDownload($store,$settings,$total+(int)$settings['first_total']);
                } else {
                    $store->write('UPDATE marketing_subsplash_state SET expected_total=?,page_number=page_number+1,phase=? WHERE audience_id=?',
                        [$total,$settings['phase'],$store->audienceId]);
                }
            }
            $store->write("UPDATE marketing_subsplash_state SET last_error='',failures=0 WHERE audience_id=?", [$store->audienceId]);
        });
        return 1;
    } catch (Throwable $error) {
        if ($store === null || $settings === null) throw $error;
        if ($store !== null && $settings !== null) {
            // Do not propagate response bodies, credential values, donor data or SQL to logs/UI.
            $message = $error instanceof SubsplashException || $error instanceof InvalidArgumentException ? $error->getMessage() : 'Subsplash sync could not finish. Existing giving history was retained. Check the account configuration and retry.';
            $delay = $error instanceof SubsplashException ? $error->retryAfter : 300;
            $store->transaction(function () use ($store,$settings,$message,$delay): void {
                if (subsplashCurrentRun($store,$settings)) $store->write("UPDATE marketing_subsplash_state SET phase=IF(phase='test','test','idle'),run_key=NULL,last_error=?,failures=failures+1,next_run_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL ? SECOND) WHERE audience_id=?", [$message,$delay,$store->audienceId]);
            });
        }
        return 0;
    } finally { $db->query("DO RELEASE_LOCK('marketing_subsplash_sync')"); }
}

/** Start or replace a staged download with settings and state locked. */
function subsplashBeginDownload(AudienceStore $store, array &$settings, array $state, bool $forceFull = false): void
{
    $stats = audienceJson((string)($state['stats_json'] ?? '{}'));
    $checkpoint = $stats['checkpoint'] ?? [];
    // Re-fetch older snapshots at the next authorized sync, without starting a paused schedule.
    $incremental = !$forceFull && $state['managed'] && ($checkpoint['version'] ?? null) === SUBSPLASH_SNAPSHOT_VERSION
        && preg_match('/^[a-f0-9]{32}$/D', (string)($checkpoint['run'] ?? ''))
        && isset($checkpoint['watermark'],$checkpoint['full_at'])
        && strtotime($checkpoint['watermark'].' UTC') !== false
        && strtotime($checkpoint['watermark'].' UTC') <= time()-60
        && strtotime($checkpoint['full_at'].' UTC') <= time()-60
        && strtotime($checkpoint['full_at'].' UTC') > time()-86400;
    if ($incremental) {
        $baseline = $store->one('SELECT COUNT(*) n,COUNT(IF(amount>0 AND gross_cents IS NULL,1,NULL)) legacy
            FROM marketing_subsplash_gifts WHERE audience_id=? AND run_key=?', [$store->audienceId,$checkpoint['run']]);
        $incremental = !(int)$baseline['legacy'] && (int)$baseline['n'] === (int)($stats['downloaded'] ?? -1);
    }
    // Stamp the download at its start so a run spanning an upgrade cannot skip the backfill.
    $stats['active_run'] = ['version'=>SUBSPLASH_SNAPSHOT_VERSION,'mode'=>$incremental?'incremental':'full','baseline'=>$incremental?$checkpoint['run']:null,
        'since'=>$incremental?gmdate('Y-m-d H:i:s',strtotime($checkpoint['watermark'].' UTC')-120):null,
        'full_at'=>$incremental?$checkpoint['full_at']:null];
    $settings['stats_json'] = json_encode($stats,JSON_THROW_ON_ERROR);
    $settings['run_key'] = bin2hex(random_bytes(16)); $settings['phase'] = 'donations';
    $settings['page_number'] = 1; $settings['expected_total'] = null; $settings['first_total'] = 0;
    $settings['started_at'] = gmdate('Y-m-d H:i:s', time()-60);
    $store->write("UPDATE marketing_subsplash_state SET phase='donations',run_key=?,page_number=1,expected_total=NULL,first_total=0,started_at=?,stats_json=? WHERE audience_id=?", [$settings['run_key'],$settings['started_at'],$settings['stats_json'],$store->audienceId]);
    foreach (['funds','schedules'] as $kind) $store->write("DELETE FROM marketing_giving_$kind WHERE audience_id=? AND published=0",[$store->audienceId]);
    // Keep the last published snapshot until the replacement commits.
    $store->write('DELETE FROM marketing_subsplash_gifts WHERE audience_id=? AND (? IS NULL OR run_key<>?)', [$store->audienceId,$checkpoint['run']??null,$checkpoint['run']??null]);
}

/** Settings edits invalidate old worker responses without holding row locks during HTTP. */
function subsplashCurrentRun(AudienceStore $store, array $expected): ?array
{
    $settings = $store->one('SELECT version FROM marketing_subsplash_settings WHERE audience_id=? FOR UPDATE', [$store->audienceId]);
    $state = $store->one('SELECT * FROM marketing_subsplash_state WHERE audience_id=? FOR UPDATE', [$store->audienceId]);
    return $settings && (int)$settings['version']===(int)$expected['version'] && $state['run_key']===$expected['run_key'] && $state['phase']===$expected['phase'] ? $state : null;
}
