<?php

declare(strict_types=1);

require_once __DIR__ . '/persistent_file_backup_helpers.php';
require_once __DIR__ . '/restore_security_helpers.php';

const DNR_DATABASE_BACKUP_FORMAT = 'dnr-database-backup';
const DNR_DATABASE_BACKUP_LEGACY_VERSION = 1;
const DNR_DATABASE_BACKUP_VERSION = 3;
const DNR_DATABASE_BACKUP_ENCRYPTED_LEGACY_MAGIC = "DNRBACKUP-ENC-1\n";
const DNR_DATABASE_BACKUP_ENCRYPTED_UNCOMPRESSED_MAGIC = "DNRBACKUP-ENC-2\n";
const DNR_DATABASE_BACKUP_ENCRYPTED_MAGIC = "DNRBACKUP-ENC-3\n";
const DNR_DATABASE_BACKUP_ENCRYPTION_CHUNK_BYTES = 65536;
// Gzip framing and worst-case DEFLATE expansion for one 64 KiB chunk.
const DNR_DATABASE_BACKUP_COMPRESSION_OVERHEAD_BYTES = 64;
// Leave headroom for base64/encryption framing on 64-bit hosts. Disk capacity,
// not PHP memory or a browser request timeout, bounds background exports.
const DNR_DATABASE_BACKUP_DEFAULT_MAX_BYTES = PHP_INT_MAX >> 4;
const DNR_DATABASE_BACKUP_MINIMUM_PASSWORD_BYTES = 16;

final class DatabaseBackupCapacityException extends RuntimeException {
    public function __construct(int $maximum_bytes) {
        parent::__construct('The database and uploaded files exceed the configured backup limit of '
            . databaseBackupMaximumSizeLabel($maximum_bytes)
            . '. Ask your administrator to review the backup size limit and available disk space.', 413);
    }
}

final class DatabaseBackupStorageException extends RuntimeException {}

function databaseBackupCheckDiskSpace(string $directory, int $next_bytes = 0): void {
    $reserve = filter_var(getenv('DNR_DATABASE_BACKUP_FREE_RESERVE_BYTES') ?: '1073741824', FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1048576, 'max_range' => PHP_INT_MAX >> 4]]);
    if ($reserve === false) throw new RuntimeException('Invalid backup free-space reserve.');
    $available = @disk_free_space($directory);
    if ($available === false || $available < $reserve + $next_bytes) {
        throw new DatabaseBackupStorageException('There is not enough free disk space for this backup. Free space or expand backup storage, then try again.');
    }
}

function databaseBackupConnection() {
    $host = (string) (getenv('DB_HOST') ?: 'db');
    $user = (string) (getenv('MYSQL_BACKUP_USER') ?: 'dnrbackup');
    $password = configurationSecret('MYSQL_BACKUP_PASSWORD');
    $database = (string) (getenv('MYSQL_DATABASE') ?: 'dnr');
    if ($password === '') {
        throw new RuntimeException('Database backup credentials are not configured.');
    }

    try {
        $connection = new mysqli($host, $user, $password, $database);
        $connection->set_charset('utf8mb4');
        return $connection;
    } catch (mysqli_sql_exception $exception) {
        throw new RuntimeException(
            'Database backup connection failed: ' . $exception->getMessage(),
            0,
            $exception
        );
    }
}

function databaseBackupMaximumBytes() {
    $configured = filter_var(
        getenv('DNR_DATABASE_BACKUP_MAX_BYTES') ?: '0',
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 0, 'max_range' => DNR_DATABASE_BACKUP_DEFAULT_MAX_BYTES]]
    );

    if ($configured === false || ($configured > 0 && $configured < 1048576) || PHP_INT_SIZE < 8) {
        throw new RuntimeException('Backup limit must be 0 (disk-limited) or at least 1 MiB on a 64-bit host.');
    }
    return $configured ?: DNR_DATABASE_BACKUP_DEFAULT_MAX_BYTES;
}

