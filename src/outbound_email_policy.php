<?php
declare(strict_types=1);

// Read on every delivery. Queue-time checks cannot cover a later policy or account change.
/** @return array{account_key:string,segment_name:string,audience_id:int,segment_id:int,recipients:list<string>,reply_to:string}|null */
function outboundEmailPolicy(): ?array
{
    $path = getenv('DNR_OUTBOUND_EMAIL_POLICY_FILE');
    if ($path === false || $path === '') {
        $required = getenv('DNR_OUTBOUND_EMAIL_POLICY_REQUIRED');
        $host = strtolower((string) parse_url((string) getenv('DNR_PUBLIC_BASE_URL'), PHP_URL_HOST));
        if (!in_array($required, [false, '', '0'], true)
            || in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)) {
            throw new DomainException('Local email delivery requires an approved recipient policy.');
        }
        return null;
    }
    try {
        $json = @file_get_contents($path);
        if ($json === false || strlen($json) > 16384) throw new RuntimeException('Unavailable policy.');
        $policy = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($policy) || ($policy['version'] ?? null) !== 1
            || ($policy['segment_name'] ?? '') !== 'testSegment'
            || !is_int($policy['segment_id'] ?? null) || $policy['segment_id'] < 1
            || !is_int($policy['audience_id'] ?? null) || $policy['audience_id'] < 1
            || !is_string($policy['account_key'] ?? null)
            || !is_array($policy['recipients'] ?? null) || !array_is_list($policy['recipients']) || count($policy['recipients']) !== 4) {
            throw new RuntimeException('Invalid policy.');
        }
        if (array_key_exists('expires_at', $policy)
            && (!is_int($policy['expires_at']) || $policy['expires_at'] <= time())) {
            throw new RuntimeException('Expired recipient policy.');
        }
        $addresses = [];
        foreach ($policy['recipients'] as $email) {
            if (!is_string($email)) throw new RuntimeException('Invalid recipient.');
            $email = strtolower(trim($email));
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Invalid recipient.');
            $addresses[] = $email;
        }
        if (count(array_unique($addresses)) !== 4) throw new RuntimeException('Duplicate recipient.');
        sort($addresses);
        $replyTo = strtolower(trim((string)($policy['reply_to'] ?? '')));
        if (!in_array($replyTo, $addresses, true)) throw new RuntimeException('Reply destination must be a test recipient.');
        return [
            'account_key' => $policy['account_key'],
            'segment_name' => $policy['segment_name'],
            'audience_id' => $policy['audience_id'],
            'segment_id' => $policy['segment_id'],
            'recipients' => $addresses,
            'reply_to' => $replyTo,
        ];
    } catch (Throwable $e) {
        throw new DomainException('Email is blocked: the configured recipient safety policy is unavailable or invalid.', 0, $e);
    }
}

/** Re-check live membership for every delivery, including a reused SMTP connection. */
function requireOutboundEmailRecipients(string $recipient, ?array $visibleRecipients = null, ?mysqli $db = null): ?string
{
    $policy = outboundEmailPolicy();
    if ($policy === null) return null;
    $addresses = [strtolower(trim($recipient))];
    foreach (smtpNormalizeVisibleRecipients($visibleRecipients) ?? [] as $group) array_push($addresses, ...$group);
    foreach ($addresses as $address) {
        if (!in_array($address, $policy['recipients'], true)) {
            throw new DomainException('Email is blocked: local delivery is restricted to the four testSegment connections.');
        }
    }
    try {
        require_once __DIR__ . '/account_helpers.php';
        if (!function_exists('currentAccountKey') || !hash_equals($policy['account_key'], currentAccountKey())) {
            throw new RuntimeException('Wrong account.');
        }
        $db ??= applicationDatabaseConnection();
        $segment = $db->execute_query('SELECT name,filters_json FROM marketing_segments WHERE audience_id=? AND id=?', [$policy['audience_id'], $policy['segment_id']])->fetch_assoc();
        if (!$segment || $segment['name'] !== $policy['segment_name']) throw new RuntimeException('Missing segment.');
        // Restrict the policy segment to exact email rules; other fields cannot widen its scope.
        $tree = json_decode($segment['filters_json'], true, 16, JSON_THROW_ON_ERROR);
        if (($tree['match'] ?? '') !== 'any' || count($tree['rules'] ?? []) !== 4) throw new RuntimeException('Changed segment.');
        $rules = [];
        foreach ($tree['rules'] as $rule) {
            if (isset($rule['rules']) || ($rule['field'] ?? '') !== 'email' || ($rule['operator'] ?? '') !== 'is' || !is_string($rule['value'] ?? null)) throw new RuntimeException('Changed segment.');
            $rules[] = strtolower(trim($rule['value']));
        }
        sort($rules);
        if ($rules !== $policy['recipients']) throw new RuntimeException('Changed segment.');
        // Only an OR of four exact addresses is supported. Keep direct mail independent
        // of MessageMonkey view helpers and never interpret general filter expressions.
        $members = $db->execute_query('SELECT email FROM marketing_contacts
            WHERE audience_id=? AND deleted_at IS NULL AND is_archived=0 AND email IN (?,?,?,?)',
            [$policy['audience_id'], ...$rules])->fetch_all(MYSQLI_ASSOC);
        $emails = array_map(static fn(array $row): string => strtolower(trim($row['email'])), $members);
        sort($emails);
        if ($emails !== $policy['recipients']) throw new RuntimeException('Changed membership.');
        return $policy['reply_to'];
    } catch (Throwable $e) {
        throw new DomainException('Email is blocked: the four testSegment connections could not be verified. Check the local recipient safety policy.', 0, $e);
    }
}
