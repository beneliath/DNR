<?php
declare(strict_types=1);

const GIVING_PAYMENT_METHODS = ['card'=>'Card','check'=>'Check','ach'=>'ACH','cash'=>'Cash','other'=>'Other','unknown'=>'Unknown'];
const GIVING_MANUAL_FREQUENCIES = ['as_of'=>'monthly', 'quarterly'=>'quarterly', 'annually'=>'annually'];

/** Preserve existing saved "as_of" filters as monthly. */
function audienceManualFrequency(string $operator): string
{
    return GIVING_MANUAL_FREQUENCIES[$operator] ?? throw new InvalidArgumentException('Choose a manual giving frequency.');
}

/** Shared eligibility for the dashboard and its donor segments. */
function audiencePendingAchCondition(string $alias): string
{
    return "($alias.source_status='pending' AND $alias.payment_method='ach'
        AND $alias.amount IS NULL AND $alias.gross_cents>$alias.fee_cents)";
}

/** Giving dates are stored in UTC; saved filters retain their chosen calendar timezone. */
function audienceGivingRuleDay(string $value, array $node): DateTimeImmutable
{
    if (!audienceValidDate($value) || $value < '1000-01-01' || $value > '9998-12-31') throw new InvalidArgumentException('Enter a valid giving date between 1000 and 9998.');
    $timezone = validateUserTimezone($node['timezone'] ?? 'UTC') ?? 'UTC';
    $day = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone($timezone));
    if (!$day || $day->format('Y-m-d') !== $value) throw new InvalidArgumentException('This giving date does not exist in the selected timezone.');
    return $day;
}

function audienceGivingRuleDays(string $value): int
{
    if (!ctype_digit($value) || (int)$value < 1 || (int)$value > 36500) throw new InvalidArgumentException('Enter a day count between 1 and 36500.');
    return (int)$value;
}

function audienceGivingRuleInstant(DateTimeImmutable $date): string
{
    return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}

/** The dashboard and Connections both exclude the incomplete month containing the reference date. */
function audienceManualRecurringWindow(DateTimeImmutable $asOf): array
{
    $end = $asOf->modify('first day of this month')->setTime(0, 0);
    return [$end->modify('-1 year')->setTime(0, 0), $end];
}

/** Half-open windows include every instant on the selected end date, including fractions. */
function audienceGivingRulePeriod(array $node, array &$params, bool $previous = false, bool $allowAll = false): string
{
    $period = audienceText($node, 'period', 20) ?: ($allowAll ? 'all' : 'between');
    if ($period === 'all' && $allowAll) return '';
    if ($period === 'last_days') {
        $days = audienceGivingRuleDays(audienceText($node, 'days', 10));
        $params[] = $previous ? 2 * $days : $days;
        $end = 'UTC_TIMESTAMP(6)';
        if ($previous) { $end = 'DATE_SUB(UTC_TIMESTAMP(6), INTERVAL ? DAY)'; $params[] = $days; }
        return ' AND gd.donated_at>=DATE_SUB(UTC_TIMESTAMP(6), INTERVAL ? DAY) AND gd.donated_at<'.$end;
    }
    if ($period !== 'between') throw new InvalidArgumentException('Choose a supported giving period.');
    $start = audienceGivingRuleDay(audienceText($node, 'start_date', 10), $node);
    $last = audienceGivingRuleDay(audienceText($node, 'end_date', 10), $node);
    if ($start > $last) throw new InvalidArgumentException('The giving end date must be on or after the start date.');
    $end = $last->modify('+1 day')->setTime(0, 0);
    if ($previous) {
        // Count calendar days even where a timezone's DST transition skips midnight.
        $calendarStart = new DateTimeImmutable($start->format('Y-m-d'), new DateTimeZone('UTC'));
        $calendarLast = new DateTimeImmutable($last->format('Y-m-d'), new DateTimeZone('UTC'));
        $days = (int)$calendarStart->diff($calendarLast)->days + 1;
        $end = $start;
        $start = $start->modify('-'.$days.' days')->setTime(0, 0);
    }
    $params[] = audienceGivingRuleInstant($start);
    $params[] = audienceGivingRuleInstant($end);
    return ' AND gd.donated_at>=? AND gd.donated_at<?';
}

