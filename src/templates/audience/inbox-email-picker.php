<?php if(count($forwardMessages)===1): $original=$forwardMessages[0]; ?>
    <input type="hidden" name="message_id" value="<?= (int)$original['id'] ?>">
    <p><strong><?= $h($original['email_subject']) ?></strong><br><?= $h($original['sender_email']) ?> · <?php $time($original['occurred_at']); ?></p>
<?php else: ?>
    <label><?= $h($emailLabel) ?>
        <select name="message_id"><?php foreach($forwardMessages as $original): ?>
            <option value="<?= (int)$original['id'] ?>"<?= $selectedMessage===(int)$original['id']?' selected':'' ?>><?= $h($original['email_subject'].' · '.audienceProfileDate($original['occurred_at']).' · '.mb_substr($original['body_text'],0,60)) ?></option>
        <?php endforeach; ?></select>
    </label>
<?php endif; ?>