/** Approximate serialized size; InnoDB statistics are estimates, not an export guarantee. */
function databaseBackupEstimatedBytes(mysqli $conn): int {
    $result = $conn->query("SELECT COALESCE(SUM(DATA_LENGTH), 0) AS data_bytes,
        COALESCE(SUM(TABLE_ROWS), 0) AS row_count FROM information_schema.tables
        WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'");
    $row = $result->fetch_assoc();
    $fileBytes = (int) $conn->query('SELECT COALESCE(SUM(size), 0) FROM stored_files')->fetch_row()[0];
    // Include external files, base64 framing, database rows and the schema header.
    return databaseBackupBase64EncodedBytes((int) $row['data_bytes'] + $fileBytes) + (int) ceil($fileBytes / 49152) * 200
        + (int) $row['row_count'] * 512 + 131072;
}

function databaseBackupBase64EncodedBytes(int $binary_bytes): int {
    return 4 * (int) ceil(max(0, $binary_bytes) / 3);
}

function databaseBackupMaximumSizeLabel($bytes) {
    $megabytes = (int) floor(((int) $bytes) / 1048576);
    return $megabytes . ' MB';
}

function databaseBackupMaximumEncryptedBytes($maximum_plaintext_bytes) {
    $maximum_plaintext_bytes = (int) $maximum_plaintext_bytes;
    $frame_count = max(
        1,
        (int) ceil($maximum_plaintext_bytes / DNR_DATABASE_BACKUP_ENCRYPTION_CHUNK_BYTES)
    );

    return strlen(DNR_DATABASE_BACKUP_ENCRYPTED_MAGIC)
        + SODIUM_CRYPTO_PWHASH_SALTBYTES
        + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES
        + $maximum_plaintext_bytes
        + ($frame_count * (DNR_DATABASE_BACKUP_COMPRESSION_OVERHEAD_BYTES
            + 4 + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES));
}

function databaseBackupDeriveEncryptionKey($password, $salt, bool $legacy_profile = false) {
    return sodium_crypto_pwhash(
        SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES,
        (string) $password,
        $salt,
        $legacy_profile
            ? SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE
            : SODIUM_CRYPTO_PWHASH_OPSLIMIT_MODERATE,
        $legacy_profile
            ? SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE
            : SODIUM_CRYPTO_PWHASH_MEMLIMIT_MODERATE,
        SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13
    );
}

function databaseBackupWriteBytes($handle, $bytes) {
    if (is_callable($handle)) {
        $handle($bytes);
        return;
    }
    $length = strlen($bytes);
    $offset = 0;
    while ($offset < $length) {
        $chunk = substr($bytes, $offset, min(1048576, $length - $offset));
        $written = fwrite($handle, $chunk);
        if ($written === false || $written < 1) {
            throw new RuntimeException('Unable to write the database backup.');
        }
        $offset += $written;
    }
}

function databaseBackupReadExactBytes($handle, $length) {
    $value = '';
    while (strlen($value) < $length) {
        $chunk = fread($handle, $length - strlen($value));
        if ($chunk === false || $chunk === '') {
            throw new RuntimeException('The encrypted database backup is incomplete.');
        }
        $value .= $chunk;
    }

    return $value;
}

function encryptDatabaseBackup($plaintext_path, $password, $maximum_plaintext_bytes = null) {
    $maximum_plaintext_bytes = $maximum_plaintext_bytes ?: databaseBackupMaximumBytes();
    if (!is_string($password) || strlen($password) < DNR_DATABASE_BACKUP_MINIMUM_PASSWORD_BYTES) {
        throw new InvalidArgumentException(
            'The backup encryption password must contain at least '
            . DNR_DATABASE_BACKUP_MINIMUM_PASSWORD_BYTES . ' characters.'
        );
    }
    if (preg_match('/[\x00-\x1F\x7F]/', $password) === 1) {
        throw new InvalidArgumentException('The backup encryption password cannot contain control characters.');
    }

    $plaintext_size = @filesize($plaintext_path);
    if ($plaintext_size === false || $plaintext_size < 1 || $plaintext_size > $maximum_plaintext_bytes) {
        throw new RuntimeException('The database backup cannot be encrypted at its current size.');
    }

    $encrypted_path = tempnam(sys_get_temp_dir(), 'dnr-encrypted-backup-');
    if ($encrypted_path === false) {
        throw new RuntimeException('Unable to create a temporary encrypted backup file.');
    }
    $input = fopen($plaintext_path, 'rb');
    $output = fopen($encrypted_path, 'wb');
    if ($input === false || $output === false) {
        if (is_resource($input)) {
            fclose($input);
        }
        if (is_resource($output)) {
            fclose($output);
        }
        @unlink($encrypted_path);
        throw new RuntimeException('Unable to create the encrypted database backup.');
    }

    $key = null;
    $stream_state = null;
    try {
        $salt = random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES);
        $key = databaseBackupDeriveEncryptionKey($password, $salt);
        [$stream_state, $stream_header] =
            sodium_crypto_secretstream_xchacha20poly1305_init_push($key);

        databaseBackupWriteBytes($output, DNR_DATABASE_BACKUP_ENCRYPTED_MAGIC);
        databaseBackupWriteBytes($output, $salt);
        databaseBackupWriteBytes($output, $stream_header);

        $current_chunk = fread($input, DNR_DATABASE_BACKUP_ENCRYPTION_CHUNK_BYTES);
        if ($current_chunk === false || $current_chunk === '') {
            throw new RuntimeException('The database backup is empty.');
        }
        $plaintext_bytes = 0;
        while (true) {
            $next_chunk = fread($input, DNR_DATABASE_BACKUP_ENCRYPTION_CHUNK_BYTES);
            if ($next_chunk === false) {
                throw new RuntimeException('Unable to read the database backup for encryption.');
            }
            $is_final = $next_chunk === '' && feof($input);
            $tag = $is_final
                ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL
                : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE;
            $plaintext_bytes += strlen($current_chunk);
            if ($plaintext_bytes > $maximum_plaintext_bytes) {
                throw new DatabaseBackupCapacityException($maximum_plaintext_bytes);
            }
            // Independent gzip members keep compression and decompression bounded.
            $compressed_chunk = gzencode($current_chunk, 6);
            if ($compressed_chunk === false) {
                throw new RuntimeException('Unable to compress the database backup.');
            }
            $ciphertext = sodium_crypto_secretstream_xchacha20poly1305_push(
                $stream_state,
                $compressed_chunk,
                DNR_DATABASE_BACKUP_ENCRYPTED_MAGIC,
                $tag
            );
            databaseBackupWriteBytes($output, pack('N', strlen($ciphertext)));
            databaseBackupWriteBytes($output, $ciphertext);

            if ($is_final) {
                break;
            }
            $current_chunk = $next_chunk;
        }

        fclose($input);
        fclose($output);
        $input = null;
        $output = null;
        $encrypted_size = filesize($encrypted_path);
        if ($encrypted_size === false
            || $encrypted_size > databaseBackupMaximumEncryptedBytes($maximum_plaintext_bytes)
        ) {
            throw new RuntimeException('The encrypted database backup exceeds the configured size limit.');
        }

        return ['path' => $encrypted_path, 'size' => $encrypted_size];
    } catch (Throwable $exception) {
        if (is_resource($input)) {
            fclose($input);
        }
        if (is_resource($output)) {
            fclose($output);
        }
        @unlink($encrypted_path);
        throw $exception;
    } finally {
        if (is_string($key)) {
            sodium_memzero($key);
        }
        if (is_string($stream_state)) {
            sodium_memzero($stream_state);
        }
    }
}

