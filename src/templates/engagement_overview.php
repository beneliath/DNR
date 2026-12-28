<section class="engagement-card engagement-compact-overview" id="engagement-overview" aria-label="Engagement Overview">
    <dl class="engagement-overview-facts">
        <div>
            <dt>Event Dates</dt>
            <dd><?= htmlspecialchars(engagementViewDateRange($engagement['event_start_date'], $engagement['event_end_date'])) ?></dd>
        </div>
        <div>
            <dt>Venue</dt>
            <dd><?= htmlspecialchars($venue) ?></dd>
            <?php if ($has_location): ?>
                <dd><a href="https://www.google.com/maps/dir/?api=1&amp;destination=<?= rawurlencode($venue) ?>" target="_blank" rel="noopener noreferrer">Get Directions</a></dd>
            <?php endif; ?>
        </div>
        <div>
            <dt><?= $lead_contact ? htmlspecialchars(engagementContactRoleLabel($lead_contact['engagement_contact_roles'][0])) : 'Primary Host' ?></dt>
            <?php if ($lead_contact): ?>
                <dd><a href="view_contact.php?id=<?= (int) $lead_contact['id'] ?>"><?= htmlspecialchars(trim($lead_contact['contact_first_name'] . ' ' . $lead_contact['contact_last_name'])) ?></a></dd>
                <?php if (!empty($lead_contact['contact_phone'])): ?>
                    <dd><a href="tel:<?= htmlspecialchars($lead_contact['contact_phone']) ?>"><?= htmlspecialchars(formatPhoneNumberForDisplay($lead_contact['contact_phone'])) ?></a></dd>
                <?php elseif (!empty($lead_contact['contact_email'])): ?>
                    <dd><a href="mailto:<?= htmlspecialchars($lead_contact['contact_email']) ?>"><?= htmlspecialchars($lead_contact['contact_email']) ?></a></dd>
                <?php endif; ?>
            <?php else: ?><dd>No active contact</dd><?php endif; ?>
        </div>
        <div>
            <dt><?= htmlspecialchars(\Dnr\Domain\ReferenceData::label($event_type_label)) ?></dt>
            <dd><a href="#engagement-contacts">Event Contacts (<?= count($event_day ? $active_contacts : $contacts) ?>)</a></dd>
            <dd><a href="#engagement-presentations"><?= !$presentations && !empty($engagement['presentation_not_required']) ? 'No Presentation Required' : 'Presentations (' . count($presentations) . ')' ?></a></dd>
        </div>
    </dl>
    <?php if (!empty($engagement['event_description'])): ?>
        <details class="engagement-description"><summary>Event Description</summary><p><?= nl2br(htmlspecialchars($engagement['event_description'])) ?></p></details>
    <?php endif; ?>
</section>
