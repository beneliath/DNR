<?php
declare(strict_types=1);

require_once __DIR__.'/audience_summary_address.php';

/** Offline GeoNames lookups. See data/analytics-us-locations.txt for source and attribution. */
final class AudienceAiLocations
{
    private array $postal = [];
    private array $cities = [];
    private array $states = [];

    public static function index(): self
    {
        static $index;
        return $index ??= new self();
    }

    private function __construct()
    {
        foreach (addressRegionChoices('US') as $code => $state) {
            $this->states[strtolower($code)] = $this->states[strtolower($state['name'])] = $code;
        }
        $stream = gzopen(__DIR__.'/data/analytics-us-locations.tsv.gz', 'rb');
        if (!$stream) throw new RuntimeException('The location index is unavailable.');
        try {
            while (($line = gzgets($stream)) !== false) {
                [$zip, $city, $state, $lat, $lon] = explode("\t", rtrim($line));
                $point = [$city.', '.$state, (float)$lat, (float)$lon];
                if ($zip !== '') $this->postal[$zip] = $point;
                else $this->cities[self::name($city)][$state] = $point;
            }
        } finally {
            gzclose($stream);
        }
    }

    private static function name(string $text): string
    {
        $key = aiCoachNormalize(str_replace(["'", '’', '.'], '', $text));
        return preg_replace(['/\bsaint\b/', '/\bfort\b/', '/\bmount\b/'], ['st', 'ft', 'mt'], $key);
    }

    /** The state qualifies the reference city only. Never filter candidates to that state. */
    public function origin(string $question, ?string $stateHint = null): array
    {
        if (preg_match('/(?<![\d.])(-?\d{1,2}\.\d+)\s*,\s*(-?\d{1,3}\.\d+)\b/', $question, $match)
            && abs((float)$match[1]) <= 90 && abs((float)$match[2]) <= 180) {
            return [$match[1].', '.$match[2], (float)$match[1], (float)$match[2]];
        }
        $text = self::name($question);
        if (preg_match_all('/\b(\d{5})\b/', $text, $matches)) {
            if (count(array_unique($matches[1])) !== 1) throw new InvalidArgumentException('Which single ZIP code should I measure from?');
            $zip = $matches[1][0];
            if (!isset($this->postal[$zip])) throw new InvalidArgumentException("I couldn’t locate ZIP $zip. What US city and state should I use?");
            [$label, $lat, $lon] = $this->postal[$zip];
            return ["$label $zip", $lat, $lon];
        }
        $words = explode(' ', $text);
        $places = [];
        for ($i = 1; $i < count($words); ++$i) {
            for ($n = min(3, count($words)-$i); $n > 0; --$n) {
                $state = $this->states[implode(' ', array_slice($words, $i, $n))] ?? null;
                if (!$state) continue;
                for ($j = max(0, $i-7); $j < $i; ++$j) {
                    $city = implode(' ', array_slice($words, $j, $i-$j));
                    if (isset($this->cities[$city][$state])) {
                        $places[$city.' '.$state] = $this->cities[$city][$state];
                        break 2;
                    }
                }
            }
        }
        if (count($places) === 1) return reset($places);
        if ($places) throw new InvalidArgumentException('Which single city and state should I measure from?');
        // Unqualified names must identify a single location. Never guess between states.
        $candidates = preg_split('/\b(?:near|to|around|of|from|in|about|visiting|closest|nearest)\s+/', $text);
        foreach (array_reverse($candidates) as $candidate) {
            $city = trim(preg_split('/\s+(?:and|this|next|tomorrow|today|who|show|how|please|by)\b/', $candidate, 2)[0]);
            $matches = $this->cities[$city] ?? [];
            if ($stateHint && isset($matches[$stateHint])) return $matches[$stateHint];
            if (count($matches) === 1) return reset($matches);
            if ($matches) {
                $options = count($matches) <= 5 ? ' ('.implode(', ', array_keys($matches)).')' : '';
                throw new InvalidArgumentException('Which state'.$options.' should I use for '.explode(',', reset($matches)[0])[0].'? You can also give a ZIP code.');
            }
        }
        throw new InvalidArgumentException('What US city and state or five-digit ZIP code should I measure from?');
    }

    /** Prefer the mailing ZIP, falling back to a known city and state. Never use interaction IPs. */
    public function address(string $value): ?array
    {
        if (trim($value) === '') return null;
        // Some imports use double spaces, others put the entire address in field one.
        if (!str_contains($value, "\n") && substr_count($value, '  ') === 5) {
            $legacy = explode('  ', $value);
            if (trim($legacy[2]) !== '' && normalizeAddressRegion('US', $legacy[3]))
                $value = implode("\n", $legacy);
        }
        $parts = audienceAddressParts($value);
        if (substr_count($value, "\n") >= 3) {
            $country = normalizeAddressCountryCode($parts['country']);
            if (!in_array($country, ['', 'US'], true)) return null;
            $region = trim($parts['region']);
            $city = $parts['city'];
            $postal = trim($parts['postal_code']);
        } else {
            $line = trim(preg_replace('/[\s,]+(?:U\.?S\.?(?:A\.?)?|United States(?: of America)?)\s*$/i', '', trim($value)));
            $country = $line !== trim($value) ? 'US' : '';
            $postal = '';
            if (preg_match('/\b(\d{5})(?:[- ]\d{4})?$/D', $line, $match)) {
                $postal = $match[1];
                $line = rtrim(substr($line, 0, -strlen($match[0])), " ,\t\r\n");
            }
            $words = explode(' ', self::name($line));
            $region = $city = '';
            for ($n = min(3, count($words)); $n > 0; --$n) {
                $region = $this->states[implode(' ', array_slice($words, -$n))] ?? '';
                if ($region !== '') {
                    $city = implode(' ', array_slice($words, 0, -$n));
                    break;
                }
            }
            if ($region === '' && $line !== '' && $country !== 'US') return null;
            if ($region && str_contains($line, ',')) {
                $name = preg_quote(addressRegionName('US', $region), '/');
                $before = preg_replace('/[\s,]+(?:'.$region.'|'.$name.')$/i', '', $line);
                if ($before !== $line) {
                    $segments = explode(',', $before);
                    $city = trim(end($segments));
                }
            }
        }
        $state = $this->states[self::name($region)] ?? '';
        if ($region !== '' && $state === '' && $country !== 'US') return null;
        if (preg_match('/^(\d{5})(?:[- ]\d{4})?$/D', $postal, $match) && isset($this->postal[$match[1]])) {
            $point = $this->postal[$match[1]];
            if ($state === '' || str_ends_with($point[0], ', '.$state)) return $point;
        }
        return $this->cities[self::name($city)][$state] ?? null;
    }

    /** Haversine distance on a sphere with mean Earth radius in miles. */
    public static function miles(array $a, array $b): float
    {
        $h = sin(deg2rad($a[1]-$b[1])/2)**2 + cos(deg2rad($a[1])) * cos(deg2rad($b[1])) * sin(deg2rad($a[2]-$b[2])/2)**2;
        return 2 * 3958.7613 * asin(sqrt(min(1, $h)));
    }
}
