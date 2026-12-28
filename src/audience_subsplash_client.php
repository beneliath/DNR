<?php
declare(strict_types=1);
require_once __DIR__.'/audience_giving.php';

final class SubsplashException extends RuntimeException
{
    public function __construct(string $message, public readonly int $retryAfter = 300) { parent::__construct($message); }
}

/** Read-only resource client. Credentials never enter URLs, logs, or exception messages. */
final class SubsplashClient
{
    public function __construct(private readonly string $clientId, public array $credentials, private readonly mixed $transport = null, private readonly mixed $observe = null) {}

    private function request(string $url, ?string $body, array $headers): array
    {
        $start = hrtime(true);
        try {
            $response = $this->send($url, $body, $headers);
            return $response;
        } finally {
            if ($this->observe !== null) {
                ($this->observe)(basename(parse_url($url, PHP_URL_PATH)), (int)($response['status'] ?? 0),
                    (int)round((hrtime(true) - $start) / 1000000), $this->retry);
            }
        }
    }

    private bool $retry = false;

    private function send(string $url, ?string $body, array $headers): array
    {
        if ($this->transport !== null) return ($this->transport)($url, $body, $headers);
        $curl = curl_init($url); $data = ''; $retry = 300;
        curl_setopt_array($curl, [CURLOPT_FOLLOWLOCATION=>false, CURLOPT_CONNECTTIMEOUT=>3, CURLOPT_TIMEOUT=>12,
            CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS, CURLOPT_PROXY=>'', CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_HTTPHEADER=>$headers, CURLOPT_HEADERFUNCTION=>static function ($handle, string $line) use (&$retry): int {
                if (preg_match('/^Retry-After:\s*(\d+)/i', $line, $m)) $retry = max(60, min(86400, (int)$m[1]));
                return strlen($line);
            }, CURLOPT_WRITEFUNCTION=>static function ($handle, string $chunk) use (&$data): int {
                if (strlen($data) + strlen($chunk) > 8 * 1024 * 1024) return 0;
                $data .= $chunk; return strlen($chunk);
            }]);
        if ($body !== null) curl_setopt_array($curl, [CURLOPT_POST=>true, CURLOPT_POSTFIELDS=>$body]);
        if (curl_exec($curl) === false) throw new SubsplashException('Subsplash did not respond. The current giving history is unchanged.');
        return ['status'=>(int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE), 'body'=>$data, 'retry_after'=>$retry];
    }

    private function decode(array $response): array
    {
        $status = $response['status'];
        if ($status === 429) throw new SubsplashException('Subsplash rate limit reached. The sync will retry automatically.', max(60, min(86400, (int)($response['retry_after'] ?? 300))));
        if ($status === 401 || $status === 403) throw new SubsplashException('Subsplash access was denied. Check the credentials and Giving/People permissions.', 3600);
        if ($status !== 200) throw new SubsplashException('Subsplash returned an unsuccessful response. The current giving history is unchanged.');
        try { $value = json_decode($response['body'], true, 64, JSON_THROW_ON_ERROR); }
        catch (JsonException) { throw new SubsplashException('Subsplash returned invalid data. The current giving history is unchanged.'); }
        if (!is_array($value)) throw new SubsplashException('Subsplash returned an invalid response.');
        return $value;
    }

