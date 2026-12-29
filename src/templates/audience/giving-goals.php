<?php
$goals = audienceJson($audience['settings_json'] ?? '{}')['giving_goals'] ?? [];
$targets = ['monthly'=>['Monthly Net Goal','mtd'], 'annual'=>['Annual Net Goal','ytd']];
?>
<section id="giving-goals" aria-label="Giving Goals">
    <?php if ($goals): ?>
    <div class="giving-goal-grid">
        <?php foreach ($targets as $key=>[$label,$field]):
            if (empty($goals[$key])) continue;
            $actual=(int)$g['summary'][$field];
            $goal=(int)$goals[$key];
            $progress=givingGoalProgress($actual,$goal,$w['today'],$key==='annual');
        ?>
        <div>
            <div class="giving-goal-amount">
                <b><?= $label ?></b>
                <span><?= givingUsd($actual) ?> of <?= givingUsd($goal) ?></span>
                <strong><?= number_format($progress['percent'],1) ?>%</strong>
            </div>
            <progress aria-label="<?= $label ?>" value="<?= min($actual,$goal) ?>" max="<?= $goal ?>"></progress>
            <small>Projected at current pace · <?= givingUsd($progress['projected']) ?> (<?= number_format($progress['projectedPercent'],1) ?>%)</small>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?php if ($canManage && isset($audience['version'],$csrf)): ?>
    <details class="giving-goal-settings"<?= !empty($saveGoals) ? ' open' : '' ?>>
        <summary><?= $goals ? 'Edit Giving Goals' : 'Set Giving Goals' ?></summary>
        <p class="audience-help">These targets apply to this audience each month and year. Leave a field blank to remove that goal. Projections use average net giving per calendar day through today.</p>
        <form method="post" action="<?= $h($url($givingParams)) ?>">
            <?= $csrf ?>
            <input type="hidden" name="action" value="save_giving_goals">
            <input type="hidden" name="version" value="<?= (int)$audience['version'] ?>">
            <?php foreach ($targets as $key=>[$label]):
                $amount = isset($goals[$key]) ? number_format($goals[$key]/100,2,'.','') : '';
                if (!empty($saveGoals) && is_string($_POST[$key]??null)) $amount=$_POST[$key];
            ?>
            <label><?= $label ?> (USD)<input type="text" name="<?= $key ?>" inputmode="decimal" maxlength="40" value="<?= $h($amount) ?>"></label>
            <?php endforeach; ?>
            <button data-pending-reminder="giving-goals-save-goals" type="submit" class="primary">Save Goals</button>
        </form>
    </details>
    <?php endif; ?>
</section>
