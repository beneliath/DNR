<?php

function expectCalendarViewerFeature(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "Calendar viewer feature test failed: {$message}\n");
        exit(1);
    }
}

$root = dirname(__DIR__);
$page = file_get_contents($root . '/src/view_calendar.php');
$viewer = file_get_contents($root . '/src/templates/calendar_month_viewer.php');
$items = file_get_contents($root . '/src/templates/calendar_day_items.php');
$helpers = file_get_contents($root . '/src/calendar_helpers.php');
$styles = file_get_contents($root . '/src/assets/css/modern.css');
$page_styles = file_get_contents($root . '/src/assets/css/pages/calendar_subscription.css');

expectCalendarViewerFeature(
    str_contains($page, '<h1>Calendar</h1>')
        && str_contains($page, '<main class="container calendar-subscription">')
        && str_contains($page, "include 'templates/calendar_month_viewer.php'")
        && str_contains($viewer, 'id="event-calendar"')
        && str_contains($viewer, 'class="calendar-month-table"')
        && str_contains($viewer, 'class="calendar-daily-agenda"')
        && str_contains($viewer, 'calendarViewerPageUrl($calendar_month[\'previous_month\'], $calendar_view_mode)')
        && str_contains($viewer, '$calendar_day[\'previous_day\']')
        && str_contains($viewer, '$calendar_day[\'next_day\']')
        && str_contains($viewer, 'calendar_day_items.php')
        && str_contains($items, 'calendarViewerEventUrl($engagement)')
        && str_contains($helpers, "'view_engagement.php'"),
    'the Calendar page should render a desktop month grid and a mobile day agenda with event links.'
);

expectCalendarViewerFeature(
    str_contains($page, "normalizeCalendarViewerMode(")
        && str_contains($page, "fetchCalendarViewerTasks(")
        && str_contains($page, "fetchCalendarViewerMedia(")
        && str_contains($page, "['my_tasks', 'all_tasks', 'everything']")
        && str_contains($page, "['birthdays', 'everything']")
        && str_contains($helpers, "'events' => 'Events'")
        && str_contains($helpers, "'media' => 'Media'")
        && str_contains($helpers, "'my_tasks' => 'My Tasks'")
        && str_contains($helpers, "'all_tasks' => 'All Tasks'")
        && str_contains($helpers, "'birthdays' => 'Birthdays'")
        && str_contains($helpers, "'everything' => 'Everything'")
        && str_contains($viewer, 'class="calendar-view-filters"')
        && str_contains($viewer, 'calendar-filter-swatch-birthday')
        && str_contains($viewer, 'calendar-filter-swatch-media')
        && str_contains($viewer, "\$mode_value === 'birthdays' || \$mode_value === 'everything'")
        && str_contains($items, 'calendar-task-<?php echo $task_tone; ?>'),
    'the calendar should switch between events, media, personal tasks, all tasks, birthdays, and their combined view.'
);

expectCalendarViewerFeature(
    str_contains($helpers, 'function calendarMonthContext(')
        && str_contains($helpers, 'function calendarDayContext(')
        && str_contains($helpers, 'function fetchCalendarViewerEngagements(')
        && str_contains($helpers, 'function fetchCalendarViewerTasks(')
        && str_contains($helpers, 'function calendarEventsByDate(')
        && str_contains($helpers, 'function calendarTasksByDate(')
        && str_contains($helpers, 'e.event_end_date >= ?'),
    'the calendar viewer should load events overlapping the grid and active tasks due within it.'
);

expectCalendarViewerFeature(
    str_contains($styles, '.calendar-month-table {')
        && preg_match('/html body main\.container,[^{]*\{[^}]*background-color:\s*transparent\s*!important;/s', $styles) === 1
        && str_contains($styles, 'min-width: 900px;')
        && str_contains($styles, '.calendar-month-control')
        && preg_match('/\.calendar-month-navigation\s*\{[^}]*background:\s*transparent\s*!important;/s', $styles) === 1
        && preg_match('/\.calendar-view-filters\s*\{[^}]*background:\s*transparent\s*!important;/s', $styles) === 1
        && preg_match('/\.calendar-subscriptions-section\s*\{[^}]*background:\s*transparent\s*!important;/s', $styles) === 1
        && str_contains($styles, '.calendar-view-filter-events')
        && str_contains($styles, '.calendar-view-filter-media')
        && str_contains($styles, '.calendar-filter-swatch-media')
        && str_contains($styles, '.calendar-event-media')
        && str_contains($styles, '.calendar-view-filter-birthdays')
        && str_contains($styles, '.calendar-filter-swatch-my-task')
        && str_contains($styles, '.calendar-filter-swatch-birthday')
        && str_contains($styles, '.calendar-task-mine')
        && str_contains($styles, '.calendar-task-other')
        && str_contains($styles, '.calendar-event-canceled')
        && str_contains($styles, '.calendar-event-birthday')
        && str_contains($styles, '.calendar-daily-agenda')
        && str_contains($styles, '.calendar-agenda-navigation')
        && preg_match('/@media \(max-width: 860px\)[\s\S]*?\.calendar-month-scroll\s*\{[^}]*display:\s*none !important;/s', $styles) === 1
        && str_contains($styles, '--calendar-today: #be185d;')
        && str_contains($styles, '--calendar-today: #f9a8d4;')
        && preg_match('/\.calendar-month-table td\.is-today\s*\{[^}]*background:\s*var\(--calendar-today-bg\) !important;[^}]*box-shadow:\s*inset 0 0 0 3px var\(--calendar-today\);/s', $styles) === 1
        && preg_match('/\.calendar-today-label\s*\{[^}]*background:\s*var\(--calendar-today\);[^}]*color:\s*var\(--surface\);/s', $styles) === 1
        && str_contains($styles, '@media (max-width: 860px)'),
    'the calendar should use responsive color-coded items, a mobile daily agenda, and a distinct current-day treatment.'
);

expectCalendarViewerFeature(
    str_contains($page, 'assets/css/pages/calendar_subscription.min.css')
        && str_contains($page, '<body class="calendar-subscription-body">')
        && str_contains($page, 'page-heading calendar-subscription-heading')
        && preg_match('/\.calendar-subscription\s*\{[^}]*max-width:\s*var\(--app-content-max\);/s', $page_styles) === 1
        && preg_match('/\.calendar-subscription-heading h1\s*\{[^}]*font-size:\s*clamp\(1\.8rem,\s*3vw,\s*2\.3rem\);/s', $page_styles) === 1
        && preg_match('/\.calendar-subscription-body \.app-footer\s*\{[^}]*max-width:\s*var\(--app-content-max\);/s', $page_styles) === 1,
    'the Calendar page should use the Dashboard browsing width, heading scale, and footer alignment.'
);

echo "Calendar viewer feature tests passed.\n";
