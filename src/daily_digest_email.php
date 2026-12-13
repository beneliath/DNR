<?php

declare(strict_types=1);
require_once __DIR__ . '/email_ascii_footer.php';

function dailyTaskDigestHtmlEscape(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** @param array<string, scalar|null> $query */
function dailyTaskDigestHtmlUrl(
    string $path,
    array $query = [],
    string $fragment = ''
): string {
    $url = applicationPublicUrl($path, $query);
    if ($fragment !== '') {
        $url .= '#' . rawurlencode($fragment);
    }
    return dailyTaskDigestHtmlEscape($url);
}

/** @return array{background: string, color: string} */
function dailyTaskDigestPriorityStyle(mixed $priority): array
{
    return match ((string) $priority) {
        'urgent' => ['background' => '#fff0ee', 'color' => '#b42318'],
        'high' => ['background' => '#fff3d8', 'color' => '#843600'],
        'low' => ['background' => '#e7f6ef', 'color' => '#137a55'],
        default => ['background' => '#eeedff', 'color' => '#5146ce'],
    };
}

/** @return array{background: string, color: string} */
function dailyTaskDigestStatusStyle(mixed $status): array
{
    return match ((string) $status) {
        'in_progress' => ['background' => '#eeedff', 'color' => '#5146ce'],
        'waiting' => ['background' => '#fff3d8', 'color' => '#843600'],
        'completed' => ['background' => '#e7f6ef', 'color' => '#137a55'],
        'canceled' => ['background' => '#fff0ee', 'color' => '#b42318'],
        default => ['background' => '#f0f1f8', 'color' => '#555e7b'],
    };
}

/** @return array{background: string, color: string} */
function dailyTaskDigestConfirmationStyle(mixed $status): array
{
    return match ((string) $status) {
        'confirmed' => ['background' => '#e7f6ef', 'color' => '#137a55'],
        'under_review' => ['background' => '#fff3d8', 'color' => '#843600'],
        'work_in_progress' => ['background' => '#eeedff', 'color' => '#5146ce'],
        default => ['background' => '#f0f1f8', 'color' => '#555e7b'],
    };
}

/** @param array<string, mixed> $task */
function dailyTaskDigestTaskSubject(array $task): array
{
    if (function_exists('followUpTaskSubjectFromRow')) {
        return followUpTaskSubjectFromRow($task);
    }
    return [
        'type' => 'general',
        'label' => applicationGeneralWorkLabel(),
        'url' => 'tasks.php',
    ];
}

/**
 * @param array<string, mixed> $user
 * @param array<string, mixed> $digest
 */
function renderDailyTaskDigestText(
    array $user,
    array $digest,
    string $businessDate
): string {
    $name = trim((string) ($user['first_name'] ?? ''));
    if ($name === '') {
        $name = trim((string) ($user['username'] ?? 'there')) ?: 'there';
    }
    $role = (string) ($user['role'] ?? '');
    $canManage = in_array($role, ['admin', 'editor'], true);
    $brandName = applicationBrandName();
    $dashboard = is_array($digest['dashboard'] ?? null) ? $digest['dashboard'] : [];
    $counts = is_array($digest['counts'] ?? null) ? $digest['counts'] : [];
    $taskSummary = is_array($dashboard['task_summary'] ?? null)
        ? $dashboard['task_summary']
        : [
            'active' => (int) ($counts['active'] ?? 0),
            'overdue' => (int) ($counts['dashboard_overdue'] ?? $counts['overdue'] ?? 0),
            'today' => (int) ($counts['dashboard_today'] ?? $counts['today'] ?? 0),
        ];
    $myTasks = is_array($dashboard['my_tasks'] ?? null)
        ? $dashboard['my_tasks']
        : array_slice(array_merge(
            is_array($digest['overdue'] ?? null) ? $digest['overdue'] : [],
            is_array($digest['today'] ?? null) ? $digest['today'] : [],
            is_array($digest['upcoming'] ?? null) ? $digest['upcoming'] : [],
            is_array($digest['waiting'] ?? null) ? $digest['waiting'] : []
        ), 0, 8);
    $upcoming = is_array($dashboard['upcoming_engagements'] ?? null)
        ? $dashboard['upcoming_engagements']
        : [];
    $readiness = is_array($dashboard['readiness_items'] ?? null)
        ? $dashboard['readiness_items']
        : [];
    $closeouts = is_array($dashboard['financial_closeouts'] ?? null)
        ? $dashboard['financial_closeouts']
        : (is_array($digest['closeouts'] ?? null) ? $digest['closeouts'] : []);
    $upcomingCount = (int) ($dashboard['upcoming_count'] ?? count($upcoming));
    $closeoutCount = (int) (
        $dashboard['financial_closeout_count']
        ?? $counts['closeouts']
        ?? count($closeouts)
    );
    $inboundCount = $canManage
        ? (int) ($dashboard['inbound_review_count'] ?? 0)
        : 0;
    $statusLabels = followUpTaskStatuses();
    $priorityLabels = followUpTaskPriorities();
    $dashboardDays = applicationWorkflowSetting('dashboard_upcoming_days');

    $lines = [
        'Good day, ' . $name . '.',
        '',
        'Here is your ' . $brandName . ' operations view for '
            . digestDisplayDate($businessDate) . '.',
        '',
        'Dashboard Summary',
        '- Engagements, Next ' . $dashboardDays . ' Days: ' . $upcomingCount,
        '- My Active Work: ' . (int) ($taskSummary['active'] ?? 0),
        '- My Overdue Work: ' . (int) ($taskSummary['overdue'] ?? 0),
        '- Due Today: ' . (int) ($taskSummary['today'] ?? 0),
        '- Financial Closeouts: ' . $closeoutCount,
    ];
    if ($canManage) {
        $lines[] = '- Mail for Review: ' . $inboundCount;
    }

    $lines[] = '';
    $lines[] = 'Upcoming Engagements (' . $upcomingCount . ')';
    if ($upcoming === []) {
        $lines[] = '- No upcoming engagements.';
    } else {
        foreach ($upcoming as $engagement) {
            $lines[] = '- ' . dashboardEngagementLabel($engagement) . ' · '
                . (string) ($engagement['organization_name'] ?? 'Organization') . ' · '
                . dashboardDateRangeLabel(
                    $engagement['event_start_date'] ?? '',
                    $engagement['event_end_date'] ?? ''
                );
            $lines[] = '  ' . applicationPublicUrl('view_engagement.php', [
                'id' => (int) ($engagement['id'] ?? 0),
            ]);
        }
        if ($upcomingCount > count($upcoming)) {
            $lines[] = '- … and ' . ($upcomingCount - count($upcoming)) . ' more';
        }
    }

    $lines[] = '';
    $lines[] = 'My Work (' . (int) ($taskSummary['active'] ?? 0) . ')';
    if ($myTasks === []) {
        $lines[] = '- No active assigned work. You are caught up.';
    } else {
        foreach ($myTasks as $task) {
            $dueState = followUpTaskDueState($task['due_date'] ?? null, $businessDate);
            $subject = dailyTaskDigestTaskSubject($task);
            $status = (string) ($task['status'] ?? 'open');
            $priority = (string) ($task['priority'] ?? 'normal');
            $lines[] = '- [' . ($priorityLabels[$priority] ?? ucfirst($priority))
                . ' · ' . ($statusLabels[$status] ?? \Dnr\Domain\ReferenceData::label($status)) . '] '
                . trim((string) ($task['title'] ?? 'Task')) . ' — '
                . $dueState['label'];
            $waitingOn = trim((string) ($task['waiting_on'] ?? ''));
            if ($waitingOn !== '') {
                $lines[] = '  Waiting On: ' . $waitingOn;
            }
            $lines[] = '  Related: ' . (string) ($subject['label'] ?? applicationGeneralWorkLabel())
                . ' — ' . applicationPublicUrl((string) ($subject['url'] ?? 'tasks.php'));
            $lines[] = '  Open: ' . ($canManage
                ? applicationPublicUrl('edit_task.php', [
                    'id' => (int) ($task['id'] ?? 0),
                    'return_to' => 'dashboard.php',
                ])
                : applicationPublicUrl((string) ($subject['url'] ?? 'tasks.php')));
        }
        if ((int) ($taskSummary['active'] ?? 0) > count($myTasks)) {
            $lines[] = '- … and '
                . ((int) $taskSummary['active'] - count($myTasks)) . ' more';
        }
    }

    $lines[] = '';
    $readinessCount = (int)($dashboard['readiness_count'] ?? count($readiness));
    $lines[] = 'Event Readiness (' . $readinessCount . ')';
    if ($readinessCount > count($readiness)) {
        $lines[] = 'View all affected events · '.applicationPublicUrl('dashboard.php').'#event-readiness';
    }
    if ($readiness === []) {
        $lines[] = '- Upcoming records are ready.';
    } else {
        foreach ($readiness as $engagement) {
            $issues = is_array($engagement['readiness_issues'] ?? null)
                ? $engagement['readiness_issues']
                : dashboardEngagementReadinessIssues($engagement);
            $lines[] = '- ' . dashboardEngagementLabel($engagement) . ' — '
                . implode('; ', array_map('strval', $issues));
            $lines[] = '  ' . applicationPublicUrl(
                $canManage ? 'edit_engagement.php' : 'view_engagement.php',
                ['id' => (int) ($engagement['id'] ?? 0)]
            );
        }
    }

    $lines[] = '';
    $lines[] = 'Financial Closeouts (' . $closeoutCount . ')';
    if ($closeouts === []) {
        $lines[] = '- Closeouts are current.';
    } else {
        foreach ($closeouts as $engagement) {
            $title = dashboardEngagementLabel($engagement);
            $endDate = (string) (
                ($engagement['event_end_date'] ?? '')
                ?: ($engagement['event_start_date'] ?? '')
            );
            $lines[] = '- ' . $title . ' · '
                . (string) ($engagement['organization_name'] ?? 'Organization')
                . ' — ended ' . $endDate;
            $lines[] = '  ' . applicationPublicUrl(
                $canManage ? 'close_engagement.php' : 'view_engagement.php',
                ['id' => (int) ($engagement['id'] ?? 0)]
            );
        }
        if ($closeoutCount > count($closeouts)) {
            $lines[] = '- … and ' . ($closeoutCount - count($closeouts)) . ' more';
        }
    }

    if ($canManage && $inboundCount > 0) {
        $lines[] = '';
        $lines[] = 'Review inbound mail: ' . applicationPublicUrl(
            'inbound_mail.php',
            ['status' => 'review']
        );
    }
    $lines[] = '';
    $lines[] = 'Open your work queue: ' . applicationPublicUrl('tasks.php', [
        'view' => 'my',
    ]);
    $lines[] = 'Open your Dashboard: ' . applicationPublicUrl('dashboard.php');
    $lines[] = 'Manage delivery settings in My Profile > Notification Preferences.';

    return implode("\n", $lines);
}

/**
 * Render a deliberately light-only, email-client-compatible Dashboard snapshot.
 * Dynamic values are escaped here even though the same data is escaped on the
 * web Dashboard; queued mail must remain safe when records change later.
 *
 * @param array<string, mixed> $user
 * @param array<string, mixed> $digest
 */
function renderDailyTaskDigestHtml(
    array $user,
    array $digest,
    string $businessDate
): string {
    $name = trim((string) ($user['first_name'] ?? ''));
    if ($name === '') {
        $name = trim((string) ($user['username'] ?? 'there')) ?: 'there';
    }
    $role = (string) ($user['role'] ?? '');
    $canManage = in_array($role, ['admin', 'editor'], true);
    $brandName = applicationBrandName();
    $displayDate = digestDisplayDate($businessDate);
    $dashboardUpcomingDays = applicationWorkflowSetting('dashboard_upcoming_days');
    $dashboard = is_array($digest['dashboard'] ?? null) ? $digest['dashboard'] : [];
    $counts = is_array($digest['counts'] ?? null) ? $digest['counts'] : [];

    $taskSummary = is_array($dashboard['task_summary'] ?? null)
        ? $dashboard['task_summary']
        : [
            'active' => (int) ($counts['overdue'] ?? 0)
                + (int) ($counts['today'] ?? 0)
                + (int) ($counts['upcoming'] ?? 0)
                + (int) ($counts['waiting'] ?? 0),
            'overdue' => (int) ($counts['overdue'] ?? 0),
            'today' => (int) ($counts['today'] ?? 0),
        ];
    $myTasks = is_array($dashboard['my_tasks'] ?? null)
        ? $dashboard['my_tasks']
        : array_slice(array_merge(
            is_array($digest['overdue'] ?? null) ? $digest['overdue'] : [],
            is_array($digest['today'] ?? null) ? $digest['today'] : [],
            is_array($digest['upcoming'] ?? null) ? $digest['upcoming'] : [],
            is_array($digest['waiting'] ?? null) ? $digest['waiting'] : []
        ), 0, 8);
    $upcomingEngagements = is_array($dashboard['upcoming_engagements'] ?? null)
        ? $dashboard['upcoming_engagements']
        : [];
    $readinessItems = is_array($dashboard['readiness_items'] ?? null)
        ? $dashboard['readiness_items']
        : [];
    $financialCloseouts = is_array($dashboard['financial_closeouts'] ?? null)
        ? $dashboard['financial_closeouts']
        : (is_array($digest['closeouts'] ?? null) ? $digest['closeouts'] : []);
    $upcomingCount = (int) ($dashboard['upcoming_count'] ?? count($upcomingEngagements));
    $financialCloseoutCount = (int) (
        $dashboard['financial_closeout_count']
        ?? $counts['closeouts']
        ?? count($financialCloseouts)
    );
    $inboundReviewCount = $canManage
        ? (int) ($dashboard['inbound_review_count'] ?? 0)
        : 0;
    $statusLabels = function_exists('followUpTaskStatuses')
        ? followUpTaskStatuses()
        : [
            'open' => 'Open',
            'in_progress' => 'In Progress',
            'waiting' => 'Waiting',
            'completed' => 'Completed',
            'canceled' => 'Canceled',
        ];

    $preheader = sprintf(
        '%d active task%s, %d overdue, and %d due today.',
        (int) ($taskSummary['active'] ?? 0),
        (int) ($taskSummary['active'] ?? 0) === 1 ? '' : 's',
        (int) ($taskSummary['overdue'] ?? 0),
        (int) ($taskSummary['today'] ?? 0)
    );
    $dashboardUrl = dailyTaskDigestHtmlUrl('dashboard.php');
    $taskQueueUrl = dailyTaskDigestHtmlUrl('tasks.php', ['view' => 'my']);
    $engagementsUrl = dailyTaskDigestHtmlUrl('engagements.php', [
        'sort_by' => 'date',
        'date_sort' => 'asc',
    ]);
    $closeoutsUrl = dailyTaskDigestHtmlUrl('dashboard.php', [], 'financial-closeouts');
    $inboundUrl = dailyTaskDigestHtmlUrl('inbound_mail.php', ['status' => 'review']);
    $newTaskUrl = dailyTaskDigestHtmlUrl('add_task.php', [
        'return_to' => 'dashboard.php',
    ]);
    $newEngagementUrl = dailyTaskDigestHtmlUrl('index.php');
    $h = 'dailyTaskDigestHtmlEscape';
    $header = [
        'title' => $brandName . ' Daily Digest',
        'preheader' => $preheader,
        'kicker' => 'Daily Digest',
        'daylight' => true,
        'heading' => 'Good day, ' . $name,
        'subtitle' => $displayDate,
        'url' => applicationPublicUrl('dashboard.php'),
        'action' => 'Open Dashboard',
        'brand' => applicationBrandLabel(),
        'logo' => emailBrandLogoUrl(),
    ];
    $metrics = [
        ['label' => 'Engagements', 'count' => $upcomingCount, 'color' => '#5146ce', 'escapedUrl' => $engagementsUrl],
        ['label' => 'My Active Work', 'count' => (int) ($taskSummary['active'] ?? 0), 'color' => '#137a55', 'escapedUrl' => $taskQueueUrl],
        ['label' => 'My Overdue Work', 'count' => (int) ($taskSummary['overdue'] ?? 0), 'color' => '#b42318', 'escapedUrl' => $taskQueueUrl],
    ];
    // Retain the main styling inline in clients that strip the <head>.
    $surface = 'width:100%;table-layout:fixed;border:1px solid #e1e4f0;border-radius:16px;background:#fff;overflow:hidden';
    $heading = 'margin:0;color:#1c203b;font-weight:700;letter-spacing:-.025em;font-size:18px;line-height:1.35';
    $record = 'font-size:15px;font-weight:700;color:#1c203b;line-height:1.45;text-decoration:none';
    $detail = 'margin:4px 0 0;color:#606984;font-size:13px;line-height:1.45';
    $action = 'color:#5146ce;font-size:13px;line-height:1.45;font-weight:700;text-decoration:none';
    $pill = 'display:inline-block;box-sizing:border-box;max-width:100%;padding:4px 9px;border-radius:8px;font-size:12px;font-weight:600;line-height:16px;';
    $row = 'padding:15px 22px;border-top:1px solid #e1e4f0';
    ob_start();
    require __DIR__ . '/templates/report-email-header.php';
    ?>
                <tr><td align="center" bgcolor="#f8f9fd" style="padding:14px 12px;border-top:1px solid #e1e4f0;border-radius:0 0 17px 17px">
                    <table role="presentation" width="100%" style="width:100%;table-layout:fixed"><tr>
                        <td align="center">
                            <a class="digest-shortcut" href="<?= $closeoutsUrl ?>" style="<?= $action ?>">Financial Closeouts
                                <strong style="<?= $pill ?>color:#843600;background:#fff3d8"><?= $financialCloseoutCount ?></strong>
                            </a>
                        </td>
                        <?php if ($canManage): ?>
                        <td align="center" style="border-left:1px solid #e1e4f0">
                            <a class="digest-shortcut" href="<?= $inboundUrl ?>" style="<?= $action ?>">Mail for Review
                                <strong style="<?= $pill ?>color:#5146ce;background:#eeedff"><?= $inboundReviewCount ?></strong>
                            </a>
                        </td>
                        <?php endif; ?>
                    </tr></table>
                </td></tr>
            </table>
        </td></tr>
        <tr><td style="padding-top:16px">
            <table role="presentation" width="100%" class="email-surface" bgcolor="#ffffff" style="<?= $surface ?>">
                <tr><td class="content-padding" style="padding:18px 22px">
                    <table role="presentation" width="100%" style="width:100%"><tr>
                        <td>
                            <h2 style="<?= $heading ?>">Upcoming Engagements</h2>
                        </td>
                        <td align="right" style="padding-left:10px;white-space:nowrap">
                            <a href="<?= $engagementsUrl ?>" style="<?= $action ?>">View All&nbsp;→</a>
                        </td>
                    </tr></table>
                    <p style="<?= $detail ?>">Events starting or continuing in the next <?= $dashboardUpcomingDays ?> days</p>
                </td></tr>
                <?php if (!$upcomingEngagements): ?>
                    <tr><td align="center" style="<?= $row ?>;color:#606984;font-size:14px">No upcoming engagements</td></tr>
                <?php endif; ?>
                <?php foreach ($upcomingEngagements as $engagement):
                    $engagementUrl = dailyTaskDigestHtmlUrl('view_engagement.php', ['id' => (int) ($engagement['id'] ?? 0)]);
                    $issues = is_array($engagement['readiness_issues'] ?? null)
                        ? $engagement['readiness_issues']
                        : (function_exists('dashboardEngagementReadinessIssues') ? dashboardEngagementReadinessIssues($engagement) : []);
                    $confirmation = dailyTaskDigestConfirmationStyle($engagement['confirmation_status'] ?? '');
                ?>
                <tr><td class="content-padding" style="<?= $row ?>">
                    <table role="presentation" width="100%" style="width:100%;table-layout:fixed"><tr>
                        <td class="mobile-column" style="padding-right:12px">
                            <a href="<?= $engagementUrl ?>" style="<?= $record ?>"><?= $h(dashboardEngagementLabel($engagement)) ?></a>
                            <div style="<?= $detail ?>"><?= $h($engagement['organization_name'] ?? 'Organization') ?> · <?= $h(dashboardDateRangeLabel($engagement['event_start_date'] ?? '', $engagement['event_end_date'] ?? '')) ?></div>
                        </td>
                        <td class="record-meta" align="right" width="37%" style="width:37%">
                            <?php if ($issues): ?>
                            <span style="<?= $pill ?>background:#fff0ee;color:#b42318"><?= count($issues) ?> detail<?= count($issues) === 1 ? '' : 's' ?> needed</span>
                            <?php endif; ?>
                            <span style="<?= $pill ?>background:<?= $confirmation['background'] ?>;color:<?= $confirmation['color'] ?>"><?= $h(dashboardConfirmationStatusLabel($engagement['confirmation_status'] ?? '')) ?></span>
                        </td>
                    </tr></table>
                </td></tr>
                <?php endforeach; ?>
            </table>
        </td></tr>
        <tr><td style="padding-top:16px">
            <table role="presentation" width="100%" class="email-surface" bgcolor="#ffffff" style="<?= $surface ?>;table-layout:auto">
                <tr><td class="content-padding" colspan="2" style="padding:18px 22px">
                    <table role="presentation" width="100%" style="width:100%"><tr>
                        <td>
                            <h2 style="<?= $heading ?>">My Work</h2>
                        </td>
                        <td align="right" style="padding-left:10px;white-space:nowrap">
                            <a href="<?= $taskQueueUrl ?>" style="<?= $action ?>">Open My Work&nbsp;→</a>
                        </td>
                    </tr></table>
                    <p style="<?= $detail ?>"><?= (int) ($taskSummary['today'] ?? 0) ?> due today, ordered by urgency and due date.</p>
                </td></tr>
                <?php if (!$myTasks): ?>
                    <tr><td colspan="2" align="center" style="<?= $row ?>;color:#606984;font-size:14px">No active assigned work. You are caught up.</td></tr>
                <?php endif; ?>
                <?php foreach ($myTasks as $task):
                    $dueState = followUpTaskDueState($task['due_date'] ?? null, $businessDate);
                    [$rowClass, $rowBackground, $edgeColor] = match ($dueState['key']) {
                        'overdue' => ['task-row-overdue', '#ffe8ee', '#d92d20'],
                        'today' => ['task-row-today', '#e4f2ff', '#2563eb'],
                        default => ['email-surface', '#ffffff', '#ffffff'],
                    };
                    $subject = dailyTaskDigestTaskSubject($task);
                    $subjectUrl = dailyTaskDigestHtmlUrl((string) ($subject['url'] ?? 'tasks.php'));
                    $taskUrl = $canManage
                        ? dailyTaskDigestHtmlUrl('edit_task.php', ['id' => (int) ($task['id'] ?? 0), 'return_to' => 'dashboard.php'])
                        : $subjectUrl;
                    $priority = dailyTaskDigestPriorityStyle($task['priority'] ?? 'normal');
                    $status = dailyTaskDigestStatusStyle($task['status'] ?? 'open');
                ?>
                <tr class="<?= $rowClass ?>" bgcolor="<?= $rowBackground ?>">
                    <td width="4" class="task-edge-<?= $h($dueState['key']) ?>" bgcolor="<?= $edgeColor ?>" style="width:4px;background-color:<?= $edgeColor ?>"></td>
                    <td class="content-padding task-content-cell" bgcolor="<?= $rowBackground ?>" style="<?= $row ?>;padding-left:18px;background-color:<?= $rowBackground ?>">
                        <table role="presentation" width="100%" style="width:100%;table-layout:fixed"><tr>
                            <td class="mobile-column" style="padding-right:12px">
                                <a href="<?= $taskUrl ?>" style="<?= $record ?>"><?= $h($task['title'] ?? 'Task') ?></a>
                                <div style="<?= $detail ?>"><a href="<?= $subjectUrl ?>" style="color:#48516d;text-decoration:none"><?= $h($subject['label'] ?? applicationGeneralWorkLabel()) ?></a></div>
                            </td>
                            <td class="record-meta" align="right" width="41%" style="width:41%">
                                <span style="<?= $pill ?>background:<?= $priority['background'] ?>;color:<?= $priority['color'] ?>"><?= $h($dueState['label']) ?></span>
                                <span style="<?= $pill ?>background:<?= $status['background'] ?>;color:<?= $status['color'] ?>"><?= $h($statusLabels[$task['status'] ?? ''] ?? ($task['status'] ?? 'Open')) ?></span>
                            </td>
                        </tr></table>
                    </td>
                </tr>
                <?php endforeach; ?>
            </table>
        </td></tr>
        <tr><td style="padding:24px 2px 12px">
            <h2 style="<?= $heading ?>">Needs Attention</h2>
            <?php if ($canManage && $inboundReviewCount > 0): ?>
                <p style="<?= $detail ?>"><a href="<?= $inboundUrl ?>" style="<?= $action ?>"><?= $inboundReviewCount ?> Message<?= $inboundReviewCount === 1 ? '' : 's' ?> Awaiting Review&nbsp;→</a></p>
            <?php endif; ?>
        </td></tr>
        <tr><td>
            <table role="presentation" width="100%" style="width:100%;table-layout:fixed"><tr>
                <td class="mobile-column" width="50%" valign="top" style="width:50%;padding-right:7px">
                    <table role="presentation" width="100%" class="email-surface" bgcolor="#ffffff" style="<?= $surface ?>">
                        <tr><td style="padding:17px 18px">
                            <h3 style="<?= $heading ?>;font-size:16px">Event Readiness (<?= (int) ($dashboard['readiness_count'] ?? count($readinessItems)) ?>)</h3>
                            <p style="<?= $detail ?>">Missing essentials for upcoming events.</p>
                            <?php if (($dashboard['readiness_count'] ?? 0) > count($readinessItems)): ?>
                                <a href="<?= $dashboardUrl ?>#event-readiness" style="<?= $action ?>">View All Affected Events</a>
                            <?php endif; ?>
                        </td></tr>
                        <?php if (!$readinessItems): ?>
                            <tr><td style="<?= $row ?>;color:#606984;font-size:14px">Upcoming records are ready</td></tr>
                        <?php endif; ?>
                        <?php foreach ($readinessItems as $engagement):
                            $readinessUrl = dailyTaskDigestHtmlUrl(
                                $canManage ? 'edit_engagement.php' : 'view_engagement.php',
                                ['id' => (int) ($engagement['id'] ?? 0)]
                            );
                            $issues = is_array($engagement['readiness_issues'] ?? null)
                                ? $engagement['readiness_issues'] : dashboardEngagementReadinessIssues($engagement);
                        ?>
                        <tr><td style="<?= $row ?>;padding:14px 18px">
                            <a href="<?= $readinessUrl ?>" style="<?= $record ?>;font-size:14px"><?= $h(dashboardEngagementLabel($engagement)) ?></a>
                            <div style="margin-top:4px">
                                <?php foreach ($issues as $issue): ?>
                                <span style="<?= $pill ?>margin:3px 2px 0 0;color:#843600;background:#fff3d8"><?= $h($issue) ?></span>
                                <?php endforeach; ?>
                            </div>
                        </td></tr>
                        <?php endforeach; ?>
                    </table>
                </td>
                <td class="mobile-column" width="50%" valign="top" style="width:50%;padding-left:7px">
                    <table role="presentation" width="100%" class="email-surface" bgcolor="#ffffff" style="<?= $surface ?>">
                        <tr><td style="padding:17px 18px">
                            <h3 style="<?= $heading ?>;font-size:16px">Financial Closeouts</h3>
                            <p style="<?= $detail ?>">Past events awaiting final figures.</p>
                        </td></tr>
                        <?php if (!$financialCloseouts): ?>
                            <tr><td style="<?= $row ?>;color:#606984;font-size:14px">Closeouts are current</td></tr>
                        <?php endif; ?>
                        <?php foreach ($financialCloseouts as $engagement):
                            $closeoutItemUrl = dailyTaskDigestHtmlUrl(
                                $canManage ? 'close_engagement.php' : 'view_engagement.php',
                                ['id' => (int) ($engagement['id'] ?? 0)]
                            );
                            $endDate = (string) (($engagement['event_end_date'] ?? '') ?: ($engagement['event_start_date'] ?? ''));
                            $daysOverdue = isset($engagement['days_overdue'])
                                ? (int) $engagement['days_overdue']
                                : max(0, (int) (new DateTimeImmutable($businessDate))->diff(new DateTimeImmutable($endDate))->days);
                        ?>
                        <tr><td style="<?= $row ?>;padding:14px 18px">
                            <a href="<?= $closeoutItemUrl ?>" style="<?= $record ?>;font-size:14px"><?= $h(dashboardEngagementLabel($engagement)) ?></a>
                            <div style="<?= $detail ?>"><?= $h($engagement['organization_name'] ?? 'Organization') ?> · ended <?= $h($endDate) ?></div>
                            <strong style="display:block;color:#843600;font-size:12px;margin-top:6px"><?= $daysOverdue ?> day<?= $daysOverdue === 1 ? '' : 's' ?> overdue</strong>
                        </td></tr>
                        <?php endforeach; ?>
                    </table>
                </td>
            </tr></table>
        </td></tr>
        <?php if ($canManage): ?>
            <tr><td align="center" style="padding-top:19px">
                <a href="<?= $newTaskUrl ?>" style="<?= $action ?>;display:inline-block;padding:10px">+ New Task</a>
                <a href="<?= $newEngagementUrl ?>" style="<?= $action ?>;display:inline-block;padding:10px">+ New Engagement</a>
            </td></tr>
        <?php endif; ?>
    <?php
    $footerAction = 'Open Your Dashboard';
    $footerNote = 'This is your scheduled ' . $brandName . ' Daily Digest. Manage delivery settings in My Profile > Notification Preferences.';
    require __DIR__ . '/templates/report-email-footer.php';
    $html = ob_get_clean();
    if (!is_string($html)) {
        throw new RuntimeException('Unable to render the daily work digest.');
    }
    return trim($html);
}
