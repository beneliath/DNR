<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/email_helpers.php';

function expectSmtpSessionProtocol(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "SMTP session protocol test failed: {$message}\n");
        exit(1);
    }
}

/** @param resource $connection */
function smtpFakeRelayWrite($connection, string $response): void
{
    if (fwrite($connection, $response . "\r\n") === false) {
        throw new RuntimeException('The fake relay could not write a response.');
    }
}

/** @param resource $connection */
function smtpFakeRelayRead($connection): string
{
    $line = fgets($connection, 8192);
    if ($line === false) {
        throw new RuntimeException('The fake relay connection closed unexpectedly.');
    }
    return rtrim($line, "\r\n");
}

/** @param resource $connection */
function smtpFakeRelayExpect($connection, string $prefix): string
{
    $line = smtpFakeRelayRead($connection);
    if (!str_starts_with($line, $prefix)) {
        throw new RuntimeException("Expected {$prefix}, received {$line}.");
    }
    return $line;
}

/** @param resource $connection */
function smtpFakeRelayHandshake($connection): void
{
    stream_set_timeout($connection, 5);
    smtpFakeRelayWrite($connection, '220 fake-relay ESMTP');
    smtpFakeRelayExpect($connection, 'EHLO ');
    smtpFakeRelayWrite($connection, '250 fake-relay');
}

/** @param resource $connection */
function smtpFakeRelayEnvelope($connection, bool $acknowledge): string
{
    smtpFakeRelayExpect($connection, 'MAIL FROM:<sender@example.test>');
    smtpFakeRelayWrite($connection, '250 sender accepted');
    smtpFakeRelayExpect($connection, 'RCPT TO:<recipient@example.test>');
    smtpFakeRelayWrite($connection, '250 recipient accepted');
    smtpFakeRelayExpect($connection, 'DATA');
    smtpFakeRelayWrite($connection, '354 send message');
    $messageLines = [];
    while (($line = smtpFakeRelayRead($connection)) !== '.') {
        $messageLines[] = $line;
    }
    if ($acknowledge) {
        smtpFakeRelayWrite($connection, '250 queued');
    }
    return implode("\r\n", $messageLines);
}

/**
 * @param resource $server
 * @return array{connections: int, messages: int, quits: int,
 *   message_data: ?string, error: ?string}
 */
