# Storage and delivery operations

## Integration tests

Run `sh scripts/run_integration_tests.sh disposable`. The runner creates a random
`dnr-test-*` Compose project, new credentials, private notice files, and labeled
volumes. It verifies ownership before running fixtures and destroys only its own
project afterward. Existing localhost databases and uploaded files are not test
targets. To reuse already-built images, set `DNR_TEST_APP_IMAGE`,
`DNR_TEST_INGRESS_IMAGE`, and `DNR_TEST_DATABASE_IMAGE` explicitly. Tests remain in
fresh volumes even when images are reused. Teardown removes the image tags generated for
that run, including after a failed test. Caller-supplied image references are retained.

### Local Docker Desktop storage

Run `python3 scripts/local_docker_storage.py` to check free space on the Docker
filesystem that holds the local MOED database. Use `--apply` for an immediate
cleanup or `--install` to install the current user's macOS LaunchAgent. It checks
every 15 minutes and starts cleanup below 16 GiB free. It removes unused
`dnr-test-<12 hex digits>-app|ingress|database:latest` tags at least two days old
from completed test projects, then clears build cache older than 24 hours if
space is still low. If more room is needed, it removes superseded, untagged Open
WebUI images oldest first. It retains tagged and digest-addressed images, all
images used by running or stopped containers, and the two newest unused
untagged Open WebUI versions for rollback. Account data, release images and rollback tags are outside its cleanup
scope. The guard writes its results to `~/Library/Application Support/MOED/`
and exits with an error if Docker still needs more space.

## Uploaded files and capacity

PDFs, PowerPoints, and portraits remain immutable files in `uploaded_files`.
The database holds references, metadata, and checksums. Replacing or removing a
file detaches its reference; it does not immediately delete the old bytes.
Database Backup shows current and retained byte totals. Its estimate includes the
base64 expansion of retained files. Background exports stream compressed encrypted
archives to the isolated `backup_jobs` volume, verify them, and retain completed
archives for 24 hours. Capacity is disk-limited by default; the old 2 GiB in-memory
cap no longer applies. Preserve the configured free-space reserve, monitor all
account volumes, and download/offload valuable archives before expiry. Use the
native restore-verified deployment backup for scheduled and off-host recovery.
The private `backup_restore_work` volume stages plaintext only for CLI restores;
use host disk encryption and clean up abandoned restore staging with maintenance
processes stopped. See README's encrypted backup configuration and restore runbook.

MessageMonkey audience exports use the existing `audience-jobs` worker to write
CSV files and a ZIP on the private `audience_exports` volume. JSON reads are
bounded by bytes and rows; individual saved export records are limited to 16 MiB.
Completed ZIPs remain available for 24 hours and support authenticated byte-range
downloads through the isolated download pool. Expired or failed downloads can be
prepared again from their saved export rows without reselecting live connections.
Deleting a connection invalidates affected cached ZIPs before redacting its rows;
deleting export history removes access immediately. Cleanup preserves downloads
already holding a file lock. This disposable cache is excluded from recovery
backups and can be rebuilt from the database.

Keep enough free disk for both CSV staging and ZIP output. The worker reserves
1 GiB (`DNR_AUDIENCE_EXPORT_MIN_FREE_BYTES`, minimum 64 MiB) and checks additional
space before compression; exhausted storage produces a retryable export failure.
Monitor the audience worker and `Audience ZIP downloads` queue in Gatus. The
archive builder restarts interrupted work from its saved rows and checks current
editor permission before publishing it.

Campaign review, recipient preparation, and resend selection now read bounded
batches rather than buffering the entire audience. Candidate reads also use a
2 MiB batch budget and reject individual custom-field payloads above 16 MiB.
The 100,000-recipient limit still applies. Recipient preparation remains one transaction: a bad final
recipient rolls back the whole snapshot, and retries cannot publish a partial
send. Named resend membership is sealed with each original recipient so later
tag changes cannot alter the approved resend audience.

Run `python3 scripts/integration_environment.py audience-capacity` for isolated
archive recovery, download-pool, queue-health, and campaign integration checks.
Set `DNR_AUDIENCE_LARGE_EXPORT=1 DNR_CAMPAIGN_SCALE_COUNT=100000
DNR_CAMPAIGN_SCALE_FIELD_BYTES=4096` to include the larger-than-2.5-GiB ZIP and
100,000-recipient memory qualification. These fixtures use disposable databases
and fake delivery adapters; they never send external mail.

