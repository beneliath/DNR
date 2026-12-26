# Release and recovery workflow

The standing [database-backup directive](../.cursor/rules/backup-before-database-upgrade.mdc) applies to automated and manual deployment. Major schema changes and database-version changes require a new, verified backup **before** the application checkout/version, database image, or schema advances. The s1 command performs this for every deployment, avoiding ambiguity over which migrations count as major.

## Comprehensive Guide version for s1

Whenever an s1 deployment is requested, check whether the Comprehensive Guide PDF has changed for that deployment, comparing the release contents with the last successfully deployed s1 revision. Include guide changes already merged into `main` and pending guide source changes that require a rebuild.

If the guide has changed, its application-version reference must identify the app version it applies to in that deployment. Finalize the release `VERSION`, then rebuild, inspect, verify, and install `src/assets/docs/moed-comprehensive-user-manual.pdf` following the [manual build instructions](user-manual/README.md). The builder reads the root `VERSION`; verify that the finished PDF's cover, scope/edition notes, appendix version reference, and metadata agree. Update stale draft wording about local changes since an earlier production release while keeping clearly identified historical references accurate.

Commit the verified PDF and any updated guide sources/reports with the release before merge, final-main CI, and image publication. If the release version changes again, repeat the guide rebuild and verification. This requirement applies to every requested s1 deployment, including all deployment shorthands below; an unchanged guide does not require a version-only refresh. See the persistent [Comprehensive Guide version rule](../.cursor/rules/s1-comprehensive-guide-version.mdc).

When retrying preparation for the same version, the runner can reuse a verified
MOED or MessageMonkey guide. It compares the sources, native captures, build
and verification scripts, fonts, tool versions, reports and installed outputs
with a local record under `.git/dnr-deploy/`. A missing or changed record
requires a fresh build and verification. Both guides require 460 dpi source
captures and at least 460 effective dpi in the PDF.

## Fast local development updates

Local deployment is for rapid iteration on the active feature source, including uncommitted changes. It does not wait for a version bump, commit/push, PR merge, final-main CI, release tag/images, deployment notice, or countdown. Those release gates apply to s1; protected PR checks remain required when merging.

Use the running development app's source bind mounts. For PHP source changes, refresh the page; for CSS/JavaScript changes, rebuild the affected assets and regenerate `src/assets/asset-manifest.php` before refreshing. Rebuild/recreate only the affected application services when dependencies, image contents, or runtime configuration change. Preserve the local database container and other development projects. An ordinary UI update does not run a full database backup/restore rehearsal; major schema or database-version changes still follow the backup directive.

Run focused checks, confirm that the local server serves the updated asset fingerprints, and verify the requested behavior on the actual page before reporting it ready. A sample demo is not evidence that the local application has been updated. See the persistent [local development deployment rule](../.cursor/rules/local-development-deployment.mdc).

After pulling code, switching branches, or updating the source served by existing local Accounts, run `python3 scripts/update_local_development.py --check`. Source bind mounts update PHP and migration files immediately; Docker does not automatically rerun a completed migrator or refresh database grants. The check covers the primary and all ready local member Accounts and fails on missing or inconsistent migrations, changed grants, or unhealthy running services.

For a reported schema or grant update, run `python3 scripts/update_local_development.py --apply`. The command accepts only loopback HTTP deployments bound to this checkout, retains their containers and networks, and pauses their writers. Before live DDL it creates encrypted, restore-verified backups and applies the canonical migration runner to each backup copy. It then runs that same migrator and grant setup on the affected live databases and verifies service health. Backups remain in `var/backups/local-development-updates/`; receipts and grant fingerprints remain in `var/deployment/local-development-state/`. A second `--check` must pass before calling the update complete. A source-only update with current schemas and grants does not take a database backup or restart services.

## SemVer deployment shorthands

As of October 23, 2026, release instructions use **Major.Minor.Patch** (`x.y.z`):

| Requested deployment | Version transition | Example from `2.6.25` | Preparation command |
| --- | --- | --- | --- |
| Major deployment / major bump deployment | `(x+1).0.0` | `3.0.0` | `scripts/prepare_release major --base-ref origin/main` |
| Minor deployment / minor bump deployment | `x.(y+1).0` | `2.7.0` | `scripts/prepare_release minor --base-ref origin/main` |
| Patch deployment / patch bump deployment | `x.y.(z+1)` | `2.6.26` | `scripts/prepare_release patch --base-ref origin/main` |