function smtpFakeRelayRun($server, string $scenario): array
{
    $result = [
        'connections' => 0,
        'messages' => 0,
        'quits' => 0,
        'message_data' => null,
        'error' => null,
    ];
    try {
        $first = stream_socket_accept($server, 5);
        if (!is_resource($first)) {
            throw new RuntimeException('The fake relay did not receive its first connection.');
        }
        $result['connections']++;
        if($scenario==='greeting-quota'){smtpFakeRelayWrite($first,'421 Hourly external limit reached');fclose($first);return $result;}
        smtpFakeRelayHandshake($first);

        if ($scenario === 'reuse') {
            smtpFakeRelayEnvelope($first, true);
            $result['messages']++;
            smtpFakeRelayEnvelope($first, true);
            $result['messages']++;
            smtpFakeRelayExpect($first, 'QUIT');
            $result['quits']++;
            smtpFakeRelayWrite($first, '221 goodbye');
            fclose($first);
            return $result;
        }

        if (in_array($scenario, ['html', 'recipient-headers', 'attachment', 'inline-image', 'marketing-headers'], true)) {
            $result['message_data'] = smtpFakeRelayEnvelope($first, true);
            $result['messages']++;
            smtpFakeRelayExpect($first, 'QUIT');
            $result['quits']++;
            smtpFakeRelayWrite($first, '221 goodbye');
            fclose($first);
            return $result;
        }

        if ($scenario === 'pre-data-reconnect') {
            smtpFakeRelayEnvelope($first, true);
            $result['messages']++;
            // Leave an explicit shutdown response behind so the reused client
            // discovers a known pre-DATA failure on its next envelope.
            smtpFakeRelayWrite($first, '421 idle connection closed');
            fclose($first);

            $second = stream_socket_accept($server, 5);
            if (!is_resource($second)) {
                throw new RuntimeException('The fake relay did not receive the reconnect.');
            }
            $result['connections']++;
            smtpFakeRelayHandshake($second);
            smtpFakeRelayEnvelope($second, true);
            $result['messages']++;
            smtpFakeRelayExpect($second, 'QUIT');
            $result['quits']++;
            smtpFakeRelayWrite($second, '221 goodbye');
            fclose($second);
            return $result;
        }

        if (in_array($scenario, ['slow-ack', 'fragmented-ack'], true)) {
            smtpFakeRelayEnvelope($first, false);
            $result['messages']++;
            if ($scenario === 'slow-ack') sleep(12);
            else {
                fwrite($first, '250');
                usleep(1100000);
                fwrite($first, ' queued');
                usleep(1100000);
            }
            smtpFakeRelayWrite($first, $scenario === 'slow-ack' ? '250 queued' : '');
            smtpFakeRelayExpect($first, 'QUIT');
            $result['quits']++;
            smtpFakeRelayWrite($first, '221 goodbye');
            fclose($first);
            return $result;
        }

        if (in_array($scenario, ['post-data-failure', 'final-timeout', 'partial-ack', 'progress-failure'], true)) {
            smtpFakeRelayEnvelope($first, false);
            $result['messages']++;
            if (in_array($scenario, ['final-timeout', 'progress-failure'], true)) {
                // Only the client may end this wait. A fixed relay delay can turn
                // the client's own timeout into a disconnect on a busy runner.
                stream_set_timeout($first, 8);
                if (fread($first, 1) !== '' || !feof($first)) {
                    throw new RuntimeException('Expected the client to close after ' . $scenario);
                }
            }
            if ($scenario === 'partial-ack') fwrite($first, '250 queued');
            fclose($first);
            $unexpected = @stream_socket_accept($server, 2);
            if (is_resource($unexpected)) {
                $result['connections']++;
                fclose($unexpected);
            }
            return $result;
        }

        if (in_array($scenario, ['post-data-permanent','post-data-quota'], true)) {
            smtpFakeRelayEnvelope($first, false);
            $result['messages']++;
            smtpFakeRelayWrite($first, $scenario === 'post-data-quota' ? '550 daily sending quota reached' : '554 message content rejected');
            fclose($first);
            $unexpected = @stream_socket_accept($server, 2);
            if (is_resource($unexpected)) {
                $result['connections']++;
                fclose($unexpected);
            }
            return $result;
        }

        if (in_array($scenario, ['temporary-rejection', 'permanent-rejection', 'daily-quota'], true)) {
            smtpFakeRelayExpect($first, 'MAIL FROM:<sender@example.test>');
            smtpFakeRelayWrite($first, '250 sender accepted');
            smtpFakeRelayExpect($first, 'RCPT TO:<recipient@example.test>');
            smtpFakeRelayWrite(
                $first,
                $scenario === 'daily-quota' ? '451 daily sending limit reached' : ($scenario === 'temporary-rejection'
                    ? '451 temporary relay failure'
                    : '550 no such recipient')
            );
            fclose($first);
            $unexpected = @stream_socket_accept($server, 2);
            if (is_resource($unexpected)) {
                $result['connections']++;
                fclose($unexpected);
            }
            return $result;
        }

        throw new RuntimeException('Unknown fake SMTP relay scenario.');
    } catch (Throwable $exception) {
        $result['error'] = $exception->getMessage();
        return $result;
    }
}

/**
 * @return array{
 *   connections: int,
 *   messages: int,
 *   quits: int,
 *   message_data: ?string,
 *   error: ?string,
 *   client_error: ?string,
 *   client_type: ?string,
 *   child_status: int
 * }|null
 */
