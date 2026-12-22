<?php
declare(strict_types=1);
require_once __DIR__.'/audience_giving_rules.php';

/** Calendar arithmetic is done in the signed-in user's zone, including DST boundaries. */
function audienceAiPeriodStart(DateTimeImmutable $day, string $unit): DateTimeImmutable
{
    $month=(int)$day->format('n');
    return match ($unit) {
        'week'=>$day->modify('monday this week'),
        'month'=>$day->modify('first day of this month'),
        'quarter'=>$day->setDate((int)$day->format('Y'),1+3*intdiv($month-1,3),1),
        'year'=>$day->setDate((int)$day->format('Y'),1,1),
        default=>$day,
    };
}

function audienceAiPeriodShift(DateTimeImmutable $day, string $unit, int $count): DateTimeImmutable
{
    if ($unit==='quarter') { $unit='month'; $count*=3; }
    if (!in_array($unit,['month','year'],true)) return $day->modify("$count $unit");
    // Clamp to the target month instead of overflowing Feb 29 or the 31st.
    $first=$day->modify('first day of this month')->modify("$count $unit");
    return $first->modify('+'.(min((int)$day->format('j'),(int)$first->format('t'))-1).' days');
}

/** Resolved periods are half-open. A rolling streak excludes the unfinished calendar bucket. */
function audienceAiDonationPeriod(array $plan, array $window, string $timezone, string $asOf): array
{
    $zone=['timezone'=>$timezone];
    $today=audienceGivingRuleDay($asOf,$zone);
    $end=$today->modify('+1 day');
    $kind=$plan['period'];
    $cadence=$plan['cadence'];
    $length=$plan['length'];
    $prior=null;
    if ($kind==='all_time') {
        $start=null;
    } elseif ($kind==='selected'||$kind==='dates') {
        $dates=$kind==='selected'?$window:$plan;
        $start=audienceGivingRuleDay($dates['start'],$zone);
        $end=audienceGivingRuleDay($dates['end'],$zone)->modify('+1 day');
        if ($kind==='dates' && $end>$today->modify('+1 day')) throw new InvalidArgumentException('Choose dates ending today or earlier.');
        if ($start->diff($end)->days>36525) throw new InvalidArgumentException('Choose up to 100 years or use all time.');
    } elseif (str_starts_with($kind,'last_')) {
        $unit=substr($kind,5,-1);
        if ($length<1 || $length>['day'=>36500,'week'=>5200,'month'=>1200,'quarter'=>400,'year'=>100][$unit])
            throw new InvalidArgumentException('Choose a duration between one day and 100 years.');
        if ($cadence!=='none') $end=audienceAiPeriodStart($today,$cadence);
        $start=audienceAiPeriodShift($end,$unit,-$length);
        $prior=audienceAiPeriodShift($end,$unit,-2*$length);
    } else {
        [$which,$unit]=explode('_',$kind);
        $start=audienceAiPeriodStart($today,$unit);
        if ($which==='previous') {
            $end=$start;
            $start=audienceAiPeriodShift($end,$unit,-1);
            $prior=audienceAiPeriodShift($start,$unit,-1);
        } else {
            if ($cadence!=='none') $end=audienceAiPeriodStart($today,$cadence);
            $prior=audienceAiPeriodShift($start,$unit,-1);
        }
    }
    if ($start!==null && $start>=$end) throw new InvalidArgumentException('Choose a range containing at least one completed period.');
    if ($start===null && ($cadence!=='none'||in_array($plan['cohort'],['lapsed','retained','increased','decreased','returning'],true)
        || in_array($plan['metric'],['change','retention'],true)))
        throw new InvalidArgumentException('Which dates should I use to check giving history?');
    $buckets=0;
    if ($cadence!=='none') {
        // A partial calendar period at either edge should never count against a donor.
        $aligned=audienceAiPeriodStart($start,$cadence);
        if ($aligned<$start) $aligned=audienceAiPeriodShift($aligned,$cadence,1);
        $end=audienceAiPeriodStart($end,$cadence);
        if ($aligned>=$end) throw new InvalidArgumentException('Choose a range containing at least one full '.$cadence.'.');
        $start=$aligned;
        $diff=$start->diff($end);
        $buckets=match ($cadence) {
            'day'=>$diff->days, 'week'=>intdiv($diff->days,7), 'month'=>$diff->y*12+$diff->m,
            'quarter'=>intdiv($diff->y*12+$diff->m,3), 'year'=>$diff->y,
        };
        $prior=audienceAiPeriodShift($start,$cadence,-$buckets);
    }
    if ($start!==null && !$prior) {
        // Whole calendar months compare to the same number of preceding months.
        $diff=$start->diff($end);
        $prior=$start->format('j')==='1' && $end->format('j')==='1'
            ? audienceAiPeriodShift($start,'month',-($diff->y*12+$diff->m))
            : $start->modify('-'.$diff->days.' days');
    }
    return compact('start','end','prior','buckets','timezone');
}

/** MySQL installations need not have timezone tables. Bind the actual UTC offset transitions. */
function audienceAiLocalGiftSql(array $period, array &$params): string
{
    $end=$period['end'];
    $zone=$end->getTimezone();
    $from=$period['start']??new DateTimeImmutable('1000-01-01',$zone);
    $transitions=$zone->getTransitions($from->getTimestamp(),$end->getTimestamp());
    $offset=$zone->getOffset($from);
    $parts=[];
    foreach (array_slice($transitions?:[],1) as $change) {
        if ($change['offset']===$offset) continue;
        $parts[]='WHEN d.donated_at < ? THEN CAST(? AS SIGNED)';
        array_push($params,gmdate('Y-m-d H:i:s',$change['ts']),$offset);
        $offset=$change['offset'];
    }
    $params[]=$offset;
    $seconds=$parts?'CASE '.implode(' ',$parts).' ELSE CAST(? AS SIGNED) END':'CAST(? AS SIGNED)';
    return "TIMESTAMPADD(SECOND,$seconds,d.donated_at)";
}

function audienceAiGiftBucketSql(string $unit): string
{
    return match ($unit) {
        'day'=>"DATE_FORMAT(g.local_date,'%Y-%m-%d')",
        'week'=>"DATE_FORMAT(g.local_date,'%x-W%v')",
        'month'=>"DATE_FORMAT(g.local_date,'%Y-%m')",
        'quarter'=>"CONCAT(YEAR(g.local_date),'-Q',QUARTER(g.local_date))",
        'year'=>'YEAR(g.local_date)',
    };
}
