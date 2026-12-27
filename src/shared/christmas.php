<?php
declare(strict_types=1);

// Off by default. Set DNR_CHRISTMAS to the requested December year for one season.
function christmasDecorationsActive(?DateTimeImmutable $now = null): bool
{
    $year = getenv('DNR_CHRISTMAS');
    if ($year === false || !preg_match('/^[1-9][0-9]{3}$/D', $year)) return false;
    $date = ($now ?? new DateTimeImmutable())->setTimezone(new DateTimeZone('America/Chicago'))->format('Y-m-d');
    return $date >= $year.'-12-01' && $date < ((int)$year + 1).'-01-06';
}
