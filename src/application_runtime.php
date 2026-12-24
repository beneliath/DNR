<?php

declare(strict_types=1);

foreach ([dirname(__DIR__) . '/vendor/autoload.php', '/opt/dnr/vendor/autoload.php'] as $autoload) {
    if (is_file($autoload)) {
        require_once $autoload;
        break;
    }
}

spl_autoload_register(static function (string $class): void {
    $prefix = 'Dnr\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relative = substr($class, strlen($prefix));
    $path = __DIR__ . '/app/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($path)) {
        require_once $path;
    }
});

function applicationTimezoneName(): string
{
    return deploymentConfig()->string('defaults.timezone');
}

function deploymentConfig(): \Dnr\Config\DeploymentConfig
{
    static $configuration = null;
    if (!$configuration instanceof \Dnr\Config\DeploymentConfig) {
        $configuration = \Dnr\Config\DeploymentConfig::load();
    }
    // Bootstrap can request branding before the connection exists. Apply the
    // private Account overrides only after the connection has been established.
    if (function_exists('accountsEnabled') && accountsEnabled() && ($GLOBALS['conn'] ?? null) instanceof mysqli) {
        static $accountConfiguration = null;
        static $accountVersion = null;
        $profile = currentAccountProfile();
        if ($accountVersion !== $profile['version']) {
            $accountConfiguration = $configuration->withAccountOverrides($profile['settings']);
            $accountVersion = $profile['version'];
        }
        return $accountConfiguration;
    }
    return $configuration;
}

function applicationBrandName(): string
{
    return deploymentConfig()->string('brand.display_name');
}

function applicationBrandNativeName(): string
{
    return deploymentConfig()->string('brand.native_name');
}

function applicationBrandLabel(): string
{
    return trim(applicationBrandName() . ' ' . applicationBrandNativeName());
}

function applicationPageTitle(string $section = ''): string
{
    $section = trim($section);
    return $section === '' ? applicationBrandName() : $section . ' - ' . applicationBrandName();
}

function applicationBrandLogo(string $theme = 'light'): string
{
    return deploymentConfig()->string($theme === 'dark' ? 'brand.logo_dark' : 'brand.logo_light');
}

function applicationBrandEmailLogo(): string
{
    return deploymentConfig()->string('brand.logo_email');
}

function applicationCalendarName(): string
{
    return deploymentConfig()->string('brand.calendar_name');
}

function applicationWorkflowSetting(string $name): int
{
    return deploymentConfig()->integer('workflow.' . $name);
}

function applicationDefaultSpeaker(): string
{
    return deploymentConfig()->string('defaults.speaker');
}

function applicationDefaultCountry(): string
{
    return deploymentConfig()->string('defaults.country');
}

function applicationDefaultPhoneCountryCode(): string
{
    return deploymentConfig()->string('defaults.phone_country_code');
}

function applicationGeneralWorkLabel(): string
{
    return 'General ' . applicationBrandName() . ' work';
}

function applicationInboundMarkerTag(int $engagementId, string $prefix): string
{
    if ($engagementId < 1) {
        throw new InvalidArgumentException('The Engagement routing marker requires a valid ID.');
    }
    $normalizedPrefix = strtolower(trim($prefix));
    if ($normalizedPrefix === '') {
        throw new InvalidArgumentException('The Engagement routing marker requires a prefix.');
    }
    $digest = hash_hmac(
        'sha256',
        "dnr-inbound-routing-v1\0{$normalizedPrefix}\0{$engagementId}",
        \Dnr\Security\InboundRoutingKey::bytes(),
        true
    );
    return rtrim(strtr(base64_encode(substr($digest, 0, 16)), '+/', '-_'), '=');
}

function applicationInboundMarker(int $engagementId): string
{
    if (getenv('DNR_ACCOUNTS_ENABLED') === '1' && getenv('DNR_ACCOUNT_MAIL_ENABLED') === '1') {
        require_once __DIR__ . '/account_mail_helpers.php';
        return accountMailMarker('E', $engagementId);
    }
    $prefix = deploymentConfig()->string('inbound_email.emitted_marker_prefix');
    return '[' . $prefix . '#' . $engagementId . '.'
        . applicationInboundMarkerTag($engagementId, $prefix) . ']';
}

