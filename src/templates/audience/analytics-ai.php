<?php
$givingChat=($aiWindow['dataset']??'')==='giving';
$askLabel=$canManage?'Ask About Campaigns, Audience Connections, or Giving':'Ask About Campaigns or Audience Connections';
$filterQuery=$givingChat?['view'=>'analytics','section'=>'giving','range'=>'custom']+array_intersect_key($aiWindow,array_flip(['start','end','compare','scope'])):['view'=>'analytics']+$aiWindow;
$aiStarters=$givingChat ? array_map(static fn($text)=>['question'=>$text,'dataset'=>'giving'],AUDIENCE_AI_GIVING_QUESTIONS) : [
    ['question'=>'How did my campaigns perform in the last 30 days?','dataset'=>'email'],
    ['question'=>'Which links got the most clicks in my last 3 campaigns?','dataset'=>'email'],
    ['question'=>'How has my audience changed in the last 90 days?','dataset'=>'audience'],
    ['question'=>'How many connections have a mailing address?','dataset'=>'audience'],
    ...($canManage ? [
        ['question'=>'How many connections in California gave every month for the last two years?','dataset'=>'audience'],
        ['question'=>'How much did first-time donors give this year?','dataset'=>'audience'],
    ] : []),
];
?>
<div class="analytics-ai-mode-switch"><?php include __DIR__.'/ai-mode-tabs.php'; ?></div>
<section class="ai-assistant analytics-ai-chat" data-ai-root data-ai-chat aria-label="Analytics AI">
    <aside class="analytics-ai-history" id="analytics-ai-history" data-ai-history-panel aria-label="Chat History">
        <button data-button="secondary" class="analytics-ai-new" type="button" data-ai-new><?php audienceNavIcon('rename'); ?>New Chat</button>
        <div class="ai-history-heading"><h2>Recent</h2><button data-button="secondary" type="button" data-ai-history-reset<?= empty($aiConfig['history']['can_remove_history'])?' hidden':'' ?><?= empty($historyRows)?' disabled':'' ?> title="Reset this browser’s list; saved requests are retained for review">Reset List</button></div><?php include __DIR__.'/ai-history-list.php'; ?>
    </aside>
    <div class="analytics-ai-main">
        <div class="analytics-ai-toolbar"><button data-button="secondary" type="button" data-ai-history-toggle aria-controls="analytics-ai-history" aria-expanded="true"><?php audienceNavIcon('text'); ?><span>Hide Chat History</span></button><details class="analytics-ai-scope"><summary>Report Scope</summary><p data-ai-chat-scope><?= $h($aiWindow['start'].' to '.$aiWindow['end'].' '.($aiWindow['timezone']??'UTC').' · '.$aiWindow['dataset']) ?></p><a href="<?= $h($url($filterQuery)) ?>">Change Report Filters</a><p><?= $givingChat ? ($aiWindow['scope']==='subsplash'?'Includes unmatched gifts.':'Matched gifts only.') : 'Inbox messages are excluded.' ?></p></details></div>
        <div class="analytics-ai-conversation">
            <div class="analytics-ai-welcome" data-ai-welcome><div><svg class="analytics-ai-mark" viewBox="0 0 48 48" fill="none" aria-hidden="true"><path d="M24 13v30M9 28h30M13 17l22 22M35 17 13 39" stroke="currentColor" stroke-width="5"/><circle cx="24" cy="7" r="4" fill="currentColor"/></svg><h2>Hi,</h2><p><?= $canManage?'Explore campaign results, find connections, or see how giving changes over time.':'Explore campaign results, find connections, or see how your audience has grown.' ?></p></div></div>
            <div class="analytics-ai-suggestions" data-ai-chat-suggestions aria-label="Suggested Questions"><?php foreach($aiStarters as$starter): $starterWindow=['dataset'=>$starter['dataset']]; ?><button type="button" data-ai-starter data-ai-window="<?= $h(json_encode($starterWindow,JSON_THROW_ON_ERROR)) ?>"><?= $h($starter['question']) ?></button><?php endforeach; ?></div>
            <div class="analytics-ai-transcript" data-ai-chat-transcript role="log" aria-label="Analytics AI Conversation" aria-live="polite" hidden></div>
            <div class="ai-thinking analytics-ai-thinking" data-ai-thinking hidden aria-hidden="true"><?php include __DIR__.'/ai-thinking-dots.php'; ?><span>Analytics AI is working on your response…</span></div>
            <section data-ai-result hidden><div data-ai-analysis></div><div data-ai-recommendations></div></section><section data-ai-check-result hidden></section>
        </div>
        <div class="analytics-ai-compose-area">
            <form class="analytics-ai-composer" data-ai-form data-native-validation method="post"><?= csrfInput() ?><label class="sr-only" for="analytics-ai-question"><?= $h($askLabel) ?></label><textarea id="analytics-ai-question" name="prompt" rows="1" maxlength="1500" required placeholder="<?= $h($askLabel) ?>"<?= $aiPrompt!==''?' autofocus':'' ?>><?= $h($aiPrompt) ?></textarea><button type="submit" data-ai-generate aria-label="Ask Analytics AI" title="Ask Analytics AI"<?= !$aiConfig['enabled'] || trim($aiPrompt)===''?' disabled':'' ?>><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m4 3 17 9-17 9 3-9-3-9Zm3 9h14"/></svg></button><button data-button="secondary" type="button" data-ai-stop hidden>Stop</button></form>
            <p data-ai-status role="status" aria-live="polite"></p>
            <?php if(!$aiConfig['enabled']): ?><p class="audience-notice">AI assistance is not enabled for this deployment.</p><?php endif; ?>
            <p class="analytics-ai-disclosure">AI can make mistakes. Check important info.</p>
        </div>
    </div>
    <script type="application/json" id="audience-ai-config"><?= json_encode($aiConfig,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_THROW_ON_ERROR) ?></script>
</section>
