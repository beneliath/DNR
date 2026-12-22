<?php

require_once __DIR__ . '/../src/database_backup_helpers.php';

function expectDatabaseBackup($condition, $message) {
    if (!$condition) {
        fwrite(STDERR, "Database backup helper test failed: {$message}\n");
        exit(1);
    }
}

function writeTestDatabaseBackup(
    $path,
    array $schema,
    array $rows,
    $version = DNR_DATABASE_BACKUP_VERSION
) {
    $counts = array_fill_keys(array_column($schema, 'name'), 0);
    foreach ($rows as $row) {
        $counts[$row['table']]++;
    }

    $tables = [];
    foreach ($schema as $table) {
        $table['row_count'] = $counts[$table['name']];
        $tables[] = $table;
    }
    $header = [
        'type' => 'header',
        'format' => DNR_DATABASE_BACKUP_FORMAT,
        'version' => $version,
        'created_at' => '2026-08-18T12:00:00Z',
        'application_version' => 'test',
        'schema_fingerprint' => databaseBackupSchemaFingerprint($tables),
        'tables' => $tables,
    ];

    $handle = fopen($path, 'wb');
    $bytes = 0;
    $hash = hash_init('sha256');
    databaseBackupWriteLine($handle, $header, $bytes, 1048576, $hash);
    foreach ($rows as $row) {
        databaseBackupWriteLine(
            $handle,
            ['type' => 'row', 'table' => $row['table'], 'values' => $row['values']],
            $bytes,
            1048576,
            $hash
        );
    }
    databaseBackupWriteLine(
        $handle,
        ['type' => 'end', 'row_count' => count($rows), 'sha256' => hash_final($hash)],
        $bytes,
        1048576
    );
    fclose($handle);
}

function writeLegacyEncryptedDatabaseBackup(string $plaintextPath, string $password): string
{
    $plaintext = file_get_contents($plaintextPath);
    if (!is_string($plaintext) || $plaintext === '') {
        throw new RuntimeException('Unable to read the legacy encryption fixture.');
    }
    $salt = random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES);
    $key = databaseBackupDeriveEncryptionKey($password, $salt, true);
    [$state, $streamHeader] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
    $ciphertext = sodium_crypto_secretstream_xchacha20poly1305_push(
        $state,
        $plaintext,
        '',
        SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL
    );
    $path = tempnam(sys_get_temp_dir(), 'dnr-legacy-encrypted-backup-test-');
    if ($path === false) {
        throw new RuntimeException('Unable to create the legacy encryption fixture.');
    }
    file_put_contents(
        $path,
        DNR_DATABASE_BACKUP_ENCRYPTED_LEGACY_MAGIC
            . $salt
            . $streamHeader
            . pack('N', strlen($ciphertext))
            . $ciphertext
    );
    sodium_memzero($key);
    sodium_memzero($state);
    return $path;
}

$schema = [
    [
        'name' => 'users',
        'engine' => 'InnoDB',
        'columns' => [
            ['name' => 'id', 'type' => 'int', 'nullable' => false, 'default' => null, 'extra' => 'auto_increment', 'collation' => null],
            ['name' => 'username', 'type' => 'varchar(50)', 'nullable' => false, 'default' => null, 'extra' => '', 'collation' => 'utf8mb4_0900_ai_ci'],
            ['name' => 'secret', 'type' => 'binary(3)', 'nullable' => true, 'default' => null, 'extra' => '', 'collation' => null],
        ],
    ],
    [
        'name' => 'security_audit_log',
        'engine' => 'InnoDB',
        'columns' => [
            ['name' => 'id', 'type' => 'bigint unsigned', 'nullable' => false, 'default' => null, 'extra' => 'auto_increment', 'collation' => null],
            ['name' => 'details', 'type' => 'varchar(255)', 'nullable' => true, 'default' => null, 'extra' => '', 'collation' => 'utf8mb4_0900_ai_ci'],
        ],
    ],
];

