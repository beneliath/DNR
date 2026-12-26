<?php
$series=$basis==='gross' ? $g['grossTimeline'] : $g['timeline'];
$peak=max(array_column($series,0));
$priorSeries = $g['comparison'][$basis] ?? [];
if ($basis==='gross' && empty($g['comparison']['known']) && !empty($g['priorCount'])) $priorSeries=[];
$currentPeak=max(array_column($series,1));
$priorPeak=max($priorSeries ?: [0]);
$high=max(1,$currentPeak,$priorPeak);
$width=900/count($series);
$monthly=$w['days']>120;
$points=$soloPoints=[];
$priorPath = $priorLabels = [];
$draw = 'M';
foreach (array_keys($series) as $n=>$key) {
    if (!isset($priorSeries[$key])) { $draw='M'; continue; }
    $range=$g['comparison']['ranges'][$key];
    $dateLabel=$fmtDay(new DateTimeImmutable($range['from']));
    if ($range['to']!=$range['from']) $dateLabel.=' – '.$fmtDay(new DateTimeImmutable($range['to']));
    $priorLabels[$key]=$dateLabel.' · '.givingUsd($priorSeries[$key]);
    $priorPath[]=sprintf('%s%.2f,%.2f',$draw,($n+0.5)*$width,165-155*$priorSeries[$key]/$high);
    $draw='L';
}
foreach (array_values($series) as $n=>[$qty,$amt]) {
    $x=($n+0.5)*$width;
    $points[]=sprintf('%.2f,%.2f',$x,165-155*$amt/$high);
    if ($priorPeak>$currentPeak && $currentPeak) $soloPoints[]=sprintf('%.2f,%.2f',$x,165-155*$amt/$currentPeak);
}
?>
<div class="giving-key">
    <span class="giving-count-key">Donations · peak <?= number_format($peak) ?></span>
    <div class="giving-amount-keys">
        <span class="giving-amount-key"><?= ucfirst($basis) ?> giving · peak <?= givingUsd($currentPeak) ?></span>
        <?php if ($priorPath): ?><span class="giving-comparison-key">Comparison<?= $basis==='gross' && $g['comparison']['known']<$g['priorCount'] ? ' (partial)' : '' ?> · peak <?= givingUsd($priorPeak) ?></span><?php endif; ?>
    </div>
</div>
<div class="giving-trend">
<svg class="giving-plot" role="img" aria-label="Donation Counts and <?= ucfirst($basis) ?> Amounts with Independent Scales" viewBox="0 0 900 170" preserveAspectRatio="none">
    <?php foreach ([10,62,114,165] as $y): ?><path d="M0 <?= $y ?>h900" stroke="currentColor" opacity=".16"/><?php endforeach; ?>
    <?php $x=0; foreach ($series as [$qty,$amt]): $height=155*$qty/max(1,$peak); ?>
        <rect class="giving-bar" x="<?= $x+0.1*$width ?>" y="<?= 165-$height ?>" width="<?= $width*0.8 ?>" height="<?= $height ?>" rx="1" vector-effect="non-scaling-stroke"/>
    <?php $x+=$width; endforeach; ?>
    <?php if (count($points)===1): ?><circle class="giving-single-point" cx="450" cy="<?= explode(',',$points[0])[1] ?>" r="5"/><?php endif; ?>
    <polyline class="amount-halo" points="<?= implode(' ',$points) ?>" fill="none" stroke-linejoin="round" vector-effect="non-scaling-stroke"/>
    <polyline class="amount-line" <?php if ($soloPoints): ?>data-solo-points="<?= implode(' ',$soloPoints) ?>" <?php endif; ?>points="<?= implode(' ',$points) ?>" fill="none" stroke-width="2.5" stroke-linejoin="round" vector-effect="non-scaling-stroke"/>
    <?php if ($priorPath):
        $comparisonPath = implode(' ',$priorPath).(count($priorPath)===1 ? 'h5' : '');
    ?>
    <g class="giving-comparison" fill="none" stroke-linejoin="round" stroke-dasharray="8 5">
        <path class="giving-comparison-halo" d="<?= $comparisonPath ?>" stroke-width="6" vector-effect="non-scaling-stroke"/>
        <path class="giving-comparison-line" d="<?= $comparisonPath ?>" stroke-width="3" vector-effect="non-scaling-stroke"/>
    </g>
    <?php endif; ?>
    <?php $x=0; foreach ($series as $day=>[$qty,$amt]):
        $date = new DateTimeImmutable($monthly ? $day.'-01' : $day, $w['today']->getTimezone()); ?>
        <rect class="giving-hit" x="<?= $x ?>" width="<?= $width ?>" height="170" fill="transparent"
              data-bin="<?= $date->format($monthly ? 'Y-m' : 'Y-m-d') ?>" data-date="<?= $date->format($monthly ? 'F Y' : 'D, M j, Y') ?>"
              <?php if ($priorPath): ?>data-comparison="<?= $h($priorLabels[$day]??'No corresponding date') ?>"<?php endif; ?>
              data-gifts="<?= number_format($qty).($qty===1?' gift':' gifts') ?>" data-amount="<?= givingUsd($amt).' '.$basis ?>"/>
    <?php $x+=$width; endforeach; ?>
</svg>
<input type="range" aria-label="Giving by <?= $monthly ? 'Month' : 'Day' ?>" aria-controls="giving-trend-gifts" aria-haspopup="dialog"
       aria-description="Use the arrow keys to select a period, then press Enter to view gifts."
       min="0" max="<?= count($series)-1 ?>" value="<?= count($series)-1 ?>" hidden>
<div class="giving-inspect" aria-hidden="true" hidden>
    <div class="giving-tooltip">
        <strong data-giving-date></strong>
        <span data-giving-gifts></span>
        <span data-giving-amount></span>
        <?php if ($priorPath): ?><small data-giving-comparison></small><?php endif; ?>
    </div>
</div>
</div>
<div class="giving-key giving-dates">
    <div role="group" aria-label="Selected Period">
        <time datetime="<?= $w['start']->format('Y-m-d') ?>"><?= $fmtDay($w['start']) ?></time>
        <time datetime="<?= $w['end']->format('Y-m-d') ?>"><?= $fmtDay($w['end']) ?></time>
    </div>
    <?php if ($priorPath): ?>
    <div class="giving-comparison-dates" role="group" aria-label="Comparison Period">
        <time datetime="<?= $w['from']->format('Y-m-d') ?>"><?= $fmtDay($w['from']) ?></time>
        <time datetime="<?= $w['to']->format('Y-m-d') ?>"><?= $fmtDay($w['to']) ?></time>
    </div>
    <?php endif; ?>
</div>
