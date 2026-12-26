<section class="audience-notes" aria-label="Connection Notes">
    <p class="audience-help">Browse notes from active and archived connections. Search note text, connection names, email addresses, or authors.</p>
    <div class="audience-definition-controls mm-search-row">
        <span class="notes-compact-title" aria-hidden="true"><?= $h($pageTitle) ?></span>
        <form method="get" class="audience-list-search audience-definition-search">
            <?php audienceInputs(array_diff_key($noteQuery,['note_search'=>true])); ?>
            <label class="search-with-icon"><?php audienceNavIcon('search'); ?><input id="connection-note-search" type="search" name="note_search" maxlength="200" autocomplete="off" aria-label="Search Connection Notes" placeholder="Search Notes" value="<?= $h($noteSearch) ?>"></label>
            <button type="submit" data-mm-search-text="connection-note-search">Search</button>
        </form>
        <form method="get" class="audience-definition-sort">
            <?php audienceInputs(array_diff_key($noteQuery,['note_order'=>true])); ?>
            <label for="connection-note-order">Sort By</label>
            <select id="connection-note-order" name="note_order" data-auto-submit>
                <option value="newest"<?= $noteOrder==='newest'?' selected':'' ?>>Date Added (Newest First)</option>
                <option value="oldest"<?= $noteOrder==='oldest'?' selected':'' ?>>Date Added (Oldest First)</option>
            </select>
        </form>
        <a class="mm-clear-all" href="<?= $h($url(['view'=>'notes','per_page'=>$pageSize])) ?>">Clear All</a>
    </div>
    <div class="audience-notes-list">
        <?php foreach($noteRows as$note): $connectionName=trim($note['first_name'].' '.$note['last_name']); ?>
            <article class="audience-note" data-note-id="<?= (int)$note['id'] ?>">
                <header class="audience-notes-heading">
                    <div>
                        <a class="audience-notes-connection" href="<?= $h($url(['view'=>'contact','id'=>$note['contact_id'],'tab'=>'notes'])) ?>"><?= $h($connectionName!==''?$connectionName:($note['email']??'Subsplash Donor #'.$note['contact_id'])) ?></a>
                        <?php if($note['is_archived']): ?><span class="audience-help"> · Archived</span><?php endif; ?>
                        <?php if($connectionName!==''&&!empty($note['email'])): ?><span class="audience-notes-email audience-help"><?= $h($note['email']) ?></span><?php endif; ?>
                    </div>
                    <time class="audience-help" datetime="<?= $h(str_replace(' ','T',$note['created_at']).'Z') ?>"><?= $h(audienceProfileDate($note['created_at'])) ?></time>
                </header>
                <p class="audience-notes-author audience-help">Added by <?= $h($note['actor_label']) ?><?= $note['version']>1?' · edited':'' ?></p>
                <p class="preserve-lines audience-notes-body"><?= $h($note['body']) ?></p>
            </article>
        <?php endforeach; ?>
        <?php if(!$noteRows): ?><p class="audience-empty"><?= $noteSearch!==''?'No connection notes match your search.':'No connection notes yet. Add a note from a connection’s profile.' ?></p><?php endif; ?>
    </div>
    <?php audiencePagination(['total'=>$noteTotal,'page'=>$notePage,'size'=>$pageSize,'label'=>'Connection Notes Pages','params'=>$noteQuery,'url'=>$url]); ?>
</section>