$encoded = databaseBackupEncodedValues(
    ['id' => '7', 'username' => 'admin', 'secret' => "\x00\xFF\x10"],
    ['id', 'username', 'secret']
);
$decoded = databaseBackupDecodedValues($encoded, 3);
expectDatabaseBackup($decoded === ['7', 'admin', "\x00\xFF\x10"], 'binary values should round-trip exactly.');
expectDatabaseBackup(
    databaseBackupDecodedValues([null], 1) === [null],
    'SQL NULL should remain distinct from an empty string.'
);
expectDatabaseBackup(
    databaseBackupBase64EncodedBytes(0) === 0
        && databaseBackupBase64EncodedBytes(1) === 4
        && databaseBackupBase64EncodedBytes(3) === 4
        && databaseBackupBase64EncodedBytes(4) === 8,
    'backup capacity calculations should match base64 block expansion.'
);
$maximum_pdf_bytes = 100 * 1024 * 1024;
$original_backup_limit = getenv('DNR_DATABASE_BACKUP_MAX_BYTES');
try {
    putenv('DNR_DATABASE_BACKUP_MAX_BYTES');
    expectDatabaseBackup(databaseBackupMaximumBytes() === DNR_DATABASE_BACKUP_DEFAULT_MAX_BYTES, 'export and restore should be disk-limited by default.');
    foreach ([1048576, 1073741824, 2147483648, 4294967296] as $limit) {
        putenv('DNR_DATABASE_BACKUP_MAX_BYTES=' . $limit);
        expectDatabaseBackup(databaseBackupMaximumBytes() === $limit, 'valid lower limits and the 2 GiB boundary should be accepted.');
    }
    foreach (['1048575', '-1', 'invalid'] as $limit) {
        putenv('DNR_DATABASE_BACKUP_MAX_BYTES=' . $limit);
        $rejected = false;
        try { databaseBackupMaximumBytes(); } catch (RuntimeException $e) { $rejected = true; }
        expectDatabaseBackup($rejected, 'out-of-range and malformed configured limits must be rejected.');
    }
    expectDatabaseBackup(databaseBackupMaximumEncryptedBytes(2147483648) > 2147483648,
        'the encrypted limit must allow authenticated framing above the full 2 GiB plaintext limit.');
} finally {
    putenv($original_backup_limit === false ? 'DNR_DATABASE_BACKUP_MAX_BYTES' : 'DNR_DATABASE_BACKUP_MAX_BYTES=' . $original_backup_limit);
}
expectDatabaseBackup(
    DNR_DATABASE_BACKUP_DEFAULT_MAX_BYTES
        >= databaseBackupBase64EncodedBytes($maximum_pdf_bytes) + (64 * 1024 * 1024),
    'the default archive limit should fit a maximum PDF row with capacity for normal data.'
);

$timestamp_schema = [[
    'name' => 'timestamped_rows',
    'engine' => 'InnoDB',
    'columns' => [
        ['name' => 'id', 'type' => 'int', 'nullable' => false, 'default' => null, 'extra' => 'auto_increment', 'collation' => null],
        ['name' => 'created_at', 'type' => 'timestamp', 'nullable' => false, 'default' => 'CURRENT_TIMESTAMP', 'extra' => 'DEFAULT_GENERATED', 'collation' => null],
        ['name' => 'updated_at', 'type' => 'timestamp', 'nullable' => false, 'default' => 'CURRENT_TIMESTAMP', 'extra' => 'DEFAULT_GENERATED on update CURRENT_TIMESTAMP', 'collation' => null],
        ['name' => 'computed_value', 'type' => 'int', 'nullable' => true, 'default' => null, 'extra' => 'STORED GENERATED', 'collation' => null],
    ],
]];
expectDatabaseBackup(
    databaseBackupExportColumnNames($timestamp_schema[0]) === ['id', 'created_at', 'updated_at'],
    'current backups should include default-generated timestamps but omit computed columns.'
);
expectDatabaseBackup(
    databaseBackupExportColumnNames(
        $timestamp_schema[0],
        DNR_DATABASE_BACKUP_LEGACY_VERSION
    ) === ['id'],
    'legacy backups should retain their original generated-column interpretation.'
);