function applicationInquiryInboundMarkerTag(int $inquiryId, string $prefix): string
{
    if ($inquiryId < 1) {
        throw new InvalidArgumentException('The Inquiry routing marker requires a valid ID.');
    }
    $normalizedPrefix = strtolower(trim($prefix));
    if ($normalizedPrefix === '') {
        throw new InvalidArgumentException('The Inquiry routing marker requires a prefix.');
    }
    $digest = hash_hmac(
        'sha256',
        "dnr-inbound-inquiry-routing-v1\0{$normalizedPrefix}\0{$inquiryId}",
        \Dnr\Security\InboundRoutingKey::bytes(),
        true
    );
    return rtrim(strtr(base64_encode(substr($digest, 0, 16)), '+/', '-_'), '=');
}

function applicationInquiryInboundMarker(int $inquiryId): string
{
    if (getenv('DNR_ACCOUNTS_ENABLED') === '1' && getenv('DNR_ACCOUNT_MAIL_ENABLED') === '1') {
        require_once __DIR__ . '/account_mail_helpers.php';
        return accountMailMarker('I', $inquiryId);
    }
    $prefix = deploymentConfig()->string('inbound_email.emitted_marker_prefix');
    return '[' . $prefix . '-I#' . $inquiryId . '.'
        . applicationInquiryInboundMarkerTag($inquiryId, $prefix) . ']';
}

function applicationInquiryInboundMarkerIsValid(
    string $prefix,
    int $inquiryId,
    string $tag
): bool {
    if ($inquiryId < 1 || preg_match('/\A[A-Za-z0-9_-]{22}\z/D', $tag) !== 1) {
        return false;
    }
    return hash_equals(applicationInquiryInboundMarkerTag($inquiryId, $prefix), $tag);
}

function applicationInboundMarkerIsValid(string $prefix, int $engagementId, string $tag): bool
{
    if ($engagementId < 1 || preg_match('/\A[A-Za-z0-9_-]{22}\z/D', $tag) !== 1) {
        return false;
    }
    return hash_equals(applicationInboundMarkerTag($engagementId, $prefix), $tag);
}

function applicationInboundMarkerExample(int $engagementId = 123): string
{
    if (getenv('DNR_ACCOUNTS_ENABLED') === '1' && getenv('DNR_ACCOUNT_MAIL_ENABLED') === '1') {
        require_once __DIR__ . '/account_helpers.php';
        return '[MOED@' . currentAccountKey() . '#E' . $engagementId . '.<signed-token>]';
    }
    return '[' . deploymentConfig()->string('inbound_email.emitted_marker_prefix')
        . '#' . $engagementId . '.<signed-token>]';
}

function applicationTimezone(): DateTimeZone
{
    return new DateTimeZone(applicationTimezoneName());
}

function applicationBusinessDate(?DateTimeImmutable $instant = null): string
{
    $instant ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
    return $instant->setTimezone(applicationTimezone())->format('Y-m-d');
}

function applicationBusinessDateOffset(
    int $days,
    ?DateTimeImmutable $instant = null
): string {
    $business_date = new DateTimeImmutable(
        applicationBusinessDate($instant) . ' 12:00:00',
        applicationTimezone()
    );
    return $business_date->modify(sprintf('%+d days', $days))->format('Y-m-d');
}

/** Convert a local calendar date boundary to the UTC value used by database queries. */
function applicationDateBoundaryUtc(string $date, bool $followingDay = false): string
{
    $local = DateTimeImmutable::createFromFormat('!Y-m-d', $date, applicationTimezone());
    if (!$local || $local->format('Y-m-d') !== $date) {
        throw new InvalidArgumentException('Choose a valid calendar date.');
    }
    if ($followingDay) $local = $local->modify('+1 day');
    return $local->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}

function applicationTimestampLabel(mixed $timestamp, string $format = 'Y-m-d H:i'): string
{
    if ($timestamp === null || trim((string) $timestamp) === '') return '';
    try {
        return (new DateTimeImmutable((string) $timestamp, new DateTimeZone('UTC')))
            ->setTimezone(applicationTimezone())
            ->format($format);
    } catch (Throwable $exception) {
        return (string) $timestamp;
    }
}

/** @param list<string>|null $candidate_paths */
function applicationVersion(?array $candidate_paths = null): string
{
    $candidate_paths ??= [
        dirname(__DIR__) . '/VERSION',
        '/opt/dnr/VERSION',
    ];
    foreach ($candidate_paths as $candidate_path) {
        if (!is_file($candidate_path)) {
            continue;
        }
        // A replaced development bind mount can pass stat while reads fail.
        $contents = @file_get_contents($candidate_path);
        if ($contents === false) {
            continue;
        }
        $version = trim($contents);
        if (preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+(?:[-+][0-9A-Za-z.-]+)?\z/', $version) === 1) {
            return $version;
        }
    }
    return 'dev';
}

