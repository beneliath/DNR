<?php
$donationRecovery = $error !== '' && in_array($_POST['action'] ?? '', ['save_donation', 'delete_donation'], true);
$donationValues = [];
if ($donationRecovery) {
    foreach (['donation_id', 'version', 'donation_date', 'donation_amount', 'donation_timezone'] as $key) {
        $donationValues[$key] = is_scalar($_POST[$key] ?? null) ? mb_substr((string)$_POST[$key], 0, 100) : '';
    }
}
$donationZone = userDisplayTimezoneName();
?>
<?php if ($givingManaged): ?><p class="audience-help">Giving history is synchronized from Subsplash. Make financial corrections there; email permissions remain controlled in MessageMonkey.</p><?php endif; ?>
<?php if (!empty($schedules['rows'])): ?>
<section id="giving-recurring">
    <h2>Recurring Gifts</h2>
    <?php require __DIR__.'/giving-schedule-warning.php'; ?>
    <?php $scheduleParams=['view'=>'contact','id'=>$id,'tab'=>'giving']; require __DIR__.'/giving-schedules.php'; ?>
</section>
<?php endif; ?>
<div class="section-title">
    <h2>Giving History</h2>
    <?php if (($canManage && !$givingManaged)): ?><button type="button" class="primary" data-donation-edit="{}">Add Donation</button><?php endif; ?>
</div>
<?php if (!empty($activityDonation) && !$highlightedDonations): ?>
    <p class="audience-help">This donation is no longer in this connection’s giving history.</p>
<?php endif; ?>
<div class="person-giving-history"><div class="audience-table-scroll">
    <table class="data-table audience-table" data-mm-paginated-table>
        <thead><tr><th scope="col" aria-sort="<?= $givingDirection==='asc'?'ascending':'descending' ?>"><a href="<?= $h($url(['view'=>'contact','id'=>$id,'tab'=>'giving','giving_size'=>$givingSize,'giving_direction'=>$givingDirection==='asc'?'desc':'asc'])) ?>">Date and Time <?= $givingDirection==='asc'?'↑':'↓' ?></a></th><th scope="col" class="currency-cell"><?= !empty($extendedGiving)?'Net':'Amount' ?> (USD)</th><th scope="col" class="currency-cell">Running Total (USD)</th><th scope="col">Source</th><?php if (!empty($extendedGiving)): ?><th>Gross (USD)</th><th>Fees (USD)</th><th>Fund</th><th>Gift Type</th><?php endif; ?><?php if (($canManage && !$givingManaged)): ?><th scope="col">Actions</th><?php endif; ?></tr></thead>
        <tbody>
        <?php foreach ($givingRows as $donation):
            $matched = in_array((int)$donation['id'], $highlightedDonations ?? [], true);
            $editValues = ['donation_id'=>$donation['id'], 'version'=>$donation['version'], 'donation_amount'=>$donation['amount'],
                'donation_date'=>userDisplayInstant($donation['donated_at'])->format('Y-m-d H:i:s.uP'), 'donation_timezone'=>$donationZone];
            $encoded = $h(json_encode($editValues, JSON_THROW_ON_ERROR));
        ?>
            <tr<?= $matched?' id="giving-gift-'.(int)$donation['id'].'" class="activity-donation-match"':'' ?>>
                <td><?= $h(formatUserTimestamp($donation['donated_at'], 'M j, Y, g:i:s A')) ?>
                    <?php if ($matched && count($highlightedDonations)>1): ?>
                        <small>Possible match · <?= count($highlightedDonations) ?> gifts share this time and amount</small>
                    <?php elseif ($matched): ?><span class="sr-only">Selected gift</span><?php endif; ?>
                </td>
                <td class="currency-cell">$<?= $h(number_format((float)$donation['amount'], 2, '.', ',')) ?></td>
                <td class="currency-cell" data-giving-running-total>$<?= $h(number_format((float)$donation['running_total'], 2, '.', ',')) ?></td>
                <td><?= $h($donation['source']) ?></td>
                <?php if (!empty($extendedGiving)): ?>
                    <?php foreach (['gross_cents','fee_cents'] as $column): ?><td class="currency-cell"><?= givingUsd($donation[$column]===null?null:(int)$donation[$column]) ?></td><?php endforeach; ?>
                    <td class="giving-text"><?= $h(givingFundList($donation['designations'],$givingFunds)) ?></td>
                    <td><?= match($donation['frequency']){'one_time'=>'One-time','recurring'=>'Recurring',default=>'—'} ?></td>
                <?php endif; ?>
                <?php if (($canManage && !$givingManaged)): ?><td><div class="audience-actions audience-donation-actions">
                    <button type="button" class="action-icon-button" data-donation-edit="<?= $encoded ?>" aria-label="Edit Donation" data-tooltip="Edit"><?= actionIconSvg('edit') ?></button>
                    <?php if (($canDelete && !$givingManaged)): ?><button type="button" class="action-icon-button" data-donation-delete="<?= $encoded ?>" data-admin-unlock-required aria-label="Delete Donation" data-tooltip="Delete (Admin Unlock Required)"><?= actionIconSvg('delete') ?></button><?php endif; ?>
                </div></td><?php endif; ?>
            </tr>
        <?php endforeach; ?>
        <?php if (!$givingRows): ?><tr><td colspan="<?= (($canManage && !$givingManaged) ? 5 : 4) + (!empty($extendedGiving)?4:0) ?>" class="audience-empty">No donations recorded</td></tr><?php endif; ?>
        </tbody>
    </table>
