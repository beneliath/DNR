<?php
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/task_bulk_helpers.php';
$conn=applicationDatabaseConnection(); startSecureSession(); requireLogin();
if (!canManageFollowUpTasks($_SESSION['role'] ?? '')) { http_response_code(403); exit('Forbidden.'); }
header('Cache-Control: no-store');
$error=''; $results=[]; $preview=null;
$return=safeFollowUpTaskReturnUrl($_POST['return_to'] ?? 'tasks.php');
try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new InvalidArgumentException('Select tasks from the Tasks page first.');
    requireValidCsrfToken();
    if (($_POST['action'] ?? '') === 'apply') {
        $token=is_string($_POST['token'] ?? null)?$_POST['token']:'';
        $preview=$_SESSION['task_bulk_previews'][$token] ?? null;
        if (!$preview || $preview['expires']<time()) throw new InvalidArgumentException('This preview expired or was already applied. Select the tasks again.');
        unset($_SESSION['task_bulk_previews'][$token]);
        $return=$preview['return'];
        foreach ($preview['tasks'] as $task) {
            try { applyTaskBulkItem($conn,$task,$preview['operation'],(int)$_SESSION['user_id']); $result='Updated'; }
            catch (Throwable $e) { $result=$e instanceof InvalidArgumentException?$e->getMessage():'Could not update; review the task and try again'; applicationLog('warning','Bulk task update skipped',['task_id'=>$task['id'],'error'=>$e->getMessage()]); }
            $results[]=['title'=>$task['title'],'result'=>$result];
        }
    } else {
        $ids=bulkDeleteIds($_POST['selected_ids'] ?? null); $operation=taskBulkOperation($_POST); $tasks=[];
        $versions=is_array($_POST['versions'] ?? null)?$_POST['versions']:[];
        foreach ($ids as $id) {
            $task=fetchFollowUpTask($conn,$id);
            if (!$task || !is_string($versions[$id] ?? null) || !hash_equals($task['updated_at'],$versions[$id])) throw new InvalidArgumentException('A selected task changed. Reload Tasks before reviewing this update.');
            $tasks[]=$task;
        }
        $valueLabel=$operation['operation']==='complete' ? followUpTaskStatuses()[$operation['value']] : $operation['value'];
        if ($operation['operation']==='assign') {
            $owner=$operation['value']?$conn->execute_query("SELECT username FROM users WHERE id=? AND account_status='active'",[$operation['value']])->fetch_assoc():null;
            if ($operation['value'] && !$owner) throw new InvalidArgumentException('Choose an active owner.');
            $valueLabel=$owner['username']??'Unassigned';
        }
        $token=bin2hex(random_bytes(24));
        $preview=['tasks'=>$tasks,'operation'=>$operation,'label'=>$valueLabel?:'No due date','return'=>$return,'expires'=>time()+900];
        if (count($_SESSION['task_bulk_previews'] ?? [])>=5) array_shift($_SESSION['task_bulk_previews']);
        $_SESSION['task_bulk_previews'][$token]=$preview;
    }
} catch (InvalidArgumentException $e) { $error=$e->getMessage(); }
$h=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');
$status_labels=followUpTaskStatuses();
?>
<!DOCTYPE html><html lang="en"><?php renderPageHead(applicationPageTitle('Bulk Task Update'),['styles'=>['assets/css/style.min.css','assets/css/modern.min.css','assets/css/pages/task_bulk.min.css']]); ?><body class="task-bulk-body">
<?php include 'templates/header.php'; ?><main class="container task-bulk-page">
<header class="page-heading task-bulk-heading"><h1><?php echo $results?'Bulk Update Results':'Review Task Updates'; ?></h1></header>
<?php if ($error): ?><p class="error" role="alert"><?php echo $h($error); ?></p>
<?php elseif ($results): ?><p class="task-bulk-summary"><?php echo count(array_filter($results,fn($r)=>$r['result']==='Updated')); ?> of <?php echo count($results); ?> tasks updated</p>
<div class="task-bulk-table-scroll" role="region" aria-label="Task Update Results" tabindex="0"><table class="data-table task-bulk-table"><thead><tr><th scope="col">Task</th><th scope="col">Result</th></tr></thead><tbody><?php foreach($results as $result): ?><tr><td><?php echo $h($result['title']); ?></td><td><?php echo $h($result['result']); ?></td></tr><?php endforeach; ?></tbody></table></div>
<?php elseif ($preview): ?><p class="task-bulk-summary"><?php echo $h(['assign'=>'Set Owner To ','due'=>'Set Due Date To ','complete'=>'Set Status To '][$preview['operation']['operation']].$preview['label']); ?> for <?php echo count($preview['tasks']); ?> selected tasks</p>
<p class="task-bulk-note" id="task-bulk-note">Each task is checked again before applying. Changed, completed, or archived tasks are skipped and reported individually.</p>
<div class="task-bulk-table-scroll" role="region" aria-label="Selected Tasks and Current Values" tabindex="0"><table class="data-table task-bulk-table task-bulk-preview" aria-describedby="task-bulk-note"><thead><tr><th scope="col">Task</th><th scope="col">Current Owner</th><th scope="col">Current Due Date</th><th scope="col">Current Status</th></tr></thead><tbody><?php foreach($preview['tasks'] as $task): ?><tr><td><?php echo $h($task['title']); ?>
<?php if ($preview['operation']['operation'] === 'complete' && followUpTaskNeedsFinancialCloseout($task)): ?>
    <br><small>Skipped until the financial report is finalized</small>
<?php endif; ?>
</td><td><?php echo $h($task['assignee_username']?:'Unassigned'); ?></td><td><?php echo $h($task['due_date']?:'None'); ?></td><td><span class="task-status task-status-<?php echo $h($task['status']); ?>"><?php echo $h($status_labels[$task['status']] ?? $task['status']); ?></span></td></tr><?php endforeach; ?></tbody></table></div>
<?php endif; ?>
<div class="task-bulk-actions">
<a data-button="tertiary" class="button-secondary" href="<?php echo $h($return); ?>">Back to Tasks</a>
<?php if (!$error && !$results && $preview): ?><form class="task-bulk-apply" method="post" action="task_bulk.php"><?php echo csrfInput(); ?><input type="hidden" name="action" value="apply"><input type="hidden" name="token" value="<?php echo $h($token); ?>"><button data-pending-reminder="task_bulk-edit" type="submit" class="button-primary">Apply Updates</button></form><?php endif; ?>
</div></main><?php include 'templates/footer.php'; ?></body></html>
