<?php
declare(strict_types=1);

require_once __DIR__.'/audience_giving.php';
require_once __DIR__.'/audience_design.php';

/** Measure temporal associations, independently per delivery and per type of evidence.
 * A second click can extend the window, but never count an existing gift twice.
 */
function audienceCampaignGiving(AudienceStore $store,int $delivery,array $snapshot,int $days): array
{
    if (!isset(AUDIENCE_RESPONSE_WINDOWS[$days])) throw new InvalidArgumentException('Choose a supported giving window.');
    $links=audienceGivingLinks($snapshot['draft']['design']??[]);
    foreach ($snapshot['variants']??[] as $variant) $links+=audienceGivingLinks($variant['design']??[]);
    $hashes=array_keys($links);
    $donate=$hashes ? "UNION ALL SELECT 'donate',contact_id,recipient_id,event_at FROM clicks
        WHERE link_hash IN (".implode(',',array_fill(0,count($hashes),'?')).')' : '';
    $sql="WITH eligible AS (
        SELECT r.id,r.contact_id,r.delivery_started_at,r.accepted_at
        FROM marketing_campaign_recipients r JOIN marketing_contacts c ON c.id=r.contact_id AND c.audience_id=r.audience_id
        JOIN marketing_campaign_deliveries d ON d.id=r.delivery_id AND d.audience_id=r.audience_id
        WHERE r.audience_id=? AND r.delivery_id=? AND r.state='accepted' AND c.deleted_at IS NULL AND d.flow_run_id=0
        AND NOT EXISTS (SELECT 1 FROM marketing_message_events b WHERE b.audience_id=r.audience_id AND b.recipient_id=r.id
            AND b.source='provider' AND b.event_type IN ('hard-bounce','soft-bounce','rejected') AND b.event_at<=UTC_TIMESTAMP())
    ), evidence AS (
        SELECT r.contact_id,r.id recipient_id,e.event_type,e.event_at,e.source,e.details_json
        FROM eligible r JOIN marketing_message_events e ON e.recipient_id=r.id AND e.audience_id=?
        WHERE e.event_type IN ('delivered','click') AND e.event_at<=UTC_TIMESTAMP()
          AND e.event_at>=COALESCE(r.delivery_started_at,r.accepted_at)
    ), clicks AS (
        SELECT contact_id,recipient_id,event_at,JSON_UNQUOTE(JSON_EXTRACT(details_json,'$.link_hash')) link_hash
        FROM evidence WHERE event_type='click' AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(details_json,'$.bot')),'false')<>'true'
    ), touches AS (
        SELECT 'delivery' kind,contact_id,recipient_id,MIN(event_at) observed FROM evidence
        WHERE event_type='delivered' AND source='provider' GROUP BY contact_id,recipient_id
        UNION ALL SELECT 'click',contact_id,recipient_id,event_at FROM clicks
        $donate
    ), gifts AS (
        SELECT DISTINCT t.kind,d.id,d.contact_id,d.amount,d.donated_at
        FROM touches t JOIN marketing_donations d ON d.contact_id=t.contact_id
        AND d.donated_at>=t.observed AND d.donated_at<DATE_ADD(t.observed,INTERVAL $days DAY) AND d.donated_at<=UTC_TIMESTAMP(6)
    ), sums AS (
        SELECT g.kind,COUNT(*) gifts,COUNT(DISTINCT g.contact_id) donors,SUM(g.amount)*100 cents,
            COUNT(DISTINCT IF(NOT EXISTS(SELECT 1 FROM marketing_donations p WHERE p.contact_id=g.contact_id AND p.donated_at<g.donated_at),g.contact_id,NULL)) first_donors
        FROM gifts g GROUP BY g.kind
    ), commitments AS (
        SELECT t.kind,COUNT(DISTINCT s.contact_id) partners FROM touches t
        JOIN marketing_giving_schedules s ON s.contact_id=t.contact_id AND s.audience_id=? AND s.published=1 AND s.fresh=1
        AND s.started_at>=t.observed AND s.started_at<DATE_ADD(t.observed,INTERVAL $days DAY) AND s.started_at<=UTC_TIMESTAMP()
        GROUP BY t.kind
    )
    SELECT a.*,g.gifts,g.donors,g.cents,g.first_donors,c.partners FROM
        (SELECT kind,COUNT(DISTINCT contact_id) people,COUNT(DISTINCT recipient_id) messages FROM touches GROUP BY kind) a
        LEFT JOIN sums g ON g.kind=a.kind LEFT JOIN commitments c ON c.kind=a.kind";
    $aid=$store->audienceId;
    $rows=array_column($store->all($sql,[$aid,$delivery,$aid,...$hashes,$aid]),null,'kind');
    $types=['delivery'=>'After Delivery','click'=>'After Any Click'];
    if ($links) $types['donate']='After a Donate Link Click';
    $result=[];
    foreach ($types as $key=>$label) {
        $r=$rows[$key]??[];
        $n=(int)($key==='delivery'?($r['messages']??0):($r['people']??0));
        $donors=(int)($r['donors']??0);
        $cents=(int)($r['cents']??0);
        $result[$key]=['label'=>$label,'audience'=>$n,'gifts'=>(int)($r['gifts']??0),'donors'=>$donors,
            'cents'=>$cents,'first'=>(int)($r['first_donors']??0),'recurring'=>(int)($r['partners']??0),
            'conversion'=>$n ? round($donors*100/$n,1) : null,'per_email'=>$n ? (int)round($cents/$n) : null];
    }
    return $result;
}
