<?php foreach ($day_events as $engagement): ?>
    <?php
    $event_label = calendarViewerEventLabel($engagement);
    $event_meta = calendarViewerEventMeta($engagement);
    $event_href = calendarViewerEventUrl($engagement);
    ?>
    <a class="calendar-item calendar-event calendar-event-<?php echo calendarViewerEventTone($engagement); ?>" href="<?php echo htmlspecialchars($event_href, ENT_QUOTES, 'UTF-8'); ?>">
        <span class="calendar-item-title"><?php echo htmlspecialchars($event_label, ENT_QUOTES, 'UTF-8'); ?></span>
        <span class="calendar-item-meta"><?php echo htmlspecialchars(implode(' · ', $event_meta), ENT_QUOTES, 'UTF-8'); ?></span>
    </a>
<?php endforeach; ?>
<?php foreach ($day_birthdays as $birthday): ?>
    <?php
    $birthday_label = calendarViewerEventLabel($birthday);
    $birthday_meta = calendarViewerEventMeta($birthday);
    $birthday_href = calendarViewerEventUrl($birthday);
    ?>
    <a class="calendar-item calendar-event calendar-event-birthday" href="<?php echo htmlspecialchars($birthday_href, ENT_QUOTES, 'UTF-8'); ?>">
        <span class="calendar-item-title"><?php echo htmlspecialchars($birthday_label, ENT_QUOTES, 'UTF-8'); ?></span>
        <span class="calendar-item-meta"><?php echo htmlspecialchars(implode(' · ', $birthday_meta), ENT_QUOTES, 'UTF-8'); ?></span>
    </a>
<?php endforeach; ?>
<?php foreach ($day_tasks as $task): ?>
    <?php
    $task_tone = calendarViewerTaskTone($task, $user_id);
    $assignee_label = $task_tone === 'mine'
        ? 'My task'
        : (trim((string) ($task['assignee_username'] ?? '')) ?: 'Unassigned');
    $task_status = $calendar_task_status_labels[$task['status'] ?? ''] ?? calendarStatusLabel($task['status'] ?? '');
    $task_priority = $calendar_task_priority_labels[$task['priority'] ?? ''] ?? calendarStatusLabel($task['priority'] ?? '');
    $task_href = $can_manage_calendar_tasks
        ? 'edit_task.php?id=' . (int) $task['id'] . '&return_to=' . rawurlencode($calendar_return_url)
        : 'tasks.php?view=' . ($calendar_view_mode === 'my_tasks' ? 'my' : 'all');
    ?>
    <a class="calendar-item calendar-task calendar-task-<?php echo $task_tone; ?>" href="<?php echo htmlspecialchars($task_href, ENT_QUOTES, 'UTF-8'); ?>">
        <span class="calendar-item-title"><?php echo htmlspecialchars(calendarViewerTaskLabel($task), ENT_QUOTES, 'UTF-8'); ?></span>
        <span class="calendar-item-meta"><?php echo htmlspecialchars($assignee_label . ' · ' . $task_priority . ' · ' . $task_status, ENT_QUOTES, 'UTF-8'); ?></span>
    </a>
<?php endforeach; ?>
