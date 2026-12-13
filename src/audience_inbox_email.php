<?php
declare(strict_types=1);
require_once __DIR__.'/email_helpers.php';
require_once __DIR__.'/email_ascii_footer.php';
require_once __DIR__.'/user_time_helpers.php';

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
            : 'You enabled email notifications in Inbox. Manage delivery in Inbox > Notifications.')
        . "\n\n" . emailAsciiFooterText();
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
    // The worker has no browser session. An explicit UTC preference is distinct from no selection.
    $zone = $displayTimezone !== null && isset(userTimezoneOptions()[$displayTimezone])
        ? new DateTimeZone($displayTimezone) : applicationTimezone();
    $localTime = ($sentAt ?? new DateTimeImmutable())->setTimezone($zone);
    $h = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $header = [
        'title' => $subject,
        'preheader' => $intro,
        'daylight' => (int) $localTime->format('G') < 18,
        'kicker' => 'MessageMonkey · Audience Inbox',
        'heading' => 'Your Inbox Has New Activity',
        'url' => $url,
        'action' => 'Open Inbox',
        'brand' => applicationBrandLabel(),
        'logo' => applicationPublicUrl('assets/dnr-logo-email.svg', ['v' => applicationVersion(), 'rev' => 'transparent-1']),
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

/** Preserve delivery of older queued notifications that embedded their logos. */
function audienceInboxAlertInlineImages(array $images):array
{
    if(count($images)>2)throw new DomainException('Invalid Inbox email images.');
    $files=[];foreach($images as$image)$files[]=emailInlineImages([$image])[0];return $files;
}
