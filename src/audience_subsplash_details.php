<?php
declare(strict_types=1);

use Dnr\Security\ApplicationKey;

const SUBSPLASH_SCHEDULE_STATUSES = ['active','paused','canceled','failed'];

function audienceGivingAnalyticsInstalled(mysqli $db): bool
{
    return (int)$db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()
        AND table_name IN ('marketing_giving_schedules','marketing_giving_funds','marketing_subsplash_requests')")->fetch_row()[0] === 3;
}

function audienceGivingPaymentMethodsInstalled(mysqli $db): bool
{
    return (int)$db->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE()
        AND table_name IN ('marketing_donations','marketing_subsplash_gifts') AND column_name='payment_method'")->fetch_row()[0] === 2;
}

function subsplashScheduleDate(mixed $date): ?string
{
    if (!$date) return null;
    if (!is_string($date) || !preg_match('/(?:Z|[+-]\d{2}:?\d{2})$/D',$date)) throw new SubsplashException('Invalid recurring date.');
    try { return substr(audienceDonationTimestamp($date,'','UTC'),0,19); }
    catch (InvalidArgumentException) { throw new SubsplashException('Invalid recurring date.'); }
}

/** Designation Money is explicitly denominated in cents. The top-level amount is described as decimal but typed integer. */
function subsplashSchedule(array $row, string $status): array
{
    if (($row['status'] ?? null) !== $status || !in_array($status,SUBSPLASH_SCHEDULE_STATUSES,true)) throw new SubsplashException('Unexpected recurring status.');
    $profile = $row['_embedded']['profile']['id'] ?? null;
    $parts = subsplashDesignations($row);
    $amount = $parts === null ? null : array_sum(json_decode($parts,true,8,JSON_THROW_ON_ERROR));
    if ($amount === null && preg_match('/^(\d{1,10})\.(\d{2})$/D',(string)($row['amount'] ?? ''),$match)) {
        $amount = (int)$match[1]*100 + (int)$match[2];
    }
    if (($row['currency'] ?? 'USD') !== 'USD' || $amount > 999999999999) $amount = null;
    return [subsplashUuid($row['id'] ?? null),$profile === null ? null : subsplashUuid($profile),$status,
        $amount,mb_substr((string)($row['recurrence_rule'] ?? ''),0,150),
        subsplashScheduleDate($row['created_at'] ?? null),subsplashScheduleDate($row['next_process_at'] ?? null),$parts];
}

