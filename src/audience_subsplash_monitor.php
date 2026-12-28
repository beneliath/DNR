<?php
declare(strict_types=1);

function subsplashApiActivity(AudienceStore $store, ?array $settings = null): array
{
    $end = intdiv(time(),3600)*3600;
    $start = $end - 23*3600;
    $status = ['requests'=>0,'failed'=>0,'limited'=>0,'retried'=>0,'duration'=>0];
    $hourly = array_fill(0,24,$status);
    $rows = $store->all("SELECT TIMESTAMPDIFF(HOUR,?,requested_at) bucket,COUNT(*) requests,
        SUM(status_code<>200) failed,SUM(status_code=429) limited,SUM(retry) retried,SUM(duration_ms) duration
        FROM marketing_subsplash_requests WHERE audience_id=? AND requested_at>=? AND requested_at<? GROUP BY bucket",
        [gmdate('Y-m-d H:i:s',$start),$store->audienceId,gmdate('Y-m-d H:i:s',$start),gmdate('Y-m-d H:i:s',$end+3600)]);
    foreach ($rows as $row) {
        $bucket = (int)$row['bucket'];
        foreach ($status as $key=>$value) {
            $hourly[$bucket][$key] = (int)$row[$key];
            $status[$key] += $hourly[$bucket][$key];
        }
    }
    $last = $store->one("SELECT MAX(requested_at) success FROM marketing_subsplash_requests WHERE audience_id=? AND status_code=200",[$store->audienceId])['success'];
    $state = $settings ?? $store->one('SELECT stats_json FROM marketing_subsplash_state WHERE audience_id=?',[$store->audienceId]);
    $keys = ['added','updated','profiles','excluded','needs_attention'];
    if ($settings !== null) array_push($keys,'funds','schedules');
    $stats = array_intersect_key(audienceJson($state['stats_json'] ?? '{}'),array_flip($keys));
    $hours = array_column($hourly,'requests');
    return compact('hours','hourly','start','last','stats') + $status;
}

/** Admin-only. Resolve display names locally, never publish proposed email addresses in sync statistics. */
function subsplashContactReview(AudienceStore $store, array $settings, array $input): array
{
    $review = audienceJson($settings['stats_json'] ?? '{}')['contact_review'] ?? [];
    if (!$review) return [];
    $size = 10;
    $total = count($review);
    $pages = (int)ceil($total/$size);
    $page = min($pages,max(1,\Dnr\Http\RequestInput::positiveInt($input,'review_page')));
    $ids = array_keys(array_slice($review,($page-1)*$size,$size,true));
    $marks = implode(',',array_fill(0,count($ids),'?'));
    $rows = $store->all("SELECT id,first_name,last_name FROM marketing_contacts
        WHERE audience_id=? AND deleted_at IS NULL AND id IN ($marks) ORDER BY last_name,first_name,id",[$store->audienceId,...$ids]);
    foreach ($rows as $i=>$row) $rows[$i]['reason'] = $review[$row['id']];
    return compact('rows','page','pages','total');
}

function subsplashIssuePage(AudienceStore $store, array $input, bool $export): array
{
    $search = audienceText($input,'issue_search',100);
    $size = audiencePageSize($input);
    $page = max(1,(int)($input['page'] ?? 1));
    // Existing snapshots can still have the former label until the next full refresh.
    $labels = [SUBSPLASH_LEGACY_GDPR_REASON,SUBSPLASH_PROFILE_ISSUES['gdpr']];
    $reason = "COALESCE(NULLIF(g.reason,''),IF(p.reason=?, ?, NULLIF(p.reason,'')),
        IF(g.profile_id IS NULL,'The donation has no donor profile.','The donor could not be assigned.'))";
    $source = " FROM marketing_subsplash_gifts g JOIN marketing_subsplash_state s ON s.audience_id=g.audience_id AND s.run_key=g.run_key
        LEFT JOIN marketing_subsplash_profiles p ON p.audience_id=g.audience_id AND p.remote_id=g.profile_id AND p.run_key=g.run_key
        WHERE g.audience_id=? AND s.phase='idle' AND s.last_error='' AND s.last_success_at IS NOT NULL
        AND (g.reason<>'' OR (g.amount>0 AND (p.contact_id IS NULL OR p.reason<>'')))";
    $parameters = [$store->audienceId];
    if ($search !== '') {
        $source .= " AND (LOCATE(?,g.remote_id)>0 OR LOCATE(?,$reason)>0)";
        array_push($parameters,$search,$search,...$labels);
    }
    $sql = "SELECT g.remote_id,$reason reason".$source.' ORDER BY g.id';
    if ($export) {
        releaseApplicationSessionLock();
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="subsplash-skipped.csv"');
        $out = fopen('php://output','w');
        fputcsv($out,['Subsplash Donation ID','Reason'],',','"','');
        foreach ($store->db->execute_query($sql,[...$labels,...$parameters]) as $row) {
            fputcsv($out,[audienceCsvCell($row['remote_id']),audienceCsvCell($row['reason'])],',','"','');
        }
        fclose($out);
        exit;
    }
    $total = (int)$store->one('SELECT COUNT(*) n'.$source,$parameters)['n'];
    $page = min($page,max(1,(int)ceil($total/$size)));
    $issues = $store->all($sql.' LIMIT ? OFFSET ?',[...$labels,...$parameters,$size,($page-1)*$size]);
    $params = ['view'=>'subsplash','issue_search'=>$search,'per_page'=>$size,'page'=>$page];
    return compact('issues','total','size','page','params','search');
}
