<?php
declare(strict_types=1);

require_once __DIR__.'/audience_rules.php';
require_once __DIR__.'/shared/addresses.php';

/** Names, custom fields and GeoIP labels can themselves contain an email address. */
function audienceSummaryLabel(mixed $value): string
{
    if (!is_string($value) || str_contains($value, '@')) return '';
    return trim(preg_replace('/\s+/u', ' ', $value) ?? '');
}

function audienceSummaryAddress(mixed $value): array
{
    $parts = audienceAddressParts($value);
    $city = audienceSummaryLabel($parts['city']);
    $state = audienceSummaryLabel($parts['region']);
    if ($city !== '' || $state !== '' || !is_string($value) || str_contains($value, "\n")) {
        return [$city, $state];
    }

    // Older Mailchimp imports have a single mailing line. Only use a recognizable
    // state before a ZIP and a city separable from the street.
    static $statePattern;
    if ($statePattern === null) {
        $states = addressRegionChoices('US');
        $names = array_merge(array_keys($states), array_column($states, 'name'));
        $statePattern = '/\b('.implode('|', array_map(static fn(string $name): string => preg_quote($name, '/'), $names)).')\s+\d{5}(?:-\d{4})?\b/i';
    }
    if (!preg_match($statePattern, $value, $match, PREG_OFFSET_CAPTURE)) {
        return ['', ''];
    }
    $state = normalizeAddressRegion('US', $match[1][0]);
    if (!$state) return ['', ''];
    $beforeState = rtrim(substr($value, 0, $match[1][1]), " ,\t");
    $segments = explode(',', $beforeState);
    $lastPart = trim(end($segments));
    $streetType = '(?:street|st|avenue|ave|road|rd|drive|dr|lane|ln|court|ct|boulevard|blvd|circle|cir|way|parkway|pkwy)';
    if (preg_match('/(?:\b'.$streetType.'\.?|\bP\.?O\.?\s+Box\s+\d+)\s+(\p{L}[\p{L} .\'’\-]*)$/iuD', $lastPart, $match)
        && preg_match('/\d/', $lastPart)) {
        $city = $match[1];
    } elseif (preg_match('/^\p{L}[\p{L} .\'’\-]*$/uD', $lastPart) && !preg_match('/\b'.$streetType.'\.?$/iuD', $lastPart)) {
        $city = $lastPart;
    }
    return [audienceSummaryLabel($city), $state];
}
