<?php

declare(strict_types=1);
require_once __DIR__ . '/database_backup_helpers.php';

/** The web pool passes an authenticated session capability, never database credentials. */
function requestDatabaseBackupJob(array $request, bool $download = false): array {
    if (accountsEnabled()) $request['account_key'] = currentAccountKey();
    $curl = curl_init((string) (getenv('DNR_BACKUP_SERVICE_URL') ?: 'http://backup/export.php'));
    $body = ''; $headers = []; $status = 0; $sent = false;
    curl_setopt_array($curl, [CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Expect:'],
        CURLOPT_POSTFIELDS => json_encode($request, JSON_THROW_ON_ERROR),
        CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => $download ? 0 : 30,
        CURLOPT_LOW_SPEED_LIMIT => 1, CURLOPT_LOW_SPEED_TIME => 120,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_PROXY => '',
        CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$status, &$headers): int {
            if (preg_match('/\AHTTP\/\S+ (\d{3})/', $line, $match)) { $status = (int) $match[1]; $headers = []; }
            elseif (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $headers[strtolower(trim($name))] = trim($value);
            }
            return strlen($line);
        },
        CURLOPT_WRITEFUNCTION => static function ($handle, string $data) use ($download, &$body, &$headers, &$status, &$sent): int {
            if ($download && in_array($status, [200, 206], true)) {
                if (!$sent) { databaseBackupForwardDownloadHeaders($status, $headers); $sent = true; }
                echo $data; flush();
                return connection_aborted() ? 0 : strlen($data);
            }
            if (strlen($body) + strlen($data) > 16384) return 0;
            $body .= $data;
            return strlen($data);
        },
    ]);
    $ok = curl_exec($curl);
    if ($ok === false) throw new RuntimeException('The backup service did not respond. Check progress before starting another backup.', 503);
    if (!in_array($status, [200, 206], true)) {
        $error = json_decode($body, true);
        throw new RuntimeException(is_string($error['error'] ?? null) ? $error['error'] : 'The backup request failed.', $status ?: 503);
    }
    if ($download) {
        if (!$sent) databaseBackupForwardDownloadHeaders($status, $headers);
        return [];
    }
    $result = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
    if (!is_array($result) || !in_array($result['status'] ?? '', ['queued', 'running', 'verifying', 'ready', 'failed'], true)) {
        throw new RuntimeException('The backup service returned an invalid status.');
    }
    return $result;
}

function databaseBackupForwardDownloadHeaders(int $status, array $headers): void {
    if (($headers['content-type'] ?? '') !== 'application/octet-stream'
        || !preg_match('/\Aattachment; filename="dnr-database-[0-9]{8}-[0-9]{6}Z-[a-f0-9]{8}\.dnrbackup"\z/D', $headers['content-disposition'] ?? '')
        || !ctype_digit($headers['content-length'] ?? '')) throw new RuntimeException('The exporter returned an invalid download.');
    http_response_code($status);
    foreach (['content-type', 'content-disposition', 'content-length', 'content-range', 'accept-ranges', 'etag'] as $name) {
        if (isset($headers[$name])) header($name . ': ' . $headers[$name]);
    }
}
