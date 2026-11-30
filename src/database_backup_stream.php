<?php

declare(strict_types=1);
require_once __DIR__ . '/database_backup_helpers.php';

/** ENC-3 writer: at most one 64 KiB frame is retained, never a plaintext file. */
final class DatabaseBackupEncryptedStream {
    private $output;
    private ?string $state = null;
    private string $buffer = '';
    private int $plainBytes = 0;
    private int $diskCheckedAt = 0;
    private $hash;

    public function __construct(private string $path, string $key, string $salt, private int $maximum, private $progress = null) {
        databaseBackupCheckDiskSpace(dirname($path));
        $this->output = fopen($path, 'xb');
        if ($this->output === false) throw new RuntimeException('Unable to create the encrypted backup.');
        chmod($path, 0600);
        [$this->state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
        $this->hash = hash_init('sha256');
        databaseBackupWriteBytes($this->output, DNR_DATABASE_BACKUP_ENCRYPTED_MAGIC . $salt . $header);
    }

    public function write(string $bytes): void {
        $length = strlen($bytes);
        if ($length > $this->maximum - $this->plainBytes) throw new DatabaseBackupCapacityException($this->maximum);
        hash_update($this->hash, $bytes);
        $this->plainBytes += $length;
        for ($offset = 0; $offset < $length;) {
            // Keep a full final frame until another byte arrives.
            if (strlen($this->buffer) === DNR_DATABASE_BACKUP_ENCRYPTION_CHUNK_BYTES) $this->frame(false);
            $size = min(DNR_DATABASE_BACKUP_ENCRYPTION_CHUNK_BYTES - strlen($this->buffer), $length - $offset);
            $this->buffer .= substr($bytes, $offset, $size);
            $offset += $size;
        }
        if ($this->plainBytes - $this->diskCheckedAt >= 1048576) {
            databaseBackupCheckDiskSpace(dirname($this->path), 1048576);
            $this->diskCheckedAt = $this->plainBytes;
            if ($this->progress !== null) ($this->progress)($this->plainBytes, ftell($this->output));
        }
    }

    private function frame(bool $final): void {
        $compressed = gzencode($this->buffer, 6);
        if ($compressed === false) throw new RuntimeException('Unable to compress the database backup.');
        $cipher = sodium_crypto_secretstream_xchacha20poly1305_push($this->state, $compressed,
            DNR_DATABASE_BACKUP_ENCRYPTED_MAGIC, $final ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL
                : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE);
        databaseBackupWriteBytes($this->output, pack('N', strlen($cipher)) . $cipher);
        $this->buffer = '';
    }

    public function finish(): array {
        if ($this->plainBytes === 0) throw new RuntimeException('The backup is empty.');
        $this->frame(true);
        if (!fflush($this->output) || !fsync($this->output)) throw new RuntimeException('Unable to persist the encrypted backup.');
        $size = ftell($this->output);
        fclose($this->output);
        $this->output = null;
        sodium_memzero($this->state);
        return ['size' => $size, 'plaintext_size' => $this->plainBytes, 'plaintext_sha256' => hash_final($this->hash)];
    }

    public function __destruct() {
        if (is_resource($this->output)) fclose($this->output);
        if (is_string($this->state)) sodium_memzero($this->state);
    }
}