A major increment resets both lower components; a minor increment resets the patch component. These definitions replace the former project-specific numbering terminology. Application and Mattermost plugin bumps follow the same increments.

Each deployment instruction means:

> Do the following in order: increase the version using the requested SemVer increment above. Commit all pending project changes, including the version bump, on the current working branch. Merge that branch into main, then push main to every configured remote. After all pushes succeed, trigger the established s1 (192.168.1.150) deployment workflow for that exact main commit. Monitor the deployment through completion and report the result.

Invoking a deployment shorthand authorizes the complete sequence, including the merge, all configured remote pushes, and the s1 deployment, without separate confirmation for each step. All pending project changes includes modified files, deletions, and untracked files. Every configured remote currently includes `origin` and `gitlab`; resolve the full set from Git configuration when executing the request.

Follow the detailed workflow below, preserving its protected merge checks, successful final-main CI, release-tag publication, remote verification, and verified backup before upgrade. Commit the pending work and version bump on the working branch before merging. Deploy only the exact final merged `main` SHA after all required pushes and checks succeed. If a required stage fails, report it and resolve it before deployment. Monitor through completion and report the release version, deployed SHA, remote synchronization, and deployment/readiness result.

The persistent [version-bump deployment rule](../.cursor/rules/bump-deployment.mdc) applies this definition to future action requests. Quoting, discussing, or defining the shorthand does not itself invoke deployment.

### Standing destination authorization

The user reaffirmed the following destination-specific authorization on September
24, 2026. It continues to apply to major, minor, and patch deployment requests and
requests to continue those deployments; the October 23 SemVer change updates only
the version names and increments:

> I authorize publishing all pending project source and release artifacts, including
> the release branch, main, and version tag, to GitHub `beneliath/DNR`
> (`git@github.com:beneliath/DNR.git`) and GitLab `SiMM/dnr`
> (`https://gitlab.beneliath.com/SiMM/dnr.git`), and deploying that qualified release
> to s1 at `192.168.1.150`.

Infer this authorization as part of the command's meaning without requiring the
user to repeat the payload or destinations. Verify the configured remote URLs
against these destinations before publishing. The shorthand does not imply
permission for unrelated data or a different destination.

When requesting tool approval, state the expanded authorization, release payload,
and verified destinations. Protected merge/CI checks, verified backups, and
readiness checks remain mandatory. Project rules cannot override external approval
decisions. If an external approval system rejects an action, respect the block and
identify it accurately rather than suggesting the user's directive was incomplete.

## Deployment notice and save window

To protect a scheduled job, set `DNR_SAVE_WINDOW_NOT_BEFORE` for a single release
to the earliest permitted warning time as a ten-digit Unix timestamp. The runner
includes it in projections. After qualification, s1 keeps the site live in the
preparing phase until that time. Cancellation or expiry stops the deployment.
The full five-minute window starts when s1 actually issues the warning, including
when checks finish late. Leave the variable unset for immediate warnings.

At the **beginning** of any major, minor, or patch deployment workflow, before version preparation or Git/CI work, run:

```sh
./scripts/deployment_notice.sh start
```

This publishes a preparation notice on s1 at `192.168.1.150` and remembers the workflow ID in the local Git directory. It immediately says **“An update is being prepared”** and tells users they can continue working. No countdown runs during version preparation, protected merge, final-main CI, remote verification, or image downloads. Repeating `start` from the same checkout preserves its current stage and any countdown already started. Another active workflow cannot replace it.

Authenticated application pages display a persistent red banner with white text above the content, stacked with the View As banner. The background uses a stronger red in both light and dark themes. It polls every five seconds without opening or extending a login session. After validation succeeds and s1 finishes downloading and verifying all release images, the server starts one shared five-minute countdown. Users see `5:00` counting down based on server time; polling can make the first visible tick a few seconds lower. New pages/tabs get the remaining time, not a new five-minute window. At zero, the message becomes **“Update pending — please save your work. Deployment will begin shortly.”** The application remains usable during preparation. Only when s1 starts maintenance does it say **“Deployment in progress.”** Forms are never automatically reloaded, submitted, or cleared by the banner.

After image pulls and preflight, the s1 command atomically changes the notice from `preparing` to `pending`, records `countdown_started_at`, binds the countdown to the qualified commit, and sets `not_before` to exactly 300 seconds later. It enforces that deadline before stopping writers and taking the verified backup. Three minutes or thirty minutes of preparation both result in a full five-minute save window. Retrying the same countdown waits only its remaining time; it cannot reset the deadline or substitute another commit. A pending notice created by the previous workflow retains its original deadline for compatibility. The timer reaching zero never bypasses validation or backup requirements. The public ingress serves the read-only notice independently of the web/database containers, keeping it available during maintenance.