    public function get(string $path, array $query): array
    {
        if (!in_array($path, ['/donations/v1/donations', '/people/v1/profiles', '/donations/v1/recurring-donations', '/payments/v1/funds'], true)) throw new LogicException('Unsupported Subsplash resource.');
        for ($attempt = 0; $attempt < 2; ++$attempt) {
            $this->retry = $attempt > 0;
            if (empty($this->credentials['token']) || ($this->credentials['expires_at'] ?? 0) <= time() + 30) {
                $token = $this->decode($this->request('https://api.subsplash.com/tokens/v1/token', http_build_query([
                    'grant_type'=>'client_credentials', 'client_id'=>$this->clientId, 'client_secret'=>$this->credentials['secret'],
                ]), ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json']));
                if (!is_string($token['access_token'] ?? null) || preg_match('/[\r\n]/', $token['access_token']) || strlen($token['access_token']) > 16384
                    || !is_numeric($token['expires_in'] ?? null) || (int)$token['expires_in'] < 1) throw new SubsplashException('Subsplash returned an invalid access token.');
                $this->credentials['token'] = $token['access_token'];
                $this->credentials['expires_at'] = time() + min(86400, (int)$token['expires_in']);
            }
            $response = $this->request('https://core.subsplash.com'.$path.'?'.http_build_query($query), null,
                ['Accept: application/hal+json', 'Collection-Total: include', 'Authorization: Bearer '.$this->credentials['token']]);
            if ($response['status'] === 401 && $attempt === 0) { unset($this->credentials['token']); continue; }
            return $this->decode($response);
        }
        throw new SubsplashException('Subsplash authentication failed.');
    }
}

function subsplashUuid(mixed $value): string
{
    if (!is_string($value) || !preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/i', $value)) throw new SubsplashException('Subsplash returned an invalid record ID.');
    return strtolower($value);
}

/** Validate completeness instead of accepting a malformed/partial page as end-of-data. */
function subsplashCollection(array $response, string $kind): array
{
    $rows = $response['_embedded'][$kind] ?? null;
    $total = $response['total'] ?? null;
    if (!is_array($rows) || !array_is_list($rows) || count($rows) > 100 || !is_int($total) || $total < 0 || $total > 100000
        || (isset($response['count']) && $response['count'] !== count($rows))) throw new SubsplashException('Subsplash returned an incomplete collection or exceeded the 100,000-record sync limit.');
    return [$rows, $total];
}

/** Ignore unusable optional fields independently. Never turn a malformed name into "Array" or truncate it over a good one. */
function subsplashDonorIdentity(array $row): array
{
    $email = is_string($row['email'] ?? null) ? strtolower(trim($row['email'])) : '';
    $data = ['email'=>strlen($email) <= 254 && filter_var($email,FILTER_VALIDATE_EMAIL) ? $email : ''];
    foreach (['first_name','last_name'] as $key) {
        $name = $row[$key] ?? '';
        $data[$key] = is_string($name) && mb_check_encoding($name,'UTF-8') && !preg_match('/[\x00-\x1f\x7f]/',$name)
            && mb_strlen(trim($name)) <= 100 ? trim($name) : '';
    }
    return $data;
}

function subsplashProfileData(array $row): array
{
    return subsplashDonorIdentity($row) + subsplashProfileDetails($row);
}

/** Optional contact details never turn a valid gift into a failed download. */
function subsplashProfileDetails(array $row): array
{
    $details = ['address'=>null,'phone'=>''];
    $address = $row['_embedded']['address'] ?? null;
    if (is_array($address) && empty($address['deleted_at']) && (!isset($address['org_key']) || $address['org_key'] === ($row['org_key'] ?? null)) && is_string($address['street'] ?? null) && trim($address['street']) !== '') {
        $lines = preg_split('/\R/u', trim($address['street']));
        $parts = ['address1'=>array_shift($lines),'address2'=>implode(', ', $lines),'city'=>$address['city']??'',
            'region'=>$address['state']??'','postal_code'=>$address['postal_code']??'','country'=>$address['country']??''];
        if (count(array_filter($parts, static fn($value) => !is_string($value) || mb_strlen($value) > 300 || preg_match('/[\x00-\x1f\x7f]/', $value))) === 0) $details['address'] = $parts;
    }
    $number = $row['phone_number'] ?? null;
    if (is_array($number) && is_string($number['country']['calling_code'] ?? null) && is_string($number['significant'] ?? null)) {
        $phone = $number['country']['calling_code'].$number['significant'];
        if (preg_match('/^\+[1-9][0-9]{7,14}$/D', $phone)) $details['phone'] = $phone;
    }
    if ($details['phone'] === '' && is_string($row['phone'] ?? null) && preg_match('/^\+?[0-9]{7,15}$/D', $row['phone'])) $details['phone'] = $row['phone'];
    return $details;
}

/** Only retain the reporting category, never an instrument ID, description or digits. */
function subsplashPaymentMethod(array $row): ?string
{
    foreach ([$row['instrument_type'] ?? null, $row['_embedded']['instrument']['type'] ?? null] as $type) {
        if (!is_string($type) || trim($type)==='') continue;
        return match (strtolower(trim($type))) {
            'visa','mastercard','american express','discover','jcb','diners club','card'=>'card',
            'ach'=>'ach', 'check'=>'check', 'cash'=>'cash',
            default=>'other',
        };
    }
    return null;
}

/** Processed USD gifts and the dashboard-only details of pending ACH payments. */
function subsplashGift(array $row, string $org): array
{
    $id = subsplashUuid($row['id'] ?? null);
    if (($row['org_key'] ?? null) !== $org) throw new SubsplashException('Subsplash returned data for a different organization.');
    $status = is_string($row['status'] ?? null) ? strtolower(trim($row['status'])) : '';
    $gift = ['id'=>$id, 'profile_id'=>null, 'donated_at'=>null, 'amount'=>null, 'status'=>$status, 'reason'=>''];
    $method = subsplashPaymentMethod($row);
    $pendingAch = $status === 'pending' && $method === 'ach';
    if (!$pendingAch && !in_array($status, AUDIENCE_PROCESSED_DONATION_STATUSES, true)) {
        if (!in_array($status, ['pending','failed','refunded','partial refund','disputed','deleted'], true)) {
            throw new SubsplashException('Subsplash returned an unknown donation status.');
        }
        return $gift;
    }
    // Subsplash omits this optional HAL relationship when a donation has no refunds,
    // even with include=refunds. Present refunds still exclude a processed gift. Malformed
    // relationship data must never be treated as an empty refund list.
    $embedded = $row['_embedded'] ?? [];
    if (!is_array($embedded)) throw new SubsplashException('Subsplash returned invalid donation details.');
    $refunds = array_key_exists('refunds', $embedded) ? $embedded['refunds'] : [];
    if (!is_array($refunds) || !array_is_list($refunds)) throw new SubsplashException('Subsplash returned invalid refund information.');
    if ($refunds) { $gift['reason'] = 'Refunded gifts are excluded from giving totals.'; return $gift; }
    $money = $row['total_amount'] ?? []; $fee = $row['total_fee'] ?? [];
    if (($money['currency'] ?? null) !== 'USD' || ($fee['currency'] ?? null) !== 'USD') {
        $gift['reason'] = 'Only USD donations can be included.'; return $gift;
    }
    if (!is_int($money['value'] ?? null) || !is_int($fee['value'] ?? null) || $money['value'] < 0 || $fee['value'] < 0
        || $money['value'] > 999999999999 || $fee['value'] > $money['value']) throw new SubsplashException('Subsplash returned an invalid donation amount.');
    $net = $money['value'] - $fee['value'];
    if ($net === 0) { $gift['reason'] = 'The donation has no positive net amount.'; return $gift; }
    if (isset($embedded['profile']['org_key']) && $embedded['profile']['org_key'] !== $org) {
        throw new SubsplashException('Subsplash returned a donation owner for a different organization.');
    }
    $profile = $embedded['profile']['id'] ?? null;
    // A gift can lack a donor. Keep its financial details in the snapshot.
    // Publication to a connection still requires a matched profile.
    if ($profile !== null) $gift['profile_id'] = subsplashUuid($profile);
    $date = $row['auth_date'] ?? '';
    if (!is_string($date) || !preg_match('/(?:Z|[+-]\d{2}:?\d{2})$/D', $date)) throw new SubsplashException('Subsplash returned a donation timestamp without a UTC offset.');
    try { $gift['donated_at'] = audienceDonationTimestamp($date, '', 'UTC'); }
    catch (InvalidArgumentException) { throw new SubsplashException('Subsplash returned an invalid donation timestamp.'); }
    // Only positive posted amounts enter contact history and trigger donation events.
    // Keep pending ACH in the snapshot with exact gross and fee cents until it clears.
    if (!$pendingAch) $gift['amount'] = intdiv($net, 100).'.'.str_pad((string)($net % 100), 2, '0', STR_PAD_LEFT);
    $gift['gross_cents'] = $money['value'];
    $gift['fee_cents'] = $fee['value'];
    $gift['payment_method'] = $method;
    $gift['frequency'] = in_array($row['frequency'] ?? '', ['one_time','recurring'], true) ? $row['frequency'] : null;
    // A donor may have multiple independent recurring plans, including ones for the same amount.
    $gift['recurring_id'] = $gift['frequency'] === 'recurring' && isset($embedded['recurring']['id'])
        ? subsplashUuid($embedded['recurring']['id']) : null;
    $gift['designations'] = subsplashDesignations($row, $money['value']);
    return $gift;
}

/** Preserve actual split allocations. Never attribute the entire gift to each fund. */
function subsplashDesignations(array $row, ?int $expected = null): ?string
{
    $parts = $row['designations'] ?? [];
    if (!is_array($parts) || !array_is_list($parts) || !$parts) return null;
    $result = [];
    foreach ($parts as $part) {
        $amount = $part['amount'] ?? null;
        if (($amount['currency'] ?? null) !== 'USD' || !is_int($amount['value'] ?? null)
            || $amount['value'] < 0 || $amount['value'] > 999999999999) return null;
        try { $id = subsplashUuid($part['fund'] ?? null); }
        catch (SubsplashException) { return null; }
        $result[$id] = ($result[$id] ?? 0) + $amount['value'];
    }
    if ($expected !== null && array_sum($result) !== $expected) return null;
    return json_encode($result, JSON_THROW_ON_ERROR);
}
