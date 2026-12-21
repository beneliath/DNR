<?php
declare(strict_types=1);

const AUDIENCE_RESPONSE_WINDOWS = [1=>'24 Hours',3=>'3 Days',7=>'7 Days',14=>'14 Days',30=>'30 Days'];
const AUDIENCE_CONTACT_GIVING_UNPAGED_LIMIT = 25;
// A pending transfer has already been processed. A pending payment has not.
const AUDIENCE_PROCESSED_DONATION_STATUSES = ['paid', 'batched', 'transfer pending', 'transfer_pending'];

function audienceResponseDays(array $input): int
{
    $days = \Dnr\Http\RequestInput::positiveInt($input, 'giving_days');
    return isset(AUDIENCE_RESPONSE_WINDOWS[$days]) ? $days : 7;
}

function givingUsd(?int $cents): string
{
    return $cents === null ? '—' : '$'.number_format(intdiv($cents,100)).'.'.sprintf('%02d',$cents%100);
}

/** Keep imported money exact, including formatted dollar amounts. */
function audienceDonationAmount(string $value): string
{
    $value = trim($value);
    if (!preg_match('/^\$?\s*((?:[0-9]+|[0-9]{1,3}(?:,[0-9]{3})+))(?:\.([0-9]{1,2}))?$/D', $value, $match)) {
        throw new InvalidArgumentException('Enter a positive donation amount in USD with up to two decimal places.');
    }
    $whole = ltrim(str_replace(',', '', $match[1]), '0') ?: '0';
    $fraction = str_pad($match[2] ?? '', 2, '0');
    if (strlen($whole) > 10 || ($whole === '0' && $fraction === '00')) {
        throw new InvalidArgumentException('Enter a donation amount between $0.01 and $9,999,999,999.99.');
    }
    return $whole . '.' . $fraction;
}

/** Dates without an offset use the explicitly selected import/editor timezone. */
function audienceDonationTimestamp(string $date, string $time, string $timezone): string
{
    if (!in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
        throw new InvalidArgumentException('Choose a valid donation time zone.');
    }
    $value = trim($date) . (trim($time) === '' ? '' : ' ' . trim($time));
    // Some exports append an abbreviation after their authoritative numeric offset.
    $value = preg_replace('/([+-][0-9]{2}:?[0-9]{2})\s+[A-Z]{2,5}$/D', '$1', $value);
    if (!preg_match('/^(\d{4}-\d{2}-\d{2}|\d{1,2}\/\d{1,2}\/\d{4})(?:[ T](\d{2}:\d{2})(?::(\d{2})(\.\d{1,6})?)?\s*(Z|[+-]\d{2}:?\d{2})?)?$/D', $value, $parts)) {
        throw new InvalidArgumentException('Use YYYY-MM-DD or MM/DD/YYYY, with an optional time and UTC offset. Map a separate time column together with its date column.');
    }
    $day = $parts[1];
    if (str_contains($day, '/')) {
        [$month, $dayOfMonth, $year] = explode('/', $day);
        $day = sprintf('%04d-%02d-%02d', (int)$year, (int)$month, (int)$dayOfMonth);
    }
    $clock = ($parts[2] ?? '00:00') . ':' . (($parts[3] ?? '') ?: '00');
    $fraction = ($parts[4] ?? '') ?: '.000000';
    $offset = $parts[5] ?? '';
    if ($offset !== '' && $offset !== 'Z') {
        $digits = str_replace(':', '', substr($offset, 1));
        if ((int)substr($digits, 0, 2) > 14 || (int)substr($digits, 2, 2) > 59
            || ((int)substr($digits, 0, 2) === 14 && substr($digits, 2, 2) !== '00')) {
            throw new InvalidArgumentException('Enter a valid donation UTC offset.');
        }
    }
    $normalized = $day . ' ' . $clock . $fraction . $offset;
    $format = '!Y-m-d H:i:s.u' . ($offset === '' ? '' : 'P');
    $instant = DateTimeImmutable::createFromFormat($format, $normalized, new DateTimeZone($timezone));
    $errors = DateTimeImmutable::getLastErrors();
    if (!$instant || ($errors && ($errors['warning_count'] || $errors['error_count']))
        || $instant->format('Y-m-d H:i:s') !== $day . ' ' . $clock) {
        throw new InvalidArgumentException('Enter a valid donation date and time.');
    }
    $utc = $instant->setTimezone(new DateTimeZone('UTC'));
    if ($utc->format('Y') < '1000' || $utc->format('Y') > '9999') {
        throw new InvalidArgumentException('Enter a donation date between years 1000 and 9999.');
    }
    return $utc->format('Y-m-d H:i:s.u');
}

