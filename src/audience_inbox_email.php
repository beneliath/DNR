<?php
declare(strict_types=1);
require_once __DIR__.'/email_helpers.php';
require_once __DIR__.'/user_time_helpers.php';

function audienceInboxEmailDaylight(?string $displayTimezone, ?DateTimeImmutable $sentAt): bool
{
    // The worker has no browser session. An explicit UTC preference is distinct from no selection.
    $zone = $displayTimezone !== null && isset(userTimezoneOptions()[$displayTimezone])
        ? new DateTimeZone($displayTimezone) : applicationTimezone();
    return (int) ($sentAt ?? new DateTimeImmutable())->setTimezone($zone)->format('G') < 18;
}

/** Keep queued alerts free of conversation content and render the scenery at delivery. */
function audienceInboxAlertCopy(string $url, bool $sample, string $kind): array
{
    if (!filter_var($url, FILTER_VALIDATE_URL) || !in_array(parse_url($url, PHP_URL_SCHEME), ['http','https'], true)) {
        throw new InvalidArgumentException('A valid Inbox URL is required.');
    }
    $subject = ($sample ? '[Sample] ' : '') . 'New activity in MessageMonkey Inbox';
    $intro = $sample ? 'This is the sample MessageMonkey Inbox notification you requested.'
        : ($kind === 'comment' ? 'A team member added an internal note to a conversation.' : 'There is a new message in your Audience Inbox.');
    $text = $intro . "\n\nOpen Inbox: " . $url . "\n\n"
        . ($sample ? 'This is a one-time preview. No customer message content is included.'
            : 'You enabled email notifications in Inbox. Manage delivery in Inbox > Notifications.');
    return ['subject' => $subject, 'text' => $text, 'intro' => $intro];
}

function audienceInboxAlertEmail(
    string $url,
    bool $sample = false,
    string $kind = 'inbound',
    ?string $displayTimezone = null,
    ?DateTimeImmutable $sentAt = null
): array {
    ['subject' => $subject, 'text' => $text, 'intro' => $intro] = audienceInboxAlertCopy($url, $sample, $kind);
    $h = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $header = [
        'title' => $subject,
        'preheader' => $intro,
        'daylight' => audienceInboxEmailDaylight($displayTimezone, $sentAt),
        'kicker' => 'MessageMonkey · Audience Inbox',
        'heading' => 'Your Inbox Has New Activity',
        'url' => $url,
        'action' => 'Open Inbox',
        'brand' => applicationBrandLabel(),
        'logo' => applicationPublicUrl('assets/dnr-logo-email.svg', emailBrandLogoQuery()),
    ];
    $footerAction = 'Open Inbox';
    $footerNote = $sample ? 'This is a one-time preview email. No customer message content is included.'
        : 'You enabled email notifications in Inbox. Manage your preferences in Inbox > Notifications.';
    ob_start();
    require __DIR__ . '/templates/report-email-header.php';
    ?>
                <tr><td class="content-padding" style="padding:24px 28px 26px">
                    <?php if ($sample): ?>
                        <span style="display:inline-block;margin-bottom:12px;padding:5px 10px;background:#eeedff;color:#433a9f;border-radius:7px;font-size:12px;font-weight:700">SAMPLE NOTIFICATION</span>
                    <?php endif; ?>
                    <p style="margin:0;font-size:17px;line-height:1.5;font-weight:650;color:#1c203b"><?= $h($intro) ?></p>
                    <p style="margin:8px 0 0;font-size:15px;line-height:1.6;color:#555e7b">Open the conversation to read the message, reply, or leave a note for your team.</p>
                </td></tr>
            </table>
        </td></tr>
    <?php
    require __DIR__ . '/templates/report-email-footer.php';
    return ['subject' => $subject, 'text' => $text, 'html' => trim((string) ob_get_clean()), 'inline_images' => []];
}