$legacy_backup_path = tempnam(sys_get_temp_dir(), 'dnr-legacy-backup-test-');
writeTestDatabaseBackup(
    $legacy_backup_path,
    $timestamp_schema,
    [['table' => 'timestamped_rows', 'values' => [base64_encode('9')]]],
    DNR_DATABASE_BACKUP_LEGACY_VERSION
);
$legacy_columns = null;
$legacy_inspection = inspectDatabaseBackup(
    $legacy_backup_path,
    $timestamp_schema,
    1048576,
    static function ($table, $columns) use (&$legacy_columns) {
        $legacy_columns = $columns;
    }
);
expectDatabaseBackup(
    $legacy_inspection['row_count'] === 1 && $legacy_columns === ['id'],
    'version 1 backups should remain readable with their original exported columns.'
);

$backup_path = tempnam(sys_get_temp_dir(), 'dnr-backup-test-');
writeTestDatabaseBackup($backup_path, $schema, [
    ['table' => 'users', 'values' => $encoded],
    ['table' => 'security_audit_log', 'values' => [base64_encode('1'), null]],
]);

$consumed_rows = [];
$inspection = inspectDatabaseBackup(
    $backup_path,
    $schema,
    1048576,
    static function ($table, $columns, $values) use (&$consumed_rows) {
        $consumed_rows[] = [$table['name'], $columns, $values];
    }
);
expectDatabaseBackup($inspection['row_count'] === 2, 'the inspector should count every row.');
expectDatabaseBackup($inspection['table_count'] === 2, 'the inspector should count every table.');
expectDatabaseBackup(
    $consumed_rows[0][0] === 'users' && $consumed_rows[1][0] === 'security_audit_log',
    'rows should be passed to the restore consumer in table order.'
);

$encryption_password = 'correct horse battery staple';
$short_password_rejected = false;
try {
    encryptDatabaseBackup($backup_path, str_repeat('x', 15), 1048576);
} catch (InvalidArgumentException $exception) {
    $short_password_rejected = str_contains($exception->getMessage(), 'at least 16');
}
expectDatabaseBackup(
    $short_password_rejected,
    'new backup passwords should meet the stronger minimum length.'
);
$encrypted = encryptDatabaseBackup($backup_path, $encryption_password, 1048576);
expectDatabaseBackup(
    file_get_contents($encrypted['path'], false, null, 0, strlen(DNR_DATABASE_BACKUP_ENCRYPTED_MAGIC))
        === DNR_DATABASE_BACKUP_ENCRYPTED_MAGIC,
    'encrypted backups should use the versioned DNR encrypted-container header.'
);
$decrypted = decryptDatabaseBackup($encrypted['path'], $encryption_password, 1048576);
expectDatabaseBackup(
    hash_file('sha256', $decrypted['path']) === hash_file('sha256', $backup_path),
    'authenticated encryption should round-trip the complete backup exactly.'
);
$legacy_encrypted_path = writeLegacyEncryptedDatabaseBackup($backup_path, $encryption_password);
$legacy_decrypted = decryptDatabaseBackup($legacy_encrypted_path, $encryption_password, 1048576);
expectDatabaseBackup(
    hash_file('sha256', $legacy_decrypted['path']) === hash_file('sha256', $backup_path),
    'the versioned reader should preserve restore support for legacy encrypted backups.'
);

try {
    decryptDatabaseBackup($encrypted['path'], 'incorrect backup password', 1048576);
    expectDatabaseBackup(false, 'an incorrect encryption password should be rejected.');
} catch (RuntimeException $exception) {
    expectDatabaseBackup(
        str_contains($exception->getMessage(), 'password is incorrect'),
        'an incorrect password should return a safe authentication error.'
    );
}

$encrypted_tampered_path = tempnam(sys_get_temp_dir(), 'dnr-encrypted-backup-test-');
$encrypted_tampered = file_get_contents($encrypted['path']);
$tamper_index = strlen($encrypted_tampered) - 3;
$encrypted_tampered[$tamper_index] = chr(ord($encrypted_tampered[$tamper_index]) ^ 1);
file_put_contents($encrypted_tampered_path, $encrypted_tampered);
try {
    decryptDatabaseBackup($encrypted_tampered_path, $encryption_password, 1048576);
    expectDatabaseBackup(false, 'tampered ciphertext should be rejected.');
} catch (RuntimeException $exception) {
    expectDatabaseBackup(
        str_contains($exception->getMessage(), 'encrypted file is damaged'),
        'authenticated encryption should detect ciphertext tampering.'
    );
}