function decryptDatabaseBackup($encrypted_path, $password, $maximum_plaintext_bytes = null, ?callable $sink = null, ?string $derived_key = null) {
    $maximum_plaintext_bytes = $maximum_plaintext_bytes ?: databaseBackupMaximumBytes();
    $maximum_encrypted_bytes = databaseBackupMaximumEncryptedBytes($maximum_plaintext_bytes);
    $encrypted_size = @filesize($encrypted_path);
    $minimum_size = strlen(DNR_DATABASE_BACKUP_ENCRYPTED_MAGIC)
        + SODIUM_CRYPTO_PWHASH_SALTBYTES
        + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES
        + 4
        + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES;
    if ($encrypted_size === false
        || $encrypted_size < $minimum_size
        || $encrypted_size > $maximum_encrypted_bytes
    ) {
        throw new RuntimeException('Select a supported encrypted DNR backup within the configured size limit.');
    }

    $directory = (string) (getenv('DNR_DATABASE_BACKUP_TEMP_PATH') ?: sys_get_temp_dir());
    if ($sink === null) databaseBackupCheckDiskSpace($directory);
    $plaintext_path = $sink === null ? tempnam($directory, 'dnr-decrypted-backup-') : null;
    if ($plaintext_path === false) {
        throw new RuntimeException('Unable to create a temporary restore file.');
    }
    $input = fopen($encrypted_path, 'rb');
    $output = $sink ?? fopen($plaintext_path, 'wb');
    if ($input === false || $output === false) {
        if (is_resource($input)) {
            fclose($input);
        }
        if (is_resource($output)) {
            fclose($output);
        }
        if ($plaintext_path !== null) @unlink($plaintext_path);
        throw new RuntimeException('The encrypted DNR backup could not be opened.');
    }

    $key = null;
    $stream_state = null;
    try {
        $magic = databaseBackupReadExactBytes($input, strlen(DNR_DATABASE_BACKUP_ENCRYPTED_MAGIC));
        $legacy_profile = hash_equals(DNR_DATABASE_BACKUP_ENCRYPTED_LEGACY_MAGIC, $magic);
        $compressed = hash_equals(DNR_DATABASE_BACKUP_ENCRYPTED_MAGIC, $magic);
        if (!$compressed && !$legacy_profile && !hash_equals(DNR_DATABASE_BACKUP_ENCRYPTED_UNCOMPRESSED_MAGIC, $magic)) {
            throw new RuntimeException('The selected file is not an encrypted DNR backup.');
        }
        $salt = databaseBackupReadExactBytes($input, SODIUM_CRYPTO_PWHASH_SALTBYTES);
        $stream_header = databaseBackupReadExactBytes(
            $input,
            SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES
        );
        $key = $derived_key ?? databaseBackupDeriveEncryptionKey((string) $password, $salt, $legacy_profile);
        $stream_state = sodium_crypto_secretstream_xchacha20poly1305_init_pull(
            $stream_header,
            $key
        );

        $plaintext_bytes = 0;
        $saw_final = false;
        while (!$saw_final) {
            $length_bytes = databaseBackupReadExactBytes($input, 4);
            $length = unpack('Nlength', $length_bytes)['length'];
            $maximum_frame_length = DNR_DATABASE_BACKUP_ENCRYPTION_CHUNK_BYTES
                + ($compressed ? DNR_DATABASE_BACKUP_COMPRESSION_OVERHEAD_BYTES : 0)
                + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES;
            if ($length < SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES
                || $length > $maximum_frame_length
            ) {
                throw new RuntimeException('The encrypted backup contains an invalid frame.');
            }

            $ciphertext = databaseBackupReadExactBytes($input, $length);
            $pulled = sodium_crypto_secretstream_xchacha20poly1305_pull(
                $stream_state,
                $ciphertext,
                $compressed ? $magic : ''
            );
            if ($pulled === false) {
                throw new RuntimeException('The encrypted backup authentication failed.');
            }
            [$plaintext, $tag] = $pulled;
            if (!in_array($tag, [
                SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE,
                SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL,
            ], true)) {
                throw new RuntimeException('The encrypted backup contains an unsupported frame.');
            }
            if ($compressed) {
                // Authenticate first, then bound expansion even for a malicious gzip member.
                // Leave one sentinel byte for zlib to finish an exact-size frame.
                // The check below still rejects output larger than the 64 KiB limit.
                $plaintext = @gzdecode($plaintext, DNR_DATABASE_BACKUP_ENCRYPTION_CHUNK_BYTES + 1);
                if ($plaintext === false || $plaintext === ''
                    || strlen($plaintext) > DNR_DATABASE_BACKUP_ENCRYPTION_CHUNK_BYTES) {
                    throw new RuntimeException('The compressed backup contains an invalid frame.');
                }
            }
            $plaintext_bytes += strlen($plaintext);
            if ($plaintext_bytes > $maximum_plaintext_bytes) {
                throw new RuntimeException('The decrypted backup exceeds the configured size limit.');
            }
            if ($sink === null && ($plaintext_bytes % 1048576) < strlen($plaintext)) {
                databaseBackupCheckDiskSpace($directory, strlen($plaintext));
            }
            databaseBackupWriteBytes($output, $plaintext);
            $saw_final = $tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL;
        }

        $trailing_byte = fread($input, 1);
        if ($trailing_byte !== '' || !feof($input)) {
            throw new RuntimeException('The encrypted backup contains trailing data.');
        }
        if ($plaintext_bytes < 1) {
            throw new RuntimeException('The decrypted backup is empty.');
        }

        fclose($input);
        if (is_resource($output)) fclose($output);
        $input = null;
        $output = null;
        return ['path' => $plaintext_path, 'size' => $plaintext_bytes];
    } catch (Throwable $exception) {
        if (is_resource($input)) {
            fclose($input);
        }
        if (is_resource($output)) {
            fclose($output);
        }
        if ($plaintext_path !== null) @unlink($plaintext_path);
        if ($exception instanceof DatabaseBackupStorageException || str_contains($exception->getMessage(), 'not an encrypted DNR backup')) {
            throw $exception;
        }
        throw new RuntimeException(
            'The backup password is incorrect or the encrypted file is damaged.'
        );
    } finally {
        if (is_string($key)) {
            sodium_memzero($key);
        }
        if (is_string($stream_state)) {
            sodium_memzero($stream_state);
        }
    }
}

function databaseBackupJson(array $value) {
    return json_encode(
        $value,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
    );
}

function databaseBackupIdentifier($identifier) {
    if (!is_string($identifier) || preg_match('/\A[A-Za-z0-9_]+\z/', $identifier) !== 1) {
        throw new RuntimeException('The backup contains an invalid database identifier.');
    }

    return '`' . $identifier . '`';
}