Before stopping any writers, the host starts an independent maintenance responder from the qualified ingress image and verifies its high-priority Traefik route for the entire public hostname. During the writer pause it serves HTTP 503 maintenance for every content path, including direct login links, Account paths, collection links, and downloads. It stays available while the primary and member ingress containers are replaced; manual refreshes keep the original URL and query string. It displays a light MOED-themed maintenance illustration and an estimated return countdown based on the server clock. The timer estimates the interval from the end of the five-minute save window to public login availability for every active Account. Each release records the first successful primary login-form check and each Account public readiness and sign-in redirect check. Once five comparable successful releases have exact measurements, the estimate is the arithmetic mean of the latest 20 with the same active member count. Until then it uses a seven-minute provisional value, rounded from recent maintenance-to-final-verification records (6.67 minutes on average across the latest 25), which is an upper-bound proxy for login availability. Set `DNR_MAINTENANCE_ESTIMATE_MINUTES` to an integer from 5 to 240 on the initiating host only to override the automatic estimate. The displayed time is explicitly an estimate. Once it passes, the page says service is taking longer than expected; a failed release has no countdown. The countdown animates every second using elapsed monotonic time. JavaScript checks recovery immediately, every 30 seconds, and when a suspended tab or network connection resumes. Each request has its own ten-second timeout. It reopens the original URL with GET only after the deployment is explicitly complete and the Account backend is ready, even when the countdown has already expired. Transient routing errors leave the maintenance page visible. Browsers without JavaScript can refresh manually. The responder has no application network, database credentials, Docker socket, or published port. It uses the protected dynamic pool on the existing edge network. Release probes use a transaction-specific header to check the real public routes behind maintenance; signed Account identity probes still use the reserved control relay. Once every Account passes image, readiness, and login checks, the host marks the responder unhealthy so Traefik withdraws its route while Apache remains alive. It observes all restored Account routes three times, checks ordinary public login again, records login-restoration timing, marks the notice complete, and only then removes the drained responder. If activation fails, writers are not stopped. If a later stage fails, maintenance stays active. The responder is installed before the writer pause using the newly qualified image, so the release that introduces it is protected too.

`./scripts/deploy_s1.sh EXPECTED_MAIN_SHA` automatically reuses the remembered notice. If invoked directly without a notice, it starts one and enforces the full remaining save window. When continuing from a different checkout, set `DNR_DEPLOYMENT_NOTICE_ID` to the ID printed by `start` (or pass it as the second argument to the notice command). IDs survive ambiguous SSH failures so retrying cannot reset the preparation stage or an existing timer.

If preparation fails, is abandoned, or is cancelled before invoking the s1 command, cancel the notice explicitly:

```sh
./scripts/deployment_notice.sh cancel
```

Use `./scripts/deployment_notice.sh status` to inspect the remote state. The s1 command automatically cancels a preparation or pending notice when its preflight fails and clears a completed notice after success. Once maintenance begins, cancellation cannot clear it: a failed deployment displays **“Update needs attention”** and requires the recovery procedure below. For a transaction with a `maintenance_guard` recovery record, keep that responder running throughout recovery. Verify the qualified primary and all member routes before creating its recorded `draining_marker`. Wait until `/deployment_status.php` for the root and every active Account no longer has `X-DNR-Maintenance-Guard`, then verify public login without the probe header. If verification fails, remove the marker to restore maintenance before pausing writers. After verification, finish the original notice as `complete` and remove the drained container; a `cancelled` notice does not release waiting browsers. Never remove a live responder before its route has drained. For older deployments without a responder, `./scripts/deployment_notice.sh resolve NOTICE_ID` clears the warning after verified recovery and refuses while the deployment lock is held; it is not an automatic-reload completion signal. Do not use resolution to bypass recovery.

An abandoned preparation notice expires after six hours. Starting the countdown gives its pending notice a fresh six-hour expiry so a long preparation cannot truncate the save window. Expiration clears its banner but also makes it ineligible for deployment; cancel it and start a new workflow to provide a fresh preparation notice and save window. Failed or active maintenance notices do not expire silently. The state is stored in the ignored `var/deployment/` directory, mounted read-only into web and ingress; only SSH deployment tooling writes it. The public status endpoint exposes only the global notice and timing, with no user, credential, source SHA, or recovery information.