// Historical installations added contact notes before photo metadata. The
// archive's positional values must still be bound by their original names.
$photos = ['contact_photo', 'contact_photo_thumbnail', 'contact_photo_thumbnail_mime',
    'contact_photo_mime', 'contact_photo_sha256', 'contact_photo_updated_at'];
$contactsLayout = static function (bool $legacy) use ($photos): array {
    $names = $legacy ? ['contact_notes', ...$photos] : [...$photos, 'contact_notes'];
    $columns = ['id', 'organization_id', 'contact_first_name', 'contact_last_name', ...$names,
        'is_deleted', 'contact_photo_key', 'contact_photo_thumbnail_key', 'merged_into_id'];
    $indexes = ['  KEY `idx_contacts_archived` (`is_deleted`),',
        '  KEY `idx_contacts_last_first` (`contact_last_name`,`contact_first_name`),'];
    $keys = $legacy ? ['contacts_ibfk_1' => 'organization_id', 'contacts_ibfk_2' => 'contact_photo_key',
        'contacts_ibfk_3' => 'contact_photo_thumbnail_key'] : ['contacts_ibfk_1' => 'contact_photo_key',
        'contacts_ibfk_2' => 'contact_photo_thumbnail_key', 'fk_baseline_contact_organization' => 'organization_id'];
    $foreign = [];
    foreach ($keys as $key => $column) {
        $target = $column === 'organization_id' ? '`organizations` (`id`)' : '`stored_files` (`storage_key`)';
        $foreign[] = "  CONSTRAINT `$key` FOREIGN KEY (`$column`) REFERENCES $target,";
    }
    return [
        'name' => 'contacts', 'engine' => 'InnoDB',
        'columns' => array_map(static fn($name) => ['name' => $name, 'type' => 'text'], $columns),
        'definition' => implode("\n", [
            'CREATE TABLE `contacts` (',
            ...array_map(static fn($name) => "  `$name` text,", $columns),
            ...($legacy ? array_reverse($indexes) : $indexes),
            ...$foreign,
            '  CONSTRAINT `fk_contact_merge_target` FOREIGN KEY (`merged_into_id`) REFERENCES `contacts` (`id`)',
            ') ENGINE=InnoDB',
        ]),
    ];
};
$upgraded = [$contactsLayout(true)];
$clean = [$contactsLayout(false)];
$historicalPath = tempnam(sys_get_temp_dir(), 'dnr-layout-test-');
try {
    $values = ['contact_notes' => 'original', 'contact_photo' => "\x00\xff"];
    writeTestDatabaseBackup($historicalPath, $upgraded, [['table' => 'contacts',
        'values' => databaseBackupEncodedValues($values, databaseBackupExportColumnNames($upgraded[0]))]]);
    $row = null;
    inspectDatabaseBackup($historicalPath, $clean, 1048576,
        static function ($table, $columns, $values) use (&$row) { $row = array_combine($columns, $values); });
    expectDatabaseBackup($row['contact_notes'] === 'original' && $row['contact_photo'] === "\x00\xff",
        'historical column order must preserve text and binary fields.');
    expectDatabaseBackup(databaseBackupSchemaFingerprint($upgraded) !== databaseBackupSchemaFingerprint($clean),
        'the raw archive fingerprints must remain distinct.');
    foreach (['foreign key target', 'index order', 'column type', 'unrecognized alias'] as $change) {
        $other = $clean;
        $other[0]['definition'] = match ($change) {
            'foreign key target' => str_replace('`organizations`', '`users`', $clean[0]['definition']),
            'index order' => str_replace('`contact_last_name`,`contact_first_name`', '`contact_first_name`,`contact_last_name`', $clean[0]['definition']),
            'unrecognized alias' => str_replace('fk_baseline_contact_organization', 'unknown_constraint', $clean[0]['definition']),
            default => $clean[0]['definition'],
        };
        if ($change === 'column type') $other[0]['columns'][1]['type'] = 'varchar(10)';
        try {
            inspectDatabaseBackup($historicalPath, $other, 1048576);
            expectDatabaseBackup(false, "layout compatibility must reject a changed $change.");
        } catch (RuntimeException $e) {
            expectDatabaseBackup(str_contains($e->getMessage(), 'different database schema'), 'reject schema drift before data.');
        }
    }
    // Even a compatible target fingerprint cannot replace the source fingerprint.
    file_put_contents($historicalPath, str_replace(databaseBackupSchemaFingerprint($upgraded),
        databaseBackupSchemaFingerprint($clean), file_get_contents($historicalPath)));
    try {
        inspectDatabaseBackup($historicalPath, $clean, 1048576);
        expectDatabaseBackup(false, 'a substituted archive fingerprint must fail.');
    } catch (RuntimeException $e) {
        expectDatabaseBackup(str_contains($e->getMessage(), 'different database schema'), 'validate source fingerprint first.');
    }
} finally {
    unlink($historicalPath);
}