function databaseBackupSchemaDescriptor(mysqli $conn) {
    $tables_result = $conn->query(
        "SELECT TABLE_NAME, ENGINE
         FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'
         ORDER BY CASE WHEN TABLE_NAME = 'security_audit_log' THEN 1 ELSE 0 END,
                  TABLE_NAME"
    );
    if (!$tables_result) {
        throw new RuntimeException('Unable to inspect the database tables.');
    }

    $tables = [];
    while ($table = $tables_result->fetch_assoc()) {
        $table_name = (string) $table['TABLE_NAME'];
        $table_identifier = databaseBackupIdentifier($table_name);
        $create_result = $conn->query("SHOW CREATE TABLE {$table_identifier}");
        if (!$create_result) {
            throw new RuntimeException('Unable to inspect a database table definition.');
        }
        $create_row = $create_result->fetch_assoc();
        $create_sql = (string) ($create_row['Create Table'] ?? '');
        if ($create_sql === '') {
            throw new RuntimeException('Unable to inspect a database table definition.');
        }
        // MySQL includes the next generated identifier in SHOW CREATE TABLE.
        // It is data state rather than schema state, so omit it from compatibility checks.
        $normalized_create_sql = preg_replace('/ AUTO_INCREMENT=[0-9]+\b/', '', $create_sql);

        $columns_stmt = $conn->prepare(
            'SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA, COLLATION_NAME
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
             ORDER BY ORDINAL_POSITION'
        );
        if (!$columns_stmt) {
            throw new RuntimeException('Unable to inspect the database columns.');
        }
        $columns_stmt->bind_param('s', $table_name);
        if (!$columns_stmt->execute()) {
            $columns_stmt->close();
            throw new RuntimeException('Unable to inspect the database columns.');
        }

        $columns = [];
        $columns_result = $columns_stmt->get_result();
        while ($column = $columns_result->fetch_assoc()) {
            $column_name = (string) $column['COLUMN_NAME'];
            databaseBackupIdentifier($column_name);
            $columns[] = [
                'name' => $column_name,
                'type' => (string) $column['COLUMN_TYPE'],
                'nullable' => $column['IS_NULLABLE'] === 'YES',
                'default' => $column['COLUMN_DEFAULT'],
                'extra' => (string) $column['EXTRA'],
                'collation' => $column['COLLATION_NAME'],
            ];
        }
        $columns_stmt->close();

        if (!$columns) {
            throw new RuntimeException('A database table has no restorable columns.');
        }

        $tables[] = [
            'name' => $table_name,
            'engine' => (string) $table['ENGINE'],
            'definition' => $normalized_create_sql,
            'columns' => $columns,
        ];
    }

    if (!$tables) {
        throw new RuntimeException('The database does not contain any tables to back up.');
    }

    return $tables;
}

function databaseBackupSchemaFingerprint(array $tables) {
    $schema = [];
    foreach ($tables as $table) {
        $schema[] = [
            'name' => $table['name'] ?? null,
            'engine' => $table['engine'] ?? null,
            'definition' => $table['definition'] ?? null,
            'columns' => $table['columns'] ?? null,
        ];
    }

    return hash('sha256', databaseBackupJson($schema));
}

/**
 * Pre-baseline installs used MySQL-assigned key names and applied two contact
 * migrations in a different order. Compare only these known layout variants.
 * Never rewrite the archive or the column order used to decode/insert its rows.
 */
function databaseBackupRestoreFingerprint(array $tables): string {
    foreach ($tables as &$table) {
        $name = $table['name'];
        if (!in_array($name, ['contacts', 'engagements', 'presentations'], true)
            || !is_string($table['definition'] ?? null)) {
            continue;
        }
        $definition = $table['definition'];
        if ($name === 'contacts') {
            // Move the notes field across this exact block of photo fields.
            // Retain every column's full metadata and SHOW CREATE declaration.
            $block = ['contact_notes', 'contact_photo', 'contact_photo_thumbnail',
                'contact_photo_thumbnail_mime', 'contact_photo_mime', 'contact_photo_sha256', 'contact_photo_updated_at'];
            $names = array_column($table['columns'], 'name');
            $start = array_search('contact_notes', $names, true);
            if ($start !== false && array_slice($names, $start, count($block)) === $block) {
                $lines = explode("\n", $definition);
                foreach ($block as $offset => $column) {
                    if (!str_starts_with($lines[$start + 1 + $offset] ?? '', "  `$column` ")) {
                        continue 2;
                    }
                }
                $notes = array_splice($table['columns'], $start, 1);
                array_splice($table['columns'], $start + count($block) - 1, 0, $notes);
                $notesLine = array_splice($lines, $start + 1, 1);
                array_splice($lines, $start + count($block), 0, $notesLine);
                $definition = implode("\n", $lines);
            }
            $lastFirst = '  KEY `idx_contacts_last_first` (`contact_last_name`,`contact_first_name`),';
            $archived = '  KEY `idx_contacts_archived` (`is_deleted`),';
            $table['definition'] = strtr($definition, [
                "$lastFirst\n$archived" => "$archived\n$lastFirst",
                '  CONSTRAINT `contacts_ibfk_1` FOREIGN KEY (`organization_id`)' =>
                    '  CONSTRAINT `fk_baseline_contact_organization` FOREIGN KEY (`organization_id`)',
                '  CONSTRAINT `contacts_ibfk_2` FOREIGN KEY (`contact_photo_key`)' =>
                    '  CONSTRAINT `contacts_ibfk_1` FOREIGN KEY (`contact_photo_key`)',
                '  CONSTRAINT `contacts_ibfk_3` FOREIGN KEY (`contact_photo_thumbnail_key`)' =>
                    '  CONSTRAINT `contacts_ibfk_2` FOREIGN KEY (`contact_photo_thumbnail_key`)',
            ]);
        } elseif ($name === 'engagements') {
            $table['definition'] = strtr($definition, [
                '  KEY `organization_id` (`organization_id`)' =>
                    '  KEY `fk_baseline_engagement_organization` (`organization_id`)',
                '  CONSTRAINT `engagements_ibfk_1` FOREIGN KEY (`organization_id`)' =>
                    '  CONSTRAINT `fk_baseline_engagement_organization` FOREIGN KEY (`organization_id`)',
            ]);
        } else {
            $table['definition'] = str_replace('  CONSTRAINT `presentations_ibfk_1` FOREIGN KEY (`engagement_id`)',
                '  CONSTRAINT `fk_baseline_presentation_engagement` FOREIGN KEY (`engagement_id`)', $definition);
        }
        // SHOW CREATE orders foreign keys by constraint name. Compare the
        // complete clauses, including target columns and ON DELETE/UPDATE rules.
        $lines = explode("\n", $table['definition']);
        $keys = [];
        foreach ($lines as $index => $line) {
            if (str_starts_with($line, '  CONSTRAINT `') && str_contains($line, '` FOREIGN KEY (')) {
                $keys[$index] = $line;
            }
        }
        $sorted = array_values($keys);
        sort($sorted, SORT_STRING);
        foreach (array_keys($keys) as $offset => $index) {
            $lines[$index] = $sorted[$offset];
        }
        $table['definition'] = implode("\n", $lines);
    }
    unset($table);
    return databaseBackupSchemaFingerprint($tables);
}

