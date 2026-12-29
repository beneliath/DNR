<section class="campaign-delivery-card campaign-giving" id="giving-response" aria-labelledby="campaign-giving-title">
    <header class="section-title">
        <h2 id="campaign-giving-title">Giving Response</h2>
        <form method="get" action="audience.php#giving-response" class="audience-actions" data-giving-filters>
            <?php audienceInputs(['view'=>'campaign-delivery','id'=>$id]); ?>
            <label>Attribution Window
                <select name="giving_days"><?php foreach (AUDIENCE_RESPONSE_WINDOWS as $days=>$label): ?>
                    <option value="<?= $days ?>"<?= $givingDays===$days?' selected':'' ?>><?= $label ?></option>
                <?php endforeach; ?></select>
            </label>
            <button data-pending-reminder="campaign-giving-filter" class="audience-button" type="submit">Apply</button>
        </form>
    </header>
    <p class="audience-help">Each window starts at a confirmed delivery or a tracked click. Each gift counts once per column. Columns can overlap, so don’t add them together. Timing alone cannot establish that this email caused a gift.</p>
    <?php if (empty($draft['tracking']['clicks']) && empty($draft['tracking']['plain_clicks'])): ?>
        <p class="audience-notice">Click tracking was off for this email. Giving after a click cannot be measured.</p>
    <?php endif; ?>
    <div class="campaign-giving-columns">
        <?php foreach ($givingResponse as $kind=>$row):
            $deliveryBasis=$kind==='delivery';
            $basis=$deliveryBasis?'Delivered Emails':'Unique Clickers';
            $metrics=[
                $basis=>number_format($row['audience']),
                'Donors'=>number_format($row['donors']),
                'Donations'=>number_format($row['gifts']),
                'First-Time Donors'=>number_format($row['first']),
                'New Recurring Donors'=>number_format($row['recurring']),
            ];
            if ($deliveryBasis) $metrics['Net per Delivered Email']=givingUsd($row['per_email']);
            else $metrics['Click-to-Donation Rate']=$row['conversion']===null?'—':number_format($row['conversion'],1).'%';
        ?>
        <section>
            <h3><?= $row['label'] ?></h3>
            <strong><?= $row['audience']?givingUsd($row['cents']):'—' ?> <small>Net USD</small></strong>
            <dl><?php foreach ($metrics as $label=>$value): ?>
                <div><dt><?= $label ?></dt><dd><?= $label===$basis || $row['audience']?$value:'—' ?></dd></div>
            <?php endforeach; ?></dl>
        </section>
        <?php endforeach; ?>
    </div>
    <p class="audience-help">Known bots, bounces and rejected messages are excluded. Recurring donors are counted by the start of a synced commitment.<?= isset($givingResponse['donate'])?' Donate clicks use the exact destinations saved in Donate blocks.':' Add a Donate block to a future email to measure its giving links separately.' ?></p>
</section>