/** Include the assigner's note while keeping the original email behind the authenticated Inbox link. */
function audienceInboxReplyTaskEmail(
    int $taskId, string $assignedBy, ?string $dueDate, string $priority,
    ?string $displayTimezone = null, ?DateTimeImmutable $sentAt = null, string $note = '', bool $isEmail = true
): array {
    require_once __DIR__.'/moed/tasks/policy.php';
    require_once __DIR__.'/moed/tasks/presentation.php';
    require_once __DIR__.'/daily_digest_email.php';
    $url = applicationPublicUrl('tasks.php', ['scope'=>'mine', 'view'=>'all', 'task_id'=>$taskId]);
    $action = $isEmail ? 'Reply to an email' : 'Follow up on a message';
    $subject = "New task #$taskId · ".$action;
    $intro = (trim($assignedBy) ?: 'A team member').' assigned you a task to '.lcfirst($action).' in MessageMonkey.';
    $due = inboxReplyTaskDueLabel($dueDate);
    $urgency = followUpTaskPriorities()[$priority];
    $badge = dailyTaskDigestPriorityStyle($priority);
    $note = trim($note);
    $text = "$intro\n\nDue date: $due\nUrgency: $urgency";
    if ($note !== '') $text .= "\n\nAssignment note\n".$note;
    $text .= "\n\nOpen task #$taskId: $url";
    $h = 'dailyTaskDigestHtmlEscape';
    $header = [
        'title'=>$subject, 'preheader'=>$intro, 'daylight'=>audienceInboxEmailDaylight($displayTimezone, $sentAt),
        'kicker'=>"MessageMonkey · Task #$taskId", 'heading'=>$isEmail ? 'Reply to an Email' : 'Follow Up on a Message',
        'url'=>$url, 'action'=>'Open Task', 'brand'=>applicationBrandLabel(),
        'logo'=>applicationPublicUrl('assets/dnr-logo-email.svg', emailBrandLogoQuery()),
    ];
    $footerAction = 'Open Task';
    ob_start();
    require __DIR__.'/templates/report-email-header.php';
    ?>
                <tr><td class="content-padding" style="padding:24px 28px 26px">
                    <p style="margin:0 0 18px;font-size:17px;line-height:1.5;font-weight:650;color:#1c203b"><?= $h($intro) ?></p>
                    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="width:100%;background:#f5f6fb;border-radius:10px">
                        <tr>
                            <td valign="top" style="padding:16px 8px 16px 16px">
                                <div style="font-size:13px;color:#555e7b;margin-bottom:6px">Due Date</div>
                                <strong style="font-size:16px;line-height:1.5;color:#1c203b"><?= $h($due) ?></strong>
                            </td>
                            <td valign="top" align="right" style="padding:16px 16px 16px 8px">
                                <div style="font-size:13px;color:#555e7b;margin-bottom:6px">Urgency</div>
                                <strong style="display:inline-block;padding:4px 10px;border-radius:7px;font-size:14px;background:<?= $badge['background'] ?>;color:<?= $badge['color'] ?>"><?= $h($urgency) ?></strong>
                            </td>
                        </tr>
                    </table>
                    <?php if ($note !== ''): ?>
                    <div style="margin:18px 0 0;padding:4px 0 4px 14px;border-left:3px solid #6054d9">
                        <strong style="font-size:14px;color:#555e7b">Assignment Note</strong>
                        <p style="margin:6px 0 0;font-size:16px;line-height:1.5;color:#1c203b;overflow-wrap:anywhere;word-break:break-word"><?= nl2br($h($note), false) ?></p>
                    </div>
                    <?php endif; ?>
                    <p style="margin:18px 0 0;font-size:15px;line-height:1.6;color:#555e7b">Open the task and select <strong>Open Message in MessageMonkey</strong> to read the message and reply.</p>
                </td></tr>
            </table>
        </td></tr>
    <?php
    require __DIR__.'/templates/report-email-footer.php';
    return ['subject'=>$subject, 'text'=>$text, 'html'=>trim((string)ob_get_clean())];
}

/** Preserve delivery of older queued notifications that embedded their logos. */
function audienceInboxAlertInlineImages(array $images):array
{
    if(count($images)>2)throw new DomainException('Invalid Inbox email images.');
    $files=[];foreach($images as$image)$files[]=emailInlineImages([$image])[0];return $files;
}