/** Use the report's local dates even when MySQL has no named time zone tables. */
function audienceLocalGiftSql(?DateTimeImmutable $from, DateTimeImmutable $end, array &$params): string
{
    $zone=$end->getTimezone();
    $from ??= new DateTimeImmutable('1000-01-01',$zone);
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

/**
 * Consecutive gifts on one local day share a single place in the donor's
 * stack of outstanding gifts. A letter has no gift_day, so it both pops the
 * newest group and starts a fresh group for any subsequent same-day gift.
 * Sort mail first at equal timestamps so it never covers a simultaneous gift.
 * A later drop below a group's balance marks every gift in that group thanked.
 *
 * Older gifts cannot take priority over these gifts. Newer gifts CAN, so only
 * apply the report end date and fee filters after matching through the present.
 */
function audienceGiftThanksSql(string|int $since, ?int $audienceId = null, ?DateTimeImmutable $now = null, ?DateTimeZone $timezone = null): array
{
    $utc = new DateTimeZone('UTC');
    $end = $now ?? new DateTimeImmutable('now', $timezone ?? $utc);
    $from = is_int($since) ? $end->setTimezone($utc)->modify("-$since days") : new DateTimeImmutable($since, $utc);
    $params = [];
    $local = audienceLocalGiftSql($from, $end->modify('+1 second'), $params);
    $start = is_int($since) ? 'DATE_SUB(UTC_TIMESTAMP(6), INTERVAL ? DAY)' : '?';
    $through = $now ? '?' : 'UTC_TIMESTAMP(6)';
    $audience = $audienceId === null ? '' : ' AND owner.audience_id=?';
    $params[] = $since;
    if ($now) $params[] = $now->setTimezone($utc)->format('Y-m-d H:i:s.u');
    if ($audienceId !== null) $params[] = $audienceId;
    $order = 'PARTITION BY contact_id ORDER BY event_at, delta, event_id';
    $sql = "SELECT event_id AS id, contact_id, event_at AS donated_at, balance > lowest AS thanked
        FROM (
            SELECT balances.*, MIN(balance) OVER ($order ROWS BETWEEN CURRENT ROW AND UNBOUNDED FOLLOWING) AS lowest
            FROM (
                SELECT grouped.*, SUM(IF(gift_day=previous_day,0,delta)) OVER ($order ROWS UNBOUNDED PRECEDING) AS balance
                FROM (
                    SELECT events.*, LAG(gift_day) OVER ($order) AS previous_day
                    FROM (
                        SELECT d.id AS event_id, d.contact_id, d.donated_at AS event_at, 1 AS delta, DATE($local) AS gift_day
                        FROM marketing_donations d
                        UNION ALL
                        SELECT m.id, t.contact_id, m.occurred_at, -1, NULL".AudienceStore::SENT_DONOR_MAIL."
                            AND EXISTS (SELECT 1 FROM marketing_contacts recipient
                                WHERE recipient.id=t.contact_id AND recipient.audience_id=t.audience_id)
                    ) events
                    JOIN marketing_contacts owner ON owner.id=events.contact_id AND owner.deleted_at IS NULL
                    WHERE events.event_at>=$start AND events.event_at<=$through$audience
                ) grouped
            ) balances
        ) matched WHERE delta=1";
    return [$sql, $params];
}

function audienceCompileGivingRule(array $node, array &$params): string
{
    $key = $node['field']; $op = $node['operator'];
    $base = ' FROM marketing_donations gd WHERE gd.contact_id=c.id';
    if ($key === 'giving:schedule') {
        $schedules = 'SELECT 1 FROM marketing_giving_schedules gs WHERE gs.audience_id=c.audience_id AND gs.contact_id=c.id AND gs.published=1 AND gs.fresh=1';
        if ($op === 'repeat') {
            // An unavailable feed never establishes the absence of a commitment.
            return "(SELECT COUNT(*)$base)>=2 AND (EXISTS (SELECT 1 FROM marketing_giving_schedules s WHERE s.audience_id=c.audience_id AND s.published=1 AND s.fresh=1)
                OR EXISTS (SELECT 1 FROM marketing_subsplash_state s WHERE s.audience_id=c.audience_id AND JSON_EXTRACT(s.stats_json,'$.schedules')=TRUE))
                AND NOT EXISTS ($schedules AND gs.status='active')";
        }
        $condition = match ($op) {
            'new'=>"gs.status='active' AND gs.started_at BETWEEN UTC_TIMESTAMP()-INTERVAL 30 DAY AND UTC_TIMESTAMP()",
            'long_term'=>"gs.status='active' AND gs.started_at<=UTC_TIMESTAMP()-INTERVAL 1 YEAR",
            'increased','decreased'=>"gs.changed_at>=UTC_TIMESTAMP()-INTERVAL 30 DAY AND gs.amount_cents".($op==='increased'?'>':'<')."gs.previous_cents",
            'active','paused','canceled','failed'=>"gs.status='$op'",
            default=>throw new InvalidArgumentException('Choose a recurring gift filter.'),
        };
        return "EXISTS ($schedules AND $condition)";
    }
    if ($key === 'giving:history') return ($op === 'never' ? 'NOT ' : '').'EXISTS (SELECT 1'.$base.')';
    if ($key === 'giving:unthanked') {
        $dates = [];
        $bounds = audienceGivingRulePeriod($node, $dates);
        $zone = new DateTimeZone(validateUserTimezone($node['timezone'] ?? 'UTC') ?? 'UTC');
        [$status,$args] = audienceGiftThanksSql($dates[0], timezone: $zone);
        array_push($params, ...$args, ...$dates);
        $gross = $op === 'gross' ? ' AND gd.gross_cents IS NOT NULL AND gd.fee_cents IS NOT NULL' : '';
        return "c.id IN (SELECT gd.contact_id FROM ($status) gift_status
            JOIN marketing_donations gd ON gd.id=gift_status.id WHERE gift_status.thanked=0$bounds$gross)";
    }
    $value = audienceText($node, 'value', 100);
    if ($key === 'giving:manual_recurring') {
        [$start,$end] = audienceManualRecurringWindow(audienceGivingRuleDay($value, $node));
        $frequency = audienceManualFrequency($op);
        // The annual option retains every quarterly donor, including those
        // who started in the past year. Others must also qualify the year before.
        $months = $frequency === 'monthly' ? 1 : 3;
        $periods = intdiv(12, $months);
        $params[] = audienceGivingRuleInstant($start);
        $params[] = audienceGivingRuleInstant($end);
        // Use local boundaries without depending on MySQL time zone tables.
        $period = 'CASE';
        for ($i=1; $i<$periods; ++$i) {
            $period .= " WHEN gd.donated_at<? THEN $i";
            $params[] = audienceGivingRuleInstant($start->modify('+'.($i*$months).' months')->setTime(0, 0));
        }
        $coverage = "COUNT(DISTINCT $period ELSE $periods END)=$periods";
        if ($frequency === 'annually') {
            $params[] = audienceGivingRuleInstant($start->modify('-1 year')->setTime(0, 0));
            $params[] = audienceGivingRuleInstant($start);
            $coverage = "($coverage OR EXISTS (SELECT 1 FROM marketing_donations prior_gift
                WHERE prior_gift.contact_id=gd.contact_id AND prior_gift.donated_at>=? AND prior_gift.donated_at<?
                AND prior_gift.frequency IN ('one_time','recurring') GROUP BY prior_gift.contact_id
                HAVING MAX(prior_gift.frequency='recurring')=0))";
        }
        return "(EXISTS (SELECT 1$base AND gd.donated_at>=? AND gd.donated_at<?
            AND gd.frequency IN ('one_time','recurring') GROUP BY gd.contact_id
            HAVING MAX(gd.frequency='recurring')=0 AND $coverage)
            AND NOT EXISTS (SELECT 1 FROM marketing_giving_schedules gs
                WHERE gs.audience_id=c.audience_id AND gs.contact_id=c.id AND gs.published=1 AND gs.fresh=1 AND gs.status='active'))";
    }
    if ($key === 'giving:payment_method' || $key === 'giving:activity') {
        $activity = $key === 'giving:activity';
        $periodParams = [];
        if ($activity) {
            if (in_array($op,['before','not_before'],true)) {
                $periodParams[] = audienceGivingRuleInstant(audienceGivingRuleDay($value, $node));
                $bounds = ' AND gd.donated_at<?';
            } else {
                $bounds = audienceGivingRulePeriod(['period'=>'between','start_date'=>$value]+$node,$periodParams);
            }
            $value = 'any';
        } else {
            $bounds = audienceGivingRulePeriod($node, $periodParams);
        }
        $bounds .= ' AND gd.donated_at<UTC_TIMESTAMP()+INTERVAL 1 SECOND';
        if ($value !== 'any' && !isset(GIVING_PAYMENT_METHODS[$value])) throw new InvalidArgumentException('Choose a gift payment method.');
        // The method, fee coverage and date must all describe the same gift.
        $condition = $op === 'gross' ? ' AND gd.gross_cents IS NOT NULL AND gd.fee_cents IS NOT NULL' : '';
        if ($value === 'unknown') $condition .= ' AND gd.payment_method IS NULL';
        elseif ($value !== 'any') { $condition .= ' AND gd.payment_method=?'; $params[] = $value; }
        array_push($params, ...$periodParams);
        $posted = "EXISTS (SELECT 1$base$condition$bounds)";
        if (!in_array($value, ['any','ach'], true)) return $posted;

        // A matched, unposted ACH gift in the completed snapshot also counts.
        // Exclude it once the ledger contains that remote ID, even after a rematch.
        $pending = audiencePendingAchCondition('gd');
        array_push($params, ...$periodParams);
        $negate = $activity && str_starts_with($op,'not_') ? 'NOT ' : '';
        return "$negate($posted OR EXISTS (
            SELECT 1 FROM marketing_subsplash_profiles gp
            JOIN marketing_subsplash_state st ON st.audience_id=gp.audience_id AND st.managed=1
            JOIN marketing_subsplash_gifts gd ON gd.audience_id=gp.audience_id AND gd.profile_id=gp.remote_id
                AND gd.run_key=JSON_UNQUOTE(JSON_EXTRACT(st.stats_json,'$.checkpoint.run'))
            WHERE gp.audience_id=c.audience_id AND gp.contact_id=c.id
                AND $pending AND gd.reason=''$bounds
                AND NOT EXISTS (SELECT 1 FROM marketing_donations pd JOIN marketing_contacts pc ON pc.id=pd.contact_id
                    WHERE pc.audience_id=gd.audience_id AND pc.deleted_at IS NULL AND pd.subsplash_id=gd.remote_id)))";
    }
    if (in_array($key, ['giving:date','giving:recurring_payment','giving:first','giving:last','giving:thank_you'], true)) {
        if ($key === 'giving:recurring_payment') {
            // The same posted gift must satisfy both the recurrence and calendar tests.
            $base .= " AND gd.frequency='recurring' AND gd.donated_at<UTC_TIMESTAMP()+INTERVAL 1 SECOND";
        }
        $expression = match ($key) {
            'giving:thank_you' => 'm.occurred_at',
            'giving:first' => '(SELECT MIN(gd.donated_at)'.$base.')',
            'giving:last' => '(SELECT MAX(gd.donated_at)'.$base.')',
            default => 'gd.donated_at',
        };
        if (in_array($op, ['last_days','older_days'], true)) {
            $params[] = audienceGivingRuleDays($value);
            $condition = $op === 'older_days' ? "$expression<DATE_SUB(UTC_TIMESTAMP(6), INTERVAL ? DAY)"
                : "($expression>=DATE_SUB(UTC_TIMESTAMP(6), INTERVAL ? DAY) AND $expression<=UTC_TIMESTAMP(6))";
        } else {
            $start = audienceGivingRuleDay($value, $node);
            if ($op === 'between' || $op === 'not_between') {
                $last = audienceGivingRuleDay(audienceText($node, 'end_date', 10), $node);
                if ($last < $start) throw new InvalidArgumentException('The giving end date must be on or after the start date.');
            } else $last = $start;
            if ($op === 'before') { $condition = "$expression<?"; $params[] = audienceGivingRuleInstant($start); }
            elseif ($op === 'after') { $condition = "$expression>=?"; $params[] = audienceGivingRuleInstant($start->modify('+1 day')->setTime(0, 0)); }
            else {
                $condition = "($expression>=? AND $expression<?)";
                $params[] = audienceGivingRuleInstant($start);
                $params[] = audienceGivingRuleInstant($last->modify('+1 day')->setTime(0, 0));
            }
        }
        return match ($key) {
            'giving:thank_you' => ($op==='not_between' ? 'NOT ' : '').'EXISTS (SELECT 1'.AudienceStore::SENT_DONOR_MAIL_FOR_CONTACT.' AND '.$condition.')',
            'giving:date','giving:recurring_payment' => 'EXISTS (SELECT 1'.$base.' AND '.$condition.')',
            default => $condition,
        };
    }
    if ($key === 'giving:change') {
        $current = '(SELECT COALESCE(SUM(gd.amount),0)'.$base.audienceGivingRulePeriod($node, $params).')';
        $previous = '(SELECT COALESCE(SUM(gd.amount),0)'.$base.audienceGivingRulePeriod($node, $params, true).')';
        $comparison = match ($op) { 'increased'=>'>', 'decreased'=>'<', 'unchanged'=>'=' };
        return "$current $comparison $previous";
    }
    $aggregate = match ($key) { 'giving:count'=>'COUNT(*)', 'giving:largest'=>'COALESCE(MAX(gd.amount),0)', default=>'COALESCE(SUM(gd.amount),0)' };
    $window = match ($key) { 'giving:period_total'=>audienceGivingRulePeriod($node, $params), 'giving:count'=>audienceGivingRulePeriod($node, $params, allowAll: true), default=>'' };
    if ($key === 'giving:count') {
        if (!preg_match('/^\d{1,15}$/D', $value)) throw new InvalidArgumentException('Enter a whole gift count of zero or more.');
    } elseif (!preg_match('/^\d{1,20}(?:\.\d{1,2})?$/D', $value)) throw new InvalidArgumentException('Enter a giving amount of zero or more with up to two decimal places.');
    $params[] = $value;
    $comparison = match ($op) { 'is'=>'=', 'is_not'=>'<>', 'gt'=>'>', 'gte'=>'>=', 'lt'=>'<', 'lte'=>'<=' };
    return '(SELECT '.$aggregate.$base.$window.") $comparison CAST(? AS DECIMAL(32,2))";
}