The `file-monitor` service runs a bounded checksum pass every minute, carries its
cursor and outstanding failures across restarts, and probes actual write/fsync
access. Readiness fails if this monitor is stale, files fail verification, or
free storage falls below 128 MiB (or a higher `DNR_STORAGE_MIN_FREE_BYTES`). Check
`docker compose logs file-monitor` and Database Backup for details. Restore a
missing/corrupted file from a verified backup; do not edit a checksum to hide it.

Cleanup is an operator action, never a web request. First create and verify a
backup. Preview with:

```sh
docker compose run --rm --no-deps --entrypoint php maintenance /opt/dnr/bin/maintain_file_storage.php --prune
```

Add `--apply` to record the first observation of unused files. No newly observed
file is deleted. Subsequent approved runs can delete files observed unused for
at least 30 days. Preview again before applying deletion. Any current database
reference preserves the file. Uploads, downloads, restores and backups hold
shared lifecycle locks; cleanup requires an exclusive lock and refuses a busy
volume. The grace inventory is stored privately on that volume. If it is lost,
cleanup starts a new grace period. Do not remove files directly from the volume.

Keep pre-upgrade encrypted archives through recovery verification. Cleanup of
the current volume does not remove file copies inside those archives. Restore
the matching encrypted file archive alongside a native SQL restore.

## Encryption and production deployment

Native backups now pipe SQL and file archives directly into authenticated
secretstream encryption. Restore verification decrypts through pipes into an
isolated database and bounded file verifier. No SQL dump or file archive is
staged as plaintext on the host. Legacy unfinished plaintext staging artifacts
are removed only within the backup tool's own generated backup directories.
A private random database password used by the verification container is removed
in `finally`; abandoned labeled verification containers are removed next run.

MySQL tablespace encryption does not encrypt the separate uploaded-files volume.
Production deployment therefore checks the *actual* uploaded-files mount and its
block-device ancestry for dm-crypt before any save countdown or writer shutdown.
LVM alone does not satisfy this check. Unknown storage arrangements fail closed.
The deployment receipt records the verified backing device.

S1 requires an infrastructure change if this check fails. Provision an encrypted
block device with tested unlock/recovery keys, take a fresh restore-verified
backup, pause writers, copy the existing uploaded-files volume onto that device,
verify every registered size/checksum and ownership, and mount it at Docker's
configured volume location. Verify a reboot/unlock and a restore before retiring
the old copy. Do not reformat or relocate a live production disk as part of an
application deployment. Hardware/provider encryption needs independent evidence
and an explicit preflight implementation; an environment flag cannot bypass this
requirement. Local development is not subject to the Linux production disk check.

## Download capacity

Ingress sends authenticated presentation assets and anonymous QR-file downloads
to `downloads`, a separate bounded PHP pool with read-only file access. Login
sessions are shared with `web` in a private tmpfs volume; database authorization,
QR revocation, range requests, filenames, and visit-count semantics remain in the
application. Uploads, editing, and normal navigation use `web`. The regression
suite holds all 20 download workers with slow clients while checking normal web
responses. This is origin isolation, not a guarantee about venue bandwidth or
unlimited client concurrency. Direct requests to the internal app port bypass
this routing; publish only ingress.

## Uncertain mail delivery

Every claimed account email, digest, and correspondence delivery has a unique
claim token. A stale worker cannot complete or fail a newer claim. A stable
Message-ID is retained across retries for provider investigation; it does not
promise exactly-once SMTP delivery.

A definite SMTP rejection before acceptance follows the existing retry policy.
Transport loss after DATA, a crash after sending starts, or failure to save the
accepted result puts the delivery into `delivery_uncertain`. It is never retried
automatically. Check provider logs or the recipient before resending. The outbound
message page displays the provider reference and requires acknowledgement before
retrying uncertain correspondence. Operations counts uncertain correspondence.
For account links, request a fresh link through the normal account workflow after
checking delivery. For a digest, inspect the worker queue and provider log; a
later day's digest is independent. Preserve the queue record for investigation.
