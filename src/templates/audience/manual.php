<?php
require_once dirname(__DIR__) . '/manual-example.php';
$manualExamples = [
    'subsplash-sync' => ['subsplash-activity', 'Hourly Requests and Last Completed Sync'],
    'giving-dashboard' => ['giving-dashboard', 'Summary Cards, Pending ACH and Last Successful Sync'],
    'giving-charts' => ['giving-hover', 'Giving Over Selected Time with Show Comparison On'],
    'giving-goals' => ['giving-goals', 'Monthly and Annual Net Goals Below the Period Controls'],
    'giving-donors' => ['giving-donors', 'Donor Statistics and Appreciation with the New Donors List'],
    'giving-thanks' => ['giving-thanks', 'Five Thank You Emails Sent to Four Donors'],
    'giving-payment-donors' => ['giving-payment-donors', 'Card Gifts Highlighted by Payment Method'],
    'giving-recurring' => ['giving-recurring', 'Annually Selected with Manually Recurring Donors Included in Projections'],
    'giving-trend-gifts' => ['giving-trend-gifts', 'Previous and Next Day Arrows, Gift Badges and Email Status'],
    'donate-block' => ['donate-block', 'Set a Subsplash Giving Link'],
    'email-report' => ['campaign-email-report', 'Email Report with 11 Delivery Receipts'],
    'email-report-connections' => ['email-report-connections', 'Connections Matching Observed Opens for One Delivery'],
    'campaign-giving' => ['campaign-giving', 'Compare Giving After Delivery and Clicks'],
    'giving-trigger' => ['giving-trigger', 'Set a Net Gift Threshold'],
    'home-numbers' => ['home', 'Current Audience Totals and Email Snapshot'],
    'phone-navigation' => ['mobile', 'Connections and the Phone Navigation Bar'],
    'navigation' => ['dark', 'Audience Menu with the Sidebar Collapsed'],
    'quick-jump' => ['message-jump', 'Find Campaigns with Quick Jump'],
    'connection-search' => ['connection-search', 'Find a Note and an Email About the Welcome Team'],
    'archived-search' => ['archived-search', 'Active and Archived Connections in the Same Search'],
    'profile-archive' => ['profile-archived', 'Archived Profile with a Subscribed Email Address'],
    'bulk-tag' => ['bulk-tag', 'Create a New Tag for Two Selected Connections'],
    'profile-activity' => ['profile', 'Profile Tab Counts and the Last 90 Days of Activity'],
    'connection-notes' => ['connection-notes', 'Search and Sort Connection Notes'],
    'find-connection' => ['correspondence', 'Conversations Linked to a Connection'],
    'recurring-badges' => ['connection-badges', 'Monthly, Quarterly and Annual Giving Badges in Connections'],
    'giving-history' => ['profile-recurring', 'Active Recurring Schedule Badge on Taylor Chen’s Profile'],
    'inbox-history' => ['conversation', 'Two Emails Visible with Three Internal Notes Hidden'],
    'inbox-forward' => ['inbox-forward', 'Forward a Message with a Private Note'],
    'inbox-assign' => ['inbox-assign', 'Assign a Reply with a Due Date, Urgency and Note'],
    'inbox-notes' => ['inbox-note-thread', 'Linked Notes with an Unrelated Note Collapsed'],
];
// Give the introduction, longer procedures and the Connection Notes example a full row.
$manualWideTopics = [
    'workspace', 'audience-settings', 'connection-search', 'archived-search', 'profile-archive', 'profile-activity', 'connection-notes', 'import-donations', 'subsplash-sync',
    'bulk-tag', 'email-report', 'email-report-connections',
    'giving-charts', 'giving-goals', 'giving-donors', 'giving-thanks', 'giving-recurring', 'giving-breakdowns',
    'donate-block', 'campaign-giving', 'giving-trigger', 'presentation-giving',
    'giving-dashboard', 'giving-payment-donors', 'giving-trend-gifts', 'delivery-results', 'build-flow', 'publish-form', 'inbox-history', 'inbox-reply', 'inbox-notes', 'inbox-done',
];
/** @var bool $canManage Permission supplied by renderAudienceManual(). */
/** @var bool $canDelete Permission supplied by renderAudienceManual(). */
?>
<div class="audience-manual" id="manual-top">
    <section class="manual-intro" aria-labelledby="manual-intro-title">
        <div class="manual-intro-copy">
            <div class="manual-brand-lockup"><img src="<?= $h(assetUrl('assets/audience-logo-transparent.svg')) ?>" alt="" width="48" height="48"><p class="manual-eyebrow">MessageMonkey Reference Guide</p></div>
            <h1 id="manual-intro-title">User Manual</h1>
            <p>Manage your audience, send campaigns, and understand your results.</p>
            <p class="manual-pdf-link"><a href="<?= $h(assetUrl('assets/docs/message-monkey-comprehensive-user-guide.pdf')) ?>" target="_blank" rel="noopener" aria-label="View Comprehensive User Guide (PDF, Opens in a New Tab)">View Comprehensive User Guide <span aria-hidden="true">↗</span></a></p>
        </div>
        <aside class="manual-role" aria-label="Your Current Access"><span>Your Access</span><strong><?= $h($manualRole) ?></strong><p><?= $h($manualRoleSummary) ?></p><a href="#manual-roles">Understand Roles and Access →</a></aside>
        <form class="manual-search" role="search" aria-label="Search the User Manual" data-manual-search-form>
            <label for="manual-search-input">Search the Manual</label>
            <div class="manual-search-row"><div class="manual-search-input"><?php audienceNavIcon('search'); ?><input id="manual-search-input" type="search" placeholder="Try “Import” or “Tags”" autocomplete="off" aria-describedby="manual-search-help manual-search-status" data-manual-search></div><button data-button="tertiary" type="button" data-manual-clear hidden>Clear</button></div>
            <div class="manual-search-meta"><span id="manual-search-status" role="status" aria-live="polite" data-manual-status>Showing all <?= count($manualChapters) ?> chapters.</span><span id="manual-search-help">Press <kbd>/</kbd> to search · <kbd>Enter</kbd> for the first match</span></div>
            <section class="manual-results" data-manual-results hidden aria-labelledby="manual-results-title"><h2 id="manual-results-title">Matching Topics</h2><ol data-manual-result-list></ol></section>
        </form>
        <nav class="manual-quick-links" aria-label="Popular Manual Topics"><?php foreach([['campaign-draft','Create an Email','Draft, test, and send'],['import-connections','Import Connections','Map, review, and import'],['publish-form','Publish a Form','Build, preview, and share'],['blocked-send','Fix a Sending Problem','Readiness and delivery']] as $quickIndex=>[$quickId,$quickTitle,$quickDescription]): ?><a href="#manual-<?= $h($quickId) ?>"><span class="manual-quick-number" aria-hidden="true"><?= str_pad((string)($quickIndex+1),2,'0',STR_PAD_LEFT) ?></span><span><strong><?= $h($quickTitle) ?></strong><small><?= $h($quickDescription) ?></small></span></a><?php endforeach; ?></nav>
    </section>

    <div class="manual-shell">
        <nav class="manual-toc" aria-label="Manual Chapters"><h2>On This Page</h2><ol><?php foreach($manualChapters as $index=>$chapter): ?><li><a href="#manual-<?= $h($chapter['id']) ?>" data-manual-toc><span class="manual-chapter-number" aria-hidden="true"><?= str_pad((string)($index+1),2,'0',STR_PAD_LEFT) ?></span><span><?= $h($chapter['title']) ?></span></a></li><?php endforeach; ?></ol><a class="manual-toc-top" href="#manual-top">Back to Search ↑</a></nav>
        <div class="manual-chapters">
            <section class="manual-empty" data-manual-empty hidden><h2>No Matching Topics</h2><p>Try a shorter phrase, a page name, or one task such as “send” or “tags”.</p><button data-button="secondary" type="button" data-manual-empty-clear>Show All Chapters</button></section>
            <?php foreach($manualChapters as $index=>$chapter): ?>
            <section class="manual-chapter" id="manual-<?= $h($chapter['id']) ?>" data-manual-section aria-labelledby="manual-<?= $h($chapter['id']) ?>-title">
                <header><p class="manual-eyebrow" aria-hidden="true">Chapter <?= str_pad((string)($index+1),2,'0',STR_PAD_LEFT) ?></p><h2 id="manual-<?= $h($chapter['id']) ?>-title"><?= $h($chapter['title']) ?></h2><p class="manual-chapter-summary"><?= $h($chapter['summary']) ?></p></header>
                <?php $manualLinks=array_filter($chapter['links'],static fn(array $link):bool=>!isset($link[2])||($link[2]==='manage'&&$canManage)||($link[2]==='admin'&&$canDelete));if($manualLinks): ?>
                <nav class="manual-screen-links" aria-label="<?= $h($chapter['title']) ?> Pages"><?php foreach($manualLinks as [$label,$params]): ?><a href="<?= $h($url($params)) ?>"><?= $h($label) ?><span aria-hidden="true"> ↗</span></a><?php endforeach; ?></nav>
                <?php endif; ?>
                <?php include __DIR__.'/manual-visuals.php'; ?>
                <div class="manual-topic-grid">
                    <?php foreach($chapter['topics'] as [$topicId,$topicTitle,$topicBody]): ?>
                    <article class="manual-topic<?= in_array($topicId, $manualWideTopics, true) ? ' manual-topic-wide' : '' ?>">
                        <h3 id="manual-<?= $h($topicId) ?>"><span><?= $h($topicTitle) ?></span></h3>
                        <div class="manual-topic-body">
                            <?= str_replace('<ol>','<ol class="manual-steps" role="list">',$topicBody) ?>
                            <?php if (isset($manualExamples[$topicId])) renderManualExample(...$manualExamples[$topicId]); ?>
                        </div>
                    </article>
                    <?php endforeach; ?>
                </div>
            </section>
            <?php endforeach; ?>
        </div>
    </div>
    <span class="manual-end" id="manual-end"></span>
    <nav class="manual-page-nav" aria-label="Manual Page Navigation"><span>User Manual</span><a href="#manual-top"><span aria-hidden="true">↑</span> Top</a><a href="#manual-end"><span aria-hidden="true">↓</span> Bottom</a></nav>
</div>