function runSmtpSessionScenario(string $scenario): ?array
{
    $server = @stream_socket_server('tcp://127.0.0.1:0', $errorNumber, $errorMessage);
    if (!is_resource($server)) {
        return null;
    }
    $address = (string) stream_socket_get_name($server, false);
    $separator = strrpos($address, ':');
    if ($separator === false) {
        fclose($server);
        throw new RuntimeException('Unable to determine the fake relay port.');
    }
    $port = (int) substr($address, $separator + 1);
    $resultPath = tempnam(sys_get_temp_dir(), 'dnr-smtp-result-');
    if ($resultPath === false) {
        fclose($server);
        throw new RuntimeException('Unable to create a fake relay result file.');
    }

    $pid = pcntl_fork();
    if ($pid === -1) {
        fclose($server);
        @unlink($resultPath);
        throw new RuntimeException('Unable to fork the fake SMTP relay.');
    }
    if ($pid === 0) {
        pcntl_async_signals(true);
        pcntl_signal(SIGALRM, static function (): void {
            exit(124);
        });
        pcntl_alarm(20);
        $result = smtpFakeRelayRun($server, $scenario);
        file_put_contents($resultPath, json_encode($result, JSON_THROW_ON_ERROR));
        fclose($server);
        exit($result['error'] === null ? 0 : 1);
    }

    fclose($server);
    putenv('DNR_MAIL_TRANSPORT=smtp');
    putenv('DNR_MAIL_FROM=sender@example.test');
    putenv('DNR_MAIL_FROM_NAME=DNR SMTP Test');
    putenv('DNR_SMTP_HOST=127.0.0.1');
    putenv('DNR_SMTP_PORT=' . $port);
    putenv('DNR_SMTP_ENCRYPTION=none');
    putenv('DNR_SMTP_USERNAME');
    putenv('DNR_SMTP_PASSWORD');
    putenv('DNR_SMTP_PASSWORD_FILE');
    putenv('DNR_SMTP_FINAL_ACK_TIMEOUT_SECONDS');

    $session = $scenario === 'final-timeout' ? new SmtpSession(finalAckTimeoutSeconds: 1) : null;
    $clientError = null;
    $clientType = null;
    $clientTransport = null;
    $progressCalls = 0;
    $logPath = $resultPath . '.log';
    $oldLog = ini_set('error_log', $logPath);
    try {
        if ($scenario === 'marketing-headers') {
            $session = new SmtpSession();
            $session->send('recipient@example.test', 'Marketing subject', 'Marketing body',
                messageId: '<stable-delivery-id@dnr.invalid>',
                listHeaders: ['List-Unsubscribe' => '<https://public.example/unsubscribe>', 'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click'],
                fromName: 'Community team', recipientName: 'Jamie');
        } else deliverApplicationEmailWithSession(
            $session,
            'recipient@example.test',
            'First message',
            'First message body',
            '',
            in_array($scenario, ['attachment', 'inline-image'], true)
                ? '<html><body><img src="cid:logo@dnr.invalid"></body></html>'
                : ($scenario === 'html' ? '<!doctype html><html><body><p>Rich message body.</p></body></html>' : null),
            visibleRecipients: $scenario === 'recipient-headers'
                ? ['to' => ['primary@example.test'], 'cc' => ['copy@example.test']] : null,
            messageId: '<stable-delivery-id@dnr.invalid>',
            attachments: [
                ...($scenario === 'attachment' ? [['filename' => 'request.zip', 'content_type' => 'application/zip', 'data' => "PK\x03\x04synthetic-zip"]] : []),
                ...(in_array($scenario, ['attachment', 'inline-image'], true) ? [['filename' => 'logo.png', 'content_type' => 'image/png', 'content_id' => 'logo@dnr.invalid', 'data' => file_get_contents(__DIR__ . '/../src/assets/dnr-logo-email.png')]] : []),
            ],
            progress: static function () use (&$progressCalls, $scenario): void {
                $progressCalls++;
                if ($scenario === 'progress-failure') throw new RuntimeException('Synthetic lost claim');
            }
        );
        if (in_array($scenario, ['reuse', 'pre-data-reconnect'], true)) {
            deliverApplicationEmailWithSession(
                $session,
                'recipient@example.test',
                'Second message',
                'Second message body'
            );
            if ($session instanceof SmtpSession) {
                $session->close();
                $session->close();
            }
        }
    } catch (Throwable $exception) {
        $clientType = get_class($exception);
        $clientError = get_class($exception) . ': ' . $exception->getMessage();
        $cause = $exception->getPrevious();
        if ($cause instanceof SmtpResponseException) $clientTransport = $cause->transportFailure();
    } finally {
        if ($session instanceof SmtpSession) {
            $session->close();
        }
        $session = null;
        ini_set('error_log', $oldLog);
    }

    pcntl_waitpid($pid, $status);
    $encodedResult = file_get_contents($resultPath);
    @unlink($resultPath);
    $result = is_string($encodedResult) && $encodedResult !== ''
        ? json_decode($encodedResult, true, 512, JSON_THROW_ON_ERROR)
        : ['connections' => 0, 'messages' => 0, 'quits' => 0, 'error' => 'No relay result.'];
    $result['client_error'] = $clientError;
    $result['client_type'] = $clientType;
    $result['client_transport'] = $clientTransport;
    $result['progress_calls'] = $progressCalls;
    $result['log'] = is_file($logPath) ? file_get_contents($logPath) : '';
    @unlink($logPath);
    $result['child_status'] = pcntl_wexitstatus($status);
    return $result;
}

