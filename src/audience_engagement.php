<?php
declare(strict_types=1);

// A provider failure invalidates these observations, even if the failure arrived later.
const AUDIENCE_SUCCESS_ONLY_METRICS = ['delivered','opens','clicks','total_opens','total_clicks'];
const AUDIENCE_EMAIL_REPORT_METRICS = [
    'delivered'=>'Delivery Receipts', 'opens'=>'Observed Opens', 'clicks'=>'Observed Clicks',
    'bounced'=>'Bounced', 'delayed'=>'Delayed', 'rejected'=>'Rejected',
    'complaints'=>'Complaints', 'unsubscribed'=>'Unsubscribed',
];

/** Recipient-level evidence before applying the provider failure rule. */
function audienceEngagementEvidence(string $bots):array
{
    $bot=$bots==='filtered'?" AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(e.details_json,'$.bot')),'false')<>'true'":'';
    $click="COALESCE(MAX(e.event_type='click' $bot),0)";
    return [
        'delivered'=>"COALESCE(MAX(e.event_type='delivered' AND e.source='provider'),0)",
        'failed'=>"COALESCE(MAX(e.source='provider' AND e.event_type IN ('hard-bounce','soft-bounce','rejected')),0)",
        'rejected'=>"COALESCE(MAX(e.event_type='rejected' AND e.source='provider'),0)",
        'opens'=>"COALESCE(MAX(e.event_type IN ('open','click') $bot),0)",
        'clicks'=>$click,
        'total_opens'=>"GREATEST(COALESCE(SUM(e.event_type='open' $bot),0),$click)",
        'total_clicks'=>"COALESCE(SUM(e.event_type='click' $bot),0)",
        'bounced'=>"COALESCE(MAX(e.event_type IN ('hard-bounce','soft-bounce') AND e.source='provider'),0)",
        'complaints'=>"COALESCE(MAX(e.event_type='complaint' AND e.source='provider'),0)",
        'receipt'=>"COALESCE(MAX(e.event_type IN ('send','delivered','delay','rejected','hard-bounce','soft-bounce','complaint') AND e.source='provider'),0)",
        'detected_bot'=>"COALESCE(MAX(e.event_type IN ('open','click') AND JSON_UNQUOTE(JSON_EXTRACT(e.details_json,'$.bot'))='true'),0)",
    ];
}

/** Shared, server-controlled SQL for unique engagement and delivery evidence. */
function audienceEngagementColumns(string $bots='filtered',?array $metrics=null):string
{
    $columns=audienceEngagementEvidence($bots);
    $selected=[];
    foreach($metrics??array_keys($columns)as$key){
        $value=$columns[$key];
        if(in_array($key,AUDIENCE_SUCCESS_ONLY_METRICS,true))$value="IF({$columns['failed']}=0,$value,0)";
        $selected[]=$value.' AS '.$key;
    }
    return implode(',',$selected);
}

/** One row per receipt. The report totals and the linked Connections filter use the same evidence. */
function audienceDeliveryObservationsSql(bool $testOnly=false, ?string $metric=null): string
{
    $extra = [
        'delayed'=>"COALESCE(MAX(e.event_type='delay' AND e.source='provider'),0) AS `delayed`",
        'unsubscribed'=>"EXISTS(SELECT 1 FROM marketing_contact_events ce WHERE ce.contact_id=r.contact_id
            AND ce.event_type='status' AND JSON_UNQUOTE(JSON_EXTRACT(ce.details_json,'$.to'))='unsubscribed'
            AND JSON_UNQUOTE(JSON_EXTRACT(ce.details_json,'$.recipient_id'))=CAST(r.id AS CHAR)) AS unsubscribed",
    ];
    if ($metric !== null && !isset(AUDIENCE_EMAIL_REPORT_METRICS[$metric])) {
        throw new InvalidArgumentException('Choose an Email Report metric.');
    }
    $columns = $metric === null ? audienceEngagementColumns().','.implode(',', $extra)
        : ($extra[$metric] ?? audienceEngagementColumns('filtered', [$metric]));
    $phase = $testOnly ? " AND r.phase='test'" : '';
    return "SELECT r.contact_id,r.variant_key,r.state,$columns
        FROM marketing_campaign_recipients r LEFT JOIN marketing_message_events e
            ON e.recipient_id=r.id AND e.audience_id=r.audience_id AND e.event_at<=UTC_TIMESTAMP()
        WHERE r.audience_id=? AND r.delivery_id=? $phase GROUP BY r.id";
}

function audienceEngagementExplanation():string
{
    return 'Open, click, unsubscribe and complaint rates use accepted messages minus recorded bounces or rejections. Pending receipts remain provisional. Clicks also count as opens. Known bot activity is excluded by default; privacy proxies and unidentified automation can remain.';
}