function databaseBackupExportColumnNames(
    array $table,
    $backup_version = DNR_DATABASE_BACKUP_VERSION
) {
    $backup_version = (int) $backup_version;
    if ($backup_version < DNR_DATABASE_BACKUP_LEGACY_VERSION
        || $backup_version > DNR_DATABASE_BACKUP_VERSION
    ) {
        throw new RuntimeException('The backup uses an unsupported database format version.');
    }

    $columns = [];
    foreach ($table['columns'] as $column) {
        $extra = strtolower((string) ($column['extra'] ?? ''));
        // Version 1 treated MySQL's DEFAULT_GENERATED timestamps as computed
        // columns, so their values were omitted and reset during restore. Keep
        // those legacy column rules when reading old archives, but version 2
        // excludes only actual virtual or stored generated columns.
        $is_generated = $backup_version === DNR_DATABASE_BACKUP_LEGACY_VERSION
            ? str_contains($extra, 'generated')
            : preg_match('/\b(?:virtual|stored)\s+generated\b/', $extra) === 1;
        if ($is_generated) {
            continue;
        }
        $columns[] = (string) $column['name'];
    }

    if (!$columns) {
        throw new RuntimeException('A database table has no restorable columns.');
    }

    return $columns;
}

function databaseBackupEncodedValues(array $row, array $column_names) {
    $values = [];
    foreach ($column_names as $column_name) {
        if (!array_key_exists($column_name, $row) || $row[$column_name] === null) {
            $values[] = null;
            continue;
        }
        $values[] = base64_encode((string) $row[$column_name]);
    }

    return $values;
}

function databaseBackupDecodedValues(array $encoded_values, $expected_count) {
    if (count($encoded_values) !== (int) $expected_count) {
        throw new RuntimeException('A backup row does not match its table definition.');
    }

    $values = [];
    foreach ($encoded_values as $encoded_value) {
        if ($encoded_value === null) {
            $values[] = null;
            continue;
        }
        if (!is_string($encoded_value)) {
            throw new RuntimeException('A backup row contains an invalid value.');
        }
        $decoded = base64_decode($encoded_value, true);
        if ($decoded === false) {
            throw new RuntimeException('A backup row contains an invalid encoded value.');
        }
        $values[] = $decoded;
    }

    return $values;
}

function databaseBackupWriteLine($handle, array $record, &$bytes_written, $maximum_bytes, $hash = null) {
    $json = databaseBackupJson($record);
    $next_size = (int) $bytes_written + strlen($json) + 1;
    if ($next_size > (int) $maximum_bytes) {
        throw new DatabaseBackupCapacityException((int) $maximum_bytes);
    }
    // Avoid duplicating a potentially large base64 row merely to append LF.
    databaseBackupWriteBytes($handle, $json);
    databaseBackupWriteBytes($handle, "\n");
    if ($hash !== null) {
        hash_update($hash, $json);
        hash_update($hash, "\n");
    }
    $bytes_written = $next_size;
}

/** Write the existing row format without materializing another BLOB-sized JSON/base64 string. */
function databaseBackupWriteRow($handle, string $table, array $row, array $columns, int &$bytesWritten, int $maximumBytes, $hash): void {
    $write = static function (string $bytes) use ($handle, &$bytesWritten, $maximumBytes, $hash): void {
        $bytesWritten += strlen($bytes);
        if ($bytesWritten > $maximumBytes) {
            throw new DatabaseBackupCapacityException($maximumBytes);
        }
        databaseBackupWriteBytes($handle, $bytes);
        hash_update($hash, $bytes);
    };
    $prefix = databaseBackupJson(['type' => 'row', 'table' => $table]);
    $write(substr($prefix, 0, -1) . ',"values":[');
    foreach ($columns as $index => $column) {
        if ($index > 0) $write(',');
        if ($row[$column] === null) {
            $write('null');
            continue;
        }
        $write('"');
        $value = (string) $row[$column];
        // A multiple of three preserves the canonical base64 representation across chunks.
        for ($offset = 0, $length = strlen($value); $offset < $length; $offset += 49152) {
            $write(base64_encode(substr($value, $offset, 49152)));
        }
        $write('"');
    }
    $write("]}\n");
}

function createDatabaseBackup(mysqli $conn, $application_version, $maximum_bytes = null, ?callable $sink = null) {
    lockPersistentFiles();
    $maximum_bytes = $maximum_bytes ?: databaseBackupMaximumBytes();
    $temporary_path = $sink === null ? tempnam(sys_get_temp_dir(), 'dnr-backup-') : null;
    if ($temporary_path === false) {
        throw new RuntimeException('Unable to create a temporary backup file.');
    }

    $handle = $sink ?? fopen($temporary_path, 'wb');
    if ($handle === false) {
        @unlink($temporary_path);
        throw new RuntimeException('Unable to create a temporary backup file.');
    }

    $transaction_started = false;
    try {
        if (!$conn->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ')) {
            throw new RuntimeException('Unable to prepare a consistent database snapshot.');
        }
        if (!$conn->begin_transaction(MYSQLI_TRANS_START_READ_ONLY)) {
            throw new RuntimeException('Unable to start a consistent database snapshot.');
        }
        $transaction_started = true;

        $tables = databaseBackupSchemaDescriptor($conn);
        $total_rows = 0;
        foreach ($tables as &$table) {
            if (strcasecmp((string) $table['engine'], 'InnoDB') !== 0) {
                throw new RuntimeException('Every database table must use InnoDB for a safe backup and restore.');
            }
            $table_identifier = databaseBackupIdentifier($table['name']);
            $count_result = $conn->query("SELECT COUNT(*) AS row_count FROM {$table_identifier}");
            if (!$count_result) {
                throw new RuntimeException('Unable to count a database table for backup.');
            }
            $table['row_count'] = (int) $count_result->fetch_assoc()['row_count'];
            $total_rows += $table['row_count'];
        }
        unset($table);

        $header = [
            'type' => 'header',
            'format' => DNR_DATABASE_BACKUP_FORMAT,
            'version' => DNR_DATABASE_BACKUP_VERSION,
            'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'application_version' => (string) $application_version,
            'schema_fingerprint' => databaseBackupSchemaFingerprint($tables),
            'tables' => $tables,
        ];

        $hash = hash_init('sha256');
        $bytes_written = 0;
        databaseBackupWriteLine($handle, $header, $bytes_written, $maximum_bytes, $hash);

        $written_rows = 0;
        foreach ($tables as $table) {
            $column_names = databaseBackupExportColumnNames($table);
            $column_sql = implode(', ', array_map('databaseBackupIdentifier', $column_names));
            $table_identifier = databaseBackupIdentifier($table['name']);
            $rows = $conn->query(
                "SELECT {$column_sql} FROM {$table_identifier}",
                MYSQLI_USE_RESULT
            );
            if (!$rows) {
                throw new RuntimeException('Unable to read a database table for backup.');
            }
            while ($row = $rows->fetch_assoc()) {
                databaseBackupWriteRow(
                    $handle, $table['name'], $row, $column_names,
                    $bytes_written, $maximum_bytes, $hash
                );
                $written_rows++;
            }
            $rows->free();
        }

        if ($written_rows !== $total_rows) {
            throw new RuntimeException('The database changed while the backup was being created.');
        }

        $fileCount = in_array('stored_files', array_column($tables, 'name'), true)
            ? writePersistentFilesToBackup($conn, $handle, $bytes_written, $maximum_bytes, $hash) : 0;
        $footer = [
            'type' => 'end',
            'file_count' => $fileCount,
            'row_count' => $written_rows,
            'sha256' => hash_final($hash),
        ];
        databaseBackupWriteLine($handle, $footer, $bytes_written, $maximum_bytes);
        if (is_resource($handle)) fclose($handle);
        $handle = null;
        $conn->commit();
        $transaction_started = false;

        return [
            'path' => $temporary_path,
            'created_at' => $header['created_at'],
            'row_count' => $written_rows,
            'table_count' => count($tables),
            'size' => $bytes_written,
            'file_count' => $fileCount,
        ];
    } catch (Throwable $exception) {
        if (is_resource($handle)) {
            fclose($handle);
        }
        if ($transaction_started) {
            $conn->rollback();
        }
        if ($temporary_path !== null) @unlink($temporary_path);
        throw $exception;
    }
}

