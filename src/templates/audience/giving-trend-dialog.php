<?php
$giftsUrl = $url(['view'=>'analytics','section'=>'giving','api'=>'trend_gifts','range'=>'custom',
    'start'=>$givingParams['start'],'end'=>$givingParams['end'],'scope'=>$givingParams['scope']]);
?>
<dialog id="giving-trend-gifts" class="audience-wide-dialog" aria-labelledby="giving-trend-title" data-gifts-url="<?= $h($giftsUrl) ?>">
    <form method="dialog" class="dialog-heading">
        <h2 id="giving-trend-title">Gifts</h2>
        <span class="giving-gift-legend">
            <span>
                <span><span class="giving-recurring-badge" aria-hidden="true"></span>Recurring</span>
                <span><span class="giving-mail-badge giving-thanked-badge" aria-hidden="true"><?php audienceNavIcon('mail'); ?></span>Thanked</span>
                <span><span class="giving-mail-badge giving-no-email-badge" aria-hidden="true"><?php audienceNavIcon('mail-off'); ?></span>No Email Address</span>
            </span>
            <span role="group" aria-label="Manually Recurring">
                <span class="giving-manual-prefix">Manually Recurring:</span>
                <?php foreach (GIVING_MANUAL_FREQUENCIES as $frequency): ?>
                    <span><span class="giving-manual-badge" data-frequency="<?= $h($frequency) ?>" aria-hidden="true"><?= $h($frequency[0]) ?></span><?= $frequency === 'annually' ? 'Annual' : $h(ucfirst($frequency)) ?></span>
                <?php endforeach; ?>
            </span>
        </span>
        <button type="submit" aria-label="Close" autofocus>×</button>
    </form>
    <p role="status"></p>
    <div class="giving-gift-list" hidden>
        <div class="audience-table-scroll" tabindex="0" role="region" aria-label="Gift Details">
            <table class="data-table giving-gift-table" aria-labelledby="giving-trend-title">
                <thead><tr>
                    <th scope="col">Name</th>
                    <th scope="col" aria-sort="descending">Date &amp; Time</th>
                    <th scope="col">Payment Method</th>
                    <th scope="col">Net</th>
                    <th scope="col">Gross</th>
                    <th scope="col">Lifetime Giving</th>
                </tr></thead>
                <tbody></tbody>
            </table>
        </div>
        <div class="giving-gift-footer">
            <p class="audience-help">Lifetime giving includes all posted net gifts for each donor. Pending ACH payments are excluded.</p>
            <a class="audience-button giving-segment-unthanked" target="_blank" rel="noopener" hidden
                aria-description="Open matching connections in a new tab for donors shown here with no thank-you email during the selected period">Segment Unthanked <span aria-hidden="true">↗</span></a>
        </div>
    </div>
</dialog>