function audienceImportDonation(array $mapped, array $params): ?array
{
    if (!array_key_exists('donation_amount', $mapped)) return null;
    if (array_key_exists('donation_status', $mapped)
        && !in_array(strtolower(trim($mapped['donation_status'])), AUDIENCE_PROCESSED_DONATION_STATUSES, true)) return null;
    $date = trim($mapped['donation_date'] ?? '');
    $amount = trim($mapped['donation_amount']);
    if ($date === '' && $amount === '' && trim($mapped['donation_time'] ?? '') === '') return null;
    return [
        'donated_at' => audienceDonationTimestamp($date, $mapped['donation_time'] ?? '', $params['donation_timezone']),
        'amount' => audienceDonationAmount($amount),
    ];
}

trait AudienceGiving
{
    public function givingSummary(int $personId): array
    {
        $this->person($personId);
        return $this->one('SELECT COUNT(*) total, COALESCE(SUM(amount),0.00) amount FROM marketing_donations WHERE contact_id=?', [$personId]);
    }

    /** Locate an Overview gift in the same order used by Giving History. */
    public function activityDonations(int $personId, int $donationId, bool $managed, string $direction): array
    {
        $this->person($personId);
        $order = $direction === 'asc' ? 'ASC' : 'DESC';
        $ranked = "SELECT id,source,donated_at,amount,ROW_NUMBER() OVER (ORDER BY donated_at $order,id $order) AS row_num
            FROM marketing_donations WHERE contact_id=?";
        $gift = $this->one("SELECT id,row_num FROM ($ranked) history WHERE id=?", [$personId,$donationId]);
        if ($gift) return [$gift];
        if (!$managed) return [];

        // The first Subsplash sync replaced imported gifts. Old activity retains the
        // original ID, UTC timestamp and amount. Keep ties visible rather than guessing.
        $event = $this->one("SELECT details_json FROM marketing_contact_events
            WHERE contact_id=? AND event_type='donation_added' AND details_json->>'$.donation_id'=?
            ORDER BY id DESC LIMIT 1", [$personId,(string)$donationId]);
        if (!$event) return [];
        $details = audienceJson($event['details_json']);
        if (!isset($details['donated_at'],$details['amount'])) return [];
        return $this->all("SELECT id,row_num FROM ($ranked) history
            WHERE source='Subsplash' AND donated_at=? AND amount=? ORDER BY row_num",
            [$personId,$details['donated_at'],$details['amount']]);
    }

    /** Lock the connection before checking duplicates, including concurrent imports. */
    public function saveDonation(int $personId, array $donation, int $id = 0, int $version = 0, bool $import = false): bool
    {
        return $this->transaction(function () use ($personId, $donation, $id, $version, $import) {
            if (subsplashGivingManaged($this,true)) throw new InvalidArgumentException('Subsplash manages giving history. Make donation changes in Subsplash.');
            $this->person($personId, true);
            $amount = audienceDonationAmount(audienceText($donation, 'amount', 50));
            $at = audienceDonationTimestamp(audienceText($donation, 'donated_at', 100), '', 'UTC');
            if ($id) {
                $previous = $this->one('SELECT * FROM marketing_donations WHERE id=? AND contact_id=? FOR UPDATE', [$id, $personId]);
                if (!$previous || (int)$previous['version'] !== $version) {
                    throw new InvalidArgumentException('This donation changed. Reload before editing.');
                }
            }
            $duplicate = $this->one('SELECT id FROM marketing_donations WHERE contact_id=? AND donated_at=? AND amount=? AND id<>?', [$personId, $at, $amount, $id]);
            if ($duplicate) {
                if ($import) return false;
                throw new InvalidArgumentException('A donation with this date, time, and amount already exists for this connection.');
            }
            if ($id) {
                $this->write('UPDATE marketing_donations SET donated_at=?,amount=?,actor_label=?,version=version+1 WHERE id=? AND contact_id=?', [$at, $amount, $this->actorLabel, $id, $personId]);
            } else {
                $this->write('INSERT INTO marketing_donations (contact_id,donated_at,amount,source,actor_label) VALUES (?,?,?,?,?)', [$personId, $at, $amount, $import ? 'Import' : 'Manual Entry', $this->actorLabel]);
                $id = (int)$this->db->insert_id;
            }
            $this->write('UPDATE marketing_contacts SET version=version+1 WHERE id=?', [$personId]);
            $this->event($personId, isset($previous) ? 'donation_updated' : 'donation_added', ['donation_id'=>$id, 'donated_at'=>$at, 'amount'=>$amount, 'currency'=>'USD']);
            return true;
        });
    }

    public function deleteDonation(int $personId, int $id, int $version): void
    {
        $this->transaction(function () use ($personId, $id, $version) {
            if (subsplashGivingManaged($this,true)) throw new InvalidArgumentException('Subsplash manages giving history. Make donation changes in Subsplash.');
            $this->person($personId, true);
            $this->write('DELETE FROM marketing_donations WHERE id=? AND contact_id=? AND version=?', [$id, $personId, $version]);
            if ($this->db->affected_rows !== 1) throw new InvalidArgumentException('This donation changed. Reload before deleting it.');
            $this->write('UPDATE marketing_contacts SET version=version+1 WHERE id=?', [$personId]);
            $this->event($personId, 'donation_deleted', ['donation_id'=>$id]);
        });
    }
}