function databaseBackupReadLine($handle, &$bytes_read, $maximum_bytes) {
    $line = fgets($handle);
    if ($line === false) {
        return false;
    }

    $bytes_read += strlen($line);
    if ($bytes_read > (int) $maximum_bytes) {
        throw new RuntimeException(
            'The uploaded backup exceeds the configured maximum size of '
            . databaseBackupMaximumSizeLabel($maximum_bytes) . '.'
        );
    }

    return $line;
}

function databaseBackupHeaderTables(array $header) {
    $backup_version = $header['version'] ?? null;
    if (($header['type'] ?? null) !== 'header'
        || ($header['format'] ?? null) !== DNR_DATABASE_BACKUP_FORMAT
        || !is_int($backup_version)
        || $backup_version < DNR_DATABASE_BACKUP_LEGACY_VERSION
        || $backup_version > DNR_DATABASE_BACKUP_VERSION
        || !isset($header['schema_fingerprint'], $header['tables'])
        || !is_string($header['schema_fingerprint'])
        || !is_array($header['tables'])
        || preg_match('/\A[0-9a-f]{64}\z/', $header['schema_fingerprint']) !== 1
    ) {
        throw new RuntimeException('The uploaded file is not a supported DNR database backup.');
    }

    foreach ($header['tables'] as $table) {
        if (!is_array($table)
            || !isset($table['name'], $table['engine'], $table['columns'], $table['row_count'])
            || !is_string($table['name'])
            || !is_string($table['engine'])
            || !is_array($table['columns'])
            || !is_int($table['row_count'])
            || $table['row_count'] < 0
        ) {
            throw new RuntimeException('The backup table definition is invalid.');
        }
        databaseBackupIdentifier($table['name']);
        databaseBackupExportColumnNames($table, $backup_version);
    }

    return $header['tables'];
}

