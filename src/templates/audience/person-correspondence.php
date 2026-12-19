<h2>Inbox Conversations</h2>
<?php if (!$correspondence['rows']): ?>
    <p>No direct messages or email replies with this connection yet.</p>
<?php else: ?>
    <p class="audience-help">Conversations in Trash stay here until permanently deleted.</p>
    <ul class="person-correspondence">
        <?php foreach ($correspondence['rows'] as $conversation): ?>
            <li>
                <a href="<?= $h($url(['view'=>'inbox', 'status'=>$conversation['status'], 'thread'=>(int)$conversation['thread_id']])) ?>" target="_blank" rel="noopener">
                    <span>
                        <strong><?= $h($conversation['subject'] !== '' ? $conversation['subject'] : '(No subject)') ?></strong>
                        <span class="audience-help">
                            <?php if ($conversation['source'] === 'email'): ?>Email Reply · <?php endif; ?>
                            <?= $conversation['direction']==='inbound' ? 'Received from' : 'Last sent by' ?> <?= $h($conversation['sender'] ?: 'Team member') ?> · <time><?= $h(audienceProfileDate($conversation['sent_at'])) ?></time>
                        </span>
                    </span>
                    <span class="audience-status"><?= $h(AUDIENCE_INBOX_FOLDERS[$conversation['status']]) ?></span>
                    <span class="sr-only">Opens in a New Tab</span>
                    <?php audienceNavIcon('external'); ?>
                </a>
            </li>
        <?php endforeach; ?>
    </ul>
    <?php if ($correspondence['total'] > 10) audiencePagination([
        'total'=>$correspondence['total'], 'page'=>$correspondence['page'], 'size'=>$correspondence['size'],
        'page_key'=>'message_page', 'size_key'=>'message_size', 'label'=>'Correspondence Pages',
        'params'=>['view'=>'contact', 'id'=>$id, 'tab'=>'correspondence'], 'url'=>$url,
    ]); ?>
<?php endif; ?>
