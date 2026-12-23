<?php
$giftsUrl = $url(['view'=>'analytics','section'=>'giving','api'=>'trend_gifts','range'=>'custom',
    'start'=>$givingParams['start'],'end'=>$givingParams['end'],'scope'=>$givingParams['scope']]);
?>
<dialog id="giving-trend-gifts" class="audience-wide-dialog" aria-labelledby="giving-trend-title" data-gifts-url="<?= $h($giftsUrl) ?>">
    <form method="dialog" class="dialog-heading">
        <h2 id="giving-trend-title">Gifts</h2>
        <span class="giving-gift-legend"><span class="giving-recurring-badge" aria-hidden="true"></span>Recurring Gift</span>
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
        <p class="audience-help">Lifetime giving includes all posted net gifts for each donor. Pending ACH payments are excluded.</p>
    </div>
</dialog>
