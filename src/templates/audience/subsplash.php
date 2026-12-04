<div class="audience-subsplash">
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
            <input id="subsplash-secret" type="password" name="client_secret" maxlength="4096" autocomplete="new-password"<?= $secretSaved?'':' required' ?> aria-describedby="subsplash-secret-help">
            <p class="audience-help" id="subsplash-secret-help"><?= $secretSaved?'Secret saved. Leave blank to keep it, or enter a replacement.':'Encrypted when saved and never displayed again.' ?></p>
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
    <div class="subsplash-permissions"><strong>Email permissions stay unchanged.</strong><p>Existing profile details and archive status are preserved. New donors are added as Non-Subscribed.</p></div>
</section>
<section class="audience-panel subsplash-monitor" aria-labelledby="subsplash-status-title">
    <div class="subsplash-panel-heading"><h2 id="subsplash-status-title">Sync Status</h2><span class="subsplash-status-pill<?= $settings['enabled']?' enabled':'' ?>"><?= $settings['enabled']?'Enabled':'Paused' ?></span></div>
    <dl class="subsplash-status-list">
        <div><dt>Current Step</dt><dd><?= $h(match($settings['phase']){'test'=>'Testing access','donations','hidden'=>'Downloading donations','profiles'=>'Downloading donor profiles','publish'=>'Validating and publishing',default=>'Waiting'}) ?></dd></div>
        <div><dt>Last Connection Test</dt><dd><?= $settings['last_test_at']?$h(formatUserTimestamp($settings['last_test_at'])):'Not tested' ?></dd></div>
        <div><dt>Last Successful Sync</dt><dd><?= $settings['last_success_at']?$h(formatUserTimestamp($settings['last_success_at'])):'Not synced' ?></dd></div>
        <div><dt>Next Run or Retry</dt><dd><?= $settings['next_run_at']?$h(formatUserTimestamp($settings['next_run_at'])):'Not scheduled' ?></dd></div>
    </dl>
    <?php if ($settings['last_error']): ?><p class="audience-notice error" role="alert"><?= $h($settings['last_error']) ?></p><?php endif; ?>
    <?php if ($stats): ?><p class="subsplash-counts">Last download: <strong><?= number_format($stats['downloaded']) ?></strong> donations · <strong><?= number_format($stats['included']) ?></strong> included · <strong><?= number_format($stats['excluded']) ?></strong> excluded · <strong><?= number_format($stats['needs_attention']) ?></strong> need attention.</p><?php endif; ?>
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
        <p>Each run reads the full history, including hidden gifts. Giving uses positive USD amounts after fees for paid and batched gifts. Pending, failed, disputed, deleted, fully or partially refunded gifts are excluded. Paid gifts with refunds are also excluded. No currency conversion is performed.</p>
        <?php if ($settings['managed']): ?><p>Subsplash manages giving history while the schedule is paused, too. Make financial corrections in Subsplash; donation entry and donation imports are disabled.</p><?php endif; ?>
    </details>
    <details class="subsplash-explanation"><summary>How Donors Are Matched</summary><p>The first match uses email; later runs use the Subsplash profile ID. Donors sharing an email share that connection. Missing emails and permanently deleted connections are reported below. Correct source data in Subsplash and sync again.</p></details>
</section>
<?php if ($issues): ?>
<section class="audience-panel subsplash-issues"><h2>Donations Needing Attention</h2><p>Showing up to 25 records from the current download.</p>
    <div class="audience-table-scroll"><table class="data-table audience-table"><thead><tr><th>Subsplash Donation ID</th><th>Reason</th></tr></thead><tbody>
    <?php foreach ($issues as $issue): ?><tr><td><?= $h($issue['remote_id']) ?></td><td><?= $h($issue['reason']) ?></td></tr><?php endforeach; ?>
    </tbody></table></div>
</section>
<?php endif; ?>
</div>