function applicationRequestId(): string
{
    static $request_id = null;
    if ($request_id === null) {
        $request_id = bin2hex(random_bytes(12));
    }
    return $request_id;
}

/**
 * Only fixed labels, numeric transfer data and opaque identifiers may leave the SES worker.
 *
 * @param array<string, mixed> $context
 * @return array<string, string|int|float|bool>
 */
function applicationSesLogFields(array $context): array
{
    $fields = [];
    if (in_array($context['operation'] ?? null, ['GetAccount','GetCallerIdentity','GetEmailIdentity',
        'GetConfigurationSet','GetConfigurationSetEventDestinations','SendEmail'], true)) {
        $fields['operation'] = $context['operation'];
    }
    if (is_int($context['http_status'] ?? null) && $context['http_status'] >= 100 && $context['http_status'] <= 599) {
        $fields['http_status'] = $context['http_status'];
    }
    if (is_string($context['region'] ?? null) && preg_match('/\A[a-z]{2}-(?:gov-)?[a-z]{3,12}-[0-9]\z/', $context['region'])) {
        $fields['region'] = $context['region'];
    }
    if (is_string($context['aws_request_id'] ?? null)
        && preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/i', $context['aws_request_id'])) {
        $fields['aws_request_id'] = $context['aws_request_id'];
    }
    // AWS codes come from the response body. Do not pass through arbitrary strings.
    if (in_array($context['aws_code'] ?? null, [
        'AccessDenied','AccessDeniedException','AccountSuspendedException','BadRequestException',
        'ExpiredToken','ExpiredTokenException','InternalError','InternalFailure','InternalServerError',
        'InternalServerException','InvalidClientTokenId','InvalidSignatureException','LimitExceededException',
        'MailFromDomainNotVerifiedException','MessageRejected','NotFoundException','RequestExpired',
        'RequestTimeout','RequestTimeoutException','ResourceNotFoundException','SendingPausedException',
        'ServiceUnavailable','ServiceUnavailableException','SignatureDoesNotMatch','Throttling',
        'ThrottlingException','TooManyRequestsException','UnrecognizedClientException','ValidationException',
    ], true)) {
        $fields['aws_code'] = $context['aws_code'];
    }
    if (is_bool($context['connection_error'] ?? null)) {
        $fields['connection_error'] = $context['connection_error'];
    }
    if (in_array($context['transport_exception'] ?? null, [
        \GuzzleHttp\Exception\ConnectTimeoutException::class, \GuzzleHttp\Exception\ConnectException::class,
        \GuzzleHttp\Exception\NetworkTimeoutException::class, \GuzzleHttp\Exception\NetworkException::class,
        \GuzzleHttp\Exception\ResponseTimeoutException::class, \GuzzleHttp\Exception\ResponseTransferException::class,
        \GuzzleHttp\Exception\ResponseException::class, \GuzzleHttp\Exception\RequestException::class,
    ], true)) {
        $fields['transport_exception'] = substr($context['transport_exception'], strlen('GuzzleHttp\\Exception\\'));
    }
    foreach (['curl_errno','ssl_verify_result'] as $key) {
        if (is_int($context[$key] ?? null) && $context[$key] >= 0 && $context[$key] <= 65535) {
            $fields[$key] = $context[$key];
        }
    }
    foreach (['namelookup_time','connect_time','appconnect_time','starttransfer_time','total_time',
              'size_upload','size_download'] as $key) {
        $value = $context[$key] ?? null;
        if ((is_int($value) || is_float($value)) && is_finite($value) && $value >= 0) {
            $fields[$key] = $value;
        }
    }
    if (($fields['operation'] ?? null) === 'SendEmail') {
        if (in_array($context['lane'] ?? null, ['campaign','test','inbox','inbox-alert','audience-alert',
            'confirmation','subscription-notice'], true)) {
            $fields['lane'] = $context['lane'];
            $id = $context['lane'] === 'campaign' ? 'recipient_id' : 'service_mail_id';
            if (is_int($context[$id] ?? null) && $context[$id] > 0) $fields[$id] = $context[$id];
        }
        if (is_string($context['attempt_fingerprint'] ?? null)
            && preg_match('/\A[0-9a-f]{24}\z/', $context['attempt_fingerprint'])) {
            $fields['attempt_fingerprint'] = $context['attempt_fingerprint'];
        }
        if (in_array($context['outcome'] ?? null, ['throttled','setup','permission','rejected','uncertain',
            'invalid_receipt','receipt_storage_failed'], true)) {
            $fields['outcome'] = $context['outcome'];
        }
    }
    return $fields;
}

