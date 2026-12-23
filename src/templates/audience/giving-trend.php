<?php
$series=$basis==='gross' ? $g['grossTimeline'] : $g['timeline'];
$peak=max(array_column($series,0));
$high=max(array_column($series,1));
$width=900/count($series);
$monthly=$w['days']>120;
$points=[];
foreach (array_values($series) as $n=>[$qty,$amt]) $points[]=sprintf('%.2f,%.2f',($n+0.5)*$width,165-155*$amt/max(1,$high));
?>
<div class="giving-key"><span>▮ Donations · peak <?= number_format($peak) ?></span><span>━ <?= ucfirst($basis) ?> giving · peak <?= givingUsd($high) ?></span></div>
<div class="giving-trend">
<svg class="giving-plot" role="img" aria-label="Donation Counts and <?= ucfirst($basis) ?> Amounts with Independent Scales" viewBox="0 0 900 170" preserveAspectRatio="none">
    <?php foreach ([10,62,114,165] as $y): ?><path d="M0 <?= $y ?>h900" stroke="currentColor" opacity=".16"/><?php endforeach; ?>
    <?php $x=0; foreach ($series as [$qty,$amt]): $height=155*$qty/max(1,$peak); ?>
        <rect class="giving-bar" x="<?= $x+0.1*$width ?>" y="<?= 165-$height ?>" width="<?= $width*0.8 ?>" height="<?= $height ?>" rx="1" fill="currentColor"/>
    <?php $x+=$width; endforeach; ?>
    <polyline class="amount-halo" points="<?= implode(' ',$points) ?>" fill="none" stroke-linejoin="round" vector-effect="non-scaling-stroke"/>
    <polyline class="amount-line" points="<?= implode(' ',$points) ?>" fill="none" stroke-width="2.5" stroke-linejoin="round" vector-effect="non-scaling-stroke"/>
    <?php $x=0; foreach ($series as $day=>[$qty,$amt]):
        $date = new DateTimeImmutable($monthly ? $day.'-01' : $day, $w['today']->getTimezone()); ?>
        <rect class="giving-hit" x="<?= $x ?>" width="<?= $width ?>" height="170" fill="transparent"
              data-bin="<?= $date->format($monthly ? 'Y-m' : 'Y-m-d') ?>" data-date="<?= $date->format($monthly ? 'F Y' : 'D, M j, Y') ?>"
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
    </div>
</div>
</div>
<div class="giving-key"><span><?= $fmtDay($w['start']) ?></span><span><?= $fmtDay($w['end']) ?></span></div>
