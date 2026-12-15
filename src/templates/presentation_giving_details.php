<?php
require_once __DIR__ . '/../shared/addresses.php';
require_once __DIR__ . '/../audience_interaction_location.php';
$showPages = static function (string $list, string $other) use ($giving, $linkId, $givingHours): void {
    $pager = $giving[$list . '_pager'];
    $sibling = $giving[$other . '_pager'];
    $base = 'short_links.php?' . http_build_query([
        'id' => $linkId, 'giving_hours' => $givingHours,
        'hide_repeats' => $giving['hide_repeats'] ? null : '0',
        $other . '_page' => $sibling['page'], $other . '_size' => $sibling['size'],
    ]) . '#giving-' . $list;
    renderPagination($pager['total'], $pager['page'], $pager['size'], $base, $list,
        ucfirst($list) . ' pages', $list . '_page', $list . '_size');
};
?>
<div class="qr-giving-details">
    <section id="giving-locations" aria-labelledby="giving-locations-title">
        <h3 id="giving-locations-title">Donate QR Visit Locations</h3>
        <?php if ($giving['locations']): ?>
            <table class="data-table" aria-labelledby="giving-locations-title">
                <thead><tr><th scope="col">Estimated Location</th><th scope="col">Visits</th></tr></thead>
                <tbody>
                <?php foreach ($giving['locations'] as $place): ?>
                    <tr>
                        <th scope="row"><?= isset(addressCountryChoices()[$place['country_code']]) ? $h(audienceInteractionPlace($place)) : 'Location unavailable' ?></th>
                        <td><?= $visitCount($place) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php $showPages('locations', 'donations'); ?>
            <p class="field-help">Visits include QR scans and use of the copied Donate link. IP-based locations are approximate and cannot identify donors.</p>
        <?php else: ?>
            <p>No visits from the Donate QR code or its copied link during this window.</p>
        <?php endif; ?>
    </section>
    <section id="giving-donations" aria-labelledby="giving-donations-title">
        <div class="qr-giving-donation-heading">
            <h3 id="giving-donations-title">Account Donations</h3>
            <form method="get">
                <input type="hidden" name="id" value="<?= $linkId ?>">
                <input type="hidden" name="giving_hours" value="<?= $givingHours ?>">
                <input type="hidden" name="locations_page" value="<?= $giving['locations_pager']['page'] ?>">
                <input type="hidden" name="locations_size" value="<?= $giving['locations_pager']['size'] ?>">
                <input type="hidden" name="donations_size" value="<?= $giving['donations_pager']['size'] ?>">
                <button class="qr-giving-switch" role="switch" type="submit" name="hide_repeats"
                    value="<?= $giving['hide_repeats'] ? '0' : '1' ?>" aria-checked="<?= $giving['hide_repeats'] ? 'true' : 'false' ?>">
                    Hide Non-First Recurring Gifts
                </button>
            </form>
        </div>
        <?php if ($giving['donations']): ?>
            <table class="data-table" aria-labelledby="giving-donations-title">
                <thead><tr><th scope="col">Donor and Gift Time</th><th scope="col">Net Amount</th></tr></thead>
                <tbody>
                <?php foreach ($giving['donations'] as $gift): ?>
                    <tr>
                        <th scope="row">
                            <a href="audience.php?view=contact&amp;id=<?= (int) $gift['contact_id'] ?>&amp;tab=giving"><?= $h($gift['donor']) ?></a>
                            <time datetime="<?= $h(applicationTimestampLabel($gift['donated_at'], DATE_ATOM)) ?>"><?= $h(applicationTimestampLabel($gift['donated_at'], 'M j, Y, g:i A T')) ?></time>
                        </th>
                        <td><?= givingUsd((int) $gift['cents']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php $showPages('donations', 'locations'); ?>
        <?php else: ?>
            <p><?= $giving['hide_repeats'] ? 'No donations to display with non-first recurring gifts hidden.' : 'No account donations during this window.' ?></p>
        <?php endif; ?>
    </section>
</div>
