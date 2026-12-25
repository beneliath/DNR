<?php
$methodTotal = array_sum($methods);
$keys = array_keys($methods);
$amounts = array_values($methods);
// Center the two groups of slices on 3 and 9 o'clock. Each upper and lower
// pair leaves the ring vertically, then curves away from the other label.
$slots = [2=>['right',1], 0=>['right',2], 4=>['right',3],
          5=>['left',3],  1=>['left',2],  3=>['left',1]];
$rightTotal = $amounts[0] + ($amounts[2] ?? 0) + ($amounts[4] ?? 0);
$offset = 25 - 50*$rightTotal/$methodTotal;
$slices = $anchors = [];
$callouts = strlen(givingUsd(max($methods)))<=11;
foreach ($slots as $index=>[$side,$row]) {
    if (!isset($keys[$index])) continue;
    $method = $keys[$index];
    $share = 100*$methods[$method]/$methodTotal;
    $angle = ($offset+$share/2)*3.6-90;
    $distance = count($methods)>1 ? 6 : 0;
    $dx = round($distance*cos(deg2rad($angle)),2);
    $dy = round($distance*sin(deg2rad($angle)),2);
    $href = $giftSegmentUrl($method,$basis);
    $sign = $side==='right' ? 1 : -1;
    // The largest slice on each side spans the horizontal axis. Keep its
    // connector inside the middle band, clear of the upper and lower pairs.
    if ($row===2) $angle = $side==='right' ? min($angle,10) : max($angle,170);
    $x = round(59*cos(deg2rad($angle)),2);
    $y = round(59*sin(deg2rad($angle)),2);
    // The chart is 280 units wide, with labels starting at ±78 on each side.
    $endX = $sign*74;
    $endY = ($row-2)*72;
    // All control points stay within the connector's own bounds. The final
    // tangent is horizontal where the curve meets the amount.
    if ($row===2) {
        $line = "M$x $y C".($sign*65)." $y ".($sign*68)." 0 $endX 0";
    } else {
        // Use the legend if a pair is too close or a slice approaches the middle band.
        if (($row-2)*$y<22 || (isset($anchors[$row]) && $anchors[$row]-$x<8)) $callouts=false;
        $anchors[$row] = $x;
        $bendX = round($x+($endX-$x)/3,2);
        $line = "M$x $y C$x $endY $bendX $endY $endX $endY";
    }
    $slices[$method] = compact('share','offset','side','row','line','dx','dy','href');
    $offset += $share;
}
?>
<div class="giving-method-chart<?= $callouts?' giving-method-callouts':'' ?>">
    <svg aria-hidden="true" viewBox="-60 -60 120 120" fill="none">
        <?php foreach ($slices as $method=>$slice): $sliceId='giving-'.$basis.'-'.$method; ?>
        <defs>
            <circle id="<?= $h($sliceId) ?>" r="45" pathLength="100" transform="rotate(-90)" stroke-width="30"
                stroke-dasharray="<?= $slice['share'] ?> <?= 100-$slice['share'] ?>" stroke-dashoffset="<?= -$slice['offset'] ?>"/>
        </defs>
        <a class="giving-method-<?= $h($method) ?>" data-giving-method="<?= $h($method) ?>"
            href="<?= $h($slice['href']) ?>" target="_blank" rel="noopener" tabindex="-1">
            <title><?= GIVING_PAYMENT_METHODS[$method] ?> · View Donors in a New Tab</title>
            <!-- Keep the original hit area in place while the visible slice moves. -->
            <use href="#<?= $h($sliceId) ?>" stroke="transparent"/>
            <?php if ($callouts): ?>
            <use href="#<?= $h($sliceId) ?>-line" stroke="transparent" stroke-width="6"/>
            <?php endif; ?>
            <g transform="translate(<?= $slice['dx'] ?> <?= $slice['dy'] ?>)" stroke-width="1.5">
                <use href="#<?= $h($sliceId) ?>"/>
                <?php if ($callouts): ?>
                <path id="<?= $h($sliceId) ?>-line" d="<?= $slice['line'] ?>" vector-effect="non-scaling-stroke"/>
                <?php endif; ?>
            </g>
        </a>
        <?php endforeach; ?>
    </svg>
    <?php foreach ($methods as $method=>$amount): $slice=$slices[$method]; ?>
    <a class="giving-method-label giving-method-<?= $h($method) ?>" data-giving-method="<?= $h($method) ?>"
        data-side="<?= $slice['side'] ?>" data-row="<?= $slice['row'] ?>" href="<?= $h($slice['href']) ?>"
        target="_blank" rel="noopener" title="View <?= $h(GIVING_PAYMENT_METHODS[$method]) ?> donors in a new tab">
        <span><?= GIVING_PAYMENT_METHODS[$method] ?></span>
        <strong><?= givingUsd($amount) ?></strong>
        <span>(<?= number_format($slice['share'],2) ?>%)</span>
    </a>
    <?php endforeach; ?>
</div>
