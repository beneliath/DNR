<?php
$attendance_url = recordUrlWithQuery('edit_engagement.php?id=' . $engagement_id, ['return_to' => $event_day_url . '#engagement-presentations']);
?>
<div class="event-day-layout">
    <section id="engagement-presentations" class="engagement-card">
        <h2>Presentation Schedule</h2>
        <?php if (!$presentations): ?>
            <p><?= !empty($engagement['presentation_not_required']) ? 'No presentation required for this event.' : 'No presentations scheduled yet.' ?></p>
        <?php endif; ?>
        <?php foreach ($presentations as $index => $presentation):
            $presentation_id = (int) $presentation['id'];
            $day = $presentation['presentation_date'];
            $time = formatPresentationTime($presentation['presentation_time'] ?? '');
        ?>
            <article class="event-day-slot" id="presentation-<?= $presentation_id ?>">
                <strong class="event-day-label">
                    <?= $day ? htmlspecialchars(engagementViewDateRange($day, $day)) : 'Date pending' ?>
                    · <?= htmlspecialchars($time ?: 'Time pending') ?>
                    <?php if ($presentation['duration_minutes'] !== null): ?> · <?= (int) $presentation['duration_minutes'] ?> min<?php endif; ?>
                </strong>
                <h3><?= htmlspecialchars(trim((string) $presentation['topic_title']) ?: 'Presentation ' . ($index + 1)) ?></h3>
                <p><?= htmlspecialchars($presentation['speaker_name']) ?></p>
                <div class="event-day-actions">
                    <?php if ($presentation['has_speaker_notes']): ?>
                        <a class="button-secondary" href="presentation_asset.php?id=<?= $presentation_id ?>&amp;type=notes" target="_blank" rel="noopener">Speaker Notes</a>
                    <?php endif; ?>
                    <?php if ($presentation['has_ppt_slidedeck']): ?>
                        <a class="button-secondary" href="presentation_asset.php?id=<?= $presentation_id ?>&amp;type=slidedeck">Download Slides</a>
                    <?php endif; ?>
                    <?php if ($can_manage_engagement): ?>
                        <a class="button-secondary" href="<?= htmlspecialchars($attendance_url) ?>#actual_attendance_<?= $index + 1 ?>"><?= $presentation['actual_attendance'] === null ? 'Record Attendance' : 'Edit Attendance' ?></a>
                    <?php endif; ?>
                </div>
                <?php if ($presentation['actual_attendance'] !== null): ?><p>Attendance · <?= (int) $presentation['actual_attendance'] ?></p><?php endif; ?>
                <details class="presentation-resources">
                    <summary>QR Codes</summary>
                    <?php
                    $short_link_presentation_id = $presentation_id;
                    $short_link_show_stats_action = false;
                    include __DIR__ . '/presentation_short_links.php';
                    unset($short_link_show_stats_action);
                    ?>
                </details>
            </article>
        <?php endforeach; ?>
    </section>
    <div class="event-day-side">
        <section class="engagement-card" id="engagement-contacts">
            <h2>Event Contacts</h2>
            <?php if (!$active_contacts): ?><p>No active event contacts assigned.</p><?php endif; ?>
            <?php foreach ($active_contacts as $person): ?>
                <div class="event-day-slot">
                    <strong><?= htmlspecialchars(trim($person['contact_first_name'] . ' ' . $person['contact_last_name'])) ?></strong>
                    <p><?= htmlspecialchars(implode(' · ', array_map('engagementContactRoleLabel', $person['engagement_contact_roles']))) ?></p>
                    <div class="event-day-actions">
                        <?php if ($person['contact_phone']): ?><a href="tel:<?= htmlspecialchars($person['contact_phone']) ?>"><?= htmlspecialchars(formatPhoneNumberForDisplay($person['contact_phone'])) ?></a><?php endif; ?>
                        <?php if ($person['contact_email']): ?><a href="mailto:<?= htmlspecialchars($person['contact_email']) ?>">Email</a><?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </section>
        <section class="engagement-card">
            <h2>After the Event</h2>
            <div class="event-day-actions">
                <?php if ($can_manage_engagement): ?>
                    <a class="button-secondary" href="reimbursement_expense.php">Add Expense</a>
                    <a class="button-secondary" href="reimbursement_expense.php?type=mileage">Add Mileage</a>
                    <a class="button-secondary" href="<?= htmlspecialchars($record_view_url) ?>#add-note">Add Chron Log Entry</a>
                <?php endif; ?>
                <a class="button-secondary" href="#follow-up-work">Follow-Up Tasks</a>
                <a class="button-secondary" href="<?= htmlspecialchars($record_view_url) ?>#financial-closeout">Financial Closeout</a>
            </div>
        </section>
    </div>
</div>
<?= $engagement_task_html ?>