/** Read each status explicitly. The unfiltered API omits canceled schedules. */
function subsplashReadDetails(AudienceStore $store, array $settings, SubsplashClient $client, array $query): void
{
    $stats = audienceJson($settings['stats_json']);
    $active = &$stats['active_run'];
    $phase = $settings['phase'];
    $funds = $phase === 'funds';
    $page = (int)$settings['page_number'];
    $index = $active['status_index'] ?? 0;
    $status = SUBSPLASH_SCHEDULE_STATUSES[$index];
    $query['page[number]'] = $page;
    $query += $funds ? ['filter[archived]'=>'true,false','include'=>'parent-fund']
        : ['filter[status]'=>$status,'sort'=>'id','include'=>'profile'];
    $batch = [];
    $total = $count = 0;
    try {
        $response = $client->get($funds ? '/payments/v1/funds' : '/donations/v1/recurring-donations',$query);
        [$rows,$total] = subsplashCollection($response,$funds ? 'funds' : 'recurring-donations');
        $count = 100*($page-1) + count($rows);
        if (($active['detail_total'] ?? $total) !== $total || $count > $total || ($count < $total && count($rows) < 100)
            || $total + ($active['schedule_count'] ?? 0) > 100000) throw new SubsplashException('Incomplete giving details.');
        foreach ($rows as $row) {
            if (!is_array($row) || ($row['org_key'] ?? null) !== $settings['org_key']) throw new SubsplashException('Unexpected giving organization.');
            if ($funds) {
                $parent = $row['_embedded']['parent-fund'] ?? null;
                if (($parent['org_key'] ?? $settings['org_key']) !== $settings['org_key'] || !is_string($row['name'] ?? null) || trim($row['name']) === '') throw new SubsplashException('Invalid fund.');
                $batch[] = [subsplashUuid($row['id'] ?? null),mb_substr(trim($row['name']),0,255),$parent ? subsplashUuid($parent['id'] ?? null) : null];
            } else $batch[] = subsplashSchedule($row,$status);
        }
        $ok = true;
    } catch (SubsplashException $error) {
        // Honor server backoff. A denied or incomplete optional collection must
        // never replace a published snapshot with a partial or empty one.
        if (str_contains($error->getMessage(),'rate limit')) throw $error;
        $ok = false;
    }
    $store->transaction(function () use ($store,$settings,$client,$stats,$phase,$funds,$page,$index,$batch,$ok,$total,$count): void {
        if (!subsplashCurrentRun($store,$settings)) return;
        $active = &$stats['active_run'];
        $run = $settings['run_key'];
        $aid = $store->audienceId;
        $store->write('UPDATE marketing_subsplash_settings SET credential_ciphertext=? WHERE audience_id=?',
            [ApplicationKey::seal(json_encode($client->credentials,JSON_THROW_ON_ERROR)),$aid]);
        $table = $funds ? 'marketing_giving_funds' : 'marketing_giving_schedules';
        $columns = $funds ? 'remote_id,label,parent_id' : 'remote_id,profile_id,status,amount_cents,cadence,started_at,next_at,designations';
        if ($ok) foreach ($batch as $values) {
            $slots = implode(',',array_fill(0,count($values)+2,'?'));
            $store->write("INSERT INTO $table (audience_id,run_key,$columns) VALUES ($slots) ON DUPLICATE KEY UPDATE remote_id=remote_id",[$aid,$run,...$values]);
            if ($store->db->affected_rows !== 1) { $ok = false; break; }
        }
        $next = $phase;
        $nextPage = 1;
        unset($active['detail_total']);
        if ($ok && $count < $total) {
            $nextPage = $page+1;
            $active['detail_total'] = $total;
        } elseif ($ok && !$funds && $index+1 < count(SUBSPLASH_SCHEDULE_STATUSES)) {
            $active['status_index'] = $index+1;
            $active['schedule_count'] = ($active['schedule_count'] ?? 0)+$total;
        } else {
            $active[$phase] = $ok;
            $next = $funds ? 'schedules' : 'profiles';
            if (!$ok) $store->write("DELETE FROM $table WHERE audience_id=? AND run_key=?",[$aid,$run]);
            if (!$funds && $ok) {
                $store->write("INSERT INTO marketing_subsplash_profiles (audience_id,remote_id,run_key)
                    SELECT DISTINCT audience_id,profile_id,run_key FROM marketing_giving_schedules
                    WHERE audience_id=? AND run_key=? AND profile_id IS NOT NULL
                    ON DUPLICATE KEY UPDATE
                        profile_ciphertext=IF(marketing_subsplash_profiles.run_key=?,profile_ciphertext,NULL),
                        reason=IF(marketing_subsplash_profiles.run_key=?,reason,''),run_key=?",[$aid,$run,$run,$run,$run]);
            }
        }
        $store->write('UPDATE marketing_subsplash_state SET phase=?,page_number=?,stats_json=? WHERE audience_id=?',
            [$next,$nextPage,json_encode($stats,JSON_THROW_ON_ERROR),$aid]);
    });
}

/** Called inside the same transaction as donation publication. */
function subsplashPublishGiving(AudienceStore $store, string $run, array $active, string $observedAt, ?string $givingAfter): void
{
    $aid = $store->audienceId;
    if (!empty($active['schedules'])) {
        $store->write("UPDATE marketing_giving_schedules r
            LEFT JOIN marketing_subsplash_profiles p ON p.audience_id=r.audience_id AND p.run_key=r.run_key AND p.remote_id=r.profile_id AND p.reason=''
            LEFT JOIN marketing_giving_schedules old ON old.audience_id=r.audience_id AND old.remote_id=r.remote_id AND old.published=1 AND old.profile_id=r.profile_id
            SET r.contact_id=p.contact_id,
                r.previous_cents=IF(old.amount_cents<>r.amount_cents,old.amount_cents,old.previous_cents),
                r.changed_at=IF(old.amount_cents<>r.amount_cents,UTC_TIMESTAMP(),old.changed_at)
            WHERE r.audience_id=? AND r.run_key=?",[$aid,$run]);
        // Compare complete snapshots while both are in the publication transaction. Missing rows are not cancellations.
        if ($givingAfter !== null) {
            $store->write("INSERT INTO marketing_contact_events(contact_id,actor_label,actor_type,event_type,details_json)
                SELECT r.contact_id,'Subsplash Sync','system',IF(r.status='active','gift_recurring','gift_canceled'),
                    JSON_OBJECT('schedule',r.remote_id,'at',IF(r.status='active',DATE_FORMAT(r.started_at,'%Y-%m-%d %H:%i:%s'),?))
                FROM marketing_giving_schedules r
                LEFT JOIN marketing_giving_schedules old ON old.audience_id=r.audience_id AND old.remote_id=r.remote_id AND old.published=1
                WHERE r.audience_id=? AND r.run_key=? AND r.contact_id IS NOT NULL AND r.fresh=1 AND
                    ((r.status='active' AND r.started_at>? AND r.started_at<=UTC_TIMESTAMP() AND old.remote_id IS NULL)
                    OR (r.status='canceled' AND old.status IN ('active','paused') AND old.fresh=1 AND old.contact_id=r.contact_id AND old.profile_id=r.profile_id))",
                [$observedAt,$aid,$run,$givingAfter]);
        }
    } else $store->write('UPDATE marketing_giving_schedules SET fresh=0 WHERE audience_id=? AND published=1',[$aid]);
    foreach (['funds','schedules'] as $kind) {
        if (empty($active[$kind])) continue;
        $store->write("DELETE FROM marketing_giving_$kind WHERE audience_id=? AND run_key<>?",[$aid,$run]);
        $store->write("UPDATE marketing_giving_$kind SET published=1 WHERE audience_id=? AND run_key=?",[$aid,$run]);
    }
}
