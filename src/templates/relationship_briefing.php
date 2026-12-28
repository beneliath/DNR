<?php
$briefLast = $briefing['last'];
$briefNext = $briefing['next'];
$briefAction = $briefing['action'];
$briefLatest = $briefing['latest'];
$briefEscape = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<section class="relationship-briefing" id="relationship-briefing" aria-labelledby="briefing-heading">
    <div class="briefing-heading">
        <h2 id="briefing-heading">Relationship Briefing</h2>
        <div class="briefing-links">
            <?php if ($record_note_entity === 'organization'): ?>
                <a href="#organization-contacts"><?= count($organization_contacts) ?> <?= count($organization_contacts) === 1 ? 'Contact' : 'Contacts' ?></a>
                <?php if ($organization_contacts): ?>
                    <a href="<?= $briefEscape(recordUrlWithQuery('view_contact.php?id=' . $organization_contacts[0]['id'], ['return_to' => $record_view_url . '#organization-contacts'])) ?>"><?= $briefEscape(trim($organization_contacts[0]['contact_first_name'] . ' ' . $organization_contacts[0]['contact_last_name'])) ?></a>
                <?php endif; ?>
            <?php elseif ($briefing['profile']): ?>
                <a href="<?= $briefEscape($briefing['profile']) ?>">MessageMonkey · Email Match</a>
            <?php endif; ?>
            <a href="<?= $record_note_entity === 'organization' ? '#organization-tasks' : '#follow-up-work' ?>">Tasks</a>
        </div>
    </div>
    <?php if ($briefLast || $briefNext || $briefAction): ?>
        <dl class="briefing-facts">
            <?php if ($briefLast): ?>
                <div>
                    <dt><?= (int) $briefLast['total'] ?> Past <?= (int) $briefLast['total'] === 1 ? 'Engagement' : 'Engagements' ?><?php if ($briefLast['total'] > 1): ?> Since <?= (int) substr($briefLast['first_date'], 0, 4) ?><?php endif; ?></dt>
                    <dd><a href="<?= $briefEscape($briefLast['url']) ?>"><?= $briefEscape($briefLast['event_title'] ?: 'Untitled Engagement') ?></a>
                        <span><?= engagementViewDateRange($briefLast['event_start_date'], $briefLast['event_end_date']) ?> · <?= relationshipElapsed($briefLast['ended'], $briefing['today']) ?></span>
                    </dd>
                </div>
            <?php endif; ?>
            <?php if ($briefNext): ?>
                <div>
                    <dt><?= $briefNext['event_start_date'] <= $briefing['today'] ? 'Current Engagement' : 'Next Engagement' ?></dt>
                    <dd><a href="<?= $briefEscape($briefNext['url']) ?>"><?= $briefEscape($briefNext['event_title'] ?: 'Upcoming Engagement') ?></a>
                        <span><?= engagementViewDateRange($briefNext['event_start_date'], $briefNext['event_end_date']) ?> · <?= $briefEscape($briefNext['confirmation']) ?></span>
                    </dd>
                </div>
            <?php endif; ?>
            <?php if ($briefAction): ?>
                <div>
                    <dt><?= $briefAction['source'] === 'inquiry' ? 'Next Inquiry Action' : 'Next Follow-Up' ?></dt>
                    <dd><a href="<?= $briefEscape($briefAction['url']) ?>"><?= $briefEscape($briefAction['title']) ?></a>
                        <span><?= $briefEscape($briefAction['due_label']) ?> · <?= $briefEscape($briefAction['username'] ?: 'Unassigned') ?><?= $briefAction['status'] === 'waiting' ? ' · Waiting' : '' ?></span>
                    </dd>
                </div>
            <?php endif; ?>
        </dl>
    <?php endif; ?>
    <?php if ($briefLatest): ?>
        <p class="briefing-latest">
            <span><?= $briefEscape($briefLatest['kind']) ?> · <?= engagementViewDateRange($briefLatest['date'], $briefLatest['date']) ?></span>
            <a href="<?= $briefEscape($briefLatest['url']) ?>"><?= $briefEscape($briefLatest['title']) ?></a>
        </p>
    <?php endif; ?>
    <?php if ($briefing['history']): ?>
        <details class="briefing-history">
            <summary>Recent History</summary>
            <ol>
                <?php foreach ($briefing['history'] as $briefEntry): ?>
                    <li>
                        <time datetime="<?= $briefEscape($briefEntry['date']) ?>"><?= engagementViewDateRange($briefEntry['date'], $briefEntry['date']) ?></time>
                        <span><?= $briefEscape($briefEntry['kind']) ?></span>
                        <a href="<?= $briefEscape($briefEntry['url']) ?>"><?= $briefEscape($briefEntry['title']) ?></a>
                    </li>
                <?php endforeach; ?>
            </ol>
        </details>
    <?php elseif (!$briefNext && !$briefAction): ?>
        <p class="briefing-latest">No activity recorded yet. <?php if ($record_can_add_note): ?><a href="#add-note">Record a Conversation</a><?php endif; ?></p>
    <?php endif; ?>
</section>