function inspectDatabaseBackup($path, array $current_schema, $maximum_bytes = null, $row_consumer = null, bool $restore_files = false) {
    $maximum_bytes = $maximum_bytes ?: databaseBackupMaximumBytes();
    $file_size = @filesize($path);
    if ($file_size === false || $file_size < 1 || $file_size > $maximum_bytes) {
        throw new RuntimeException(
            'Select a non-empty DNR backup no larger than '
            . databaseBackupMaximumSizeLabel($maximum_bytes) . '.'
        );
    }

    $handle = fopen($path, 'rb');
    if ($handle === false) {
        throw new RuntimeException('The uploaded backup could not be opened.');
    }

    $fileState = ['expected' => [], 'key' => null, 'count' => 0, 'handle' => null, 'path' => null];
    $filesStarted = false;
    $fileReferences = [];
    $registeredFiles = [];
    try {
        $bytes_read = 0;
        $header_line = databaseBackupReadLine($handle, $bytes_read, $maximum_bytes);
        if ($header_line === false) {
            throw new RuntimeException('The uploaded backup is empty.');
        }
        try {
            $header = json_decode(trim($header_line), true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable $exception) {
            throw new RuntimeException('The uploaded file is not a valid DNR database backup.');
        }
        if (!is_array($header)) {
            throw new RuntimeException('The uploaded file is not a valid DNR database backup.');
        }

        $backup_tables = databaseBackupHeaderTables($header);
        $backup_version = $header['version'];
        $current_fingerprint = databaseBackupSchemaFingerprint($current_schema);
        $backup_fingerprint = databaseBackupSchemaFingerprint($backup_tables);
        if (!hash_equals($backup_fingerprint, $header['schema_fingerprint'])
            || (!hash_equals($current_fingerprint, $backup_fingerprint)
                && !hash_equals(databaseBackupRestoreFingerprint($current_schema), databaseBackupRestoreFingerprint($backup_tables)))
        ) {
            throw new RuntimeException(
                'This backup was created from a different database schema. '
                . 'Deploy the matching DNR version and migrations before restoring it.'
            );
        }

        $table_indexes = [];
        $expected_counts = [];
        foreach ($backup_tables as $index => $table) {
            if (isset($table_indexes[$table['name']])) {
                throw new RuntimeException('The backup contains a duplicate table definition.');
            }
            if (strcasecmp($table['engine'], 'InnoDB') !== 0) {
                throw new RuntimeException('The backup contains a table that cannot be restored atomically.');
            }
            $table_indexes[$table['name']] = $index;
            $expected_counts[$table['name']] = $table['row_count'];
        }

        $hash = hash_init('sha256');
        hash_update($hash, $header_line);
        $actual_counts = array_fill_keys(array_keys($expected_counts), 0);
        $total_rows = 0;
        $last_table_index = 0;
        $footer = null;

        while (($line = databaseBackupReadLine($handle, $bytes_read, $maximum_bytes)) !== false) {
            try {
                $record = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            } catch (Throwable $exception) {
                throw new RuntimeException('The backup contains invalid data.');
            }
            if (!is_array($record)) {
                throw new RuntimeException('The backup contains invalid data.');
            }

            if (($record['type'] ?? null) === 'end') {
                $footer = $record;
                break;
            }
            if (in_array($record['type'] ?? null, ['file_chunk', 'file_end'], true)) {
                if ($backup_version < 3) throw new RuntimeException('Unexpected files in a legacy backup.');
                $filesStarted = true;
                consumePersistentBackupRecord($record, $fileState, $restore_files);
                hash_update($hash, $line);
                continue;
            }
            if ($filesStarted) throw new RuntimeException('Database rows cannot follow backup files.');
            if (($record['type'] ?? null) !== 'row'
                || !isset($record['table'], $record['values'])
                || !is_string($record['table'])
                || !is_array($record['values'])
                || !isset($table_indexes[$record['table']])
            ) {
                throw new RuntimeException('The backup contains an invalid row record.');
            }

            $table_index = $table_indexes[$record['table']];
            if ($table_index < $last_table_index) {
                throw new RuntimeException('The backup rows are not in the required table order.');
            }
            $last_table_index = $table_index;
            $table = $backup_tables[$table_index];
            $column_names = databaseBackupExportColumnNames($table, $backup_version);
            $values = databaseBackupDecodedValues($record['values'], count($column_names));

            if ($record['table'] === 'stored_files') {
                $metadata = persistentBackupMetadata(array_combine($column_names, $values));
                $key = $metadata['storage_key'];
                if (isset($fileState['expected'][$key])) throw new RuntimeException('Duplicate file metadata in backup.');
                $fileState['expected'][$key] = $metadata;
                $registeredFiles[$key] = true;
            }
            $referenceColumns = match ($record['table']) {
                'users' => ['profile_picture_key', 'profile_picture_thumbnail_key'],
                'contacts' => ['contact_photo_key', 'contact_photo_thumbnail_key'],
                'speakers' => ['photo_key', 'photo_thumbnail_key'],
                'presentation_notes' => ['storage_key'],
                default => [],
            };
            foreach ($referenceColumns as $column) {
                $position = array_search($column, $column_names, true);
                if ($position !== false && $values[$position] !== null) $fileReferences[$values[$position]] = true;
            }
            $actual_counts[$record['table']]++;
            if ($actual_counts[$record['table']] > $expected_counts[$record['table']]) {
                throw new RuntimeException('The backup contains more rows than its header declares.');
            }
            $total_rows++;
            hash_update($hash, $line);

            unset($line, $record);
            if (is_callable($row_consumer)) {
                $row_consumer($table, $column_names, $values);
            }
            unset($values);
        }

        if (!is_array($footer)
            || !isset($footer['row_count'], $footer['sha256'])
            || !is_int($footer['row_count'])
            || !is_string($footer['sha256'])
            || preg_match('/\A[0-9a-f]{64}\z/', $footer['sha256']) !== 1
        ) {
            throw new RuntimeException('The backup is incomplete.');
        }
        if (array_diff_key($fileReferences, $registeredFiles) !== []) {
            throw new RuntimeException('The backup contains dangling persistent file references.');
        }
        if ($fileState['expected'] !== [] || $fileState['key'] !== null
            || ($footer['file_count'] ?? 0) !== $fileState['count']) {
            throw new RuntimeException('The backup is missing persistent files.');
        }
        if ($footer['row_count'] !== $total_rows || $actual_counts !== $expected_counts) {
            throw new RuntimeException('The backup row counts do not match its header.');
        }
        if (!hash_equals(hash_final($hash), $footer['sha256'])) {
            throw new RuntimeException('The backup integrity check failed.');
        }

        while (($trailing_line = fgets($handle)) !== false) {
            if (trim($trailing_line) !== '') {
                throw new RuntimeException('The backup contains unexpected trailing data.');
            }
        }

        fclose($handle);
        return [
            'header' => $header,
            'tables' => $backup_tables,
            'row_count' => $total_rows,
            'table_count' => count($backup_tables),
            'size' => $bytes_read,
            'file_count' => $fileState['count'],
        ];
    } catch (Throwable $exception) {
        cleanupPersistentBackupState($fileState);
        fclose($handle);
        throw $exception;
    }
}

function databaseBackupBindValues(mysqli_stmt $stmt, array $values) {
    $parameters = [str_repeat('s', count($values))];
    foreach ($values as $value) {
        $parameters[] = $value;
    }
    $references = [];
    foreach ($parameters as $index => &$parameter) {
        $references[$index] = &$parameter;
    }
    unset($parameter);

    return call_user_func_array([$stmt, 'bind_param'], $references);
}

function restoreDatabaseBackup(
    mysqli $conn,
    $path,
    array $current_schema,
    array $actor,
    $maximum_bytes = null
) {
    $maximum_bytes = $maximum_bytes ?: databaseBackupMaximumBytes();
    lockPersistentFiles();
    // Validate the entire archive first, then install immutable files before
    // changing any database rows. Existing files are never removed or replaced;
    // a failed restore leaves the original database and its files usable.
    inspectDatabaseBackup($path, $current_schema, $maximum_bytes);
    inspectDatabaseBackup($path, $current_schema, $maximum_bytes, null, true);
    // This generation cannot be rewound by restoring database rows or registered files.
    // Publish it before mutation; even a rolled-back restore keeps sessions revoked and mail held.
    prepareAccountRestoreSecurity();
    $prepared_inserts = [];
    $foreign_keys_disabled = false;
    $transaction_started = false;
    $audit_ready = false;

    $prepare_audit_restore = static function () use ($conn, &$audit_ready) {
        if ($audit_ready) {
            return;
        }

        if (!$conn->query('UPDATE users SET auth_version = auth_version + 1')) {
            throw new RuntimeException('Unable to invalidate existing sessions after the restore.');
        }
        if (!$conn->query('DELETE FROM `security_audit_log`')) {
            throw new RuntimeException('Unable to prepare the restored audit log.');
        }
        $audit_ready = true;
    };

    try {
        if (!$conn->query('SET FOREIGN_KEY_CHECKS = 0')) {
            throw new RuntimeException('Unable to prepare the database restore.');
        }
        $foreign_keys_disabled = true;
        if (!$conn->begin_transaction()) {
            throw new RuntimeException('Unable to start the database restore.');
        }
        $transaction_started = true;

        foreach ($current_schema as $table) {
            $table_identifier = databaseBackupIdentifier($table['name']);
            if (!$conn->query("DELETE FROM {$table_identifier}")) {
                throw new RuntimeException('Unable to clear a database table during restore.');
            }
        }

        // Source deletion retains mail receipts via a trigger. Drain those
        // generated receipts after all clears, before restoring the snapshot's
        // own receipts. Normal application purges still retain their history.
        if (in_array('inbound_email_import_receipts', array_column($current_schema, 'name'), true)
            && !$conn->query('DELETE FROM inbound_email_import_receipts')
        ) {
            throw new RuntimeException('Unable to prepare mail receipts for restore.');
        }

        $insertRow = static function (string $table_name, array $column_names, array $values) use (
            $conn,
            &$prepared_inserts,
            $prepare_audit_restore
        ) {
            if ($table_name === 'security_audit_log') {
                $prepare_audit_restore();
            }

            if (!isset($prepared_inserts[$table_name])) {
                $table_identifier = databaseBackupIdentifier($table_name);
                $column_sql = implode(', ', array_map('databaseBackupIdentifier', $column_names));
                $placeholders = implode(', ', array_fill(0, count($column_names), '?'));
                $stmt = $conn->prepare(
                    "INSERT INTO {$table_identifier} ({$column_sql}) VALUES ({$placeholders})"
                );
                if (!$stmt) {
                    throw new RuntimeException('Unable to prepare a database table for restore.');
                }
                $prepared_inserts[$table_name] = $stmt;
            }

            $stmt = $prepared_inserts[$table_name];
            if (!databaseBackupBindValues($stmt, $values) || !$stmt->execute()) {
                throw new RuntimeException('A database row could not be restored.');
            }
            // mysqli retains bound references; release large BLOB parameters before decoding the next row.
            databaseBackupBindValues($stmt, array_fill(0, count($values), null));
        };

        // A short-link insert or delete can enqueue a purge or reset an existing
        // job. Replay the snapshot's queue last, including an empty queue, within
        // this transaction. Leave triggers enabled for normal writers throughout.
        $purges = null;
        $purgeColumns = [];
        try {
            $inspection = inspectDatabaseBackup(
                $path, $current_schema, $maximum_bytes,
                static function (array $table, array $columns, array $values) use ($insertRow, &$purges, &$purgeColumns) {
                    if ($table['name'] === 'notes_cache_purge_queue') {
                        if ($purges === null) {
                            $purges = fopen('php://temp', 'w+b');
                            if (!$purges) throw new RuntimeException('Unable to stage notes cache jobs.');
                            $purgeColumns = $columns;
                        }
                        databaseBackupWriteBytes($purges, databaseBackupJson($values) . "\n");
                        return;
                    }
                    $insertRow($table['name'], $columns, $values);
                }
            );
            if (in_array('notes_cache_purge_queue', array_column($current_schema, 'name'), true)
                && !$conn->query('DELETE FROM notes_cache_purge_queue')) {
                throw new RuntimeException('Unable to clear generated notes cache jobs.');
            }
            if (is_resource($purges)) {
                if (!rewind($purges)) throw new RuntimeException('Unable to read staged notes cache jobs.');
                while (($line = fgets($purges)) !== false) {
                    $insertRow('notes_cache_purge_queue', $purgeColumns, json_decode($line, true, 512, JSON_THROW_ON_ERROR));
                }
            }
        } finally {
            if (is_resource($purges)) fclose($purges);
        }

        $prepare_audit_restore();
        foreach ($prepared_inserts as $stmt) {
            $stmt->close();
        }
        $prepared_inserts = [];

        foreach ($inspection['tables'] as $table) {
            $table_identifier = databaseBackupIdentifier($table['name']);
            $count_result = $conn->query("SELECT COUNT(*) AS row_count FROM {$table_identifier}");
            if (!$count_result
                || (int) $count_result->fetch_assoc()['row_count'] !== (int) $table['row_count']
            ) {
                throw new RuntimeException('A restored database table failed verification.');
            }
        }

        $tableNames = array_column($current_schema, 'name');
        revokeRestoredAccountCredentials($conn, $tableNames);
        quarantineRestoredOutboundMail($conn, $tableNames);

        $actor_id = (int) ($actor['id'] ?? 0);
        $actor_username = substr((string) ($actor['username'] ?? ''), 0, 50);
        $restored_actor_id = null;
        if ($actor_id > 0 && $actor_username !== '') {
            $actor_stmt = $conn->prepare('SELECT id FROM users WHERE id = ? AND username = ?');
            $actor_stmt->bind_param('is', $actor_id, $actor_username);
            $actor_stmt->execute();
            if ($actor_stmt->get_result()->num_rows === 1) {
                $restored_actor_id = $actor_id;
            }
            $actor_stmt->close();
        }

        $audit_recorded = recordAuditEvent($conn, [
            'event_category' => 'security',
            'event_type' => 'database_restored',
            'actor_user_id' => $restored_actor_id,
            'actor_username' => $actor_username !== '' ? $actor_username : null,
            'entity_type' => 'database',
            'entity_label' => 'DNR database',
            'details' => sprintf(
                'Restored %d rows across %d tables; sessions/feeds revoked, pending mail quarantined and held',
                $inspection['row_count'],
                $inspection['table_count']
            ),
        ]);
        if (!$audit_recorded) {
            throw new RuntimeException('Unable to record the completed database restore.');
        }

        if (!$conn->commit()) {
            throw new RuntimeException('Unable to commit the database restore.');
        }
        $transaction_started = false;
        $conn->query('SET FOREIGN_KEY_CHECKS = 1');
        $foreign_keys_disabled = false;

        return $inspection;
    } catch (Throwable $exception) {
        foreach ($prepared_inserts as $stmt) {
            $stmt->close();
        }
        if ($transaction_started) {
            $conn->rollback();
        }
        if ($foreign_keys_disabled) {
            $conn->query('SET FOREIGN_KEY_CHECKS = 1');
        }
        throw $exception;
    }
}

/** One validated byte range supports retry/resume without buffering the archive. */
function databaseBackupDownloadRange(int $size, string $range): array {
    if ($range === '') return [0, $size - 1, 200];
    if (!preg_match('/\Abytes=([0-9]*)-([0-9]*)\z/D', $range, $match) || ($match[1] === '' && $match[2] === '')) throw new RuntimeException('Invalid byte range.', 416);
    if (strlen($match[1]) > 18 || strlen($match[2]) > 18) throw new RuntimeException('Invalid byte range.', 416);
    $start = $match[1] === '' ? max(0, $size - (int) $match[2]) : (int) $match[1];
    $end = $match[1] === '' || $match[2] === '' ? $size - 1 : min($size - 1, (int) $match[2]);
    if ($start >= $size || $start > $end) throw new RuntimeException('Invalid byte range.', 416);
    return [$start, $end, 206];
}
