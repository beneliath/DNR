<?php
declare(strict_types=1);

const AUDIENCE_AI_GIVING_QUESTIONS = [
    'change'=>'How did net giving change?',
    'fees'=>'How much did we pay in processing fees?',
    'recurring'=>'What share of net giving came from recurring gifts?',
];

function audienceAiCanAnalyzeGiving(string $role): bool
{
    return in_array($role,['admin','editor'],true);
}

function audienceAiRequireGivingAccess(string $role): void
{
    if (!audienceAiCanAnalyzeGiving($role)) {
        throw new DomainException('Giving analysis requires an editor or administrator.');
    }
}

function audienceAiGivingWindow(array $input): array
{
    require_once __DIR__.'/audience_giving_dashboard.php';
    $zone = new DateTimeZone(validateUserTimezone($input['timezone'] ?? '') ?? 'UTC');
    // Keep the dates that were actually applied, including across a day boundary.
    return givingWindow(['range'=>'custom']+$input, new DateTimeImmutable('now',$zone));
}

/** Only aggregate results go into the saved answer. No contact rows or donor identifiers. */
function audienceAiGivingReport(string $topic,array $g,array $w): array
{
    $percent = static fn(int $amount,int $total): string => $total ? number_format(100*$amount/$total,1).'%' : '—';
    $period = static fn($start,$end): string => $start->format('M j, Y').' – '.$end->format('M j, Y');
    $dates = $period($w['start'],$w['end']);
    $current = $g['net'];
    $count = $g['count'];
    $limitations = [];
    if (!empty($g['pendingCount'])) {
        $limitations[] = 'The selected period includes '.number_format($g['pendingCount']).' pending ACH '
            .($g['pendingCount']===1?'gift':'gifts').' totaling '.givingUsd($g['pendingNet']).' net, subject to bank clearance.';
    }
    if ($topic==='change') {
        $prior = $g['previous'];
        $diff = $current-$prior;
        $summary = $diff===0 ? 'Net giving was unchanged at '.givingUsd($current).'.'
            : 'Net giving '.($diff>0?'rose':'fell').' by '.givingUsd(abs($diff))
                .($prior ? ' ('.$percent(abs($diff),$prior).')' : '').', from '.givingUsd($prior).' to '.givingUsd($current).'.';
        if (!$prior) $limitations[] = 'There was no net giving in the comparison period, so a percentage change is unavailable.';
        $title = 'Giving by period';
        $columns = ['period'=>'Period','gifts'=>'Donations','net'=>'Net giving','average'=>'Average gift'];
        $row = static fn(string $period,int $gifts,int $net): array => ['period'=>$period,'gifts'=>number_format($gifts),
            'net'=>givingUsd($net),'average'=>givingUsd($gifts ? (int)round($net/$gifts) : null)];
        $rows = [$row($dates,$count,$current),$row($period($w['from'],$w['to']),$g['priorCount'],$prior)];
        $calculation = 'Average gift divides net giving by the number of donations. Change uses the comparison period as the baseline.';
    } elseif ($topic==='fees') {
        $known = $g['known'];
        $summary = $known ? 'Processing fees totaled '.givingUsd($g['fees'])
            .($g['gross'] ? ', or '.$percent($g['fees'],$g['gross']).' of gross giving.' : '.')
            : 'No gifts in this period have recorded fee details.';
        if ($known && $known<$count) $summary .= ' This covers only '.number_format($known).' of '.number_format($count).' gifts.';
        $title = 'Gifts with recorded fees';
        $columns = ['coverage'=>'Gifts covered','gross'=>'Gross giving','fees'=>'Fees','net'=>'After fees'];
        $rows = [['coverage'=>number_format($known).' of '.number_format($count),'gross'=>givingUsd($known ? $g['gross'] : null),
            'fees'=>givingUsd($known ? $g['fees'] : null),'net'=>givingUsd($known ? $g['gross']-$g['fees'] : null)]];
        $calculation = 'The fee rate divides processing fees by gross giving for gifts with both amounts recorded. Gifts with missing fees are excluded.';
    } elseif ($topic==='recurring') {
        $types = $g['groups']['Gift Type'];
        $recurring = $types['Recurring'] ?? 0;
        $unknown = $types['Unspecified'] ?? 0;
        if (!$current) {
            $summary = 'Net giving was zero, so the recurring share is unavailable.';
        } elseif ($unknown===$current) {
            $summary = 'Gift type was unavailable for all '.givingUsd($current).' in net giving, so the recurring share is unknown.';
        } else {
            $summary = ($unknown ? 'Identified recurring gifts' : 'Recurring gifts').' contributed '.givingUsd($recurring)
                .' of '.givingUsd($current).' in net giving ('.$percent($recurring,$current).').';
            if ($unknown) $summary .= ' Gift type was unavailable for '.givingUsd($unknown).'.';
        }
        $title = 'Net giving by gift type';
        $columns = ['type'=>'Gift type','net'=>'Net giving','share'=>'Share of total'];
        $rows = [];
        foreach ($types as $type=>$amount) $rows[] = ['type'=>$type,'net'=>givingUsd($amount),'share'=>$percent($amount,$current)];
        $calculation = 'Each share uses total net giving for the selected period, including gifts of unspecified type. Future scheduled gifts are excluded.';
    } else throw new InvalidArgumentException('Choose a supported giving report.');
    if (!$count && ($topic!=='change' || !$g['priorCount'])) $summary = 'No donations were recorded for the selected period.';
    $table = ['id'=>'giving_'.$topic,'title'=>$title,'columns'=>[],'rows'=>$rows];
    foreach ($columns as $key=>$label) $table['columns'][] = compact('key','label');
    return ['summary'=>$summary,'tables'=>$rows ? [$table] : [],'calculations'=>[$title=>$calculation],'limitations'=>$limitations];
}
