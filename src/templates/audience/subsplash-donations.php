    <figure class="subsplash-donations" aria-labelledby="subsplash-donations-title">
        <figcaption>
            <strong id="subsplash-donations-title">Donations in the Last <?= count($progress['donations']['days']) ?> Days</strong>
            <span data-donations-total><?= $h($progress['donations']['total_label']) ?></span>
        </figcaption>
        <div class="subsplash-donation-meta">
            <span data-donations-detail>Daily donations including today so far</span>
            <span class="subsplash-donation-legend" hidden><span>Donations</span><span>Amount</span></span>
        </div>
        <div class="subsplash-donation-chart" hidden>
            <div class="subsplash-donation-scale" aria-hidden="true"></div>
            <div class="subsplash-donation-plot">
                <svg preserveAspectRatio="none" aria-hidden="true"></svg>
                <input type="range" min="0" aria-label="Donations by Calendar Day">
                <span data-donations-empty hidden></span>
            </div>
            <div class="subsplash-donation-scale amount-scale" aria-hidden="true"></div>
            <div class="subsplash-donation-times" aria-hidden="true"></div>
        </div>
    </figure>
    <details class="subsplash-explanation"><summary>How Donations Are Counted</summary>
        <p>Each bar counts donations made in Subsplash from midnight to midnight in your time zone. The line shows the daily total after fees in USD, using the scale on the right. Today includes gifts made so far. Hover, tap or use the arrow keys to see a day's exact count and amount.</p>
        <p>The first sync downloads the full history, including hidden gifts. Later runs download new or changed donations and refresh donor profiles in batches. A full history refresh runs daily to catch removed records. This chart counts Paid, Batched, and Transfer Pending gifts with a positive net amount in USD. A Transfer Pending gift has finished processing and counts on its original gift date. When it becomes Paid, the same gift ID counts only once. The Giving Dashboard also includes pending ACH gifts while the bank processes them. They appear in this chart and in donor history only after processing. Failed, disputed, deleted, and fully or partially refunded gifts are excluded.</p>
        <?php if ($canConfigureSubsplash && $settings['managed']): ?><p>Subsplash manages giving history while the schedule is paused, too. Make financial corrections in Subsplash; donation entry and donation imports are disabled.</p><?php endif; ?>
    </details>
    <details class="subsplash-explanation"><summary>How Donors Are Matched</summary><p>The first match uses email when available. Donors sharing an email share a Connection. A donor with a posted gift or schedule and no valid email gets a separate Connection marked No Email Address. Later syncs use the Subsplash profile ID. After a merge, MessageMonkey checks each gift again and reconnects it when Subsplash confirms its new owner.</p>
        <p>MessageMonkey also checks the name and email on the gift when the People profile is incomplete. If Subsplash later removes those details, MessageMonkey keeps the existing Connection and gift history.</p>
        <p>Sync cannot recreate a deleted Connection. If a donor signs up again and confirms the same email address, the next sync can link their gifts to the new Connection. Email preferences stay unchanged.</p>
    </details>
