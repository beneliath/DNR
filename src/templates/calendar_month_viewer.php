<?php
$calendar_mode_labels = calendarViewerModes();
$calendar_mode_label = $calendar_mode_labels[$calendar_view_mode];
$calendar_return_url = calendarViewerPageUrl(
    $calendar_month['month'],
    $calendar_view_mode,
    $has_requested_day ? $calendar_day['date'] : null
);
$calendar_day_items = $calendar_events_by_date[$calendar_day['date']] ?? [];
$calendar_day_tasks = $calendar_tasks_by_date[$calendar_day['date']] ?? [];
if (!empty($agenda_fragment)) {
    if ($calendar_viewer_error !== '') return;
    $day_events = $calendar_day_items;
    $day_tasks = $calendar_day_tasks;
    echo '<div data-calendar-agenda="'.htmlspecialchars($calendar_day['date'], ENT_QUOTES, 'UTF-8').'">';
    include __DIR__.'/calendar_day_items.php';
    echo '</div>';
    return;
}
$calendar_groups = ['event' => 'Events', 'media' => 'Media', 'birthday' => 'Birthdays', 'task' => 'Tasks'];
$calendar_day_groups = array_fill_keys(array_keys($calendar_groups), []);
foreach ($calendar_day_items as $item) {
    $calendar_day_groups[$item['calendar_item_type'] ?? 'event'][] = $item;
}
$calendar_day_groups['task'] = $calendar_day_tasks;
$calendar_day_summary = calendarViewerSummary($calendar_view_mode, array_map('count', $calendar_day_groups));
$calendar_month_summary = calendarViewerSummary($calendar_view_mode, $calendar_month_counts) . ' this month';
?>
<section class="security-card calendar-card calendar-viewer" id="event-calendar" aria-label="Schedule Calendar" data-month="<?php echo $calendar_month['month']; ?>" data-mode="<?php echo $calendar_view_mode; ?>" data-today="<?php echo $calendar_month['today']; ?>">
    <div class="calendar-viewer-heading">
        <div class="calendar-month-heading-copy">
            <p class="calendar-viewer-kicker">Schedule Calendar</p>
            <h2 id="calendar-month-title"><?php echo htmlspecialchars($calendar_month['label'], ENT_QUOTES, 'UTF-8'); ?></h2>
            <p class="calendar-month-summary"><?php echo htmlspecialchars($calendar_month_summary, ENT_QUOTES, 'UTF-8'); ?></p>
        </div>
        <div class="calendar-agenda-heading-copy">
            <p class="calendar-viewer-kicker">Daily Agenda</p>
            <h2 id="calendar-agenda-title"><time datetime="<?php echo $calendar_day['date']; ?>"><?php echo htmlspecialchars($calendar_day['label'], ENT_QUOTES, 'UTF-8'); ?></time></h2>
            <p class="calendar-month-summary"><?php echo htmlspecialchars($calendar_day_summary, ENT_QUOTES, 'UTF-8'); ?></p>
        </div>
        <nav class="calendar-month-navigation calendar-desktop-navigation" aria-label="Calendar Month Navigation">
            <a class="calendar-month-control" href="<?php echo htmlspecialchars(calendarViewerPageUrl($calendar_month['previous_month'], $calendar_view_mode), ENT_QUOTES, 'UTF-8'); ?>" aria-label="View <?php echo htmlspecialchars((new DateTimeImmutable($calendar_month['previous_month'] . '-01'))->format('F Y'), ENT_QUOTES, 'UTF-8'); ?>">
                <span aria-hidden="true">←</span> Previous
            </a>
            <a class="calendar-month-control calendar-month-today" href="<?php echo htmlspecialchars(calendarViewerPageUrl(null, $calendar_view_mode), ENT_QUOTES, 'UTF-8'); ?>">Today</a>
            <a class="calendar-month-control" href="<?php echo htmlspecialchars(calendarViewerPageUrl($calendar_month['next_month'], $calendar_view_mode), ENT_QUOTES, 'UTF-8'); ?>" aria-label="View <?php echo htmlspecialchars((new DateTimeImmutable($calendar_month['next_month'] . '-01'))->format('F Y'), ENT_QUOTES, 'UTF-8'); ?>">
                Next <span aria-hidden="true">→</span>
            </a>
        </nav>
        <nav class="calendar-agenda-navigation" aria-label="Daily Agenda Navigation">
            <a class="calendar-month-control calendar-agenda-arrow" href="<?php echo htmlspecialchars(calendarViewerPageUrl(null, $calendar_view_mode, $calendar_day['previous_day'], true), ENT_QUOTES, 'UTF-8'); ?>" aria-label="Previous Day, <?php echo htmlspecialchars((new DateTimeImmutable($calendar_day['previous_day']))->format('l, F j, Y'), ENT_QUOTES, 'UTF-8'); ?>">
                <span aria-hidden="true">←</span>
            </a>
            <a class="calendar-month-control calendar-month-today" href="<?php echo htmlspecialchars(calendarViewerPageUrl(null, $calendar_view_mode, $calendar_day['today'], true), ENT_QUOTES, 'UTF-8'); ?>"<?php if ($calendar_day['is_today']): ?> aria-current="date"<?php endif; ?>>Today</a>
            <a class="calendar-month-control calendar-agenda-arrow" href="<?php echo htmlspecialchars(calendarViewerPageUrl(null, $calendar_view_mode, $calendar_day['next_day'], true), ENT_QUOTES, 'UTF-8'); ?>" aria-label="Next Day, <?php echo htmlspecialchars((new DateTimeImmutable($calendar_day['next_day']))->format('l, F j, Y'), ENT_QUOTES, 'UTF-8'); ?>">
                <span aria-hidden="true">→</span>
            </a>
        </nav>
    </div>

    <nav class="calendar-view-filters" aria-label="Calendar Content">
        <?php foreach ($calendar_mode_labels as $mode_value => $mode_label): ?>
            <?php
            $filter_classes = ['calendar-view-filter', 'calendar-view-filter-' . str_replace('_', '-', $mode_value)];
            $is_current_mode = $calendar_view_mode === $mode_value;
            if ($is_current_mode) $filter_classes[] = 'is-active';
            ?>
            <a class="<?php echo implode(' ', $filter_classes); ?>" href="<?php echo htmlspecialchars(calendarViewerPageUrl($calendar_month['month'], $mode_value, $has_requested_day ? $calendar_day['date'] : null), ENT_QUOTES, 'UTF-8'); ?>"<?php if ($is_current_mode): ?> aria-current="page"<?php endif; ?>>
                <span class="calendar-filter-swatches" aria-hidden="true">
                    <?php if ($mode_value === 'events' || $mode_value === 'everything'): ?><span class="calendar-filter-swatch calendar-filter-swatch-event"></span><?php endif; ?>
                    <?php if ($mode_value === 'media' || $mode_value === 'everything'): ?><span class="calendar-filter-swatch calendar-filter-swatch-media"></span><?php endif; ?>
                    <?php if (in_array($mode_value, ['my_tasks', 'all_tasks', 'everything'], true)): ?><span class="calendar-filter-swatch calendar-filter-swatch-my-task"></span><?php endif; ?>
                    <?php if (in_array($mode_value, ['all_tasks', 'everything'], true)): ?><span class="calendar-filter-swatch calendar-filter-swatch-other-task"></span><?php endif; ?>
                    <?php if ($mode_value === 'birthdays' || $mode_value === 'everything'): ?><span class="calendar-filter-swatch calendar-filter-swatch-birthday"></span><?php endif; ?>
                </span>
                <?php echo htmlspecialchars($mode_label, ENT_QUOTES, 'UTF-8'); ?>
            </a>
        <?php endforeach; ?>
    </nav>

    <?php if ($calendar_viewer_error !== ''): ?>
        <p class="error"><?php echo htmlspecialchars($calendar_viewer_error, ENT_QUOTES, 'UTF-8'); ?></p>
    <?php else: ?>
        <?php if (empty($calendar_fragment)): ?>
        <div class="calendar-daily-agenda" aria-labelledby="calendar-agenda-title">
            <?php if (!$calendar_day_items && !$calendar_day_tasks): ?>
                <p class="calendar-agenda-empty">Nothing scheduled for this day in the current view.</p>
            <?php endif; ?>
            <?php foreach ($calendar_groups as $type => $label): ?>
                <?php
                $items = $calendar_day_groups[$type];
                if (!$items) continue;
                $heading_id = 'calendar-agenda-' . strtolower($label) . '-title';
                $day_events = $type === 'task' ? [] : $items;
                $day_tasks = $type === 'task' ? $items : [];
                ?>
                <section class="calendar-agenda-group" aria-labelledby="<?= $heading_id ?>">
                    <h3 id="<?= $heading_id ?>"><?= $label ?> <span><?= count($items) ?></span></h3>
                    <div class="calendar-agenda-items">
                        <?php include __DIR__.'/calendar_day_items.php'; ?>
                    </div>
                </section>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
        <div class="calendar-month-scroll" tabindex="0" aria-label="<?php echo htmlspecialchars($calendar_month['label'] . ' ' . $calendar_mode_label . ' calendar', ENT_QUOTES, 'UTF-8'); ?>">
            <table class="calendar-month-table">
                <caption class="visually-hidden"><?php echo htmlspecialchars($calendar_month['label'] . ' ' . $calendar_mode_label, ENT_QUOTES, 'UTF-8'); ?></caption>
                <thead>
                    <tr>
                        <?php foreach (['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'] as $weekday): ?>
                            <th scope="col"><span class="calendar-weekday-full"><?php echo $weekday; ?></span><span class="calendar-weekday-short" aria-hidden="true"><?php echo substr($weekday, 0, 3); ?></span></th>
                        <?php endforeach; ?>
                    </tr>
                </thead>
                <tbody>
                <?php foreach (array_chunk($calendar_month['days'], 7) as $week): ?>
                    <tr data-week="<?php echo $week[0]; ?>">
                    <?php foreach ($week as $date): ?>
                        <?php
                        $day = new DateTimeImmutable($date);
                        $outside_month = $day->format('Y-m') !== $calendar_month['month'];
                        $is_today = $date === $calendar_month['today'];
                        $day_items = $calendar_events_by_date[$date] ?? [];
                        $day_tasks = $calendar_tasks_by_date[$date] ?? [];
                        $day_count = count($day_items) + count($day_tasks);
                        $day_events = array_slice($day_items, 0, 3);
                        $day_tasks = array_slice($day_tasks, 0, 3 - count($day_events));
                        $day_classes = ['calendar-month-day'];
                        if ($outside_month) $day_classes[] = 'is-outside-month';
                        if ($is_today) $day_classes[] = 'is-today';
                        ?>
                        <td class="<?php echo implode(' ', $day_classes); ?>">
                            <div class="calendar-day-heading">
                                <time datetime="<?php echo $date; ?>" aria-label="<?php echo htmlspecialchars($day->format('l, F j, Y'), ENT_QUOTES, 'UTF-8'); ?>">
                                    <?php if ($outside_month || $day->format('j') === '1'): ?><span><?php echo $day->format('M'); ?></span><?php endif; ?>
                                    <?php echo $day->format('j'); ?>
                                </time>
                                <?php if ($is_today): ?><span class="calendar-today-label">Today</span><?php endif; ?>
                            </div>
                            <div class="calendar-day-items" data-count="<?= $day_count ?>">
                                <?php include __DIR__.'/calendar_day_items.php'; ?>
                                <?php if ($day_count > 3): ?>
                                    <a class="calendar-more" data-calendar-more href="<?= htmlspecialchars(calendarViewerPageUrl(null, $calendar_view_mode, $date, true), ENT_QUOTES, 'UTF-8') ?>">View All <?= $day_count ?> Items</a>
                                <?php endif; ?>
                            </div>
                        </td>
                    <?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
