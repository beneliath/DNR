<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(64);
if (getenv('DNR_INTEGRATION_TARGET') !== 'disposable') {
    echo "Storage role tests skipped (requires an explicitly disposable database).\n";
    exit(0);
}
require '/var/www/html/config.php';
require_once '/var/www/html/file_storage_maintenance_helpers.php';
require_once '/var/www/html/persistent_file_migration_helpers.php';

$role = getenv('MYSQL_USER');
if (!in_array($role, ['dnrfilemonitor', 'dnrfilemigrator'], true)) exit(64);
if (array_map('basename', glob('/run/secrets/*')) !== [basename(getenv('MYSQL_PASSWORD_FILE'))]) {
    throw new RuntimeException('Unexpected worker secret.');
}
if ($role === 'dnrfilemonitor') {
    checkPersistentStorageBatch($conn);
} else {
    migratePersistentFiles($conn);
}
$denied = ['SELECT password FROM users LIMIT 0', 'SELECT * FROM marketing_contacts LIMIT 0',
    'UPDATE users SET username=username WHERE 0', 'DELETE FROM stored_files WHERE 0'];
if ($role === 'dnrfilemonitor') $denied[] = 'SELECT profile_picture FROM users LIMIT 0';
foreach ($denied as $statement) {
    try { $conn->query($statement); }
    catch (mysqli_sql_exception $e) {
        if (in_array($e->getCode(), [1142, 1143], true)) continue;
        throw $e;
    }
    throw new RuntimeException("Unexpected {$role} grant.");
}
echo "{$role} permissions verified.\n";
