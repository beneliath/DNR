<?php
declare(strict_types=1);

// Exercise the real page markup without database reads or a signed-in session.
chdir(__DIR__ . '/../../src');
if (($argv[1] ?? '') === 'coach') putenv('DNR_AI_COACH_ENABLED=1');
require 'functions.php';
require 'dashboard_helpers.php';
require 'follow_up_task_helpers.php';
require 'booking_inquiry_helpers.php';

$file = match ($argv[1] ?? '') {
    'login' => 'login.php',
    'verify' => 'verify_2fa.php',
    'manual' => 'help.php',
    default => 'dashboard.php',
};
$_SERVER['PHP_SELF'] = $_SERVER['SCRIPT_NAME'] = '/' . $file;
$_SESSION = ['_csrf_token' => 'fixture-token'];
if ($file === 'verify_2fa.php') {
    require_once 'passkey_helpers.php';
    $user = ['role' => 'editor', 'two_factor_enabled' => true];
}
if ($file === 'help.php') {
    require 'templates/manual-example.php';
    $_SESSION += ['user_id' => 11, 'username' => 'Jordan Lee', 'role' => 'admin'];
    $request_reminder_counts = ['dashboard_overdue' => 0, 'dashboard_today' => 0];
    $manual_role = 'admin';
    $manual_role_label = 'Admin';
    $manual_access_summary = 'Administrator access';
    $manual_can_manage = $manual_is_admin = true;
    $manual_brand = applicationBrandName();
    $manual_marker_example = applicationInboundMarkerExample(123);
    $manual_marker_template = str_replace('123', 'ID', $manual_marker_example);
    $manual_dashboard_days = applicationWorkflowSetting('dashboard_upcoming_days');
    $manual_task_days = applicationWorkflowSetting('task_upcoming_days');
}
if ($file === 'dashboard.php') {
    $can_manage = ($argv[1] ?? '') !== 'viewer';
    $user_role = $can_manage ? 'admin' : 'viewer';
    $_SESSION += ['user_id' => 11, 'username' => 'Jordan Lee', 'role' => $user_role];
    $display_name = 'Jordan';
    $business_date = '2026-12-12';
    $business_date_label = 'Saturday, December 12, 2026';
    $request_reminder_counts = ['dashboard_overdue' => 1, 'dashboard_today' => 1];
    $task_summary = ['all' => 3, 'today' => 1, 'active' => 3, 'overdue' => 1];
    $task_status_labels = followUpTaskStatuses();
    $dashboard_upcoming_days = 30;
    $upcoming_engagements_url = 'engagements.php';
    $readiness_page = 1;
    $booking_inquiry_count = $inbound_review_count = $readiness_total = $financial_closeout_count = 0;
    $financial_closeouts = $readiness_items = $booking_inquiries = $displayed_upcoming_engagements = [];
    $booking_pipeline_health = ['unassigned' => 0, 'overdue' => 0, 'due_next_7_days' => 0, 'missing_next_action' => 0];
    $my_tasks = [];
    foreach ([inboxReplyTaskTitle(), 'Review program', 'Send invitations'] as $i => $title) {
        $my_tasks[] = ['title' => $title, 'id' => $i + 1, 'priority' => 'normal',
            'due_date' => '2026-12-' . (11 + $i), 'status' => 'open', 'subject_type' => 'general'];
    }
    $my_tasks[0]['inbox_message_id'] = 731;
}
// Resolve template includes from the page's directory when evaluating the markup here.
$source = str_replace('__DIR__', var_export(getcwd(), true), file_get_contents($file));
eval('?>' . substr($source, strpos($source, '<!DOCTYPE html>')));
