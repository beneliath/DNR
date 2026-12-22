<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/functions.php';
putenv('DNR_REQUIRE_HTTPS=0');
putenv('DNR_SESSION_IDLE_SECONDS');
putenv('DNR_SESSION_ABSOLUTE_SECONDS');
putenv('DNR_SESSION_ROTATION_SECONDS');

if (($argv[1] ?? '') === 'worker') {
    session_save_path($argv[2]);
    session_id($argv[3]);
    startSecureSession();
    $_SESSION['visits'] = (int) ($_SESSION['visits'] ?? 0) + 1;
    $result = ['id' => session_id(), 'authenticated' => isLoggedIn(), 'csrf' => $_SESSION['_csrf_token'] ?? null];
    session_write_close();
    echo json_encode($result, JSON_THROW_ON_ERROR);
    exit;
}

function expectSessionRotation(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException('Session rotation test failed: ' . $message);
}

ob_start();
$directory = sys_get_temp_dir() . '/dnr-session-rotation-' . bin2hex(random_bytes(8));
mkdir($directory, 0700);
session_save_path($directory);
try {
    session_start();
    $oldId = session_id();
    $csrf = bin2hex(random_bytes(32));
    $_SESSION = ['user_id' => 123, 'auth_version' => 1, 'auth_complete' => true,
        '_csrf_token' => $csrf, '_session_started_at' => time() - 1000,
        '_session_last_seen_at' => time(), '_session_rotated_at' => time() - 1000];
    session_write_close();

    // Every process starts with the browser's same old cookie. Native file
    // locks must converge them onto one successor without losing any writes.
    $workers = [];
    for ($i = 0; $i < 8; $i++) {
        $process = proc_open([PHP_BINARY, __FILE__, 'worker', $directory, $oldId],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        expectSessionRotation(is_resource($process), 'worker should start');
        fclose($pipes[0]);
        $workers[] = [$process, $pipes];
    }
    $successor = null;
    foreach ($workers as [$process, $pipes]) {
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        expectSessionRotation(proc_close($process) === 0 && $errors === '', 'worker should succeed: ' . $errors);
        $result = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        $successor ??= $result['id'];
        expectSessionRotation($result['authenticated'] && $result['csrf'] === $csrf, 'overlapping requests retain authentication and CSRF');
        expectSessionRotation($result['id'] === $successor && $successor !== $oldId, 'all requests use one new ID');
    }
    session_id($successor); session_start();
    expectSessionRotation($_SESSION['visits'] === 8, 'concurrent writes must be serialized on the successor');
    session_write_close();
    session_id($oldId); session_start();
    expectSessionRotation(array_keys($_SESSION) === ['_session_transition_at', '_session_successor_id'], 'old record contains only transition metadata');
    session_write_close();

    // An expired alias cannot extend the lifetime of a current session.
    session_id($oldId); session_start();
    $_SESSION['_session_transition_at'] = time() - 31;
    session_write_close();
    session_id($oldId); startSecureSession();
    expectSessionRotation(!isLoggedIn(), 'an expired alias is anonymous');
    session_destroy();
    session_id($successor); session_start();
    expectSessionRotation(isLoggedIn(), 'rejecting an old alias does not alter the current session');

    // Rotate again, then exercise the same invalidation used by elevation/login.
    rotateApplicationSession(time());
    $current = session_id();
    session_regenerate_id(true);
    $elevated = session_id();
    $_SESSION['_admin_elevated_at'] = time();
    session_write_close();
    session_id($successor); startSecureSession();
    expectSessionRotation(!isLoggedIn() && !isset($_SESSION['_admin_elevated_at']), 'old aliases cannot recover a privilege-changing session');
    session_destroy();
    session_id($elevated); session_start();
    expectSessionRotation(isLoggedIn(), 'elevated successor remains intact');
    rotateApplicationSession(time());
    $logoutSession = session_id();
    session_unset(); session_destroy();
    session_id($elevated); startSecureSession();
    expectSessionRotation(!isLoggedIn() && session_id() !== $logoutSession, 'logout cannot be undone through an alias');
    session_destroy();

    expectSessionRotation(applicationSessionLimits() === ['idle'=>108000, 'absolute'=>0, 'rotation'=>900],
        'the default is a rolling 30-hour window with 15-minute ID rotation');
    $_SERVER['HTTP_SEC_FETCH_DEST'] = 'empty';
    $_SERVER['HTTP_SEC_FETCH_MODE'] = 'cors';
    $_SERVER['HTTP_SEC_FETCH_SITE'] = 'same-origin';
    foreach ([
        [4000, 3600, 0, true],          // The old one-hour cutoff is gone.
        [172800, 107940, 0, true],      // Last poll was 29 hours and 59 minutes ago.
        [172800, 108000, 0, false],     // A late poll cannot revive an expired session.
        [172800, 1, 172800, false],     // An explicit absolute limit still applies.
        [600, -300, 0, false],
        [-300, 1, 0, false],
    ] as [$age, $idle, $absolute, $expected]) {
        putenv("DNR_SESSION_ABSOLUTE_SECONDS=$absolute");
        session_id(''); session_start();
        $session = session_id();
        $now = time();
        $_SESSION = ['user_id'=>123, 'auth_version'=>1, 'auth_complete'=>true,
            '_session_started_at'=>$now - $age, '_session_rotated_at'=>$now, '_session_last_seen_at'=>$now - $idle];
        session_write_close();
        session_id($session); startSecureSession();
        expectSessionRotation(isLoggedIn() === $expected, "age=$age idle=$idle absolute=$absolute");
        expectSessionRotation((int) ini_get('session.gc_maxlifetime') >= 108000, 'PHP retains session data for the full idle window');
        if ($expected) {
            expectSessionRotation($_SESSION['_session_last_seen_at'] >= $now, 'background poll renews idle time');
            expectSessionRotation($_SESSION['_session_started_at'] === $now - $age, 'poll preserves sign-in time');
        }
        session_destroy();
    }
    foreach ([
        ['DNR_SESSION_IDLE_SECONDS'=>'4000','DNR_SESSION_ABSOLUTE_SECONDS'=>'3000'],
        ['DNR_SESSION_IDLE_SECONDS'=>'0'],
        ['DNR_SESSION_ABSOLUTE_SECONDS'=>'-1'],
        ['DNR_SESSION_ROTATION_SECONDS'=>'0'],
    ] as $invalid) {
        try {
            \Dnr\Config\DeploymentConfig::sessionLimits($invalid);
            throw new LogicException('Invalid timeouts accepted.');
        } catch (RuntimeException) {}
    }
} finally {
    if (session_status() === PHP_SESSION_ACTIVE) session_destroy();
    foreach (glob($directory . '/*') ?: [] as $path) unlink($path);
    rmdir($directory);
    ob_end_clean();
}
echo "Session rotation tests passed (concurrent requests, background renewal, expiry, privilege changes and logout).\n";