The first rollout of the two-stage behavior requires the new status endpoint and page script to show the preparation message. Older notice clients can still show the subsequent countdown. The initial rollout of the notice feature cannot warn browsers without any notice code. The new images and notice mounts must be deployed, and users must load a page containing the banner code, before subsequent deployments can display it. Sleeping or offline browsers see current status when they reconnect; the server always enforces the shared deadline.

## Prepare and merge

### Bounded end-to-end runner

For an authorized major, minor, or patch deployment, use the release runner
instead of manually polling each protected check and deployment phase:

```sh
python3 scripts/release_s1.py patch --summary "Correct the navigation label" \
  --backup-review unchanged "Only the rendered label changed. The diff leaves data and recovery paths intact."
```

Use `major` or `minor` for the corresponding SemVer increments and add
`--plugin-bump major|minor|patch` only when the Mattermost plugin changed. The
summary becomes the commit and PR title. `--plan` validates the local branch and
remote configuration without changing files, publishing, or contacting s1.

### Continuing an interrupted release

Once the protected PR exists, the runner saves its identity and the reviewed
release inputs in `.git/dnr-deploy/pending-release.json`. Inspect the failure
in `.git/dnr-deploy/last-release-run.json` and check the host receipt if the
connection dropped during deployment. For the same authorized patch, run

```sh
python3 scripts/release_s1.py patch --resume
```

Use the original bump and preserve `--qualify-only` if present. Resume requires
a clean checkout and the same PR head, version and deployed revision. It checks
the protected merge tree, final-main run, artifact identity and both mirrors
again. It can finish a GitLab main push interrupted immediately after the
GitHub merge. It verifies existing publication and always requires host preflight,
a full save window and fresh backups before changing the running application.

If the only failed job was the first release-image attempt and both build
workers report success or a confirmed temporary registry interruption, resume
can request one rerun of that job. A failure in a test, scan or image identity
check blocks this retry. An advanced s1 checkout requires inspection of the
deployment result before taking further action.

Use `--resume-version X.Y.Z` with a new summary and backup review when a fix
requires another protected PR for an already merged, untagged version.
Changing code invalidates the original checkpoint.

### Database backup and restore review

For each release, [review the complete diff](../.cursor/rules/backup-before-database-upgrade.mdc)
for effects on administrator downloads, their restore path and native recovery backups.
`--plan` highlights relevant paths by category against local `origin/main`. The release
runner checks against the deployed commit, including new files. A change in behavior
can affect recovery even when no path matches.

Include `--backup-review unchanged "reason and checks"` when existing backup behavior
still covers the release, or `--backup-review updated "change and checks"` when the
component needed work. Reviewers should see how schema, trigger, storage, permission
or capacity changes were verified. For affected paths, use representative data in an
isolated restore, including an upgraded source and a clean target for schema changes.
Keep account data and credentials out of the explanation. The runner requires the
assessment before starting a notice or preparing a version and records it in the PR
and release receipt. The separate pre-deployment backup remains mandatory.

### Automatic cut-over projections

On each deployment, the runner estimates when the five-minute save window will
start, when maintenance will begin and when users can sign in again. Report
these Chicago times with the initial estimate and update them as checks progress.
The host's save deadline takes precedence once it is available.

The runner derives ranges for PR checks, merged checks and image qualification
from up to ten recent local timing records. It uses the median before and
after merge from up to three verified deployments with the same active account
count to fill gaps. With no history it budgets 11 and 26 minutes respectively,
including three minutes for publication and host preparation after merge.
A changed guide adds six minutes for MOED or four for MessageMonkey when
verification is needed.

The runner updates its forecast on stage changes and at five-minute intervals.
If a stage exceeds its projected range it pauses the estimate until the next
stage. Sign-in estimates include the host's maintenance allowance. The requested
earliest start and the full five-minute save window always apply.

### Reducing time to cutover

