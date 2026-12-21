<?php
$profileHistory = ['view'=>'contact', 'id'=>$id, 'tab'=>'correspondence',
    'message_page'=>$correspondence['page'], 'message_size'=>$correspondence['size']];
if ($donorLetter): ?>
    <article class="audience-panel" id="donor-letter">
        <a href="<?= $h($url($profileHistory)) ?>">← Back to Correspondence</a>
        <h2 class="preserve-lines"><?= $h($donorLetter['subject']) ?></h2>
        <p class="audience-help">Donor Correspondence · <?= $donorLetter['direction']==='inbound' ? 'Received from' : 'Sent to' ?>
            <?= $h($donorLetter['connection_email']) ?> · <time><?= $h(audienceProfileDate($donorLetter['occurred_at'])) ?></time>
            <?php if (!$donorLetter['sender_verified']): ?> · Unverified sender<?php endif; ?>
        </p>
        <hr>
        <div class="preserve-lines"><?= $h($donorLetter['body_text']) ?></div>
        <?php if ($donorLetter['attachments']): ?>
            <h3>Attachments</h3>
            <ul><?php foreach ($donorLetter['attachments'] as $attachment): ?>
                <li><a href="<?= $h($url($profileHistory + ['letter'=>$letterId, 'attachment'=>$attachment['id']])) ?>"><?= $h($attachment['filename']) ?></a></li>
            <?php endforeach; ?></ul>
        <?php endif; ?>
    </article>
<?php return; endif; ?>
<h2><?= array_filter($correspondence['rows'], 'audienceIsDonorMail') ? 'Message History' : 'Inbox Conversations' ?></h2>
<?php if (!$correspondence['rows']): ?>
    <p>No direct messages or email replies with this connection yet.</p>
<?php else: ?>
    <p class="audience-help">Conversations in Trash stay here until permanently deleted.</p>
    <ul class="person-correspondence">
        <?php foreach ($correspondence['rows'] as $conversation):
            $donor = audienceIsDonorMail($conversation);
            $destination = $donor ? $url($profileHistory + ['letter'=>(int)$conversation['thread_id']]).'#donor-letter'
                : $url(['view'=>'inbox', 'status'=>$conversation['status'], 'thread'=>(int)$conversation['thread_id']]);
        ?>
            <li>
                <a href="<?= $h($destination) ?>">
                    <span>
                        <strong><?= $h($conversation['subject'] !== '' ? $conversation['subject'] : '(No subject)') ?></strong>
                        <span class="audience-help">
                            <?php if ($donor): ?>Donor Correspondence · <?php elseif ($conversation['source'] === 'email'): ?>Email Reply · <?php endif; ?>
                            <?= $conversation['direction']==='inbound' ? 'Received from' : ($donor ? 'Sent by' : 'Last sent by') ?> <?= $h($conversation['sender'] ?: 'Team member') ?> · <time><?= $h(audienceProfileDate($conversation['sent_at'])) ?></time>
                        </span>
                    </span>
                    <span class="audience-status"><?= $donor ? ($conversation['direction']==='inbound' ? 'Received' : 'Sent') : $h(AUDIENCE_INBOX_FOLDERS[$conversation['status']]) ?></span>
                    <?php audienceNavIcon('chevron-right'); ?>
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
