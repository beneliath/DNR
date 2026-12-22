<?php
declare(strict_types=1);

if (getenv('DNR_INTEGRATION_TEST') !== '1' || getenv('DNR_INTEGRATION_TARGET') !== 'disposable') {
    exit("Concurrent state checks require a disposable database.\n");
}
$source = getenv('DNR_TEST_SOURCE_DIR') ?: __DIR__ . '/../src';
require_once $source . '/bootstrap.php';
require_once $source . '/account_directory_helpers.php';
require_once $source . '/audience_notification_runtime.php';
require_once $source . '/audience_notification_state.php';
require_once $source . '/task_bulk_helpers.php';

final class ConcurrentStateTestConnection extends mysqli
{
    public ?Closure $beforeQuery = null;
    public ?Closure $afterQuery = null;

    public function execute_query(string $query, ?array $params = null): mysqli_result|bool
    {
        ($this->beforeQuery)?->__invoke($query);
        $result = parent::execute_query($query, $params);
        ($this->afterQuery)?->__invoke($query);
        return $result;
    }
}

$db = applicationDatabaseConnection();
$credentials = [getenv('DB_HOST') ?: 'db', getenv('MYSQL_USER') ?: 'dnruser',
    configurationSecret('MYSQL_PASSWORD'), getenv('MYSQL_DATABASE') ?: 'dnr'];
$writer = new ConcurrentStateTestConnection(...$credentials);
$reader = new mysqli(...$credentials);
$writer->set_charset('utf8mb4');
$reader->set_charset('utf8mb4');
$reader->query('SET SESSION innodb_lock_wait_timeout=5');
$suffix = bin2hex(random_bytes(8));
$username = 'concurrent-state-' . $suffix;
$user = 0;
$task = 0;
$originalAudience = null;
$originalCheckpoint = null;

// Pause at a real SQL boundary and start a competing transaction. A bounded
// asynchronous read exposes lock order without relying on worker scheduling.
$probe = static function (string $label, string $queryMatch, string $competingSql,
    bool $mustWait, bool $before, callable $operation) use ($writer, $reader): mixed {
    $called = false;
    $ready = false;
    $hook = $before ? 'beforeQuery' : 'afterQuery';
    $writer->$hook = static function (string $query) use ($queryMatch, $competingSql, $writer, $reader, $hook, &$called, &$ready): void {
        if (!str_contains($query, $queryMatch)) return;
        $writer->$hook = null;
        $called = true;
        $reader->begin_transaction();
        $reader->query($competingSql, MYSQLI_ASYNC);
        $read = [$reader];
        $errors = [];
        $reject = [];
        $ready = mysqli_poll($read, $errors, $reject, 1) > 0;
        if ($ready) {
            $reader->reap_async_query()->free();
            $reader->rollback();
        }
    };
    $result = $operation();
    $writer->$hook = null;
    if (!$called) throw new RuntimeException($label . ' did not reach the expected SQL boundary.');
    if (!$ready) {
        $read = [$reader];
        $errors = [];
        $reject = [];
        if (mysqli_poll($read, $errors, $reject, 5) !== 1) {
            throw new RuntimeException($label . ' did not release its locks after committing.');
        }
        $reader->reap_async_query()->free();
        $reader->rollback();
    }
    if ($ready === $mustWait) throw new RuntimeException($label . ' violated the required lock order.');
    return $result;
};

