<aside class="inbox-sidebar" id="inbox-sidebar" aria-label="Inbox Navigation">
    <a class="inbox-compose" href="<?= $h($url(['panel'=>'compose'])) ?>"><?php $icon('compose'); ?><span>Compose Message</span></a>
    <nav class="inbox-folders" aria-label="Conversation Status">
        <?php foreach($statusNames as$key=>$name): ?>
        <a href="<?= $h($filterUrl(['status'=>$key])) ?>"<?= $list['status']===$key&&!$panel?' aria-current="page"':'' ?>>
            <?php $icon($key); ?><span><?= $h($name) ?></span><small><?= (int)($list['counts'][$key]??0) ?></small>
        </a>
        <?php endforeach; ?>
        <a href="<?= $h($url(['panel'=>'drafts'])) ?>"<?= $draftWorkspace?' aria-current="page"':'' ?>><?php $icon('draft'); ?><span>Drafts</span><small><?= count($drafts) ?></small></a>
    </nav>
    <div class="inbox-nav-group">
        <div class="inbox-nav-heading"><h2>Sources</h2><a href="<?= $h($url(['panel'=>'sources'])) ?>" aria-label="Manage Sources"><?php $icon('settings'); ?></a></div>
        <nav aria-label="Sources">
            <a href="<?= $h($filterUrl(['source'=>''])) ?>"<?= empty($list['source'])&&!$panel?' aria-current="page"':'' ?>><?php $icon('sources'); ?><span>All Sources</span><small><?= array_sum($list['sources']??[]) ?></small></a>
            <?php foreach(['email'=>'Email Replies','contact'=>'Contact Forms','survey'=>'Survey Responses','direct'=>'Direct Messages']as$key=>$name): ?>
            <a href="<?= $h($filterUrl(['source'=>$key])) ?>"<?= ($list['source']??'')===$key&&!$panel?' aria-current="page"':'' ?>><?php $icon($key); ?><span><?= $h($name) ?></span><small><?= (int)($list['sources'][$key]??0) ?></small></a>
            <?php endforeach; ?>
        </nav>
    </div>
    <div class="inbox-nav-group">
        <div class="inbox-nav-heading"><h2>Labels</h2><a href="<?= $h($url(['panel'=>'labels'])) ?>" aria-label="Manage Labels"><?php $icon('gear'); ?></a></div>
        <nav aria-label="Labels">
            <?php if(!$labels): ?><p class="inbox-muted">Keep related conversations together.<br><a href="<?= $h($url(['panel'=>'labels','new'=>1])) ?>">Create a Label</a></p><?php endif; ?>
            <?php foreach($labels as$l): ?>
            <a href="<?= $h($filterUrl(['label'=>(int)($list['label']??0)===(int)$l['id']?0:(int)$l['id']])) ?>"<?= (int)($list['label']??0)===(int)$l['id']&&!$panel?' aria-current="page"':'' ?>><?php $icon('label'); ?><span><?= $h($l['name']) ?></span><small><?= (int)$l['message_count'] ?></small></a>
            <?php endforeach; ?>
        </nav>
    </div>
    <nav class="inbox-bottom-nav" aria-label="Inbox Tools">
        <a href="<?= $h($url(['panel'=>'templates'])) ?>"<?= $panel==='templates'?' aria-current="page"':'' ?>><?php $icon('note'); ?><span>Message Templates</span></a>
        <a href="<?= $h($url(['panel'=>'notifications'])) ?>"<?= $panel==='notifications'?' aria-current="page"':'' ?>><?php $icon('settings'); ?><span>Notifications</span></a>
        <a href="<?= $h($url(['panel'=>'sources'])) ?>"<?= $panel==='sources'?' aria-current="page"':'' ?>><?php $icon('all'); ?><span>Manage Sources</span></a>
    </nav>
