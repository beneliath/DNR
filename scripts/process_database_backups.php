<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once (getenv('DNR_TEST_SOURCE_DIR') ?: '/var/www/html') . '/bootstrap.php';
require_once (getenv('DNR_TEST_SOURCE_DIR') ?: '/var/www/html') . '/database_backup_jobs.php';
umask(0077);
processDatabaseBackupJob($conn, APP_VERSION);
