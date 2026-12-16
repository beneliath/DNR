<?php
declare(strict_types=1);

// A provider failure invalidates these observations, even if the failure arrived later.
const AUDIENCE_SUCCESS_ONLY_METRICS = ['delivered','opens','clicks','total_opens','total_clicks'];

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

function audienceEngagementExplanation():string
{
    return 'Open, click, unsubscribe and complaint rates use accepted messages minus recorded bounces or rejections. Pending receipts remain provisional. Clicks also count as opens. Known bot activity is excluded by default; privacy proxies and unidentified automation can remain.';
}
