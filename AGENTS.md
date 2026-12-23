# Project Instructions

At the next requested security review, include a recommendation to assess a coordinated GitHub and GitLab history rewrite for the previously tracked correspondence mailbox. Keep the address private and leave history unchanged pending explicit approval.

For every requested production deployment, follow [the bounded release procedure](.cursor/rules/bump-deployment.mdc). Give the user the projected cut-over and sign-in times in Chicago time without waiting for them to ask. Relay the runner's updated forecasts as checks finish or timing changes, then report the actual result.

For every release, [assess database backup and restore compatibility](.cursor/rules/backup-before-database-upgrade.mdc) across the full release diff. Record whether the backup component needed updates, why, and what was verified. Include this assessment in the release command without asking the user for a separate decision.

When changes affect MOED Docker networking, container IP allocation, account provisioning, or deployment/startup procedures, read and follow [.cursor/rules/docker-ip-collision-checks.mdc](.cursor/rules/docker-ip-collision-checks.mdc). Check collisions across shared networks and ensure static addresses remain protected when their containers are stopped.

For MOED development, releases, account provisioning, and demo-data refreshes, read and follow [.cursor/rules/account-release-parity.mdc](.cursor/rules/account-release-parity.mdc). Use one implementation and keep all active production accounts on the same latest qualified release; enforce demo visibility and provisioning restrictions through shared authorization policies.

For every database schema or migration change, also read [.cursor/rules/test-account-baseline-refresh.mdc](.cursor/rules/test-account-baseline-refresh.mdc). Update Test Account refresh compatibility and dependency cleanup in the same work, and qualify an isolated approved-baseline restore against the target/deployed schema before its next nightly run.

For a requested Test Account data refresh, read and follow [.cursor/rules/test-account-baseline-refresh.mdc](.cursor/rules/test-account-baseline-refresh.mdc). Restore the approved baseline with dates remapped to three months before and nine months after the then-current Chicago date, preserving demo logins and access controls.

Capture all help documentation screenshots at **460 dpi** using [the shared guide settings](scripts/manual/guide-settings.json). Use native browser pixels for both online examples and PDF figures. Preserve at least 460 effective dpi when placing screenshots in a PDF and run the corresponding manual verifier.