/** @param array<string, mixed> $context */
function applicationLog(string $level, string $message, array $context = []): void
{
    // Treat messages, provider diagnostics, request paths and context as untrusted.
    // Stable categories and the local call site identify failures without their payloads.
    $caller = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0] ?? [];
    $record = [
        'timestamp' => gmdate('c'),
        'level' => in_array($level, ['debug','info','notice','warning','error','critical'], true) ? $level : 'error',
        'event' => match ($message) {
            'SMTP final acknowledgement' => 'smtp.final_ack',
            'Unhandled application exception' => 'runtime.exception',
            'Fatal application error' => 'runtime.fatal',
            'Database connection failed' => 'database.connect',
            'Application email accepted by development transport' => 'mail.preview',
            'SES email request failed' => 'ses.failed',
            'SES connection verification failed' => 'ses.verification_failed',
            'File storage maintenance failed' => 'storage.maintenance',
            'Document scan delayed' => 'scanner.delayed',
            'Passkey options unavailable' => 'passkey.unavailable',
            'Audience job worker failed' => 'audience.worker_failed',
            'Background geocoding failed' => 'geocoding.failed',
            'Persistent storage migration failed' => 'storage.migration',
            default => 'application.event',
        },
        'source' => basename($caller['file'] ?? 'application') . ':' . ($caller['line'] ?? 0),
        'request_id' => applicationRequestId(),
    ];
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if (in_array($method, ['GET','POST','HEAD','PUT','PATCH','DELETE','OPTIONS'], true)) {
        $record['method'] = $method;
    }
    foreach (['status','status_code','duration_ms','acknowledgement_ms','timeout_seconds','attempt','count'] as $field) {
        if (is_int($context[$field] ?? null)) {
            $record[$field] = $context[$field];
        }
    }
    if (in_array($record['event'], ['ses.failed','ses.verification_failed'], true)) {
        $record += applicationSesLogFields($context);
    }
    if ($record['event'] === 'smtp.final_ack') {
        if (in_array($context['outcome'] ?? '', ['accepted','rejected','timeout','disconnect','progress_failure','write_failure'], true)) {
            $record['outcome'] = $context['outcome'];
        }
        if (is_string($context['smtp_message_id'] ?? null)) {
            $record['message_fingerprint'] = substr(hash('sha256', $context['smtp_message_id']), 0, 24);
        }
    }

    error_log(json_encode(
        $record,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    ) ?: '{"level":"error","message":"Unable to encode application log record"}');
}

/** @param array<string, mixed> $context */
function abortApplication(int $status, string $public_message, array $context = []): never
{
    $status = max(400, min(599, $status));
    applicationLog($status >= 500 ? 'error' : 'warning', $public_message, $context + [
        'status' => $status,
    ]);

    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, $public_message . "\nRequest ID: " . applicationRequestId() . "\n");
        exit(1);
    }
    if (!headers_sent()) {
        http_response_code($status);
        header('Cache-Control: no-store');
        header('X-Request-ID: ' . applicationRequestId());
        header('Content-Type: text/plain; charset=utf-8');
    }
    exit($public_message . "\nRequest ID: " . applicationRequestId());
}

function registerApplicationErrorHandling(): void
{
    static $registered = false;
    if ($registered) {
        return;
    }
    $registered = true;

    if (!headers_sent()) {
        header('X-Request-ID: ' . applicationRequestId());
    }

    set_exception_handler(static function (Throwable $exception): void {
        applicationLog('error', 'Unhandled application exception');
        if (PHP_SAPI === 'cli') {
            fwrite(STDERR, "The application encountered an unexpected error.\nRequest ID: " . applicationRequestId() . "\n");
            exit(1);
        }
        if (!headers_sent()) {
            http_response_code(500);
            header('Cache-Control: no-store');
            header('Content-Type: text/plain; charset=utf-8');
            header('X-Request-ID: ' . applicationRequestId());
        }
        echo "The application encountered an unexpected error.\nRequest ID: " . applicationRequestId();
    });

    register_shutdown_function(static function (): void {
        $error = error_get_last();
        if (!is_array($error)
            || !in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)
        ) {
            return;
        }
        applicationLog('critical', 'Fatal application error');
    });
}

registerApplicationErrorHandling();

// Parse and validate the non-secret deployment profile before serving work.
deploymentConfig();