</aside>
<?php if($draftWorkspace): ?>
<?php include __DIR__.'/inbox-drafts.php'; ?>
<?php elseif(!$panel): ?>
<section class="inbox-list" id="inbox-conversations" aria-label="Conversations">
    <header class="inbox-list-heading">
        <span class="inbox-eyebrow">CONVERSATIONS</span>
        <h1><?= $h($statusNames[$list['status']]) ?><span><?= (int)$list['total'] ?></span></h1>
        <div class="inbox-list-tools">
            <form method="get" class="inbox-unread-form"><input type="hidden" name="view" value="inbox"><?php foreach($baseFilters as$key=>$value)if($key!=='unread'): ?><input type="hidden" name="<?= $h($key) ?>" value="<?= $h($value) ?>"><?php endif; ?><button class="inbox-unread-filter" name="unread" value="<?= empty($list['unread'])?'1':'0' ?>" aria-pressed="<?= !empty($list['unread'])?'true':'false' ?>"><span class="inbox-switch-track" aria-hidden="true"><span></span></span><span>Unread Only</span><strong class="inbox-filter-state"><?= !empty($list['unread'])?'On':'Off' ?></strong></button></form>
            <form method="get" class="inbox-sort-form">
                <input type="hidden" name="view" value="inbox">
                <?php foreach($baseFilters as$key=>$value)if($key!=='sort'): ?><input type="hidden" name="<?= $h($key) ?>" value="<?= $h($value) ?>"><?php endif; ?>
                <input type="hidden" name="per_page" value="<?= (int)$list['per_page'] ?>">
                <label class="sr-only" for="inbox-sort">Sort Conversations</label>
                <select id="inbox-sort" name="sort" data-auto-submit>
                    <option value="newest"<?= $sort==='newest'?' selected':'' ?>>Newest First</option>
                    <option value="oldest"<?= $sort==='oldest'?' selected':'' ?>>Oldest First</option>
                </select>
                <noscript><button data-button="secondary" type="submit">Sort</button></noscript>
            </form>
        </div>
        <a class="inbox-icon-button" href="<?= $h($filterUrl()) ?>" aria-label="Refresh Messages" title="Refresh"><?php $icon('refresh'); ?></a>
    </header>
    <form class="inbox-search inbox-search-manual mm-search-row" method="get">
        <input type="hidden" name="view" value="inbox">
        <?php foreach($baseFilters as$key=>$value)if(!in_array($key,['q','page'],true)): ?><input type="hidden" name="<?= $h($key) ?>" value="<?= $h($value) ?>"><?php endif; ?>
        <label class="sr-only" for="inbox-search">Search Messages</label>
        <span class="inbox-search-field"><?php $icon('search'); ?><input id="inbox-search" type="search" name="q" placeholder="Search Messages…" maxlength="100" value="<?= $h($list['q']??'') ?>" autocomplete="off"><kbd aria-hidden="true">/</kbd></span><button type="submit" data-mm-search-text="inbox-search">Search</button><a class="mm-clear-all" href="<?= $h($clearFiltersUrl) ?>">Clear All</a>
    </form>
    <?php if($filtered): ?><div class="inbox-active-filters"><span><?= !empty($list['source'])?$h($sourceNames[$list['source']]).' · ':'' ?><?= !empty($list['label'])?'Label · ':'' ?><?= !empty($list['q'])?'“'.$h($list['q']).'” · ':'' ?><?= (int)$list['total'] ?> result<?= $list['total']===1?'':'s' ?></span><a href="<?= $h($clearFiltersUrl) ?>">Clear Filters</a></div><?php endif; ?>
    <?php $bulkEnabled=$canManage&&$list['items']&&in_array($list['status'],['trash','done'],true); ?>
    <?php if($bulkEnabled): ?>
    <?php // Reserve two POST fields for the CSRF token and the clicked action. ?>
    <form id="inbox-thread-bulk" method="post" data-max-selected="<?= min(1000,(int)ini_get('max_input_vars')-2) ?>">
        <?= $csrf ?>
        <label><input type="checkbox" data-inbox-select-all> Select All Shown</label>
        <span data-inbox-selected-count aria-live="polite">0 Selected</span>
        <div class="inbox-bulk-actions">
            <?php if($list['status']==='done'): ?>
                <button data-button="secondary" type="submit" name="action" value="inbox_thread_bulk_reopen" disabled>Reopen Selected</button>
            <?php else: ?>
                <button data-button="secondary" type="submit" name="action" value="inbox_thread_bulk_restore" disabled>Restore Selected</button>
                <?php if($canDelete): ?>
                <button type="submit" name="action" value="inbox_thread_bulk_purge" class="danger-text" data-admin-unlock-required data-confirm="Permanently delete the selected conversations and all their messages, drafts, and attachments from Inbox? This cannot be undone. Delivery receipts are kept." disabled>Delete Selected Permanently</button>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </form>
    <?php endif; ?>
    <div class="inbox-thread-list" data-page="<?= $list['page'] ?>" data-pages="<?= max(1,ceil($list['total']/$list['per_page'])) ?>" data-folder="<?= $h($list['status']) ?>">
        <?php foreach($list['items']as$item): $selected=$threadId===(int)$item['id']; ?>
        <?php if($bulkEnabled): ?><div class="inbox-bulk-row"><label class="inbox-bulk-select"><input type="checkbox" name="threads[]" value="<?= (int)$item['id'].':'.(int)$item['version'] ?>" form="inbox-thread-bulk" aria-label="Select <?= $h($item['subject']) ?>"></label><?php endif; ?>
        <a data-edge="<?= $h($item['last_activity_at'].':'.$item['id']) ?>" data-thread="<?= (int)$item['id'] ?>" class="inbox-thread-item<?= $selected?' selected':'' ?><?= $item['unread']?' unread':'' ?>" href="<?= $h($filterUrl(['thread'=>(int)$item['id']])) ?>"<?= $selected?' aria-current="true"':'' ?>>
            <span class="inbox-avatar inbox-avatar-<?= $h($item['source']) ?>" aria-hidden="true"><?= $h($initials($item['sender_name']?:$item['sender_email'])) ?></span>
            <div class="inbox-thread-copy">
                <div class="inbox-thread-meta">
                    <strong><?= $h($item['sender_name']?:$item['sender_email']) ?></strong>
                    <?php $time($item['last_activity_at']); ?>
                </div>
                <div class="inbox-thread-subject"><?= $h($item['subject']) ?></div>
                <p><?= $item['direction']==='comment'?'Team note: ':($item['direction']==='outbound'?'You: ':'') ?><?= $h(mb_substr($item['preview']??'',0,140)) ?></p>
                <div class="inbox-thread-tags">
                    <span class="inbox-message-count"><?= $messageCount((int)$item['message_count']) ?></span>
                    <?php if (($item['folder']??'')==='review'): ?><span class="inbox-label-tag"><?= $item['sender_verified']?'Unmatched Sender':'Unverified Sender' ?></span><?php endif; ?>
                    <?php if(!empty($item['forward_state'])): $forwardLabel=$item['forward_state']==='forwarded'?'Contains a Forwarded Email':'Email forward queued'; ?>
                        <span class="inbox-forward-marker" role="img" aria-label="<?= $forwardLabel ?>" title="<?= $forwardLabel ?>" data-forward-state="<?= $h($item['forward_state']) ?>" data-forward-thread="<?= (int)$item['id'] ?>"><?php $icon('forward'); $icon('clock'); ?></span>
                    <?php endif; ?>
                    <?php foreach(array_slice($item['labels'],0,1)as$name): ?><span class="inbox-label-tag"><?= $h($name) ?></span><?php endforeach; ?><?php if(count($item['labels'])>1): ?><span class="inbox-more-labels">+<?= count($item['labels'])-1 ?></span><?php endif; ?>
                    <span class="inbox-source-tag"><?php $icon($item['source']); ?><?= $h(audienceIsDonorMail($item) ? 'Donor Correspondence' : $sourceNames[$item['source']]) ?></span>
                </div>
            </div>
            <?php if($item['unread']): ?><span class="inbox-unread-dot" role="img" aria-label="Unread"></span><?php endif; ?>
        </a>
        <?php if($bulkEnabled): ?></div><?php endif; ?>
        <?php endforeach; ?>
        <?php if(!$list['items']): ?><div class="inbox-list-empty"><div class="inbox-empty-icon"><?php $icon($filtered?'search':($list['status']==='todo'?'done':'todo')); ?></div><h2><?= $filtered?'No Matching Conversations':($list['status']==='todo'?'All Caught Up':'No Conversations Here') ?></h2><p><?= $filtered?'Try another search or clear your filters.':($list['status']==='todo'?'New messages will appear here when they arrive.':'Conversations in this folder will appear here.') ?></p><?php if($filtered): ?><a href="<?= $h($clearFiltersUrl) ?>">Clear Filters</a><?php endif; ?></div><?php endif; ?>
    </div>
    <?php audiencePagination(['total'=>$list['total'],'page'=>$list['page'],'size'=>$list['per_page'],
        'label'=>$list['status']==='review'?'Conversations Needing Review':'Conversation Pages','url'=>$filterUrl]); ?>
    <div class="inbox-pane-resizer" role="separator" aria-orientation="vertical" aria-label="Resize Conversations Pane" aria-controls="inbox-conversations inbox-main" aria-valuemin="280" aria-valuemax="840" aria-valuenow="400" tabindex="0" title="Drag to resize · Arrow keys to adjust · Double-click to reset" data-inbox-divider></div>
</section>
<?php endif; ?>
