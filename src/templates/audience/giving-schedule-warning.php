<?php if (!empty($schedules['excludedDates'])): ?>
<p class="audience-help">
    <strong data-mm-status-tone="pending">Check dates in Subsplash</strong>
    <?= number_format($schedules['excludedDates']) ?> active <?= $schedules['excludedDates']===1?'schedule is':'schedules are' ?> excluded from projections because a date is more than <?= GIVING_SCHEDULE_REVIEW_YEARS ?> years ahead.
    Corrections take effect after the next successful sync.
</p>
<?php endif; ?>
