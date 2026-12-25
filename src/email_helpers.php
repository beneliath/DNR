<?php

declare(strict_types=1);
require_once __DIR__ . '/email_delivery_claim_helpers.php';
require_once __DIR__ . '/audience_mail_budget.php';
require_once __DIR__ . '/email_inline_image_helpers.php';

require_once __DIR__ . '/application_runtime.php';
require_once __DIR__ . '/restore_security_helpers.php';
require_once __DIR__ . '/outbound_email_policy.php';

// Proton limits the complete outgoing message, measured in decimal bytes.
const SMTP_MAX_MESSAGE_BYTES = 25_000_000;

function normalizeAccountEmail($email)
{
    $email = strtolower(trim((string) $email));
    if ($email === '' || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new InvalidArgumentException('Enter a valid email address.');
    }
    return $email;
}

function normalizeOptionalAccountEmail(mixed $address): string
{
    if (!is_scalar($address) || trim((string) $address) === '') {
        return '';
    }
    return normalizeAccountEmail($address);
}

function userEmailTokenHash($token)
{
    if (!is_string($token) || preg_match('/\A[A-Za-z0-9_-]{43}\z/', $token) !== 1) {
        return null;
    }
    return hash('sha256', $token, true);
}

function userEmailTokenLifetime($purpose)
{
    return match ((string) $purpose) {
        'invitation' => 7 * 24 * 60 * 60,
        'verification', 'security_notice' => 24 * 60 * 60,
        'recovery' => 60 * 60,
        default => throw new InvalidArgumentException('Invalid email-token purpose.'),
    };
}