if (!function_exists('pcntl_fork')) {
    echo "SMTP session protocol test skipped (pcntl is unavailable).\n";
    exit(0);
}

$reuse = runSmtpSessionScenario('reuse');
if ($reuse === null) {
    echo "SMTP session protocol test skipped (loopback sockets are unavailable).\n";
    exit(0);
}
expectSmtpSessionProtocol(
    $reuse['child_status'] === 0
        && $reuse['error'] === null
        && $reuse['client_error'] === null
        && $reuse['connections'] === 1
        && $reuse['messages'] === 2
        && $reuse['quits'] === 1,
    'a healthy session should carry two envelopes and emit only one QUIT even when close is repeated.'
);

foreach (['slow-ack', 'fragmented-ack'] as $scenario) {
    $delayed = runSmtpSessionScenario($scenario);
    expectSmtpSessionProtocol($delayed['child_status'] === 0 && $delayed['client_error'] === null
        && $delayed['messages'] === 1 && $delayed['connections'] === 1 && $delayed['progress_calls'] > 1,
        'Delayed and fragmented final replies must succeed with progress and without a replay: ' . $scenario);
    expectSmtpSessionProtocol(str_contains($delayed['log'], '"outcome":"accepted"')
        && str_contains($delayed['log'], '"timeout_seconds":600')
        && preg_match('/"acknowledgement_ms":(\d+)/', $delayed['log'], $timing)
        && (int)$timing[1] >= ($scenario === 'slow-ack' ? 12000 : 2200),
        'Successful acknowledgements record measured timing and the ten-minute allowance.');
}
foreach (['final-timeout'=>'timeout', 'post-data-failure'=>'disconnect', 'partial-ack'=>'disconnect', 'progress-failure'=>'progress_failure'] as $scenario=>$diagnostic) {
    $failed = runSmtpSessionScenario($scenario);
    expectSmtpSessionProtocol($failed['child_status'] === 0 && $failed['client_type'] === SmtpUncertainDeliveryException::class
        && $failed['messages'] === 1 && $failed['connections'] === 1, 'An ambiguous final acknowledgement must never replay: ' . $scenario);
    if ($scenario === 'final-timeout') {
        expectSmtpSessionProtocol($failed['progress_calls'] >= 1 && $failed['progress_calls'] <= 3,
            'A one-second acknowledgement wait must not spin on sub-millisecond reads. Progress calls: ' . $failed['progress_calls']);
    }
    expectSmtpSessionProtocol(str_contains($failed['log'], '"outcome":"' . $diagnostic . '"')
        && str_contains($failed['log'], substr(hash('sha256', '<stable-delivery-id@dnr.invalid>'), 0, 24))
        && !str_contains($failed['log'], 'stable-delivery-id@')
        && preg_match('/"acknowledgement_ms":\d+/', $failed['log']), 'Ambiguity records its exact cause, stable ID and timing: ' . $scenario);
    if ($diagnostic !== 'progress_failure') expectSmtpSessionProtocol($failed['client_transport'] === $diagnostic, 'The transport cause survives exception wrapping.');
}

