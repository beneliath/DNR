<?php
declare(strict_types=1);

/** Shared net USD targets, in cents. A blank target disables that progress bar. */
function givingGoalAmounts(array $input): array
{
    $goals = [];
    foreach (['monthly','annual'] as $key) {
        $amount = audienceText($input, $key, 40);
        if ($amount === '') continue;
        try {
            $goals[$key] = (int)str_replace('.', '', audienceDonationAmount($amount));
        } catch (InvalidArgumentException) {
            throw new InvalidArgumentException('Enter a positive '.$key.' goal in USD with up to two decimal places, or leave it blank.');
        }
    }
    return $goals;
}

function saveGivingGoals(AudienceStore $store, array $input): void
{
    if (!isset($input['monthly'],$input['annual'])) throw new InvalidArgumentException('Provide both goal fields.');
    $goals = givingGoalAmounts($input);
    $version = \Dnr\Http\RequestInput::positiveInt($input,'version');
    $store->transaction(static function() use ($store,$goals,$version) {
        $row = $store->one('SELECT settings_json,version FROM marketing_audiences WHERE id=? FOR UPDATE',[$store->audienceId]);
        if (!$row || $version !== (int)$row['version']) {
            throw new InvalidArgumentException('The audience settings changed. Reload the dashboard before saving goals.');
        }
        $settings = audienceJson($row['settings_json']);
        if ($goals) $settings['giving_goals'] = $goals;
        else unset($settings['giving_goals']);
        $store->write('UPDATE marketing_audiences SET settings_json=?, version=version+1 WHERE id=?',
            [json_encode($settings,JSON_THROW_ON_ERROR),$store->audienceId]);
    });
}

/** Include today as one calendar day, irrespective of DST or the time of the visit. */
function givingGoalProgress(int $actual, int $goal, DateTimeImmutable $today, bool $annual): array
{
    $days = $annual ? 365+(int)$today->format('L') : (int)$today->format('t');
    $elapsed = $annual ? 1+(int)$today->format('z') : (int)$today->format('j');
    $projected = (int)round($actual*$days/$elapsed);
    return ['percent'=>100*$actual/$goal, 'projected'=>$projected, 'projectedPercent'=>100*$projected/$goal];
}
