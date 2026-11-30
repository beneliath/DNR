<?php
// Used by the isolated Docker harness to exercise the actual CLI failure path.
if (getenv('DNR_INTEGRATION_TARGET') !== 'disposable') { echo "CLI restore cleanup test skipped.\n"; exit; }
require_once '/var/www/html/database_backup_helpers.php';
$root = getenv('DNR_DATABASE_BACKUP_TEMP_PATH');
if (!$root || !is_dir($root)) throw new RuntimeException('Private restore work volume required.');
$fixture = $root . '/cleanup-fixture.dnrbackup';
if (($argv[1] ?? '') === 'prepare') {
    $input = tempnam($root, 'cleanup-input-');
    file_put_contents($input, "This authenticated plaintext is deliberately not a backup archive.\n");
    $encrypted = encryptDatabaseBackup($input, file_get_contents(getenv('DNR_BACKUP_PASSWORD_FILE')));
    rename($encrypted['path'], $fixture); unlink($input);
    file_put_contents($root . '/dnr-decrypted-backup-interrupted-fixture', 'interrupted restore');
} elseif (($argv[1] ?? '') === 'verify') {
    if (glob($root . '/dnr-decrypted-backup-*')) throw new RuntimeException('Plaintext survived a failed CLI restore.');
    unlink($fixture);
    echo "CLI restore failure removes new and interrupted plaintext staging.\n";
} else { throw new InvalidArgumentException('Specify prepare or verify.'); }