$typed = runSmtpSessionScenario('recipient-headers');
$marketing = runSmtpSessionScenario('marketing-headers');
$marketingWire = $marketing['message_data'] ?? '';
expectSmtpSessionProtocol($marketing['client_error'] === null && $marketing['messages'] === 1
    && str_contains($marketingWire, 'List-Unsubscribe-Post: List-Unsubscribe=One-Click')
    && str_contains($marketingWire, 'To: =?UTF-8?B?SmFtaWU=?= <recipient@example.test>')
    && str_contains($marketingWire, 'From: =?UTF-8?B?' . base64_encode('Community team') . '?='),
    'Marketing sends preserve the reviewed From name, personalized To and one-click headers on the wire.');
$typedData = $typed['message_data'] ?? '';
expectSmtpSessionProtocol(str_contains($typedData, 'Message-ID: <stable-delivery-id@dnr.invalid>'), 'A stable Message-ID is retained in the wire message.');
expectSmtpSessionProtocol($typed !== null && $typed['child_status'] === 0
    && $typed['client_error'] === null && $typed['messages'] === 1
    && str_contains($typedData, 'To: <primary@example.test>')
    && str_contains($typedData, 'Cc: <copy@example.test>')
    && !str_contains($typedData, 'recipient@example.test') && !str_contains($typedData, 'Bcc:'),
    'Bcc delivery should use its own SMTP envelope with only To and Cc in message headers.');

$attachment = runSmtpSessionScenario('attachment');
$attachmentWire = $attachment['message_data'] ?? '';
expectSmtpSessionProtocol($attachment['client_error'] === null && str_contains($attachmentWire, 'Content-Type: multipart/mixed;')
    && str_contains($attachmentWire, 'Content-Type: multipart/alternative;')
    && str_contains($attachmentWire, 'Content-Disposition: attachment; filename="request.zip"')
    && str_contains($attachmentWire, base64_encode("PK\x03\x04synthetic-zip")), 'ZIP attachment survives SMTP wire encoding alongside plain and HTML parts.');

foreach ([$attachment, runSmtpSessionScenario('inline-image')] as $inlineResult) {
    $wire = $inlineResult['message_data'] ?? '';
    expectSmtpSessionProtocol($inlineResult['client_error'] === null && str_contains($wire, 'Content-Type: multipart/related;')
        && str_contains($wire, 'Content-ID: <logo@dnr.invalid>')
        && str_contains($wire, 'Content-Disposition: inline; filename="logo.png"'), 'The logo travels as a related inline image with or without a ZIP.');
}

$html = runSmtpSessionScenario('html');
$htmlMessage = is_array($html) && is_string($html['message_data'] ?? null)
    ? $html['message_data']
    : '';
expectSmtpSessionProtocol(
    $html !== null
        && $html['child_status'] === 0
        && $html['error'] === null
        && $html['client_error'] === null
        && $html['connections'] === 1
        && $html['messages'] === 1
        && $html['quits'] === 1
        && preg_match(
            '/^Content-Type: multipart\/alternative; boundary="[^"]+"\r?$/m',
            $htmlMessage
        ) === 1
        && str_contains($htmlMessage, 'Content-Type: text/plain; charset=UTF-8')
        && str_contains($htmlMessage, 'Content-Type: text/html; charset=UTF-8')
        && str_contains(
            $htmlMessage,
            base64_encode(smtpNormalizeLineEndings('First message body'))
        )
        && str_contains(
            $htmlMessage,
            rtrim(chunk_split(base64_encode(smtpNormalizeLineEndings(
                '<!doctype html><html><body><p>Rich message body.</p></body></html>'
            )), 76, "\r\n"), "\r\n")
        ),
    'an HTML delivery should reach the relay as multipart/alternative with both encoded bodies.'
);