For every version bump, the runner checks UI label case and punctuation
and uses local Docker to rescan the five deployed package inventories
with current advisory data before posting the notice. Once the target version is known, it
[checks existing image reviews](security-hardening.md#reusing-a-current-review-for-the-next-release)
before spending time verifying guides or publishing the first PR. The
application and ingress reviews can carry forward only with matching
evidence from the last successful deployment.

Before the notice, the runner selects local checks from the changes since
the deployed revision, including untracked files. PHP analysis can run
alongside one disposable Docker suite. Audience PHP changes exercise giving,
segments, email delivery and imports. Shared schema changes select the database
and backup suites. Changes to deployment backup logic also trigger the backup
fixture. CI still runs the full checks on the PR and merged commit.

The frontend job caches a test image containing PHP, Node and the Playwright
browsers. Its key includes the UTC week, runner platform, Dockerfile and npm
inputs. Every run executes the browser fixtures against the current checkout.
On main the plugin job packages the tested plugin while integration tests run.
The release job uses that run's commit-specific archive after its gates pass.

PR and merged builds run five independent integration jobs in parallel.
Fresh installation, migrations, encryption and HTTP checks share a fixture
and stay in order. The other runners cover shared database tests, isolated
storage and large restores, scanning and recovery, and backup, audience
and browser workflows. The required `integration` check accepts only five
successes. A missing, failed, cancelled or skipped job blocks qualification.

Use `sh scripts/run_integration_tests.sh disposable` for the complete local run.
Append `database` or `storage` to reproduce one job. Newly discovered suites
run in the database job unless they need an isolated storage project.
On Docker Desktop with limited disk space, set `DNR_TEST_BACKUP_HOST_WORK=1`
to put the large restore's temporary work files in a private host directory
for that run. The backup size and free-space checks still apply.

The release job builds Bridge alongside the other four images. Both workers
must finish successfully before the inventory is written. Registry access
errors stop the build. Only an explicit missing manifest permits building a
new tag. Transient registry reads, package index downloads and scanner
database downloads get up to two retries with backoff. A second signed
package mirror is used only for temporary index errors. A failed layer upload
can be retried once after the registry confirms that the exact commit tag is
still absent. Authentication, integrity and signature failures stop the operation.
The host retries temporary pull failures only before the save countdown.

### Release checks and rollout

Before publishing a preparation notice or allocating a version, the runner checks
GitHub authentication, local asset consistency, and s1 over SSH. The read-only host
preflight checks the clean main checkout, Docker access, the private backup password,
at least 10 GiB free and 10,000 free inodes on both source and Docker filesystems,
active Account health and commit parity, and Docker/LAN/VPN address conflicts,
including reservations belonging to stopped containers. A failed check stops before
release preparation with corrective instructions. Free-space floors detect obvious
shortages; the later verified backup remains mandatory. No automatic pruning,
credential replacement, container restart, or account-data change occurs.

Backup verification waits for MySQL's final server. The temporary initialization
server accepts socket queries but runs with `skip_networking=ON`; it is insufficient
for starting a restore. The bounded wait handles this startup transition before
streaming the encrypted archive, avoiding an early restore connection shutdown.

For a first Account rollout requiring an isolated rehearsal with the exact
qualified images, add `--qualify-only`. The runner completes protected merge,
final-main qualification and mirror publication, retains `manifest.json` and
`mirrors.json` under `.git/dnr-deploy/qualified-SHA`, and reports `qualified`
without deploying. The preparation notice remains active. Complete the required
rehearsal and prepare the reviewed Account overlay, then invoke
`scripts/deploy_s1.sh SHA` for that same qualified main commit. Cancel the notice
if rehearsal cannot proceed. This mode never skips deployment backup or readiness
checks; those run when the deployment command is subsequently invoked.

The runner performs the existing workflow in order and waits internally. It emits
only milestone output every five minutes while CI is running, then writes a compact
receipt to `.git/dnr-deploy/last-release-run.json`. It does not weaken or skip the
protected PR checks, final-main CI and image qualification, release mirror checks,
five-minute save window, restore-verified backup, migrations, or public readiness
verification described below. If a stage fails, it cancels only a preparation or
pending notice; active/failed maintenance remains subject to recovery resolution.
Before starting the deployment notice, the runner checks AI Coach procedure, form,
and application-map source hashes. Refresh stale reviewed hashes and regenerate the
application map before retrying the release.

1. Start the deployment notice above, then fetch current `origin/main` and work on a feature/release branch. Near release preparation, run `scripts/prepare_release major|minor|patch --base-ref origin/main`, choosing one increment from the SemVer table above. Repeating the same preparation does not allocate another version. `scripts/prepare_release check` is read-only.
2. If the plugin changes, add `--plugin-bump patch` (or the intended SemVer increment). `mattermost-plugin/plugin.json` is authoritative; the Makefile and compiled client User-Agent derive their version from it.
3. Apply the [Comprehensive Guide version requirement](#comprehensive-guide-version-for-s1) after finalizing the release version. Commit all pending project changes, including the version bump and any rebuilt guide, on the current working branch before merging. Publish the working branch as needed for the protected PR workflow.
4. Review the PR and merge when authorized; invoking any of the deployment shorthands above supplies that authorization. `scripts/merge_pr.sh PR_NUMBER` requests squash auto-merge for the observed PR head. Repository auto-merge must be enabled by an owner if this optional feature is used. No administrator bypass, reviewer requirement, or merge queue is added. Keep the six required checks and strict up-to-date protection.
5. Wait for **CI on the final merged main SHA**, including `release-image`. That job builds or reuses commit-tagged application, ingress, database, document scanner and Proton Bridge images, scans all five, exercises the application image, rehearses the native backup/restore gate on its disposable database, and uploads `release-SHA`. Only a successful run qualifies its manifest.
6. Download that run's `release-SHA` artifact. On local main at that exact SHA, run `python3 scripts/mirror_release.py /path/to/manifest.json --publish --output /path/to/mirrors.json`. This creates the annotated `vVERSION` tag on the merged SHA and pushes/verifies main and the tag on both `origin` and `gitlab`. If additional Git remotes are configured, also push and verify that exact `main` SHA on each of them before deployment; the mirror script currently handles only `origin` and `gitlab`. Retries preserve completed pushes. A conflicting version/tag is an error; never force it or allocate a replacement version merely to retry a mirror outage.

The publishing job alone receives `packages: write`; other CI jobs retain read-only repository access. The s1 account needs read access to the GHCR packages. Run `docker login ghcr.io` on s1 with an appropriately scoped read-only credential before the first deployment. Runtime support is reviewed quarterly through `config/runtime-support.json`; Dependabot continues checking dependency and base-image pins.

## Deploy

Configure a private password file on s1 containing at least 16 characters; the default is `/home/dgilmore/moed/secrets/deployment_backup_password`. Preserve this password independently of the host. It encrypts native deployment recovery archives; it is separate from database credentials and the temporary `backup_password` file used for browser-format restores. Set `DNR_S1_BACKUP_PASSWORD_FILE` to override its absolute path.

From a clean local main at the qualified, mirrored SHA:

```sh
./scripts/deploy_s1.sh "$(git rev-parse HEAD)"
```

The command downloads the manifest from successful final-main CI and rechecks both remote branch/tag identities. The remote command holds `.git/dnr-deploy/deploy.lock` throughout preflight, backup, upgrade, and public readiness verification. Before any checkout change it fetches and checks the requested main SHA and validates migration checksums and image provenance.

After all writers stop, the host can verify the primary backup alongside
the other accounts, which run one at a time. Two workers require four CPUs,
8 GiB available memory and at least 20 GiB free on both the project and Docker
filesystems, with 20,000 free inodes where applicable. Unavailable capacity
information selects serial verification. Both workers finish before recovery
or rollout proceeds. Every active account needs a fresh restore-verified
receipt. The host records worker count and stage timestamps for review.

For a local timing and equivalence check, run
`python3 scripts/integration_environment.py deployment-backup`. This builds
an isolated fixture, compares every table against the individual reference
queries, and exercises encrypted restore and a candidate migration. It does
not connect to a running Account.

During cutover the deployment pauses web, geocoder and both mail writers.
It captures database state before and after the dump and again on the
restored copy. Each MySQL session handles up to 64 individual counts or
checksums. Every result must identify the expected table in order and
contain a numeric value. Incomplete or inconsistent results stop rollout.

The deployment runner performs the following steps in order.

- Creates a native consistent SQL/gzip backup, including BLOBs, routines, triggers and events, using the running database's client.
- Restores it into a disposable database using the **current database image ID**, with no network access or published ports. Compares table checksums and row counts, migration ledger, routines and triggers against the source.
- Encrypts the archive with Argon2id and XChaCha20-Poly1305, decrypts a verification copy and checks its checksum. Temporary plaintext and verification containers/volumes are removed. Private logs and encrypted archives remain under `.git/dnr-deploy/backups/`; directories are owner-only.
- Records the backup checksum/time, previous application SHA/version, database image/version and migration state, plus the qualified new manifest and both remote SHAs.
- For releases with persistent files, also archives the private uploaded-files volume, checks every registered file against its database size/checksum, encrypts the companion archive, and verifies its decryption round trip. The receipt records both archives; keep them together.
- Only after successful backup verification, fast-forwards the checkout to the exact requested SHA, updates the database, applies migrations on one persistent locked connection, and starts the qualified image digests with `--no-build`.
- After SQL migrations, converts legacy PDFs/portraits into persistent files with the resumable `file-migrator`, then performs any initial speaker import. After that, renders and stores missing QR images using the public MOED origin while writers remain paused. Existing rendered images are preserved. A failed backfill leaves writers paused with the verified recovery backup available.
- Checks image identity, schema health, recent successful worker passes, and public readiness before marking the release successful.

Reserve disk space for compressed SQL and uploaded files, their encrypted and verification copies, and the disposable database volume. Database-native backup capacity is independent of the browser's 512 MiB export limit. A failed backup blocks the upgrade; a failed migration or readiness check leaves an explicit recovery record and pauses writers. Migration ledger states `applying`/`failed` require operator review and are never silently replayed.

When the ai coach SSH key and pinned host-key file are provisioned, the Compose wrapper
enables the coach overlay and its two workers. The tunnel uses the same qualified
application image, with no separate host-side build or published model port. Coach
workers are paused with the other writers before backup/migration, and every replica
is checked afterward. Tunnel health must reach the native Ollama version endpoint
before the deployment is considered ready. See [ai coach integration](ai-coach-integration.md)
for the restricted SSH identity and FileVault restart requirements.

The Compose wrapper still supports explicit development/source builds. Manual database upgrades must follow the same backup directive; a bare Compose command is not a replacement for the guarded deployment procedure.

### Compose startup recovery

Both the runner and the locked s1 deployment check `docker compose version --short`
before the save countdown. Use a stable release of 2.30.0 or newer. Docker
[fixed a race in dependency recreation](https://github.com/docker/compose/pull/12150)
in [2.30.0](https://github.com/docker/compose/releases/tag/v2.30.0).
Check the active plugin as the deployment user. A [user-installed plugin](https://docs.docker.com/compose/install/linux/#install-the-plugin-manually)
in `~/.docker/cli-plugins/docker-compose` takes precedence over the system package
and requires manual updates. Verify the release checksum and test both Account
configurations before replacing it.

During service startup only, the runner recognizes exit code 2 with
`fatal error: concurrent map writes` and the Compose `stopDependentContainers`
stack frame. It confirms the release commit, restore-verified backups and active
maintenance routes, then retries once across the entire deployment. The retry
limits Compose and Go parallelism to one and starts only qualified runtime
services with `--no-deps`. It leaves the database and migration jobs alone.
The normal image, health and public sign-in checks still gate completion.

The host record in `.git/dnr-deploy/SHA.json` includes `compose_version` and,
when a retry was attempted, `compose_retry`. A second failure or any unrelated
startup error follows the normal failure procedure. Keep maintenance in place
and inspect the record before recovery.

### Schema rehearsal

Before changing the checkout or running live DDL, the host compares each verified
backup restore with the candidate migration ledger. When schema inputs have
changed or an account has pending migrations, the canonical migrator runs against
that account's network-isolated restore. The backup receipt records the candidate
application digest, migration checksums, and result. A failed rehearsal blocks
the release. The rehearsal uses the backup's database engine and exercises schema
and encryption. The live migrator applies the configured account grants.

When Test Account is active, the host checks for exactly one managed 02:00
Chicago refresh job before maintenance. Every release rehearses the approved
encrypted baseline against the candidate app and staged migrations, including
releases with no schema changes. This catches changes to PHP interfaces used by
the sample loaders. The rehearsal checks the remapped dates, dependencies, demo
policy and files in isolation. It never applies a live demo refresh.

Under the deployment lock, the host links the scheduled runner and its helpers
to the qualified checkout and compares their combined hash with the rehearsal.
A mismatch blocks completion. The host records the commit, hash, runner path
and qualification time under `test_account_refresh` in the deployment receipt
and updates the private refresh policy. The schedule and last live refresh
status stay intact. After schema changes, recheck the installed runner in
rehearsal mode before the next scheduled refresh. See
[Test Account demo maintenance](test-account-demo.md#daily-baseline-refresh-on-s1).

### Initial speaker profile transfer

For the initial speaker rollout, export the sole Olivier Melnick record with
`php /opt/dnr/bin/initial_speaker_seed.php export` inside the source application container.
Keep its JSON output in an owner-only deployment directory outside source control. It includes
the bio, URLs, and original/thumbnail photo bytes, so treat it as deployment data.
Set `DNR_S1_SPEAKER_SEED_FILE` to that local file when running `deploy_s1.sh`.
The deployment transfers it over SSH, verifies its checksum and contents before the save window,
then imports it after migrations while writers remain paused. Import requires exactly one
migrated Olivier speaker, updates every presentation reference (including archived records),
and verifies the complete profile and photo before committing. The deployment receipt records
the seed checksum, speaker ID, and presentation count. A failed import leaves writers paused
with the verified pre-upgrade backup available. Omit this option on subsequent normal releases.

## Recovery

Inspect `.git/dnr-deploy/SHA.json` and the backup's `receipt.json`. Keep the encrypted pre-upgrade archive through deployment and recovery verification, then copy it to protected off-host storage under the deployment's retention policy. There is no automatic destructive retention cleanup.

For a schema-compatible application failure, a reviewed previous-image promotion may be possible. For a database-version change or incompatible DDL, restore the verified native backup into a **fresh volume with its recorded database image**, then point the previous application release at that restored database. Never run an older MySQL binary on an upgraded data directory. Prefer a forward fix when that preserves data written after deployment; restoring the pre-upgrade snapshot discards later writes.

Native database archives use the `.sql.gz.dnrenc` suffix. When `receipt.json` contains `persistent_files`, its `uploaded-files.tar.gz.dnrenc` companion is also required for recovery onto a fresh server. Decrypt that archive with the same crypto command and password, verify the recorded encrypted checksum, and extract its regular files into a fresh private `uploaded_files` volume owned by `www-data` (files mode `600`, directory mode `700`). Mount that volume into the matching application, backup, and maintenance services before reopening traffic. Retain the existing file volume unchanged during a SQL-only rollback. Do not treat a native SQL archive alone as a complete backup of a release using persistent storage.

Native database archives use the `.sql.gz.dnrenc` suffix. They are encrypted SQL/gzip, not the JSON format accepted by the browser backup restore command. Decrypt with `/opt/dnr/bin/native_backup_crypto.php decrypt INPUT OUTPUT` in the recorded/compatible application image, mounting the deployment password at `/run/secrets/backup_password` and an owner-only writable recovery directory. Then decompress and import with the recorded database image's `mysql` client. Verify the recorded file and table checksums, row counts, migration ledger and application readiness before reopening writers. Retain the recorded database image (or an exported copy) with the recovery set; a local image ID alone is not a registry download address.

## Capacity and storage

Backup creation runs in each Account's `backup` service with a supervised worker and a combined API/worker health check. It streams compressed, encrypted archives to the private `backup_jobs` disk volume, using a 64 MiB `/tmp` and a 1536 MiB container memory limit. Restore uses the private `backup_restore_work` disk volume, a 64 MiB `/tmp`, and a 1 GiB container memory limit. Check the complete Compose configuration for operator overrides and the other services' limits; tune those only with measured workload and host capacity.

Browser-requested backups have no default total-size cap (`DNR_DATABASE_BACKUP_MAX_BYTES=0`); available disk space and the configured free-space reserve determine capacity. A positive operator cap still limits uncompressed data. New `DNRBACKUP-ENC-3` exports gzip-compress each 64 KiB chunk before encryption; restore also accepts existing uncompressed `DNRBACKUP-ENC-1` and `DNRBACKUP-ENC-2` envelopes. The downloaded size depends on the contents. The inner version 3 archive format retains bounded file chunks and per-file checksum verification; restore installs the immutable files before replacing database rows. Native SQL/gzip and tar/gzip backups retain their existing encryption format. PDF downloads stream from persistent storage in 1 MiB chunks. PDF uploads remain bounded at 100 MiB and still validate in memory.

Uploaded PDFs and portraits use a private persistent volume with database metadata and storage keys. Database-only backups are insufficient for these files. Retain both archives named in a coordinated encrypted deployment backup's receipt. Old immutable files are retained to protect concurrent snapshots and rollback. The limits do not imply unlimited attachment capacity.

Audience ZIP exports use a separate private `audience_exports` disk volume: the `audience-jobs` worker writes it, while web and download services mount it read-only. Account release staging updates these storage contracts, backup startup and health checks, and frozen backup/download HTTP policies from the shared release definitions. New volumes use each member's Compose project name. Existing Account settings, secrets, network assignments, and recovery configuration copies remain preserved. Staging replaces the obsolete 2 GiB default backup cap with the current default and retains other explicit capacity settings. Verify both worker probes for every Account before completing a release; healthy web containers alone do not establish worker readiness.
