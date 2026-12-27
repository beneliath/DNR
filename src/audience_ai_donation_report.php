<?php
declare(strict_types=1);

/** One row per connection before applying giving requirements or aggregating the answer. */
trait AudienceAiDonationReport
{
    private function giftQuery(array $plan, array $period): array
    {
        [$where,$params]=$this->scope($plan);
        if ($plan['schedule']!=='any') {
            $where.=' AND '.audienceCompileGivingRule(['field'=>'giving:schedule','operator'=>$plan['schedule']],$params);
        }
        $start=$period['start'];
        $prior=$period['prior'];
        $group=$plan['group_by'];
        $comparison=in_array($plan['metric'],['change','retention'],true)
            || in_array($plan['cohort'],['retained','lapsed','increased','decreased'],true);
        $inRange='1';
        if ($comparison) {
            $inRange='d.donated_at>=?';
            $params[]=audienceGivingRuleInstant($start);
        }
        $local=$plan['cadence']!=='none'||in_array($group,['day','week','month','quarter','year'],true)
            ? audienceLocalGiftSql($start,$period['end'],$params) : 'NULL';
        $giftFilters=['d.donated_at<?'];
        $params[]=audienceGivingRuleInstant($period['end']);
        if ($start) {
            $giftFilters[]='d.donated_at>=?';
            $params[]=audienceGivingRuleInstant($comparison?$prior:$start);
        }
        foreach (['gift_type'=>'frequency','payment_method'=>'payment_method','gift_source'=>'source'] as $filter=>$column) {
            if ($plan[$filter]==='any') continue;
            if ($plan[$filter]==='unspecified') $giftFilters[]="NULLIF(d.$column,'') IS NULL";
            else {
                $giftFilters[]="d.$column=?";
                $params[]=$filter==='gift_source'
                    ? ['manual'=>'Manual Entry','subsplash'=>'Subsplash','import'=>'Import'][$plan[$filter]]
                    : $plan[$filter];
            }
        }
        $tests=[];
        foreach ($plan['thresholds'] as $test) {
            if ($test['field']==='gift') {
                $giftFilters[]='d.amount '.self::GIFT_OPERATORS[$test['operator']].' CAST(? AS DECIMAL(16,2))';
                $params[]=$test['value'];
            } else $tests[]=$test;
        }
        $giftWhere=implode(' AND ',$giftFilters);
        $activeBuckets=$plan['cadence']==='none'?'0':'COUNT(DISTINCT IF(g.in_range,'.audienceAiGiftBucketSql($plan['cadence']).',NULL))';
        $sql="WITH population AS (SELECT c.id FROM marketing_contacts c WHERE $where),
            gifts AS (SELECT d.contact_id, d.donated_at, CAST(d.amount*100 AS SIGNED) cents,
                d.gross_cents, d.fee_cents, d.frequency, d.source, d.payment_method,
                $inRange AS in_range, $local AS local_date
                FROM marketing_donations d JOIN population p ON p.id=d.contact_id WHERE $giftWhere),
            totals AS (
                SELECT p.id, COUNT(IF(g.in_range,1,NULL)) gifts,
                    SUM(IF(g.in_range,g.cents,0)) net,
                    MIN(IF(g.in_range,g.cents,NULL)) smallest, MAX(IF(g.in_range,g.cents,NULL)) largest,
                    SUM(IF(g.in_range,g.gross_cents,NULL)) gross, SUM(IF(g.in_range,g.fee_cents,NULL)) fees,
                    COUNT(IF(g.in_range,g.gross_cents,NULL)) gross_known, COUNT(IF(g.in_range,g.fee_cents,NULL)) fees_known,
                    SUM(IF(g.in_range=0,g.cents,0)) previous_net,
                    $activeBuckets AS active_buckets
                FROM population p LEFT JOIN gifts g ON g.contact_id=p.id GROUP BY p.id)";
        $history=in_array($plan['cohort'],['first_time','returning','never'],true)||$plan['metric']==='list'
            || array_intersect(array_column($tests,'field'),['first_gift','last_gift','lifetime','lifetime_gifts']);
        $join='';
        $columns='t.*';
        if ($history) {
            // First, last and lifetime always describe the complete ledger, even with payment filters.
            $sql.=", history AS (SELECT p.id, MIN(d.donated_at) first_gift, MAX(d.donated_at) last_gift,
                COUNT(d.id) lifetime_gifts, COALESCE(SUM(CAST(d.amount*100 AS SIGNED)),0) lifetime
                FROM population p LEFT JOIN marketing_donations d ON d.contact_id=p.id GROUP BY p.id)";
            $join=' JOIN history h ON h.id=t.id';
            $columns.=',h.first_gift,h.last_gift,h.lifetime,h.lifetime_gifts';
        }
        $cohort=$plan['cohort'];
        // A comparison must retain previous-only donors in its denominator.
        if ($plan['metric']==='retention' || ($plan['metric']==='change' && $cohort==='donors')) $cohort='all';
        $conditions=[match ($cohort) {
            'all'=>'1=1','donors'=>'t.gifts>0','repeat'=>'t.gifts>=2','no_gifts'=>'t.gifts=0','never'=>'h.lifetime_gifts=0',
            'retained'=>'t.gifts>0 AND t.previous_net>0','lapsed'=>'t.gifts=0 AND t.previous_net>0',
            'increased'=>'t.net>t.previous_net','decreased'=>'t.net<t.previous_net',
            'first_time','returning'=>'t.gifts>0',
        }];
        if ($start && in_array($cohort,['first_time','returning'],true)) {
            $conditions[]='h.first_gift'.($cohort==='first_time'?'>=':'<').'?';
            $params[]=audienceGivingRuleInstant($start);
        }
        if ($plan['cadence']!=='none') {
            $conditions[]='t.active_buckets=?';
            $params[]=$period['buckets'];
        }
        foreach ($tests as $test) {
            $field=$test['field'];
            $op=self::GIFT_OPERATORS[$test['operator']];
            if ($field==='first_gift'||$field==='last_gift') {
                $date=audienceGivingRuleDay($test['value'],$period);
                $next=audienceGivingRuleInstant($date->modify('+1 day'));
                if ($op==='=') {
                    $conditions[]="h.$field>=? AND h.$field<?";
                    array_push($params,audienceGivingRuleInstant($date),$next);
                } else {
                    $conditions[]="h.$field".($op[0]==='>'?'>=':'<').'?';
                    $params[]=in_array($op,['>','<='],true)?$next:audienceGivingRuleInstant($date);
                }
            } else {
                $prefix=str_starts_with($field,'lifetime')?'h':'t';
                $scale=str_ends_with($field,'gifts')?1:100;
                $conditions[]="$prefix.$field $op CAST(? AS DECIMAL(16,2))*$scale";
                $params[]=$test['value'];
            }
        }
        $sql.=", matched AS (SELECT $columns FROM totals t$join WHERE ".implode(' AND ',$conditions).') ';
        return [$sql,$params];
    }

    /** Per-person dimensions and payment dimensions have different denominators. */
    private function giftBreakdown(string $sql, array $params, string $group): array
    {
        $dates=in_array($group,['day','week','month','quarter','year'],true);
        if ($dates||in_array($group,['gift_type','gift_source','payment_method'],true)) {
            $label=$dates?audienceAiGiftBucketSql($group):match ($group) {
                'gift_type'=>"CASE g.frequency WHEN 'one_time' THEN 'One-time' WHEN 'recurring' THEN 'Recurring' END",
                'gift_source'=>'g.source','payment_method'=>'g.payment_method',
            };
            $from='matched m JOIN gifts g ON g.contact_id=m.id AND g.in_range';
            $measures='COUNT(DISTINCT m.id) people, COUNT(*) gifts, SUM(g.cents) net, MIN(g.cents) smallest, MAX(g.cents) largest,
                SUM(g.gross_cents) gross, SUM(g.fee_cents) fees, COUNT(g.gross_cents) gross_known, COUNT(g.fee_cents) fees_known';
        } else {
            $from='matched m JOIN marketing_contacts c ON c.id=m.id';
            $measures='COUNT(*) people, COUNT(IF(m.gifts>0,1,NULL)) donors, SUM(m.gifts) gifts, SUM(m.net) net, MIN(m.smallest) smallest, MAX(m.largest) largest,
                SUM(m.gross) gross, SUM(m.fees) fees, SUM(m.gross_known) gross_known, SUM(m.fees_known) fees_known';
            if ($group==='state') {
                $address=$this->fields[$this->giftRegionField()]['address_sql'];
                $states=addressRegionChoices('US');
                $pattern=implode('|',array_map(static fn($code)=>preg_quote(addressRegionName('US',$code),'/'),array_keys($states)));
                $sql.=", addresses AS (SELECT m.*,REPLACE(($address),CHAR(13),'') address_value FROM $from) ";
                $label="CASE WHEN LENGTH(address_value)-LENGTH(REPLACE(address_value,CHAR(10),''))>=3
                    THEN TRIM(SUBSTRING_INDEX(SUBSTRING_INDEX(address_value,CHAR(10),4),CHAR(10),-1))
                    ELSE TRIM(REGEXP_SUBSTR(address_value,?,1,1,'i')) END";
                $params[]='(?<![a-z])('.$pattern.'|[a-z]{2})(?=[[:space:]]+[0-9]{5}(-[0-9]{4})?([[:space:],]|$))';
                $pairs=[];
                foreach ($states as $code=>$state) {
                    $pairs[]='WHEN ? THEN ?';
                    array_push($params,strtolower($state['name']),$code);
                }
                $sql.=", regional AS (SELECT m.*,UPPER($label) state_code FROM addresses m) ";
                $from='regional m';
                $label="CASE LOWER(m.state_code) ".implode(' ',$pairs)." ELSE IF(m.state_code IN ('".implode("','",array_keys($states))."'),m.state_code,NULL) END";
            } else $label=$this->fields[$group]['sql'];
        }
        $order=$dates?'label ASC':'net DESC, label ASC';
        return $this->store->all($sql."SELECT /*+ MAX_EXECUTION_TIME(6000) */ COALESCE(NULLIF($label,''),'Unspecified') label,
            $measures FROM $from GROUP BY label ORDER BY $order LIMIT 101",$params);
    }

    private function giftTotals(string $sql, array $params): array
    {
        return $this->store->one($sql.'SELECT /*+ MAX_EXECUTION_TIME(6000) */ COUNT(*) people,
            COUNT(IF(gifts>0,1,NULL)) donors, SUM(gifts) gifts, SUM(net) net, MIN(smallest) smallest, MAX(largest) largest,
            SUM(fees) fees, SUM(gross) gross, SUM(fees_known) fees_known, SUM(gross_known) gross_known,
            SUM(previous_net) previous_net, COUNT(IF(previous_net>0,1,NULL)) prior_donors,
            COUNT(IF(previous_net>0 AND gifts>0,1,NULL)) retained FROM matched',$params);
    }

    private function giftScope(array $plan, array $period): string
    {
        $dates=($period['start']?->format('M j, Y')??'All history').' through '.$period['end']->modify('-1 day')->format('M j, Y');
        $parts=['Posted gifts · Current connections',$dates.' ('.$period['timezone'].')'];
        if ($this->window['source']??'') $parts[]='Signup source = '.$this->window['source'];
        if ($plan['search']!=='') $parts[]='Name or email matches '.$plan['search'];
        foreach ($plan['filters'] as $filter) {
            $field=$this->fields[$filter['field']];
            $value=$field['type']==='region'?addressRegionName('US',$filter['value']):$filter['value'];
            $operator=['eq'=>'=','gte'=>'≥','lte'=>'≤'][$filter['operator']]??str_replace('_',' ',$filter['operator']);
            $parts[]=trim($field['label'].' '.$operator.' '.$value);
        }
        foreach (['gift_source','gift_type','payment_method','schedule'] as $key) {
            if ($plan[$key]!=='any') $parts[]=ucfirst(str_replace('_',' ',$key.' = '.$plan[$key]));
        }
        foreach ($plan['thresholds'] as $test) {
            $money=in_array($test['field'],['gift','net','largest','lifetime'],true);
            $parts[]=ucfirst(str_replace('_',' ',$test['field'])).' '.self::GIFT_OPERATORS[$test['operator']].' '.($money?'$':'').$test['value'];
        }
        if ($plan['cadence']!=='none') $parts[]='At least one gift in each of '.$period['buckets'].' full calendar '.$plan['cadence'].($period['buckets']===1?'':'s');
        return implode(' · ',$parts);
    }

    private function giftValues(array $row, int $overall): array
    {
        $gifts=(int)$row['gifts'];
        $people=(int)$row['people'];
        $donors=(int)($row['donors']??$people);
        $net=(int)$row['net'];
        $values=['connections'=>number_format($people),'gifts'=>number_format($gifts),'net'=>givingUsd($net),
            'average'=>givingUsd($gifts?(int)round($net/$gifts):null),'per_donor'=>givingUsd($donors?(int)round($net/$donors):null),
            'largest'=>givingUsd(isset($row['largest'])?(int)$row['largest']:null),'smallest'=>givingUsd(isset($row['smallest'])?(int)$row['smallest']:null),
            'share'=>$overall?number_format(100*$net/$overall,1).'%':'—'];
        foreach (['gross','fees'] as $key) {
            $known=(int)$row[$key.'_known'];
            $values[$key]=givingUsd($known?(int)$row[$key]:null);
            if ($known<$gifts) $values[$key].=' ('.number_format($known).' of '.number_format($gifts).' gifts)';
        }
        return $values;
    }

    private function giftReport(array $plan, array $period, string $asOf, array $metrics, ?callable $cancelled): array
    {
        [$sql,$params]=$this->giftQuery($plan,$period);
        $group=$plan['group_by'];
        $metric=$plan['metric'];
        [$total,$groups]=$this->store->transaction(function() use ($sql,$params,$group,$cancelled) {
            $total=$this->giftTotals($sql,$params);
            if ($cancelled && $cancelled()) throw new AiCoachModelFailure('cancelled');
            return [$total,$group==='none'?[]:$this->giftBreakdown($sql,$params,$group)];
        });
        $values=$this->giftValues($total,(int)$total['net']);
        $population=match ($plan['cohort']) {
            'donors'=>'Donors','all'=>'Connections','no_gifts'=>'Connections without a gift in this period',
            'never'=>'Connections who have never given','first_time'=>'First-time donors','repeat'=>'Repeat donors',
            'returning'=>'Returning donors','retained'=>'Retained donors','lapsed'=>'Lapsed donors',
            'increased'=>'Connections giving more','decreased'=>'Connections giving less',
        };
        $names=['connections'=>'Connections','gifts'=>'Gifts','net'=>'Net giving','average'=>'Average gift','largest'=>'Largest gift',
            'smallest'=>'Smallest gift','fees'=>'Processing fees','gross'=>'Gross giving','per_donor'=>'Average per donor','share'=>'Share of net giving'];
        $calculations=['Population'=>'Each current, unarchived connection counts once. Gift dates use the saved donation date. Amounts are in USD.'];
        $limitations=['Only posted donations linked to these connections are counted. Pending payments and unmatched gifts are excluded.'];
        if ($plan['schedule']!=='any') $limitations[]='Schedule filters use the latest published, current schedules. A schedule alone does not establish a payment.';
        if ($plan['cadence']!=='none') $calculations['Continuity']='Each complete calendar '.$plan['cadence'].' must contain a qualifying gift. Extra gifts cannot fill a skipped period.';
        if (in_array($plan['cohort'],['first_time','repeat','returning'],true)) {
            $calculations['Giving history']=match ($plan['cohort']) {
                'first_time'=>'The first recorded gift falls within the period. Totals include all qualifying gifts in that period.',
                'repeat'=>'At least two qualifying gifts in the selected period.',
                'returning'=>'At least one previous gift and at least one qualifying gift during this period.',
            };
        }
        if (in_array($metric,['retention','change'],true)||in_array($plan['cohort'],['retained','lapsed','increased','decreased'],true)) {
            $calculations['Previous period']=$period['prior']->format('M j, Y').' to '.$period['start']->modify('-1 day')->format('M j, Y').'. Retained donors gave in both periods. Lapsed donors gave only in the previous one.';
        }
        if (in_array($metric,['fees','gross'],true)) $limitations[]='Amounts cover only gifts with recorded values. Missing amounts are shown as unknown.';
        $tables=[];
        $queries=[];
        $columns=static fn(array $labels)=>array_map(static fn($key,$label)=>compact('key','label'),array_keys($labels),$labels);
        $summary=$population.' matching these conditions — '.$values['connections'].'.';
        if ($metric==='connections' && $plan['cadence']!=='none') {
            $n=$period['buckets'];
            $summary=$values['connections'].' '.((int)$total['people']===1?'connection':'connections').' gave in each of the '.$n.' full '.$plan['cadence'].($n===1?'':'s').' shown.';
        } elseif ($metric==='retention') {
            $prior=(int)$total['prior_donors'];
            $retained=(int)$total['retained'];
            $summary=$prior?number_format($retained).' of '.number_format($prior).' previous donors gave again ('.number_format(100*$retained/$prior,1).'% retention).'
                :'There were no previous donors to use as a retention baseline.';
        } elseif ($metric==='change') {
            $before=(int)$total['previous_net'];
            $delta=(int)$total['net']-$before;
            $summary='Net giving '.($delta===0?'was unchanged at '.$values['net']:($delta>0?'rose':'fell').' by '.givingUsd(abs($delta))
                .($before?' ('.number_format(100*abs($delta)/$before,1).'%)':'').', from '.givingUsd($before).' to '.$values['net']).'.';
        } elseif ($metric==='list') {
            $count=(int)$total['people'];
            $limit=$plan['top']?min($count,$plan['top']):$count;
            $title=($plan['top']?'Top '.$limit.' connections':'Connections').' by '.str_replace('_',' ',$plan['rank_by']);
            $queries[]=['tool'=>'giving','plan'=>$plan,'as_of'=>$asOf,'timezone'=>$period['timezone']];
            $tables[]=['id'=>'query_0_contacts','title'=>$title,'total'=>$limit,'rows'=>[],
                'columns'=>$columns(['name'=>'Name','email'=>'Email','gifts'=>'Gifts','net'=>'Net giving','largest'=>'Largest gift',
                    'lifetime'=>'Lifetime giving','first_gift'=>'First gift','last_gift'=>'Last gift'])];
            $limitations[]='The list is read from current records when opened. First gift, last gift and lifetime giving cover the full ledger.';
        } elseif ($metric==='share') {
            $summary='Share of '.$values['net'].' in net giving by '.str_replace('_',' ',$group).'.';
        } elseif ($metric!=='connections') {
            $summary=$names[$metric].' — '.$values[$metric].'. '.$population.' — '.$values['connections'].'.';
            if (in_array($metric,['average','per_donor','largest','smallest','fees','gross'],true)&&$values[$metric][0]!=='$')
                $summary=(int)$total['gifts']?'No matching gifts have a recorded value for '.strtolower($names[$metric]).'.':'No matching donations were recorded for this period.';
        }
        if ($metric!=='list' && $metric!=='retention' && $metric!=='change') {
            $labels=array_intersect_key($names,array_flip(['connections','gifts','net','average',$metric]));
            $rows=[];
            if ($group==='none') {
                $rows[]=array_intersect_key($values,$labels);
            } else {
                $labels=['label'=>ucfirst(str_replace('_',' ',$group))]+$labels;
                foreach (array_slice($groups,0,100) as $row) {
                    $rows[]=['label'=>$row['label']]+array_intersect_key($this->giftValues($row,(int)$total['net']),$labels);
                }
                if (count($groups)>100) $limitations[]='Showing the first 100 groups. The overall result uses every matching gift.';
                $calculations['Groups']='Each group counts distinct matching connections. A donor can appear in several payment or date groups.';
            }
            $tables[]=['id'=>'giving_summary','title'=>$population,'columns'=>$columns($labels),'rows'=>$rows];
        }
        return ['purpose'=>'audience-ai','mode'=>'analytics','operation'=>'analyze','interpretation'=>'calculated',
            'summary'=>$summary,'observations'=>[],'recommendations'=>[],'reason'=>'','message'=>'Answer ready','telemetry'=>$metrics,
            'evidence'=>['window'=>$this->window,'scope_description'=>$this->giftScope($plan,$period),'facts'=>[],'series'=>[],
                'tables'=>$tables,'queries'=>$queries,'includes_samples'=>false,'calculations'=>$calculations,'limitations'=>$limitations]];
    }

    /** Resolve identities on demand for the owner only. Never persist names or send ledger rows to AI. */
    public function donationPage(array $query, int $offset, int $size, string $role): array
    {
        audienceAiRequireGivingAccess($role);
        $plan=$this->validateGiftPlan($query['plan']);
        if ($plan['metric']!=='list'||$offset<0||$offset>1000000) throw new InvalidArgumentException('Choose a valid donor results page.');
        $size=audiencePageSize(['per_page'=>$size],'per_page',100);
        $period=audienceAiDonationPeriod($plan,$this->window,$query['timezone'],$query['as_of']);
        [$sql,$params]=$this->giftQuery($plan,$period);
        $total=(int)$this->giftTotals($sql,$params)['people'];
        if ($plan['top']) $total=min($total,$plan['top']);
        if ($offset>=$total) $offset=max(0,(int)ceil($total/$size)-1)*$size;
        $limit=min($size,$total-$offset);
        $rank=$plan['rank_by'];
        $rows=$this->store->all($sql."SELECT /*+ MAX_EXECUTION_TIME(6000) */ TRIM(CONCAT(c.first_name,' ',c.last_name)) name,c.email,
            m.gifts,m.net,m.largest,m.lifetime,m.first_gift,m.last_gift FROM matched m JOIN marketing_contacts c ON c.id=m.id
            ORDER BY m.$rank DESC,m.id ASC LIMIT $limit OFFSET $offset",$params);
        $zone=new DateTimeZone($query['timezone']);
        foreach ($rows as &$row) {
            foreach (['net','largest','lifetime'] as $key) $row[$key]=givingUsd(isset($row[$key])?(int)$row[$key]:null);
            foreach (['first_gift','last_gift'] as $key) $row[$key]=$row[$key]?(new DateTimeImmutable($row[$key],new DateTimeZone('UTC')))->setTimezone($zone)->format('M j, Y'):'—';
        }
        unset($row);
        return compact('total','offset','rows');
    }
}