</div>
<?php if ($givingSummary['total'] > AUDIENCE_CONTACT_GIVING_UNPAGED_LIMIT): ?>
    <?php audiencePagination(['total'=>$givingSummary['total'], 'page'=>$givingPage, 'size'=>$givingSize, 'page_key'=>'giving_page', 'size_key'=>'giving_size', 'label'=>'Giving History Pages', 'params'=>['view'=>'contact','id'=>$id,'tab'=>'giving','giving_direction'=>$givingDirection], 'url'=>$url]); ?>
<?php endif; ?>
</div>
<?php if (($canManage && !$givingManaged)): ?>
<dialog id="donation-editor" aria-labelledby="donation-editor-title"<?= $donationRecovery && $_POST['action'] === 'save_donation' ? ' data-reopen-dialog' : '' ?>>
    <form method="post">
        <?= $csrf ?>
        <?php audienceInputs($baseForm + ['action'=>'save_donation', 'id'=>$id, 'donation_id'=>$donationValues['donation_id'] ?? 0, 'version'=>$donationValues['version'] ?? 0, 'donation_timezone'=>$donationValues['donation_timezone'] ?? $donationZone]); ?>
        <div class="dialog-heading"><h2 id="donation-editor-title"><?= !empty($donationValues['donation_id']) ? 'Edit Donation' : 'Add Donation' ?></h2><button type="button" data-close-dialog aria-label="Close Donation Editor">×</button></div>
        <?php if ($donationRecovery && $_POST['action'] === 'save_donation'): ?><p class="audience-notice error" role="alert"><?= $h($error) ?></p><?php endif; ?>
        <label for="donation-date">Donation Date and Time</label>
        <div class="donation-date-control">
            <input id="donation-date" type="text" name="donation_date" required maxlength="100" placeholder="YYYY-MM-DD HH:MM:SS" value="<?= $h($donationValues['donation_date'] ?? '') ?>" aria-describedby="donation-date-help">
            <button data-button="secondary" type="button" data-donation-now data-timezone="<?= $h($donationZone) ?>">Use Current Time</button>
        </div>
        <p class="audience-help" id="donation-date-help">Enter a date and optional time or UTC offset. Dates without an offset use <?= $h($donationZone) ?>.</p>
        <label for="donation-amount">Donation Amount (USD)</label>
        <input id="donation-amount" type="text" inputmode="decimal" name="donation_amount" required maxlength="50" value="<?= $h($donationValues['donation_amount'] ?? '') ?>">
        <p class="audience-help">Record completed donations. A matching date, time, and amount can appear once for this connection.</p>
        <div class="dialog-actions"><button data-button="tertiary" type="button" data-close-dialog>Cancel</button><button data-pending-reminder="person-giving-save-donation" class="primary" type="submit">Save Donation</button></div>
    </form>
</dialog>
<?php endif; ?>
<?php if (($canDelete && !$givingManaged)): ?>
<dialog id="donation-delete" aria-labelledby="donation-delete-title"<?= $donationRecovery && $_POST['action'] === 'delete_donation' ? ' data-reopen-dialog' : '' ?>>
    <form method="post" data-donation-delete-form data-admin-unlock-required>
        <?= $csrf ?>
        <?php audienceInputs($baseForm + ['action'=>'delete_donation', 'id'=>$id, 'donation_id'=>$donationValues['donation_id'] ?? 0, 'version'=>$donationValues['version'] ?? 0]); ?>
        <div class="dialog-heading"><h2 id="donation-delete-title">Delete Donation</h2><button type="button" data-close-dialog aria-label="Close Delete Donation Dialog">×</button></div>
        <?php if ($donationRecovery && $_POST['action'] === 'delete_donation'): ?><p class="audience-notice error" role="alert"><?= $h($error) ?></p><?php endif; ?>
        <p>Delete <span data-donation-delete-description>this donation</span>? This permanently removes it from giving history and All-Time Giving.</p>
        <div class="dialog-actions"><button data-button="tertiary" type="button" data-close-dialog>Cancel</button><button data-button="secondary" class="danger" type="submit" data-admin-unlock-required>Delete Donation</button></div>
    </form>
</dialog>
<?php endif; ?>