try {
    $db->execute_query("INSERT INTO users(username,password,role) VALUES (?,?,'editor')",
        [$username, password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT)]);
    $user = (int) $db->insert_id;
    $store = new AudienceStore($writer, 1, $user, 'Concurrent state test');
    $cases = [];
    $cases['username'] = static function () use ($writer, $reader, $user, $username, $probe): void {
        $writer->begin_transaction();
        claimDirectoryUsername($writer, 'concurrency-owner', $user, $username);
        $writer->commit();
        $probe('Username claim', 'INTO platform_login_claims',
            "SELECT username FROM platform_login_claims WHERE username='$username' FOR SHARE", true, false,
            static function () use ($writer, $user, $username): void {
                $writer->begin_transaction();
                claimDirectoryUsername($writer, 'concurrency-owner', $user, $username);
                $writer->commit();
            });
        $writer->begin_transaction();
        try {
            claimDirectoryUsername($writer, 'different-account', $user + 1, $username);
            throw new RuntimeException('A competing account took an existing username.');
        } catch (InvalidArgumentException) {
            $writer->rollback();
        }
        $claim = $reader->execute_query('SELECT account_key,user_id FROM platform_login_claims WHERE username=?', [$username])->fetch_assoc();
        if ($claim['account_key'] !== 'concurrency-owner' || (int) $claim['user_id'] !== $user) {
            throw new RuntimeException('A rejected username claim changed its owner.');
        }
    };
    $cases['alerts'] = static function () use ($db, $writer, $store, $probe, &$originalAudience, &$originalCheckpoint): void {
        $originalAudience = $store->one('SELECT settings_json FROM marketing_audiences WHERE id=1')['settings_json'];
        $originalCheckpoint = $store->one('SELECT * FROM marketing_audience_notification_state WHERE audience_id=1');
        $settings = audienceJson($originalAudience);
        $generation = bin2hex(random_bytes(16));
        $cursor = (int) $store->one('SELECT COALESCE(MAX(id),0) id FROM marketing_contact_events')['id'];
        $now = time();
        $day = gmdate('Y-m-d', audienceDailySummaryDue($now));
        $settings['subscriber_notifications'] = ['generation'=>$generation, 'start_event'=>$cursor,
            'start_at'=>gmdate('Y-m-d H:i:s', $now), 'signup_emails'=>[], 'unsubscribe_emails'=>[], 'digest_emails'=>[]];
        $db->execute_query('UPDATE marketing_audiences SET settings_json=? WHERE id=1', [json_encode($settings, JSON_THROW_ON_ERROR)]);
        $db->execute_query('INSERT INTO marketing_audience_notification_state(audience_id,generation,event_cursor,digest_day)
            VALUES (1,?,?,?) ON DUPLICATE KEY UPDATE generation=?,event_cursor=?,digest_day=?',
            [$generation, $cursor, $day, $generation, $cursor, $day]);
        $queued = $probe('Audience alert checkpoint', 'INTO marketing_audience_notification_state',
            'SELECT audience_id FROM marketing_audience_notification_state WHERE audience_id=1 FOR SHARE', true, false,
            static fn(): int => queueAudienceChangeAlerts($writer, 100, $now));
        $checkpoint = $store->one('SELECT * FROM marketing_audience_notification_state WHERE audience_id=1');
        if ($queued !== 0 || $checkpoint['generation'] !== $generation
            || (int) $checkpoint['event_cursor'] !== $cursor || $checkpoint['digest_day'] !== $day) {
            throw new RuntimeException('Concurrent alert capture reset its checkpoint or queued duplicate work.');
        }
    };
    $cases['dismissals'] = static function () use ($store, $user, $probe): void {
        foreach ([1, 2] as $number) {
            $store->write("INSERT INTO marketing_jobs(audience_id,actor_user_id,actor_label,job_type,name,state,params_json)
                VALUES (1,?,'Concurrent fixture','export',?,'complete',JSON_OBJECT())", [$user, 'Concurrent dismissal ' . $number]);
        }
        $keys = array_column(audienceBellItems($store), 'key');
        sort($keys, SORT_STRING);
        if (count($keys) !== 2) throw new RuntimeException('Expected two notification fixtures.');
        $probe('Notification dismissal batch', 'INSERT IGNORE INTO marketing_notification_dismissals',
            "SELECT notification_key FROM marketing_notification_dismissals WHERE audience_id=1 AND user_id=$user AND notification_key='{$keys[0]}' FOR SHARE",
            true, false, static fn() => audienceDismissBellItems($store, array_reverse($keys)));
        audienceDismissBellItems($store, $keys);
        $dismissed = audienceBellDismissals($store);
        sort($dismissed, SORT_STRING);
        if ($dismissed !== $keys) throw new RuntimeException('Overlapping dismissals lost or duplicated notifications.');
    };
    $cases['tasks'] = static function () use ($db, $writer, $user, $probe, &$task): void {
        $db->execute_query("INSERT INTO follow_up_tasks(title,subject_type,created_by) VALUES ('Concurrent task assignment','general',?)", [$user]);
        $task = (int) $db->insert_id;
        $snapshot = fetchFollowUpTask($db, $task);
        $operation = ['operation'=>'assign', 'value'=>$user];
        $probe('Bulk task assignment', 'SELECT id FROM users WHERE id=?',
            "SELECT id FROM follow_up_tasks WHERE id=$task FOR UPDATE", false, true,
            static fn() => applyTaskBulkItem($writer, $snapshot, $operation, $user));
        if ((int) fetchFollowUpTask($db, $task)['assigned_to'] !== $user) {
            throw new RuntimeException('Bulk assignment did not persist the selected owner.');
        }
        try {
            applyTaskBulkItem($writer, $snapshot, ['operation'=>'assign', 'value'=>0], $user);
            throw new RuntimeException('A stale bulk preview overwrote the newer assignment.');
        } catch (InvalidArgumentException) {
            if ((int) fetchFollowUpTask($db, $task)['assigned_to'] !== $user) {
                throw new RuntimeException('Rejecting a stale preview changed the assigned owner.');
            }
        }
    };
    $selected = $argv[1] ?? 'all';
    if ($selected !== 'all' && !isset($cases[$selected])) throw new InvalidArgumentException('Unknown concurrency case.');
    foreach ($cases as $name => $run) {
        if ($selected !== 'all' && $selected !== $name) continue;
        $run();
        echo $name . " concurrency checks passed.\n";
    }
} finally {
    $reader->close();
    $writer->close();
    if ($originalAudience !== null) $db->execute_query('UPDATE marketing_audiences SET settings_json=? WHERE id=1', [$originalAudience]);
    if ($originalCheckpoint !== null) $db->execute_query('UPDATE marketing_audience_notification_state SET generation=?,event_cursor=?,digest_day=? WHERE audience_id=1',
        [$originalCheckpoint['generation'], $originalCheckpoint['event_cursor'], $originalCheckpoint['digest_day']]);
    $db->execute_query('DELETE FROM platform_login_claims WHERE username=?', [$username]);
    if ($task) $db->execute_query('DELETE FROM follow_up_tasks WHERE id=?', [$task]);
    if ($user) {
        $db->execute_query("UPDATE marketing_jobs SET params_json=JSON_SET(params_json,'$.history_deleted',true) WHERE actor_user_id=?", [$user]);
        $db->execute_query('DELETE FROM users WHERE id=?', [$user]);
    }
}