/** @return array{token: string, id: int, expires_at: string, queued: bool} */
function issueUserEmailToken(
    mysqli $conn,
    $user_id,
    $purpose,
    $email,
    $created_by = null,
    $lifetime_seconds = null,
    bool $caller_manages_transaction = false
) {
    $user_id = (int) $user_id;
    $created_by = $created_by === null ? null : (int) $created_by;
    $purpose = (string) $purpose;
    $email = normalizeAccountEmail($email);
    $lifetime_seconds = $lifetime_seconds === null
        ? userEmailTokenLifetime($purpose)
        : max(300, (int) $lifetime_seconds);
    if ($user_id < 1) {
        throw new InvalidArgumentException('An email-token owner is required.');
    }

    $transport = accountMailTransport();
    $owns_transaction = !$caller_manages_transaction;
    if ($owns_transaction) {
        $conn->begin_transaction();
    }

    try {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $token_hash = userEmailTokenHash($token);
        if ($token_hash === null) {
            throw new RuntimeException('Unable to create an email token.');
        }
        $expires_at = gmdate('Y-m-d H:i:s', time() + $lifetime_seconds);

        $version_stmt = $conn->prepare(
            'SELECT auth_version, username, email, pending_email FROM users WHERE id = ? FOR UPDATE'
        );
        if (!$version_stmt) {
            throw new RuntimeException('Unable to prepare the email-token owner lookup.');
        }
        $version_stmt->bind_param('i', $user_id);
        $version_stmt->execute();
        $owner = $version_stmt->get_result()->fetch_assoc();
        $version_stmt->close();
        if (!$owner) {
            throw new InvalidArgumentException('The email-token owner is unavailable.');
        }
        if ($purpose === 'verification'
            && $email !== strtolower(trim((string) $owner['email']))
            && $email !== (string) ($owner['pending_email'] ?? '')
        ) {
            throw new InvalidArgumentException('The pending email change is no longer valid.');
        }
        $auth_version = (int) $owner['auth_version'];

        $stmt = $conn->prepare(
            'INSERT INTO user_email_tokens
                (user_id, purpose, email, auth_version, token_hash, expires_at, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        if (!$stmt) {
            throw new RuntimeException('Unable to prepare an email token.');
        }
        $stmt->bind_param(
            'ississi',
            $user_id,
            $purpose,
            $email,
            $auth_version,
            $token_hash,
            $expires_at,
            $created_by
        );
        $stmt->execute();
        $token_id = (int) $conn->insert_id;
        $stmt->close();

        $message = accountTokenEmailMessage(
            $purpose,
            $email,
            (string) $owner['username'],
            $token
        );
        queueAccountEmail(
            $conn,
            $token_id,
            $user_id,
            $purpose,
            $message['recipient'],
            $message['subject'],
            $message['body']
        );
        if ($transport === 'log') {
            deliverAccountEmail($message['recipient'], $message['subject'], $message['body']);
            completeQueuedAccountEmail($conn, $token_id, $user_id, $purpose);
        }

        if ($owns_transaction) {
            $conn->commit();
        }
        return [
            'token' => $token,
            'id' => $token_id,
            'expires_at' => $expires_at,
            'queued' => $transport === 'smtp',
        ];
    } catch (Throwable $exception) {
        if ($owns_transaction) {
            $conn->rollback();
        }
        throw $exception;
    }
}

function findUserEmailToken(mysqli $conn, $purpose, $token, $lock = false)
{
    $token_hash = userEmailTokenHash($token);
    if ($token_hash === null) {
        return null;
    }
    $purpose = (string) $purpose;
    $sql =
        'SELECT token.id AS token_id, token.user_id, token.email AS token_email,
                token.expires_at, token.auth_version AS token_auth_version,
                user.username, user.email, user.pending_email, user.email_verified_at,
                user.password, user.role, user.auth_version, user.must_change_password,
                user.two_factor_enabled, user.account_status
         FROM user_email_tokens token
         INNER JOIN users user ON user.id = token.user_id
         WHERE token.purpose = ? AND token.token_hash = ?
           AND token.consumed_at IS NULL AND token.expires_at > UTC_TIMESTAMP()
           AND token.auth_version = user.auth_version
         LIMIT 1';
    if ($lock) {
        $sql .= ' FOR UPDATE';
    }
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare email-token lookup.');
    }
    $stmt->bind_param('ss', $purpose, $token_hash);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

function consumeUserEmailToken(mysqli $conn, $token_id)
{
    $token_id = (int) $token_id;
    $stmt = $conn->prepare(
        'UPDATE user_email_tokens SET consumed_at = UTC_TIMESTAMP()
         WHERE id = ? AND consumed_at IS NULL AND expires_at > UTC_TIMESTAMP()'
    );
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare email-token consumption.');
    }
    $stmt->bind_param('i', $token_id);
    $stmt->execute();
    $consumed = $stmt->affected_rows === 1;
    $stmt->close();
    return $consumed;
}

/** Use the same cache revision for hosted PNG and SVG mastheads and previews. */
function emailBrandLogoQuery(): array
{
    return ['v' => applicationVersion(), 'rev' => 'ascent-m-1'];
}

/** Use the public hosted artwork, with an override for local email delivery. */
function emailBrandLogoUrl(): string
{
    $url = trim((string) (getenv('DNR_EMAIL_LOGO_URL') ?: ''));
    if ($url === '') {
        return applicationPublicUrl(applicationBrandEmailLogo(), emailBrandLogoQuery());
    }
    if (!filter_var($url, FILTER_VALIDATE_URL)
        || parse_url($url, PHP_URL_SCHEME) !== 'https'
        || parse_url($url, PHP_URL_USER) !== null
        || parse_url($url, PHP_URL_PASS) !== null) {
        throw new RuntimeException('DNR_EMAIL_LOGO_URL must be a public HTTPS image URL.');
    }
    return $url;
}

function applicationPublicUrl($path, array $query = [])
{
    $base_url = rtrim(trim((string) (getenv('DNR_PUBLIC_BASE_URL') ?: '')), '/');
    $scheme = strtolower((string) parse_url($base_url, PHP_URL_SCHEME));
    $requires_https = function_exists('applicationRequiresHttps')
        ? applicationRequiresHttps()
        : filter_var(getenv('DNR_REQUIRE_HTTPS') ?: '0', FILTER_VALIDATE_BOOL);
    if ($base_url === ''
        || !filter_var($base_url, FILTER_VALIDATE_URL)
        || !in_array($scheme, ['http', 'https'], true)
        || parse_url($base_url, PHP_URL_USER) !== null
        || parse_url($base_url, PHP_URL_PASS) !== null
        || parse_url($base_url, PHP_URL_QUERY) !== null
        || parse_url($base_url, PHP_URL_FRAGMENT) !== null
        || ($requires_https && $scheme !== 'https')
    ) {
        throw new RuntimeException('DNR_PUBLIC_BASE_URL must be configured before email links can be sent.');
    }
    $url = $base_url . '/' . ltrim((string) $path, '/');
    return $query === [] ? $url : $url . '?' . http_build_query($query);
}

function accountMailTransport(): string
{
    $transport = strtolower(trim((string) (getenv('DNR_MAIL_TRANSPORT') ?: 'disabled')));
    if (!in_array($transport, ['smtp', 'log'], true)) {
        throw new RuntimeException('Email delivery is disabled. Configure DNR_MAIL_TRANSPORT=smtp.');
    }
    return $transport;
}

/** @return array{recipient: string, subject: string, body: string} */
function accountTokenEmailMessage(string $purpose, string $email, string $username, string $token): array
{
    $email = normalizeAccountEmail($email);
    $brandName = applicationBrandName();
    if ($purpose === 'invitation') {
        return [
            'recipient' => $email,
            'subject' => 'Your ' . $brandName . ' account invitation',
            'body' => "You have been invited to {$brandName} as {$username}.\n\n"
                . "Accept the invitation and choose your password:\n"
                . applicationPublicUrl('accept_invitation.php', ['token' => $token]) . "\n\n"
                . 'This single-use link expires in seven days.',
        ];
    }
    if ($purpose === 'verification') {
        return [
            'recipient' => $email,
            'subject' => 'Verify your ' . $brandName . ' email address',
            'body' => "Hello {$username},\n\nVerify this email address for your {$brandName} account:\n"
                . applicationPublicUrl('verify_email.php', ['token' => $token]) . "\n\n"
                . 'This single-use link expires in 24 hours.',
        ];
    }
    if ($purpose === 'security_notice') {
        return [
            'recipient' => $email,
            'subject' => $brandName . ' recovery email change requested',
            'body' => "Hello {$username},\n\nA change to your {$brandName} recovery email was requested. "
                . "This address remains in use until the new address is verified.\n\n"
                . "If you did not request this, contact your administrator and reset your password.\n",
        ];
    }
    if ($purpose === 'recovery') {
        return [
            'recipient' => $email,
            'subject' => 'Reset your ' . $brandName . ' password',
            'body' => "Hello {$username},\n\nUse this link to choose a new {$brandName} password:\n"
                . applicationPublicUrl('recover_password.php', ['token' => $token]) . "\n\n"
                . 'This single-use link expires in one hour. If you did not request it, ignore this email.',
        ];
    }
    throw new InvalidArgumentException('Invalid email-token purpose.');
}

function queueAccountEmail(
    mysqli $conn,
    int $tokenId,
    int $userId,
    string $purpose,
    string $recipient,
    string $subject,
    string $body
): void {
    $json = json_encode([
        'recipient' => normalizeAccountEmail($recipient),
        'subject' => $subject,
        'body' => $body,
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    $ciphertext = \Dnr\Security\ApplicationKey::seal($json);
    $stmt = $conn->prepare(
        'INSERT INTO email_outbox
            (token_id, user_id, purpose, payload_ciphertext)
         VALUES (?, ?, ?, ?)'
    );
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare durable email delivery.');
    }
    $stmt->bind_param('iiss', $tokenId, $userId, $purpose, $ciphertext);
    $stmt->execute();
    $stmt->close();
}

function completeQueuedAccountEmail(
    mysqli $conn,
    int $tokenId,
    int $userId,
    string $purpose,
    ?string $claimToken = null
): void {
    $complete = $conn->prepare(
        "UPDATE email_outbox
         SET status = 'sent', sent_at = UTC_TIMESTAMP(), processing_started_at = NULL,
             payload_ciphertext = NULL, last_error = NULL
         WHERE token_id = ? AND claim_token <=> ? AND status IN ('pending', 'processing', 'retry')"
    );
    if (!$complete) {
        throw new RuntimeException('Unable to prepare email completion.');
    }
    $complete->bind_param('is', $tokenId, $claimToken);
    $complete->execute();
    if ($complete->affected_rows !== 1) {
        $complete->close();
        throw new RuntimeException('The queued email can no longer be completed.');
    }
    $complete->close();

    if ($purpose === 'security_notice') return;

    $invalidate = $conn->prepare(
        'UPDATE user_email_tokens
         SET consumed_at = UTC_TIMESTAMP()
         WHERE user_id = ? AND purpose = ? AND id < ? AND consumed_at IS NULL'
    );
    if (!$invalidate) {
        throw new RuntimeException('Unable to prepare superseded email-token invalidation.');
    }
    $invalidate->bind_param('isi', $userId, $purpose, $tokenId);
    $invalidate->execute();
    $invalidate->close();
}

function maintainQueuedAccountEmail(mysqli $conn, int $leaseSeconds = 600): void
{
    $leaseSeconds = max(60, min(3600, $leaseSeconds));
    expireUncertainEmailDeliveries($conn, 'email_outbox', $leaseSeconds);
    // A worker can die after incrementing its final attempt but before recording
    // a result. Expired final leases must enter a terminal, purgeable state.
    $conn->query("UPDATE email_outbox
        SET status = 'failed', payload_ciphertext = NULL, processing_started_at = NULL,
            last_error = 'Delivery attempts exhausted after the processing lease expired.'
        WHERE status = 'processing' AND attempts >= 8
          AND processing_started_at <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL {$leaseSeconds} SECOND)");
    $discard = $conn->query(
        "UPDATE email_outbox outbox
         INNER JOIN user_email_tokens token ON token.id = outbox.token_id
         INNER JOIN users user ON user.id = token.user_id
         SET outbox.status = 'failed', outbox.payload_ciphertext = NULL,
             outbox.processing_started_at = NULL,
             outbox.last_error = 'Queued account link is no longer valid.'
         WHERE outbox.attempts < 8
           AND outbox.payload_ciphertext IS NOT NULL
           AND (
                (outbox.status IN ('pending', 'retry')
                    AND outbox.next_attempt_at <= UTC_TIMESTAMP())
                OR (outbox.status = 'processing'
                    AND outbox.processing_started_at <= DATE_SUB(
                        UTC_TIMESTAMP(), INTERVAL {$leaseSeconds} SECOND
                    ))
           )
           AND (
                token.user_id <> outbox.user_id
                OR token.purpose <> outbox.purpose
                OR token.consumed_at IS NOT NULL
                OR token.expires_at <= UTC_TIMESTAMP()
                OR (outbox.purpose <> 'security_notice' AND token.auth_version <> user.auth_version)
                OR (outbox.purpose = 'invitation' AND user.account_status <> 'invited')
                OR (outbox.purpose IN ('verification', 'recovery')
                    AND user.account_status <> 'active')
           )"
    );
    if ($discard === false) {
        throw new RuntimeException('Unable to discard invalid queued account email.');
    }
}

/**
 * @return array{claim_token: string, smtp_message_id: string, id: int, token_id: int, user_id: int, purpose: string,
 *   payload_ciphertext: string, expires_at: string}|null
 */
function claimQueuedAccountEmail(
    mysqli $conn,
    int $leaseSeconds = 600,
    bool $performMaintenance = true
): ?array {
    $leaseSeconds = max(60, min(3600, $leaseSeconds));
    if ($performMaintenance) {
        maintainQueuedAccountEmail($conn, $leaseSeconds);
    }
    $conn->begin_transaction();
    try {
        $result = $conn->query(
            "SELECT outbox.id, outbox.token_id, outbox.user_id, outbox.purpose,
                    outbox.payload_ciphertext, token.expires_at
             FROM email_outbox outbox
             INNER JOIN user_email_tokens token ON token.id = outbox.token_id
             INNER JOIN users user ON user.id = token.user_id
             WHERE outbox.attempts < 8
               AND outbox.payload_ciphertext IS NOT NULL
               AND token.user_id = outbox.user_id
               AND token.purpose = outbox.purpose
               AND token.consumed_at IS NULL
               AND token.expires_at > UTC_TIMESTAMP()
               AND (outbox.purpose = 'security_notice' OR token.auth_version = user.auth_version)
               AND (
                    outbox.purpose = 'security_notice'
                    OR (outbox.purpose = 'invitation' AND user.account_status = 'invited')
                    OR (outbox.purpose IN ('verification', 'recovery')
                        AND user.account_status = 'active')
               )
               AND (
                    (outbox.status IN ('pending', 'retry')
                        AND outbox.next_attempt_at <= UTC_TIMESTAMP())
                    OR (outbox.status = 'processing' AND outbox.delivery_started_at IS NULL
                        AND outbox.processing_started_at <= DATE_SUB(
                            UTC_TIMESTAMP(), INTERVAL {$leaseSeconds} SECOND
                        ))
             )
             ORDER BY outbox.next_attempt_at, outbox.id
             LIMIT 1 FOR UPDATE OF outbox SKIP LOCKED"
        );
        $row = $result ? $result->fetch_assoc() : null;
        if (!$row) {
            $conn->commit();
            return null;
        }
        $id = (int) $row['id'];
        $claim = $conn->prepare(
            "UPDATE email_outbox
             SET status = 'processing', attempts = attempts + 1,
                 processing_started_at = UTC_TIMESTAMP(), last_error = NULL
             WHERE id = ?"
        );
        $claim->bind_param('i', $id);
        $claim->execute();
        $claim->close();
        $deliveryClaim = stampEmailDeliveryClaim($conn, 'email_outbox', $id);
        $conn->commit();
        return [
            ...$deliveryClaim,
            'id' => $id,
            'token_id' => (int) $row['token_id'],
            'user_id' => (int) $row['user_id'],
            'purpose' => (string) $row['purpose'],
            'payload_ciphertext' => (string) $row['payload_ciphertext'],
            'expires_at' => (string) $row['expires_at'],
        ];
    } catch (Throwable $exception) {
        $conn->rollback();
        throw $exception;
    }
}

/** @return array{recipient: string, subject: string, body: string} */
function decryptQueuedAccountEmail(string $ciphertext): array
{
    $decoded = json_decode(
        \Dnr\Security\ApplicationKey::open($ciphertext),
        true,
        4,
        JSON_THROW_ON_ERROR
    );
    if (!is_array($decoded)
        || !is_string($decoded['recipient'] ?? null)
        || !is_string($decoded['subject'] ?? null)
        || !is_string($decoded['body'] ?? null)
    ) {
        throw new RuntimeException('The queued email payload is invalid.');
    }
    return [
        'recipient' => normalizeAccountEmail($decoded['recipient']),
        'subject' => $decoded['subject'],
        'body' => $decoded['body'],
    ];
}

function failQueuedAccountEmail(
    mysqli $conn,
    int $outboxId,
    int $tokenId,
    Throwable $exception,
    bool $permanent = false,
    ?string $claimToken = null
): void {
    if (audienceDeferOperationalMail($conn, 'email_outbox', $outboxId, $claimToken, $exception)) return;
    if ($exception instanceof SmtpUncertainDeliveryException) {
        markEmailDeliveryUncertain($conn, 'email_outbox', $outboxId, $claimToken);
        return;
    }
    $error = mb_substr($exception->getMessage(), 0, 255, 'UTF-8');
    $stmt = $conn->prepare(
        "UPDATE email_outbox
         SET status = IF(? OR attempts >= 8, 'failed', 'retry'),
             processing_started_at = NULL, delivery_started_at = NULL, last_error = ?,
             payload_ciphertext = IF(? OR attempts >= 8, NULL, payload_ciphertext),
             next_attempt_at = TIMESTAMPADD(
                 MINUTE, LEAST(1440, CAST(POW(2, attempts) AS UNSIGNED)), UTC_TIMESTAMP()
             )
         WHERE id = ? AND claim_token <=> ? AND token_id = ? AND status = 'processing'"
    );
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare queued email failure handling.');
    }
    $permanentFlag = $permanent ? 1 : 0;
    $stmt->bind_param('isiisi', $permanentFlag, $error, $permanentFlag, $outboxId, $claimToken, $tokenId);
    $stmt->execute();
    $stmt->close();
}

function mailConfigurationSecret($name)
{
    if (function_exists('configurationSecret')) {
        return configurationSecret($name);
    }
    $file = trim((string) (getenv($name . '_FILE') ?: ''));
    if ($file !== '') {
        $value = @file_get_contents($file);
        return $value === false ? '' : trim($value);
    }
    return trim((string) (getenv($name) ?: ''));
}

final class SmtpResponseException extends RuntimeException
{
    public function __construct(private readonly int $statusCode, private readonly ?string $providerRetryAt = null,
        private readonly ?string $transportFailure = null)
    {
        parent::__construct(
            'SMTP server rejected a mail-delivery step with status ' . $statusCode . '.',
            $statusCode
        );
    }

    public function providerRetryAt(): ?string { return $this->providerRetryAt; }
    public function transportFailure(): ?string { return $this->transportFailure; }

    public function statusCode(): int
    {
        return $this->statusCode;
    }
}

final class SmtpPreDataException extends RuntimeException
{
}

function smtpReadResponse($stream, array $accepted_codes, ?int $timeoutSeconds = null, ?callable $progress = null)
{
    $response = '';
    $line = '';
    $deadline = $timeoutSeconds === null ? null : hrtime(true) + $timeoutSeconds * 1_000_000_000;
    try {
        while (true) {
            if ($deadline !== null) {
                $remainingNs = $deadline - hrtime(true);
                if ($remainingNs <= 0) throw new SmtpResponseException(0, null, 'timeout');
                // A fixed overall deadline prevents partial replies from extending the wait.
                // Poll in whole milliseconds so the last fraction cannot become a
                // zero-time read. Keep the worker's claim renewal interval at one second.
                $sliceMs = min(1000, (int) ceil($remainingNs / 1_000_000));
                stream_set_timeout($stream, intdiv($sliceMs, 1000), ($sliceMs % 1000) * 1000);
                if ($progress !== null) $progress();
            }
            $part = fgets($stream, 4096);
            if ($part === false) {
                $metadata = stream_get_meta_data($stream);
                if (!empty($metadata['timed_out'])) {
                    if ($deadline !== null) continue;
                    throw new SmtpResponseException(0, null, 'timeout');
                }
                throw new SmtpResponseException(0, null, feof($stream) ? 'disconnect' : 'read_error');
            }
            $response .= $part;
            $line .= $part;
            if (strlen($response) > 65536) throw new SmtpResponseException(0, null, 'invalid_response');
            if (!str_ends_with($line, "\n")) continue;
            if (strlen($line) >= 4 && $line[3] === ' ') break;
            $line = '';
        }
    } finally {
        if ($deadline !== null && is_resource($stream)) stream_set_timeout($stream, 10);
    }
    $code = (int) substr($response, 0, 3);
    if (!in_array($code, $accepted_codes, true)) {
        $retryAt = null;
        if (preg_match('/(?:hourly|daily).{0,40}(?:limit|quota)|sending.{0,30}(?:limit|quota)|rate.?limit|too many (?:messages|emails|recipients)|temporarily.{0,30}bann/i', $response)) {
            $delay = preg_match('/spam|bann/i', $response) ? 172800 : (preg_match('/daily|day/i', $response) ? 86400 : 3600);
            $retryAt = gmdate('Y-m-d H:i:s', time() + $delay);
        }
        throw new SmtpResponseException($code, $retryAt);
    }
    return $response;
}

function smtpCommand($stream, $command, array $accepted_codes)
{
    if (fwrite($stream, (string) $command . "\r\n") === false) {
        throw new RuntimeException('Unable to write to the SMTP server.');
    }
    return smtpReadResponse($stream, $accepted_codes);
}

function smtpNormalizeLineEndings($value)
{
    $value = str_replace(["\r\n", "\r"], "\n", (string) $value);
    return str_replace("\n", "\r\n", $value);
}

/** @return array{to: list<string>, cc: list<string>}|null */
function smtpNormalizeVisibleRecipients(mixed $recipients): ?array
{
    if ($recipients === null) {
        return null;
    }
    if (!is_array($recipients) || array_diff(array_keys($recipients), ['to', 'cc']) !== []
        || !is_array($recipients['to'] ?? null) || !is_array($recipients['cc'] ?? null)
        || count($recipients['to']) + count($recipients['cc']) > 25) {
        throw new InvalidArgumentException('The visible email recipients are invalid.');
    }
    $normalized = ['to' => [], 'cc' => []];
    foreach ($normalized as $type => $_addresses) {
        foreach ($recipients[$type] as $address) {
            if (!is_string($address)) {
                throw new InvalidArgumentException('The visible email recipients are invalid.');
            }
            $normalized[$type][] = normalizeAccountEmail($address);
        }
        $normalized[$type] = array_values(array_unique($normalized[$type]));
    }
    return $normalized;
}

/** @return list<string> */
function smtpRecipientHeaders(string $recipient, ?array $visibleRecipients = null): array
{
    $visibleRecipients = smtpNormalizeVisibleRecipients($visibleRecipients);
    if ($visibleRecipients === null) {
        return ['To: <' . normalizeAccountEmail($recipient) . '>'];
    }
    $headers = [];
    foreach (['to' => 'To', 'cc' => 'Cc'] as $type => $label) {
        $addresses = $visibleRecipients[$type];
        if ($addresses !== []) {
            $headers[] = $label . ': ' . implode(",\n ", array_map(
                static fn(string $address): string => '<' . $address . '>', $addresses
            ));
        } elseif ($type === 'to') {
            $headers[] = 'To: undisclosed-recipients:;';
        }
    }
    return $headers;
}

/**
 * @return array{headers: list<string>, body: string}
 */
function smtpMessageContent($plainTextBody, $htmlBody = null, array $attachments = []): array
{
    if ($attachments !== []) {
        $content = smtpMessageContent($plainTextBody, $htmlBody);
        $inline = []; $files = []; $total = 0; $contentIds = [];
        foreach ($attachments as $attachment) {
            $name = $attachment['filename'] ?? '';
            $type = $attachment['content_type'] ?? '';
            $data = $attachment['data'] ?? null;
            $cid = $attachment['content_id'] ?? null;
            if (!is_string($name) || !preg_match('/\A[A-Za-z0-9._-]{1,200}\z/', $name) || !is_string($data)) {
                throw new InvalidArgumentException('Invalid email attachment.');
            }
            if ($cid !== null) {
                if (!is_string($cid) || !preg_match('/\A[A-Za-z0-9._-]+@[A-Za-z0-9.-]+\z/', $cid)
                    || isset($contentIds[$cid]) || !in_array($type, ['image/png', 'image/jpeg'], true)
                    || strlen($data) > 256 * 1024 || !str_contains((string) $htmlBody, 'cid:' . $cid)) {
                    throw new InvalidArgumentException('Invalid inline email image.');
                }
                $contentIds[$cid] = true;
                $inline[] = $attachment;
            } else {
                if (!in_array($type, ['application/zip', 'application/pdf', 'text/csv', 'image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) {
                    throw new InvalidArgumentException('Invalid email attachment type.');
                }
                $total += strlen($data);
                if ($total > SMTP_MAX_MESSAGE_BYTES) throw new InvalidArgumentException('The complete encoded email exceeds 25 MB.');
                $files[] = $attachment;
            }
        }
        $wrap = static function (array $content, array $partsToAdd, string $subtype): array {
            $boundary = '=_dnr_' . $subtype . '_' . bin2hex(random_bytes(18));
            $parts = ['--' . $boundary, ...$content['headers'], '', $content['body']];
            foreach ($partsToAdd as $attachment) {
                $cid = $attachment['content_id'] ?? null;
                array_push($parts, '--' . $boundary,
                    'Content-Type: ' . $attachment['content_type'] . '; name="' . $attachment['filename'] . '"',
                    'Content-Disposition: ' . ($cid === null ? 'attachment' : 'inline') . '; filename="' . $attachment['filename'] . '"');
                if ($cid !== null) $parts[] = 'Content-ID: <' . $cid . '>';
                array_push($parts, 'Content-Transfer-Encoding: base64', '',
                    rtrim(chunk_split(base64_encode($attachment['data']), 76, "\n"), "\r\n"));
            }
            $parts[] = '--' . $boundary . '--';
            return ['headers' => ['Content-Type: multipart/' . $subtype . '; boundary="' . $boundary . '"'
                . ($subtype === 'related' ? '; type="multipart/alternative"' : '')], 'body' => implode("\n", $parts)];
        };
        if ($inline !== []) $content = $wrap($content, $inline, 'related');
        if ($files !== []) $content = $wrap($content, $files, 'mixed');
        return $content;
    }
    if ($htmlBody === null || (string) $htmlBody === '') {
        return [
            'headers' => [
                'Content-Type: text/plain; charset=UTF-8',
                'Content-Transfer-Encoding: 8bit',
            ],
            'body' => (string) $plainTextBody,
        ];
    }

    $boundary = '=_dnr_' . bin2hex(random_bytes(18));
    $encodePart = static function ($value): string {
        $canonical = smtpNormalizeLineEndings((string) $value);
        return rtrim(chunk_split(base64_encode($canonical), 76, "\n"), "\r\n");
    };

    return [
        'headers' => [
            'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
        ],
        'body' => implode("\n", [
            '--' . $boundary,
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
            '',
            $encodePart($plainTextBody),
            '--' . $boundary,
            'Content-Type: text/html; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
            '',
            $encodePart($htmlBody),
            '--' . $boundary . '--',
        ]),
    ];
}

function smtpTlsStreamContext($host)
{
    $host = trim((string) $host);
    $peer_name = trim((string) (getenv('DNR_SMTP_PEER_NAME') ?: $host));
    if (
        $peer_name === ''
        || strlen($peer_name) > 253
        || preg_match('/\A[A-Za-z0-9._:-]+\z/', $peer_name) !== 1
    ) {
        throw new RuntimeException('The configured SMTP TLS peer name is invalid.');
    }

    $ssl_options = [
        'verify_peer' => true,
        'verify_peer_name' => true,
        'allow_self_signed' => false,
        'peer_name' => $peer_name,
    ];
    $ca_file = trim((string) (getenv('DNR_SMTP_CA_FILE') ?: ''));
    if ($ca_file !== '') {
        if (!is_file($ca_file) || !is_readable($ca_file)) {
            throw new RuntimeException('The configured SMTP CA file is unavailable.');
        }
        $ssl_options['cafile'] = $ca_file;
    }

    return stream_context_create(['ssl' => $ssl_options]);
}

/** Format one sender for both the MIME From header and the SES sender field. */
function smtpFromMailbox(string $address, string $name): string
{
    if (preg_match('/[\r\n\x00]/', $address . $name) || !mb_check_encoding($name, 'UTF-8')) {
        throw new InvalidArgumentException('Invalid email sender.');
    }
    if ($name === '') return $address;

    // Each RFC 2047 encoded word must fit in 75 characters, including its wrapper.
    $words = [];
    $offset = 0;
    while ($offset < strlen($name)) {
        $chunk = mb_strcut($name, $offset, 45, 'UTF-8');
        $words[] = '=?UTF-8?B?' . base64_encode($chunk) . '?=';
        $offset += strlen($chunk);
    }
    return implode(' ', $words) . ' <' . $address . '>';
}

/** Build the same complete MIME message for preflight and actual SMTP delivery. */
function smtpMessageData(string $from, string $fromName, string $recipient, string $subject, string $body, string $replyTo = '', ?string $htmlBody = null, ?array $visibleRecipients = null, ?string $messageId = null, array $attachments = [], array $listHeaders = [], ?string $recipientName = null): string
{
    foreach ($listHeaders as $key => $value) {
        if (!in_array($key, ['List-Unsubscribe', 'List-Unsubscribe-Post', 'In-Reply-To', 'References'], true) || !is_string($value) || strlen($value)>998 || preg_match('/[\r\n\x00-\x1f]/', $value)) throw new InvalidArgumentException('Invalid email header.');
        if (in_array($key,['In-Reply-To','References'],true) && !preg_match('/\A<[A-Za-z0-9.!#$%&\x27*+\/=?^_`{|}~@-]{1,500}>(?: <[A-Za-z0-9.!#$%&\x27*+\/=?^_`{|}~@-]{1,500}>){0,19}\z/D',$value)) throw new InvalidArgumentException('Invalid conversation reference.');
    }
    if ($replyTo!=='' && !filter_var($replyTo,FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Invalid Reply-To address.');
    if ($recipientName !== null && preg_match('/[\r\n]/', $recipientName)) throw new InvalidArgumentException('Invalid recipient name.');
    $listLines = []; foreach ($listHeaders as $key => $value) $listLines[] = $key . ': ' . $value;
    $messageId ??= '<' . bin2hex(random_bytes(24)) . '@dnr.invalid>';
    $encoded_subject = '=?UTF-8?B?' . base64_encode((string) $subject) . '?=';
    $fromMailbox = smtpFromMailbox($from, $fromName);
    $replyToHeader = $replyTo !== '' ? 'Reply-To: <' . $replyTo . '>' : '';
    $content = smtpMessageContent($body, $htmlBody, $attachments);
    $message = smtpNormalizeLineEndings(implode("\n", [
        'From: ' . $fromMailbox,
        ...($recipientName !== null && $recipientName !== '' && $visibleRecipients === null ? ['To: =?UTF-8?B?' . base64_encode($recipientName) . '?= <' . normalizeAccountEmail($recipient) . '>'] : smtpRecipientHeaders($recipient, $visibleRecipients)),
        ...$listLines,
        ...($replyToHeader !== '' ? [$replyToHeader] : []),
        'Subject: ' . $encoded_subject,
        'Message-ID: ' . $messageId,
        'MIME-Version: 1.0',
        ...$content['headers'],
        'Date: ' . gmdate(DATE_RFC2822),
        '',
        $content['body'],
    ]));
    if (strlen($message) + 2 > SMTP_MAX_MESSAGE_BYTES) {
        throw new InvalidArgumentException('The complete encoded email exceeds 25 MB. Reduce receipt sizes or split this draft before submitting.');
    }
    return $message;
}

final class SmtpSession
{
    /** @var resource|null */
    private $stream = null;
    private string $from;
    private string $fromName;
    private int $finalAckTimeoutSeconds;

    public function __construct(private readonly ?mysqli $budgetDb = null, private readonly string $budgetLane = 'operational',
        ?int $finalAckTimeoutSeconds = null)
    {
        $configured = $finalAckTimeoutSeconds ?? filter_var(getenv('DNR_SMTP_FINAL_ACK_TIMEOUT_SECONDS') ?: '600', FILTER_VALIDATE_INT);
        if ($configured === false || $configured < 1 || $configured > 900) throw new RuntimeException('SMTP final acknowledgement timeout must be between 1 and 900 seconds.');
        $this->finalAckTimeoutSeconds = $configured;
        requireAccountOutboundMailAllowed();
        $this->from = normalizeAccountEmail(getenv('DNR_MAIL_FROM') ?: '');
        $this->fromName = deploymentConfig()->string('brand.mail_name');
        $host = trim((string) (getenv('DNR_SMTP_HOST') ?: ''));
        $encryption = strtolower(trim((string) (getenv('DNR_SMTP_ENCRYPTION') ?: 'starttls')));
        $port = (int) (getenv('DNR_SMTP_PORT') ?: ($encryption === 'tls' ? 465 : 587));
        if ($host === ''
            || $port < 1
            || $port > 65535
            || !in_array($encryption, ['none', 'starttls', 'tls'], true)
        ) {
            throw new RuntimeException('SMTP delivery is not fully configured.');
        }

        $remote = ($encryption === 'tls' ? 'tls://' : 'tcp://') . $host . ':' . $port;
        $stream = @stream_socket_client(
            $remote,
            $errorNumber,
            $errorMessage,
            10,
            STREAM_CLIENT_CONNECT,
            smtpTlsStreamContext($host)
        );
        if (!is_resource($stream)) {
            throw new RuntimeException('Unable to connect to the configured SMTP server.');
        }
        $this->stream = $stream;
        stream_set_timeout($stream, 10);
        try {
            smtpReadResponse($stream, [220]);
            $hostname = preg_replace('/[^A-Za-z0-9.-]/', '', gethostname() ?: 'localhost');
            smtpCommand($stream, 'EHLO ' . $hostname, [250]);
            if ($encryption === 'starttls') {
                smtpCommand($stream, 'STARTTLS', [220]);
                if (!stream_socket_enable_crypto($stream, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    throw new RuntimeException('Unable to establish SMTP transport encryption.');
                }
                smtpCommand($stream, 'EHLO ' . $hostname, [250]);
            }

            $username = trim((string) (getenv('DNR_SMTP_USERNAME') ?: ''));
            $password = mailConfigurationSecret('DNR_SMTP_PASSWORD');
            if ($username !== '' || $password !== '') {
                if ($username === '' || $password === '') {
                    throw new RuntimeException('Both SMTP username and password are required.');
                }
                if ($encryption === 'none') {
                    throw new RuntimeException('SMTP credentials require TLS encryption.');
                }
                smtpCommand($stream, 'AUTH PLAIN ' . base64_encode("\0{$username}\0{$password}"), [235]);
            }
        } catch (Throwable $exception) {
            $this->disconnect(false);
            if ($exception instanceof SmtpResponseException) $this->deferProviderLimit($exception);
            throw $exception;
        }
    }

    private function deferProviderLimit(SmtpResponseException $exception): void
    {
        if ($exception->providerRetryAt() === null) return;
        if ($this->budgetDb !== null && audienceMailPolicyAvailable($this->budgetDb)) {
            $this->budgetDb->execute_query('UPDATE marketing_delivery_policy SET blocked_until=GREATEST(COALESCE(blocked_until,UTC_TIMESTAMP()),?),block_reason=? WHERE audience_id=1', [$exception->providerRetryAt(), 'The SMTP provider requested a sending pause.']);
        }
        throw new MailBudgetDeferredException($exception->providerRetryAt(), 'The SMTP provider requested a sending pause.');
    }

    public function send($recipient, $subject, $body, $replyTo = '', $htmlBody = null, ?array $visibleRecipients = null, ?string $messageId = null, array $attachments = [], array $listHeaders = [], ?string $fromName = null, ?string $recipientName = null, ?callable $progress = null): bool
    {
        requireAccountOutboundMailAllowed();
        if (!is_resource($this->stream)) {
            throw new RuntimeException('The SMTP session is closed.');
        }
        $recipient = normalizeAccountEmail($recipient);
        $replyTo = requireOutboundEmailRecipients($recipient, $visibleRecipients, $this->budgetDb) ?? trim((string) $replyTo);
        if ($replyTo !== '') {
            $replyTo = normalizeAccountEmail($replyTo);
        }
        $fromName ??= $this->fromName;
        if (preg_match('/[\r\n]/', $fromName . (string) $subject . $replyTo) === 1) {
            throw new InvalidArgumentException('Mail headers contain invalid characters.');
        }

        $messageId ??= '<' . bin2hex(random_bytes(24)) . '@dnr.invalid>';
        if (!preg_match('/\A<[A-Za-z0-9._-]+@[A-Za-z0-9.-]+>\z/', $messageId)) {
            throw new InvalidArgumentException('Invalid SMTP Message-ID.');
        }
        $stream = $this->stream;
        $message = smtpMessageData($this->from, $fromName, $recipient, (string) $subject, (string) $body,
            $replyTo, $htmlBody, $visibleRecipients, $messageId, $attachments, $listHeaders, $recipientName);
        $message = preg_replace('/(?m)^\./', '..', $message) ?? $message;
        if ($this->budgetDb !== null) audienceReserveMail($this->budgetDb, $messageId, $this->budgetLane);
        try {
            smtpCommand($stream, 'MAIL FROM:<' . $this->from . '>', [250]);
            smtpCommand($stream, 'RCPT TO:<' . $recipient . '>', [250, 251]);
            smtpCommand($stream, 'DATA', [354]);
        } catch (SmtpResponseException $exception) {
            $this->disconnect(false);
            $this->deferProviderLimit($exception);
            if (in_array($exception->statusCode(), [0, 421], true)) {
                throw new SmtpPreDataException(
                    $exception->getMessage(),
                    $exception->getCode(),
                    $exception
                );
            }
            if ($exception->statusCode() >= 500 && $exception->statusCode() <= 599) {
                throw new DomainException(
                    $exception->getMessage(),
                    $exception->getCode(),
                    $exception
                );
            }
            throw $exception;
        } catch (Throwable $exception) {
            // No message body has been transferred, so the caller may safely
            // reconnect and replay this envelope once after transport loss.
            $this->disconnect(false);
            throw new SmtpPreDataException(
                $exception->getMessage(),
                (int) $exception->getCode(),
                $exception
            );
        }
        $ackStarted = null;
        $diagnostic = function (string $outcome, ?int $ackStarted, ?int $code = null) use ($messageId): void {
            applicationLog($outcome === 'accepted' ? 'info' : 'warning', 'SMTP final acknowledgement', [
                'smtp_message_id' => $messageId, 'outcome' => $outcome, 'status_code' => $code,
                'acknowledgement_ms' => $ackStarted === null ? null : (int) round((hrtime(true) - $ackStarted) / 1_000_000),
                'timeout_seconds' => $this->finalAckTimeoutSeconds,
            ]);
        };
        try {
            $wire = $message . "\r\n.\r\n";
            for ($offset = 0; $offset < strlen($wire);) {
                $written = @fwrite($stream, substr($wire, $offset, 65536));
                if ($written === false || $written === 0) throw new SmtpUncertainDeliveryException('SMTP connection was lost during DATA.');
                $offset += $written;
            }
            $ackStarted = hrtime(true);
            smtpReadResponse($stream, [250], $this->finalAckTimeoutSeconds, $progress);
            $diagnostic('accepted', $ackStarted, 250);
        } catch (SmtpResponseException $exception) {
            $diagnostic($exception->transportFailure() ?? 'rejected', $ackStarted, $exception->statusCode());
            $this->disconnect(false);
            $this->deferProviderLimit($exception);
            if ($exception->statusCode() >= 500 && $exception->statusCode() <= 599) {
                throw new DomainException(
                    $exception->getMessage(),
                    $exception->getCode(),
                    $exception
                );
            }
            if ($exception->statusCode() === 0) throw new SmtpUncertainDeliveryException('SMTP acceptance could not be confirmed.', 0, $exception);
            throw $exception;
        } catch (Throwable $exception) {
            $diagnostic($ackStarted === null ? 'data_write_failure' : 'progress_failure', $ackStarted);
            // After DATA begins, delivery state can be ambiguous. Discard this
            // connection so no subsequent envelope inherits a partial transaction.
            $this->disconnect(false);
            throw new SmtpUncertainDeliveryException('SMTP delivery could not be confirmed.', 0, $exception);
        }
        return true;
    }

    public function close(): void
    {
        $this->disconnect(true);
    }

    public function __destruct()
    {
        $this->disconnect(true);
    }

    private function disconnect(bool $sendQuit): void
    {
        if (!is_resource($this->stream)) {
            $this->stream = null;
            return;
        }
        $stream = $this->stream;
        $this->stream = null;
        if ($sendQuit) {
            try {
                smtpCommand($stream, 'QUIT', [221]);
            } catch (Throwable $exception) {
                // Closing is best-effort; the message result has already been recorded.
            }
        }
        fclose($stream);
    }
}

function sendSmtpMessage($recipient, $subject, $body, $replyTo = '', $htmlBody = null, ?array $visibleRecipients = null, ?string $messageId = null, array $attachments = [])
{
    $session = new SmtpSession();
    try {
        return $session->send($recipient, $subject, $body, $replyTo, $htmlBody, $visibleRecipients, $messageId, $attachments);
    } finally {
        $session->close();
    }
}

function deliverApplicationEmail($recipient, $subject, $body, $replyTo = '', $htmlBody = null, ?array $visibleRecipients = null, ?string $messageId = null, array $attachments = [])
{
    requireAccountOutboundMailAllowed();
    $visibleRecipients = smtpNormalizeVisibleRecipients($visibleRecipients);
    $transport = accountMailTransport();
    if ($transport === 'log') {
        applicationLog('info', 'Application email accepted by development transport', [
            'recipient' => normalizeAccountEmail($recipient),
            'subject' => (string) $subject,
        ]);
        return true;
    }
    return sendSmtpMessage($recipient, $subject, $body, $replyTo, $htmlBody, $visibleRecipients, $messageId, $attachments);
}

function deliverApplicationEmailWithSession(
    ?SmtpSession &$session,
    $recipient,
    $subject,
    $body,
    $replyTo = '',
    $htmlBody = null,
    ?array $visibleRecipients = null,
    ?string $messageId = null,
    array $attachments = [],
    ?mysqli $budgetDb = null,
    ?callable $progress = null
): bool {
    if (accountMailTransport() === 'log') {
        return deliverApplicationEmail($recipient, $subject, $body, $replyTo, $htmlBody, $visibleRecipients, $messageId, $attachments);
    }
    $reconnected = false;
    while (true) {
        $session ??= new SmtpSession($budgetDb);
        try {
            return $session->send($recipient, $subject, $body, $replyTo, $htmlBody, $visibleRecipients, $messageId, $attachments, progress: $progress);
        } catch (SmtpPreDataException $exception) {
            $session->close();
            $session = null;
            if ($reconnected) {
                throw $exception;
            }
            $reconnected = true;
        } catch (Throwable $exception) {
            $session->close();
            $session = null;
            throw $exception;
        }
    }
}

function deliverAccountEmail($recipient, $subject, $body, $htmlBody = null)
{
    return deliverApplicationEmail($recipient, $subject, $body, '', $htmlBody);
}

function sendInvitationEmail($email, $username, $token)
{
    $url = applicationPublicUrl('accept_invitation.php', ['token' => $token]);
    $brandName = applicationBrandName();
    return deliverAccountEmail(
        $email,
        'Your ' . $brandName . ' account invitation',
        "You have been invited to {$brandName} as {$username}.\n\n"
        . "Accept the invitation and choose your password:\n{$url}\n\n"
        . "This single-use link expires in seven days."
    );
}

function sendVerificationEmail($email, $username, $token)
{
    $url = applicationPublicUrl('verify_email.php', ['token' => $token]);
    $brandName = applicationBrandName();
    return deliverAccountEmail(
        $email,
        'Verify your ' . $brandName . ' email address',
        "Hello {$username},\n\nVerify this email address for your {$brandName} account:\n{$url}\n\n"
        . "This single-use link expires in 24 hours."
    );
}

function sendPasswordRecoveryEmail($email, $username, $token)
{
    $url = applicationPublicUrl('recover_password.php', ['token' => $token]);
    $brandName = applicationBrandName();
    return deliverAccountEmail(
        $email,
        'Reset your ' . $brandName . ' password',
        "Hello {$username},\n\nUse this link to choose a new {$brandName} password:\n{$url}\n\n"
        . "This single-use link expires in one hour. If you did not request it, ignore this email."
    );
}
