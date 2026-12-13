<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(64);
if (getenv('DNR_INTEGRATION_TARGET') !== 'disposable') {
    echo "Guarded mail tests skipped (requires an explicitly disposable database).\n";
    exit(0);
}
if (($argv[1] ?? '') === 'capture') {
    // Accept only one SMTP connection on the disposable container's own loopback.
    $server = stream_socket_server('tcp://127.0.0.1:0');
    echo stream_socket_get_name($server, false) . "\n";
    $client = stream_socket_accept($server, 10);
    if (!$client) exit(2);
    stream_set_timeout($client, 10);
    fwrite($client, "220 test\r\n");
    $messages = 0;
    $reply = false;
    while (($line = fgets($client)) !== false) {
        if (str_starts_with($line, 'QUIT')) {
            fwrite($client, "221 goodbye\r\n");
            exit($messages === 1 && $reply ? 0 : 1);
        }
        if (str_starts_with($line, 'RCPT') && trim($line) !== 'RCPT TO:<one@example.test>') exit(3);
        if (trim($line) === 'DATA') {
            $messages++;
            fwrite($client, "354 continue\r\n");
            while (($line = fgets($client)) !== false && trim($line) !== '.') {
                if (trim($line) === 'Reply-To: <two@example.test>') $reply = true;
                if (str_contains($line, 'outside@example.test')) exit(4);
            }
        }
        fwrite($client, "250 ok\r\n");
    }
    exit(5);
}
require_once '/var/www/html/config.php';
require_once '/var/www/html/audience_ses_worker.php';

set_exception_handler(static function (Throwable $error): never {
    do {
        fprintf(STDERR, "Policy fixture failed in %s at line %d (%s %d)\n",
            basename($error->getFile()), $error->getLine(), $error::class, $error->getCode());
    } while ($error = $error->getPrevious());
    exit(1);
});

function mustBlockDelivery(callable $attempt): void
{
    try { $attempt(); }
    catch (DomainException $e) {
        if (str_contains($e->getMessage(), 'blocked')) return;
        throw $e;
    }
    throw new RuntimeException('An invalid delivery was allowed.');
}

$worker = new mysqli('db', 'dnrmaildispatch', trim(file_get_contents('/run/secrets/test_dispatch_password')), 'dnr');
$addresses = ['one@example.test','two@example.test','three@example.test','four@example.test'];
$rules = [];
foreach ($addresses as $address) {
    $conn->execute_query("INSERT INTO marketing_contacts(audience_id,email,email_status,notes) VALUES (1,?,'subscribed','')", [$address]);
    $rules[] = ['field'=>'email','operator'=>'is','value'=>$address];
}
$conn->execute_query("INSERT INTO marketing_segments(audience_id,name,filters_json) VALUES (1,'testSegment',?)",
    [json_encode(['match'=>'any','rules'=>$rules], JSON_THROW_ON_ERROR)]);
$policy = ['version'=>1, 'account_key'=>getenv('DNR_ACCOUNT_KEY'), 'audience_id'=>1, 'segment_id'=>$conn->insert_id,
    'segment_name'=>'testSegment', 'recipients'=>$addresses, 'reply_to'=>$addresses[1]];
$file = tempnam('/tmp','email-test-');
putenv('DNR_OUTBOUND_EMAIL_POLICY_FILE=' . $file);
$write = static fn(array $change) => file_put_contents($file, json_encode($change + $policy, JSON_THROW_ON_ERROR));
try {
    foreach ([['expires_at'=>time()-1], ['account_key'=>'different-account'], ['reply_to'=>'outside@example.test']] as $bad) {
        $write($bad);
        mustBlockDelivery(fn()=>requireOutboundEmailRecipients($addresses[0], null, $worker));
    }
    $write([]);
    if (requireOutboundEmailRecipients($addresses[0], null, $worker) !== $addresses[1]) throw new RuntimeException('Incorrect reply routing.');
    mustBlockDelivery(fn()=>audienceSesDeliver($worker, ['email'=>'outside@example.test'], factory:static function() {
        throw new RuntimeException('Unexpected SES client construction.');
    }));
    $relay = proc_open([PHP_BINARY, __FILE__, 'capture'], [1=>['pipe','w']], $pipes);
    $endpoint = trim(fgets($pipes[1]));
    if (!preg_match('/\A127\.0\.0\.1:(\d+)\z/', $endpoint, $match)) throw new RuntimeException('Invalid test listener.');
    putenv('DNR_SMTP_HOST=127.0.0.1');
    putenv('DNR_SMTP_PORT=' . $match[1]);
    putenv('DNR_SMTP_ENCRYPTION=none');
    putenv('DNR_MAIL_FROM=sender@example.test');
    $session = new SmtpSession();
    try {
        $session->send($addresses[0], 'Sample', 'Synthetic fixture', 'outside@example.test');
        mustBlockDelivery(fn()=>$session->send('outside@example.test', 'Rejected', 'Synthetic fixture'));
        foreach (['to','cc'] as $group) {
            $visible = ['to'=>[$addresses[0]], 'cc'=>[]];
            $visible[$group][] = 'outside@example.test';
            mustBlockDelivery(fn()=>$session->send($addresses[0], 'Rejected', 'Synthetic fixture', '', null, $visible));
        }
        $conn->execute_query('UPDATE marketing_contacts SET is_archived=1 WHERE email=?', [$addresses[3]]);
        mustBlockDelivery(fn()=>$session->send($addresses[0], 'Stale', 'Synthetic fixture'));
        mustBlockDelivery(fn()=>audienceSesDeliver($worker, ['email'=>$addresses[0]]));
        unlink($file);
        mustBlockDelivery(fn()=>$session->send($addresses[0], 'Missing', 'Synthetic fixture'));
    } finally {
        $session->close();
        fclose($pipes[1]);
        $status = proc_close($relay);
    }
    if ($status !== 0) throw new RuntimeException('Unexpected capture result ' . $status);
} finally {
    if (is_file($file)) unlink($file);
    $conn->execute_query('DELETE FROM marketing_segments WHERE id=?', [$policy['segment_id']]);
    $conn->execute_query('UPDATE marketing_contacts SET is_archived=1 WHERE audience_id=1 AND email IN (?,?,?,?)', $addresses);
}
echo "Guarded SMTP capture, visible recipients, worker permissions, routing drift and SES denial passed.\n";
