<?php
declare(strict_types=1);

if (getenv('DNR_INTEGRATION_TEST') !== '1' || getenv('DNR_INTEGRATION_TARGET') !== 'disposable') {
    exit("Notification locking tests require a disposable database.\n");
}
$source = getenv('DNR_TEST_SOURCE_DIR') ?: __DIR__ . '/../src';
require_once $source . '/bootstrap.php';
require_once $source . '/audience_store.php';
require_once $source . '/audience_notification_state.php';

// Probe the real InnoDB lock between creating/claiming the state and reading it.
final class NotificationHistoryLockTestConnection extends mysqli
{
    public ?Closure $afterStateWrite = null;

    public function execute_query(string $query, ?array $params = null): mysqli_result|bool
    {
        $result = parent::execute_query($query, $params);
        if ($this->afterStateWrite !== null && str_starts_with($query, 'INSERT')
            && str_contains($query, 'marketing_notification_history_state')) {
            $probe = $this->afterStateWrite;
            $this->afterStateWrite = null;
            $probe();
        }
        return $result;
    }
}

$db = applicationDatabaseConnection();
$credentials = [getenv('DB_HOST') ?: 'db', getenv('MYSQL_USER') ?: 'dnruser',
    configurationSecret('MYSQL_PASSWORD'), getenv('MYSQL_DATABASE') ?: 'dnr'];
$writer = new NotificationHistoryLockTestConnection(...$credentials);
$reader = new mysqli(...$credentials);
$writer->set_charset('utf8mb4');
$reader->set_charset('utf8mb4');
$reader->query('SET SESSION innodb_lock_wait_timeout=5');
$user = 0;

try {
    $db->execute_query("INSERT INTO users(username,password,role) VALUES (?,?,'editor')",
        ['notification-lock-' . bin2hex(random_bytes(8)), password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT)]);
    $user = (int) $db->insert_id;
    $store = new AudienceStore($writer, 1, $user, 'Notification lock test');
    $state = $store->transaction(static fn(): array => audienceLockNotificationHistory($store));
    if ($state['cleared_before'] !== null || (int) $state['retention_days'] !== 365) {
        throw new RuntimeException('First-use notification state must retain its defaults.');
    }
    $cutoff = audienceNotificationRetentionCutoff(30);
    audienceClearNotificationHistory($store, $cutoff, 30);

    $readBeforeExclusiveLock = false;
    $writer->afterStateWrite = static function () use ($reader, $user, &$readBeforeExclusiveLock): void {
        $reader->begin_transaction();
        $reader->query("SELECT * FROM marketing_notification_history_state WHERE audience_id=1 AND user_id=$user FOR SHARE", MYSQLI_ASYNC);
        $read = [$reader]; $errors = []; $reject = [];
        $readBeforeExclusiveLock = mysqli_poll($read, $errors, $reject, 1) > 0;
        if ($readBeforeExclusiveLock) {
            $reader->reap_async_query()->free();
            // Let the original implementation finish so the assertion reports
            // its shared-lock regression without waiting for a lock timeout.
            $reader->rollback();
        }
    };
    $item = ['key' => hash('sha256', 'notification-lock-test'), 'occurred_at' => gmdate('Y-m-d H:i:s.u'),
        'label' => 'Test notification', 'description' => 'Concurrent history capture', 'href' => 'audience.php'];
    audienceCaptureNotificationHistory($store, [$item]);
    if ($readBeforeExclusiveLock) {
        throw new RuntimeException('Concurrent notification requests can acquire shared locks before FOR UPDATE.');
    }
    $read = [$reader]; $errors = []; $reject = [];
    if (mysqli_poll($read, $errors, $reject, 5) !== 1) {
        throw new RuntimeException('Concurrent history access must resume after capture commits.');
    }
    $state = $reader->reap_async_query()->fetch_assoc();
    $reader->rollback();
    if ($state['cleared_before'] !== $cutoff || (int) $state['retention_days'] !== 30) {
        throw new RuntimeException('Claiming the notification state must preserve its retention settings.');
    }
    if ((int) $store->one('SELECT COUNT(*) n FROM marketing_notification_history WHERE audience_id=1 AND user_id=?', [$user])['n'] !== 1) {
        throw new RuntimeException('Concurrent capture must commit its notification.');
    }
    echo "Notification history locking checks passed.\n";
} finally {
    $reader->close();
    $writer->close();
    if ($user) $db->execute_query('DELETE FROM users WHERE id=?', [$user]);
}
