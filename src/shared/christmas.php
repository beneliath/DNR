<?php
declare(strict_types=1);

// One season only. Set DNR_CHRISTMAS=0 to put away the decorations early.
function christmasDecorationsActive(?DateTimeImmutable $now = null): bool
{
    if (getenv('DNR_CHRISTMAS') === '0') return false;
    $date = ($now ?? new DateTimeImmutable())->setTimezone(new DateTimeZone('America/Chicago'))->format('Y-m-d');
    return $date >= '2026-12-01' && $date < '2027-01-06';
}
