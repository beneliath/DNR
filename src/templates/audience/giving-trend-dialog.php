<?php
$giftsUrl = $url(['view'=>'analytics','section'=>'giving','api'=>'trend_gifts','range'=>'custom',
    'start'=>$givingParams['start'],'end'=>$givingParams['end'],'scope'=>$givingParams['scope']]);
$giftPeriod = $monthly ? 'Month' : 'Day';
?>
<dialog id="giving-trend-gifts" class="audience-wide-dialog" aria-labelledby="giving-trend-title" data-gifts-url="<?= $h($giftsUrl) ?>">
    <form method="dialog" class="dialog-heading">
        <div class="giving-gift-navigation">
            <button type="button" data-giving-previous aria-label="Previous <?= $giftPeriod ?>" aria-keyshortcuts="ArrowLeft" title="Previous <?= $giftPeriod ?>">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 12H4m7-7-7 7 7 7"/></svg>
            </button>
            <h2 id="giving-trend-title" aria-live="polite">Gifts</h2>
            <button type="button" data-giving-next aria-label="Next <?= $giftPeriod ?>" aria-keyshortcuts="ArrowRight" title="Next <?= $giftPeriod ?>">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 12h16m-7-7 7 7-7 7"/></svg>
            </button>
        </div>
        <span class="giving-gift-legend">
            <span>
                <span><?php audienceRecurringBadge('recurring',legend:true); ?>Recurring</span>
                <span><span class="giving-mail-badge giving-thanked-badge" aria-hidden="true"><?php audienceNavIcon('mail'); ?></span>Thanked</span>
                <span><span class="giving-mail-badge giving-no-email-badge" aria-hidden="true"><?php audienceNavIcon('mail-off'); ?></span>No Email Address</span>
                <span><span class="giving-mail-badge giving-cleaned-badge" aria-hidden="true"><?php audienceNavIcon('mail-alert'); ?></span>Cleaned</span>
            </span>
            <span role="group" aria-label="Manually Recurring">
                <span class="giving-manual-prefix">Manually Recurring:</span>
                <?php foreach (GIVING_MANUAL_FREQUENCIES as $frequency): ?>
                    <span><?php audienceRecurringBadge($frequency,legend:true); ?><?= $frequency === 'annually' ? 'Annual' : $h(ucfirst($frequency)) ?></span>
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
                aria-description="Open Connections in a new tab for donors with an unthanked posted gift shown here, excluding Cleaned and No Email Address">
                <span>Segment Unthanked (<span data-unthanked-count></span>)</span> <span aria-hidden="true">↗</span>
            </a>
        </div>
    </div>
</dialog>
<dialog id="giving-thank-you-match" aria-labelledby="thanks-match-title">
    <form method="dialog" class="dialog-heading">
        <h2 id="thanks-match-title">Why This Gift Is Marked as Thanked</h2>
        <button type="submit" aria-label="Close Explanation" autofocus>×</button>
    </form>
    <dl>
        <dt>Gift</dt><dd data-thanks-gift></dd>
        <dt>Latest Thank-You Sent</dt><dd data-thanks-sent></dd>
    </dl>
    <p data-thanks-source></p>
    <p>A sent thank-you covers every earlier posted gift. The envelope confirms sending only. It cannot confirm delivery or which gifts the writer meant.</p>
    <a class="audience-button" target="_blank" rel="noopener" href="audience.php">View Correspondence ↗</a>
</dialog>
