<?php
$assignmentFailed = $error !== '' && ($_POST['action'] ?? '') === 'inbox_assign_reply';
$assignment = $assignmentFailed ? $_POST : [];
$selectedMessage = \Dnr\Http\RequestInput::positiveInt($assignment, 'message_id') ?? (int)$forwardMessages[0]['id'];
$assignedTo = \Dnr\Http\RequestInput::positiveInt($assignment, 'assigned_to');
$priority = \Dnr\Http\RequestInput::string($assignment, 'priority', 'normal');
?>
<dialog id="inbox-reply-task-dialog" class="inbox-email-dialog" aria-labelledby="inbox-reply-task-title"<?= $assignmentFailed?' data-reopen-dialog':'' ?>>
    <form method="post" action="<?= $h($filterUrl(['thread'=>$threadId,'message_page'=>$messagePage,'message_size'=>$messageSize,'before'=>$before])) ?>">
        <?php $form('inbox_assign_reply',['thread_id'=>$threadId,'operation_token'=>creationFormToken()]); ?>
        <div class="dialog-heading"><h2 id="inbox-reply-task-title">Assign Reply Task</h2><button type="button" data-close-dialog aria-label="Close">×</button></div>
        <?php $emailLabel='Message to Reply To'; include __DIR__.'/inbox-email-picker.php'; ?>
        <?php if ($replyReasons): ?><p class="inbox-notice"><?= $h(implode(' ', $replyReasons)) ?></p><?php endif; ?>
        <label>Assign To
            <select name="assigned_to" required>
                <option value="">Choose a MOED user</option>
                <?php foreach($replyTaskUsers as $user): ?>
                    <option value="<?= (int)$user['id'] ?>"<?= $assignedTo===(int)$user['id']?' selected':'' ?>><?= $h($user['username'].' · '.$user['email']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <div class="inbox-task-schedule">
            <label>Due Date (Optional)
                <input type="date" name="due_date" value="<?= $h(\Dnr\Http\RequestInput::string($assignment,'due_date')) ?>">
            </label>
            <label>Urgency
                <select name="priority"><?php foreach(followUpTaskPriorities() as $value=>$label): ?>
                    <option value="<?= $h($value) ?>"<?= $priority===$value?' selected':'' ?>><?= $h($label) ?></option>
                <?php endforeach; ?></select>
            </label>
        </div>
        <label for="inbox-reply-task-note">Note to Assignee (Optional)</label>
        <textarea id="inbox-reply-task-note" name="assignment_note" rows="3" maxlength="<?= AUDIENCE_INBOX_INTERNAL_NOTE_MAX ?>"><?= $h(\Dnr\Http\RequestInput::string($assignment, 'assignment_note')) ?></textarea>
        <?php if(!$replyTaskUsers): ?><p class="inbox-error">No active editors or administrators have a verified email address.</p>
        <?php elseif($forwardRequirement!==null): ?><p class="inbox-error"><?= $h($forwardRequirement) ?></p>
        <?php else: ?><p class="audience-help">MOED emails the assignee the task link, due date, urgency, and any note you add. Your team can see the assignment and note in this conversation. The note also fills in the task’s editable Notes field.</p><?php endif; ?>
        <?php if($assignmentFailed): ?><p class="inbox-error" role="alert"><?= $h($error) ?></p><?php endif; ?>
        <div class="form-actions"><button data-button="tertiary" type="button" data-close-dialog>Cancel</button>
            <button type="submit" class="primary"<?= !$replyTaskUsers||$forwardRequirement!==null?' disabled':'' ?>><?php $icon('task'); ?>Assign Task</button>
        </div>
    </form>
</dialog>
