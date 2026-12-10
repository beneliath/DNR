<div class="audience-subsplash" data-subsplash-status-url="<?= $h($url(['view'=>'subsplash','status'=>'1'])) ?>" data-subsplash-initial="<?= $h(json_encode($progress, JSON_THROW_ON_ERROR)) ?>">
<section class="audience-panel subsplash-connection" aria-labelledby="subsplash-connection-title">
    <h2 id="subsplash-connection-title">Connect Subsplash Giving</h2>
    <p class="subsplash-intro">Keep giving history current without importing files. Use credentials with read access to Giving and People.</p>
    <form id="subsplash-settings-form" method="post" class="audience-edit-form subsplash-settings-form" action="<?= $h($url(['view'=>'subsplash'])) ?>" autocomplete="off">
        <?= $csrf ?>
        <?php audienceInputs(['action'=>'subsplash_save','version'=>$settings['version']]); ?>
        <div class="subsplash-field subsplash-org-field">
            <label for="subsplash-org">Organization Key</label>
            <input id="subsplash-org" name="org_key" maxlength="8" pattern="[A-Za-z0-9]{8}" required value="<?= $h($settings['org_key']) ?>" spellcheck="false" aria-describedby="subsplash-org-help">
            <p class="audience-help" id="subsplash-org-help">Your eight-character organization key.</p>
        </div>
        <div class="subsplash-field">
            <label for="subsplash-client">Client ID</label>
            <input id="subsplash-client" name="client_id" maxlength="36" required value="<?= $h($settings['client_id']) ?>" spellcheck="false" autocomplete="off">
        </div>
        <div class="subsplash-field">
            <label for="subsplash-secret">Client Secret</label>
            <input id="subsplash-secret" type="password" name="client_secret" maxlength="4096" autocomplete="new-password" placeholder="<?= $h($secretMask) ?>"<?= $secretSaved?'':' required' ?> aria-describedby="subsplash-secret-help">
            <p class="audience-help" id="subsplash-secret-help"><?= $secretSaved?'Secret saved and cannot be viewed. Leave unchanged to keep it, or enter a replacement.':'Encrypted when saved and never displayed again.' ?></p>
        </div>
        <div class="subsplash-schedule">
            <div class="subsplash-field">
                <label for="subsplash-interval">Sync Schedule</label>
                <select id="subsplash-interval" name="interval_minutes">
                    <?php foreach ([15=>'Every 15 minutes',30=>'Every 30 minutes',60=>'Every hour',360=>'Every 6 hours',1440=>'Every day'] as $minutes=>$label): ?>
                    <option value="<?= $minutes ?>"<?= (int)$settings['interval_minutes']===$minutes?' selected':'' ?>><?= $h($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <label class="audience-check subsplash-enable"><input type="checkbox" name="enabled" value="1"<?= $settings['enabled']?' checked':'' ?>> Enable Scheduled Sync</label>
            <p class="audience-help"><?= $settings['managed']?'Pause the schedule at any time. The last successful giving history remains available.':'Save your credentials first, then test the connection and complete the first-sync safeguards.' ?></p>
        </div>
        <div class="subsplash-save"><button class="primary" type="submit">Save Settings</button><span class="audience-help">Changes take effect after saving.</span></div>
    </form>
    <div class="subsplash-permissions"><strong>Email permissions stay unchanged.</strong><p>Available mailing addresses and phone numbers fill empty contact fields. Existing values and archive status are preserved. New donors are added as Non-Subscribed.</p></div>
</section>
<section class="audience-panel subsplash-monitor" aria-labelledby="subsplash-status-title">
    <div class="subsplash-panel-heading"><h2 id="subsplash-status-title">Connection &amp; Sync Status</h2><span class="subsplash-status-pill<?= $settings['enabled']?' enabled':'' ?>"><?= $settings['enabled']?'Schedule enabled':($settings['managed']?'Schedule paused':'Schedule off') ?></span></div>
    <div id="subsplash-connection-result" class="audience-notice subsplash-connection-result <?= $h($connectionResult[0]) ?>" role="status"><strong><?= $h($connectionResult[1]) ?></strong><p><?= $h($connectionResult[2]) ?></p></div>
    <dl class="subsplash-status-list">
        <div><dt>Sync Activity</dt><dd>
            <span class="subsplash-activity" role="status"><span class="subsplash-download-spinner" aria-hidden="true"<?= $progress['downloading']?'':' hidden' ?>></span><span data-subsplash-activity><?= $h($progress['activity']) ?></span></span>
            <div class="subsplash-progress"<?= $progress['active'] && $progress['phase']!=='test'?'':' hidden' ?>>
                <p data-subsplash-step><?= $h($progress['step']) ?></p>
                <progress aria-label="Current Download Progress" max="<?= max(1,(int)$progress['total']) ?>"<?= $progress['total']!==null?' value="'.min($progress['done'],(int)$progress['total']).'"':'' ?><?= $progress['downloading']?'':' hidden' ?>></progress>
                <p data-subsplash-count><?= $progress['downloading']?number_format($progress['done']).($progress['total']!==null?' of '.number_format($progress['total']):' downloaded'):'' ?></p>
                <p class="audience-help" data-subsplash-eta><?= $progress['phase']==='publish'?'Finishing validation and saving.':'Estimating time remaining…' ?></p>
            </div>
        </dd></div>
        <div><dt>Connection Verified At</dt><dd data-subsplash-verified><?= $h($progress['verified_at']) ?></dd></div>
        <div><dt>Last Successful Sync</dt><dd data-subsplash-success><?= $h($progress['last_success']) ?></dd></div>
        <div><dt>Next Run or Retry</dt><dd data-subsplash-next><?= $h($progress['next_run']) ?></dd></div>
    </dl>
    <p class="audience-notice error" data-subsplash-error role="alert"<?= $progress['error']?'':' hidden' ?>><?= $h($progress['error']) ?></p>
    <p class="subsplash-counts"<?= $progress['counts']?'':' hidden' ?>><?= $h($progress['counts']) ?></p>
    <p class="audience-help" data-subsplash-live-note role="status" hidden></p>
    <form method="post" class="subsplash-actions" action="<?= $h($url(['view'=>'subsplash'])) ?>"><?= $csrf ?>
        <button name="action" value="subsplash_test"<?= $secretSaved?'':' disabled' ?>>Test Connection</button>
        <button name="action" value="subsplash_sync"<?= $settings['enabled']?'':' disabled' ?>>Sync Now</button>
        <a href="<?= $h($url(['view'=>'subsplash'])) ?>">Refresh Status</a>
    </form>
    <?php if (!$settings['managed']): ?>
    <div class="subsplash-safeguards">
        <h3>Before the First Sync</h3>
        <p>A complete, validated download will replace existing MessageMonkey donation history. A failed download leaves it intact.</p>
        <?php if ($backupReady): ?><div class="subsplash-backup-note"><strong>Verified backup ready</strong><span>Start the first sync before <?= $h(formatUserTimestamp(gmdate('Y-m-d H:i:s',(int)$backupReceipt['expires_at']))) ?>.</span></div>
        <?php else: ?><p><a href="database_maintenance.php">Create and download a database backup</a>, then return in the same session. Use a verified backup less than 24 hours old. The primary account requires a Superadmin.</p>
        <label class="audience-check"><input form="subsplash-settings-form" type="checkbox" name="backup_downloaded" value="1"> Backup Downloaded and Encryption Password Saved</label><?php endif; ?>
        <label class="audience-check"><input form="subsplash-settings-form" type="checkbox" name="replace_history" value="1"> Replace Existing Donation History</label>
        <p class="audience-help">Enabling the first sync requires Admin Unlock.</p>
    </div>
    <?php endif; ?>
    <details class="subsplash-explanation"><summary>How Donations Are Counted</summary>
        <p>The first sync downloads the full history, including hidden gifts. Later runs download new or changed donations and refresh donor profiles in batches. A full history refresh runs daily to catch removed records. Giving uses positive USD amounts after fees for paid and batched gifts. Pending, failed, disputed, deleted, fully or partially refunded gifts are excluded. Paid gifts with refunds are also excluded. No currency conversion is performed.</p>
        <?php if ($settings['managed']): ?><p>Subsplash manages giving history while the schedule is paused, too. Make financial corrections in Subsplash; donation entry and donation imports are disabled.</p><?php endif; ?>
    </details>
    <details class="subsplash-explanation"><summary>How Donors Are Matched</summary><p>The first match uses email; later runs use the Subsplash profile ID. Donors sharing an email share that connection. Missing emails and unavailable donor profiles are listed in Skipped Donation Details. If the source information is incorrect, correct it in Subsplash and sync again.</p></details>
</section>
<details class="audience-panel subsplash-issues"<?= $issues?'':' hidden' ?>><summary>Skipped Donation Details <span data-subsplash-skipped-count>(<?= number_format($progress['skipped']) ?>)</span></summary>
    <p>These donations are part of the excluded total. No action is required in MessageMonkey. If the donor or donation information is incorrect, correct it in Subsplash and sync again.</p>
    <p>Showing up to 25 records from the last completed sync.</p>
    <div class="audience-table-scroll"><table class="data-table audience-table"><thead><tr><th>Subsplash Donation ID</th><th>Reason</th></tr></thead><tbody>
    <?php foreach ($issues as $issue): ?><tr><td><?= $h($issue['remote_id']) ?></td><td><?= $h($issue['reason']) ?></td></tr><?php endforeach; ?>
    </tbody></table></div>
</details>
</div>