$reconnect = runSmtpSessionScenario('pre-data-reconnect');
expectSmtpSessionProtocol(
    $reconnect !== null
        && $reconnect['child_status'] === 0
        && $reconnect['error'] === null
        && $reconnect['client_error'] === null
        && $reconnect['connections'] === 2
        && $reconnect['messages'] === 2
        && $reconnect['quits'] === 1,
    'a dead reused session should reconnect and replay once when no DATA body was transferred.'
);

foreach(['greeting-quota','daily-quota','post-data-quota']as$quotaScenario){$quota=runSmtpSessionScenario($quotaScenario);expectSmtpSessionProtocol($quota!==null&&$quota['child_status']===0&&$quota['client_type']===MailBudgetDeferredException::class&&$quota['connections']===1,'Known provider quota rejection must defer without reconnect or replay.');}
foreach(['451 hourly sending limit reached'=>3600,'550 daily quota reached'=>86400,'550 temporarily banned for spam'=>172800]as$response=>$seconds){$stream=fopen('php://temp','r+');fwrite($stream,$response."\r\n");rewind($stream);try{smtpReadResponse($stream,[250]);throw new RuntimeException('Expected quota rejection.');}catch(SmtpResponseException $e){expectSmtpSessionProtocol(abs(strtotime($e->providerRetryAt().' UTC')-time()-$seconds)<3,'Provider pause duration classification');}fclose($stream);}
$mailbox=fopen('php://temp','r+');fwrite($mailbox,"552 5.2.2 mailbox quota exceeded\r\n");rewind($mailbox);try{smtpReadResponse($mailbox,[250]);throw new RuntimeException('Expected mailbox rejection.');}catch(SmtpResponseException $e){expectSmtpSessionProtocol($e->providerRetryAt()===null,'A recipient mailbox quota must not pause the whole Proton account.');}fclose($mailbox);
$postData = runSmtpSessionScenario('post-data-failure');
expectSmtpSessionProtocol(
    $postData !== null
        && $postData['child_status'] === 0
        && $postData['error'] === null
        && $postData['client_type'] === SmtpUncertainDeliveryException::class
        && $postData['connections'] === 1
        && $postData['messages'] === 1
        && $postData['quits'] === 0,
    'an ambiguous failure after DATA should surface without reconnecting or replaying the message.'
);

$postDataPermanent = runSmtpSessionScenario('post-data-permanent');
expectSmtpSessionProtocol(
    $postDataPermanent !== null
        && $postDataPermanent['child_status'] === 0
        && $postDataPermanent['error'] === null
        && $postDataPermanent['client_type'] === DomainException::class
        && $postDataPermanent['connections'] === 1
        && $postDataPermanent['messages'] === 1,
    'a permanent 554 response after DATA should fail terminally without replaying the message.'
);

$temporary = runSmtpSessionScenario('temporary-rejection');
expectSmtpSessionProtocol(
    $temporary !== null
        && $temporary['child_status'] === 0
        && $temporary['error'] === null
        && $temporary['client_type'] === SmtpResponseException::class
        && $temporary['connections'] === 1
        && $temporary['messages'] === 0,
    'a 451 response should use ordinary queue backoff without an immediate reconnect.'
);

$permanent = runSmtpSessionScenario('permanent-rejection');
expectSmtpSessionProtocol(
    $permanent !== null
        && $permanent['child_status'] === 0
        && $permanent['error'] === null
        && $permanent['client_type'] === DomainException::class
        && $permanent['connections'] === 1
        && $permanent['messages'] === 0,
    'a 550 response should be classified as permanent without reconnecting.'
);

foreach ([
    'DNR_MAIL_TRANSPORT',
    'DNR_MAIL_FROM',
    'DNR_MAIL_FROM_NAME',
    'DNR_SMTP_HOST',
    'DNR_SMTP_PORT',
    'DNR_SMTP_ENCRYPTION',
] as $name) {
    putenv($name);
}

echo "SMTP session protocol tests passed.\n";