$mismatched_schema = $schema;
$mismatched_schema[0]['columns'][1]['type'] = 'varchar(100)';
try {
    inspectDatabaseBackup($backup_path, $mismatched_schema, 1048576);
    expectDatabaseBackup(false, 'a schema mismatch should be rejected.');
} catch (RuntimeException $exception) {
    expectDatabaseBackup(
        str_contains($exception->getMessage(), 'different database schema'),
        'a schema mismatch should provide an actionable message.'
    );
}

$tampered_path = tempnam(sys_get_temp_dir(), 'dnr-backup-test-');
$tampered = file_get_contents($backup_path);
$tampered = str_replace(base64_encode('admin'), base64_encode('other'), $tampered);
file_put_contents($tampered_path, $tampered);
try {
    inspectDatabaseBackup($tampered_path, $schema, 1048576);
    expectDatabaseBackup(false, 'a tampered backup should be rejected.');
} catch (RuntimeException $exception) {
    expectDatabaseBackup(
        str_contains($exception->getMessage(), 'integrity check failed'),
        'tampering should be detected by the integrity check.'
    );
}

unlink($backup_path);
unlink($legacy_backup_path);
unlink($tampered_path);
unlink($encrypted['path']);
unlink($decrypted['path']);
unlink($encrypted_tampered_path);
unlink($legacy_encrypted_path);
unlink($legacy_decrypted['path']);

echo "Database backup helper tests passed.\n";

// Streaming rows must remain byte-compatible with the existing backup format.
$row = ['null' => null, 'binary' => random_bytes(100003), 'text' => 'plain'];
$columns = array_keys($row);
$handle = fopen('php://temp', 'w+');
$written = 0;
$hash = hash_init('sha256');
databaseBackupWriteRow($handle, 'fixture', $row, $columns, $written, 1000000, $hash);
rewind($handle);
$streamed = stream_get_contents($handle);
$expected = databaseBackupJson(['type'=>'row','table'=>'fixture','values'=>databaseBackupEncodedValues($row,$columns)]) . "\n";
expectDatabaseBackup($streamed === $expected && hash_final($hash) === hash('sha256',$expected), 'chunked base64 rows must preserve the backup format and integrity digest.');
fclose($handle);
$handle = fopen('php://temp', 'w+');
$written = 0; $hash = hash_init('sha256');
try {
    databaseBackupWriteRow($handle,'fixture',$row,$columns,$written,strlen($expected)-1,$hash);
    throw new LogicException('Backup size boundary was ignored');
} catch (DatabaseBackupCapacityException $exception) {
    expectDatabaseBackup($exception->getCode() === 413
        && str_contains($exception->getMessage(), 'available disk space'),
        'oversized streamed rows must report the configured capacity limit and storage guidance.');
}
fclose($handle);

$handle = fopen('php://temp', 'w+');
$written = 0;
try {
    databaseBackupWriteLine($handle, ['type' => 'file_chunk', 'data' => str_repeat('x', 100)], $written, 50);
    throw new LogicException('Backup line size boundary was ignored');
} catch (DatabaseBackupCapacityException $exception) {
    expectDatabaseBackup($exception->getCode() === 413, 'file records must report the same capacity error as database rows.');
} finally {
    fclose($handle);
}
