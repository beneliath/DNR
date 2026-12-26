<?php
declare(strict_types=1);

require_once __DIR__.'/audience_giving_dashboard.php';
require_once __DIR__.'/audience_pagination.php';

/** Read only the last published, processed gifts without a live ledger entry. */
function givingUnmatchedReview(AudienceStore $store, array $window, array $input, bool $showProviderIds): array
{
    $history = ($input['history'] ?? '') === 'all';
    $profile = ($input['profile'] ?? '') === 'none' ? 'none' : \Dnr\Http\RequestInput::positiveInt($input,'profile');
    if (isset($input['profile']) && !$profile) throw new InvalidArgumentException('Choose a valid donor profile.');
    $search = $showProviderIds ? audienceText($input,'search_id',36) : '';
    $size = audiencePageSize($input);
    $view = compact('history','profile','search','size','showProviderIds');
    $state = subsplashInstalled($store->db) ? $store->one('SELECT stats_json,last_success_at FROM marketing_subsplash_state
        WHERE audience_id=? AND managed=1',[$store->audienceId]) : null;
    $stats = audienceJson($state['stats_json'] ?? '{}');
    $run = $stats['checkpoint']['run'] ?? null;
    if (!$run || !$state['last_success_at']) return $view + ['synced'=>null];

    $statuses = implode(',',array_fill(0,count(AUDIENCE_PROCESSED_DONATION_STATUSES),'?'));
    // Profiles are reused during staging. Use only their stable local ID here,
    // and the reason from the same published checkpoint as the gifts.
    $source = "FROM marketing_subsplash_gifts g
        LEFT JOIN marketing_subsplash_profiles p ON p.audience_id=g.audience_id AND p.remote_id=g.profile_id
        WHERE g.audience_id=? AND g.run_key=? AND g.source_status IN ($statuses)
        AND g.amount>0 AND g.reason='' AND g.donated_at IS NOT NULL
        AND NOT EXISTS (SELECT 1 FROM marketing_donations d JOIN marketing_contacts c ON c.id=d.contact_id
            WHERE c.audience_id=g.audience_id AND c.deleted_at IS NULL AND d.subsplash_id=g.remote_id)";
    $params = [$store->audienceId,$run,...AUDIENCE_PROCESSED_DONATION_STATUSES];
    if (!$history) {
        $source .= ' AND g.donated_at>=? AND g.donated_at<?';
        array_push($params,...givingPeriodBounds($window));
    }
    if ($profile === 'none') $source .= ' AND p.id IS NULL';
    elseif ($profile) {
        $source .= ' AND p.id=?';
        $params[] = $profile;
    }
    if ($search !== '') {
        $source .= ' AND (LOCATE(?,g.remote_id)>0 OR LOCATE(?,g.profile_id)>0)';
        array_push($params,$search,$search);
    }
    $summary = $store->one("SELECT COUNT(*) gifts,COUNT(DISTINCT p.id) profiles,
        COUNT(IF(p.id IS NULL,1,NULL)) missing,COALESCE(SUM(g.amount)*100,0) net $source",$params);
    $total = $profile ? (int)$summary['gifts'] : (int)$summary['profiles'] + (int)($summary['missing'] > 0);
    $page = min(max(1,(int)ceil($total/$size)),\Dnr\Http\RequestInput::positiveInt($input,'page') ?: 1);
    $offset = ($page-1)*$size;
    $ids = $showProviderIds ? ',p.remote_id profile_id' : '';
    if ($profile) {
        if ($showProviderIds) $ids .= ',g.remote_id gift_id';
        $method = audienceGivingPaymentMethodsInstalled($store->db) ? 'g.payment_method' : 'NULL';
        $sql = "SELECT p.id,g.donated_at,g.amount*100 net,g.source_status,$method payment_method $ids
            $source ORDER BY g.donated_at DESC,g.remote_id";
    } else {
        $sql = "SELECT p.id,MAX(g.donated_at) donated_at,COUNT(*) gifts,SUM(g.amount)*100 net $ids
            $source GROUP BY p.id,p.remote_id ORDER BY donated_at DESC,p.id";
    }
    $rows = $store->all("$sql LIMIT $size OFFSET $offset",$params);
    foreach ($rows as &$row) {
        $row['issue'] = $row['id'] === null ? 'missing' : ($stats['unmatched_profiles'][$row['id']] ?? 'unknown');
    }
    unset($row);
    return $view + compact('summary','rows','total','page') + [
        'synced'=>$state['last_success_at'],'reconnected'=>(int)($stats['reconnected'] ?? 0),
    ];
}
