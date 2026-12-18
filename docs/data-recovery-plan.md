# MOED data recovery

The original recovery target was one hour. The live s1 schedule inspected on
October 1, 2026 runs every four hours at eleven minutes past, and its configured
freshness limit is **four hours and thirty minutes**. The external monitor follows
that live limit; changing the limit requires reviewing the backup cadence together.
The existing nightly s1 bare-metal backup remains in place. Its root-only backup
script and full machine restore have not been independently verified here.

## Live configuration (October 1, 2026)

Encrypted recovery snapshots run on s1 every four hours and copy directly over
encrypted SMB3 to `192.168.1.18/MOED_Backups`. A five-minute freshness check reports
failure through syslog (`moed-recovery`) if the last verified **snapshot time** is
older than the configured limit or the latest attempt failed. A separate five-minute
external monitor now emails failure and recovery notifications to
`admin@beneliath.com` using verified TLS SMTP. Its verification email was accepted
by the SMTP server on October 1. Failures repeat at most every six hours; failed
deliveries retry on the next check. Configuration is cached privately so a stopped
mail-dispatch container does not prevent the host monitor from using SMTP.

The dedicated `moed_backup` account has SMB access and read/write permission only
to this share, explicit denial of the other 27 shares, and no DSM or administrator
access. The Btrfs share uses checksums, hidden enumeration and an administrator-only
recycle bin. Credentials remain in the owner's mode-600 file
`/home/dgilmore/.config/moed-backup/nas.credentials`; they are never in the repository.

The helper bundle is installed at `/home/dgilmore/.local/lib/moed-recovery/v1/`.
Its user crontab preserves existing entries, with the original saved privately in
`~/.local/state/moed-backup/crontab-before-recovery.txt`.

The first full online recovery set was verified and published as
`20260928T021510Z-90981eee-6fac0bd643edee15`. The check reported a four-minute snapshot
age before the schedule was enabled. The earlier manually replicated release
backup remains separate from the scheduler's retention inventory.

## Interrupted backups after an s1 reboot

The recovery runner records the Linux boot ID in `status.json` while a backup is
in progress. A shutdown signal (SIGTERM) or abrupt stop leaves this marker in
place. A completed run, ordinary failure or 20-minute timeout clears it. The
`@reboot` job runs `run_nas_recovery.py --retry-after-reboot` and exits immediately
unless the marker belongs to a different boot. A clean reboot, a cron restart,
an old error without a marker, or a missed schedule while s1 was off does not
trigger a backup.

The hook waits two minutes, then checks the NAS recovery key and all accounts.
It allows up to five startup checks with two minutes between them. It releases
the locks while waiting and rechecks the marker under the job lock so a newer
manual or scheduled run takes precedence. Once ready, it makes **one new full
backup of every account**. It never resumes a partially uploaded archive.
Normal verification, retention, alerts and the four-hour schedule still apply.
The five-minute `--check` remains read-only. Run
`journalctl -t moed-recovery -b` to see the boot attempt and any readiness failures.

To upgrade an existing managed schedule, install the matching
`recovery_key_setup.py`, `run_nas_recovery.py` and
`install_nas_recovery_schedule.py` in the helper directory, in that order. Run
`python3 ~/.local/lib/moed-recovery/v1/install_nas_recovery_schedule.py --upgrade`
as the schedule owner while all account backups are healthy. The installer
accepts only the standard managed block, saves the previous crontab privately
under `~/.local/state/moed-backup/` and verifies the entire updated crontab.
Running the upgrade again leaves the installed hook unchanged. Fresh installs
include the hook by default. To disable it, remove just the managed
`@reboot` line with `crontab -e`, preserving both periodic entries.

## What each run verifies

### Account coverage (October 24, 2026)

The periodic job discovers accounts from the primary account directory on every
run. It creates a separate recovery set for Shalom in Messiah and Test Account,
and automatically includes newly provisioned accounts. It checks the database's
account identity and running release before capture. Each set includes that
account's database, MessageMonkey tables, registered uploaded files, runtime
configuration and mounted secrets, including its own application encryption key.
Member deployment metadata and the effective Compose configuration are included.

The job reports success only after **every discovered account** has a verified
NAS copy. Both five-minute checks compare coverage with the current directory;
a missing/new account, stale account copy, directory failure or failed attempt
requires attention. An offline or transitioning account causes an explicit
coverage failure; the scheduler does not start disabled accounts or silently
exclude them. Previously recorded copies are retained, including inactive
accounts' last copies. Deleted directory entries no longer require new snapshots.

The existing four-hour schedule and 270-minute freshness limit are unchanged.
Retention now applies **independently to each account**: seven days of every copy,
one copy per UTC day through day 30, a minimum of two available NAS copies, and
four local copies. Legacy untagged scheduler entries belong to the primary account.

1. Check the separately protected backup-key copy still exists on the NAS with its
   recorded hash and matches the current backup key's local coverage receipt.
2. Hold the deployment lock to exclude schema/release changes. Require InnoDB
   tables, then capture a consistent transactional database dump while users work.
3. Restore that encrypted dump into an isolated, network-disabled temporary database.
   Its MySQL data directory uses a 2 GiB temporary filesystem. The limit applies
   to the restored tables, indexes and MySQL working files, even when the host
   and NAS have more free space.
   Record its schema/data fingerprint and extract the file inventory from the restore.
4. Hold the file lifecycle lock against garbage collection while capturing precisely
   those immutable uploaded files. Decrypt and verify their content hashes.
5. Encrypt the deployment configuration, runtime secret files (including the complete
   application key/keyring), tracked application source and release image identities.
   Decrypt and verify the configuration/source archives without writing plaintext
   archives on the host.
6. Upload to a unique pending NAS directory, download every archive and receipt,
   compare hashes, and publish only after all checks pass. A failed run retains
   previous good copies. A 20-minute deadline and a job lock bound overlap.

The backup decryption key has its own NAS copy encrypted with the operator's
independent recovery passphrase. The operator entered that passphrase privately,
verified decryption, and was instructed to save it in a password manager outside
s1 and the NAS. The passphrase is not stored by the scheduler. Losing it and s1's
original key would make these encrypted copies unrecoverable.

Keep every scheduled copy for seven days, then the newest copy per UTC day through
30 days, always keeping at least two copies. Pruning only affects replicas recorded
by this scheduler, validates their receipts, and journals interrupted deletion.
Four verified local snapshots per account are retained. Manual backups and protected key
archives are not automatically deleted. Failed pending uploads may need manual
inspection and cleanup. The backup account can delete its own share's files;
separate NAS snapshots or immutable/off-site copies remain a useful additional
protection against account compromise and loss of the premises.

## Deployment backup retention on s1

The user systemd timer runs daily at **3:30 a.m. America/Chicago**. It keeps
14 days of native deployment backups on s1 and leaves sets referenced by an
open recovery in place. It publishes older sets under
`MOED_Backups/deployment-retention-v1/backups/` only after reading back and
hashing every copied file and its exact database image over encrypted SMB3.
A private local journal lets it retry an interrupted retirement.

Registry downloads (including authentication, manifests, and image layers) retry
transient timeouts, temporary DNS/connection failures, interrupted responses, and
HTTP 408/429/500/502/503/504 responses up to four attempts, waiting 5, 15, then
30 seconds. A numeric `Retry-After` can extend a wait to at most 60 seconds.
Partial downloads restart from an empty temporary file. The systemd journal logs each
retry and exhaustion without credentials or response bodies. Certificate,
checksum, and permanent HTTP failures are not retried. Exhausted downloads still
fail the job and Gatus check; local retirement still requires a verified NAS
backup and database-image archive.

The job checks running and stopped containers, retained local and NAS backup
receipts, and rollback records before pruning any matching local database image.
Deployment and scheduled snapshot locks cover local removal. The separate
four-hour snapshot policy continues to manage its own snapshots and replicas.

On s1, check the schedule and the latest run or list candidates without applying
retention:

```sh
systemctl --user list-timers moed-deployment-retention.timer
journalctl --user -u moed-deployment-retention.service -n 50
python3 -B ~/.local/lib/moed-deployment-retention/v1/deployment_retention.py --check
```

Every backup's `archive-record.json` identifies its files and database image
receipt. For an OCI image, copy the receipt's `images/blobs/sha256` objects into
a separate layout under `blobs/sha256`. Create `oci-layout` with
`{"imageLayoutVersion":"1.0.0"}` and an `index.json` with
`schemaVersion: 2` and a `manifests` array containing the receipt's `manifest`
descriptor. Use its OCI tag with a tool such as Skopeo. An image recorded as
`docker-save` can be restored with `docker image load -i` using the listed
archive. In either case, verify the loaded image ID against the backup receipt
before using the release recovery procedure.

## Operator checks

On s1:

```sh
python3 ~/.local/lib/moed-recovery/v1/run_nas_recovery.py --check
python3 ~/.local/lib/moed-recovery/v1/recovery_monitor.py --check-only
journalctl -t moed-recovery --since '2 hours ago'
journalctl -t moed-recovery-monitor --since '2 hours ago'
```

The five-minute monitor publishes a summary for all accounts under **Operations
→ Data and Recovery Health → Recovery** in the primary account. A report more
than 15 minutes old is overdue. The `--check-only` command evaluates backup
coverage without publishing. To confirm publication, check that the latest
scheduled monitor log says `application health published` and that the
**Checked** time advances in Operations.

The monitor holds a shared deployment lock only while publishing the report.
If the host holds the exclusive lock, publication waits for the next scheduled
check. This keeps the health row stable while the deployment verifies database
checksums. Freshness checks and email alerts continue during the pause.

If publication fails, the monitor logs a MySQL error number, client exit code
or exception type without printing the report or credentials. Backup checks and
alerts continue independently. The monitor runs from the private s1 helper
directory, so updating the application checkout alone does not update it.

To run one backup immediately, omit `--check`. The existing schedule does not
need to be reinstalled for a manual run. Inspect
`~/.local/state/moed-backup/status.json` privately for last success/error and
`replicas.json` for the managed inventory. Review capacity and error logs regularly.
After changing the backup encryption key, rerun `recovery_key_setup.py` interactively
before expecting scheduled backups to resume successfully.

To verify complete application restores from the latest NAS copies of **all**
accounts, run on s1:

```sh
python3 ~/.local/lib/moed-recovery/v1/verify_nas_recovery.py \
  --report ~/.local/state/moed-backup/restore-drill-YYYYMMDD.json
```

This takes the scheduler lock to prevent pruning, downloads each published set
from the NAS, and checks its completion marker and every file against the
host's recorded hash inventory before decrypting. Each restore uses a fresh
database and volumes on a private internal network with no published ports or
mail workers. Linux host routes and all Docker subnet reservations are excluded
when choosing the drill network. Live account databases and files are never
restore targets. The report records account identity, database fingerprint,
MessageMonkey table count, file integrity, encrypted-record access and synthetic
administrator password/MFA sign-in. Temporary restored data and Docker resources
are removed after each account. Reports contain no account records or secrets.

## Recovery drill and remaining limits

On October 24, 2026, fresh periodic recovery sets for **both Shalom in Messiah and
Test Account** were downloaded from the NAS and restored into disposable isolated
applications on s1. Both passed the complete database fingerprint, encrypted-record
verification, administrator password/MFA sign-in, record pages and MessageMonkey
home page. Each contained all 67 MessageMonkey tables; 135 primary-account and
196 Test Account persistent files passed integrity checks. The restores took
76.4 and 45.8 seconds respectively, excluding NAS download time. Live accounts
remained ready on release 2.7.6. The sanitized results are saved in
[data-recovery-drill-2026-10-24.json](data-recovery-drill-2026-10-24.json).
The verifier now discovers encrypted tables' primary keys, including the
MessageMonkey tables keyed by `audience_id`.

`scripts/recovery_restore_drill.py` now automates a replacement application restore:
it authenticates archive checksums, restores and fingerprints a fresh database,
checks every persistent file, restores source/migrations/configuration/application
keys, authenticates every encrypted application record, and verifies password/MFA
sign-in and record pages with a synthetic administrator. Its labelled containers
and fresh volumes use an internal network, expose no host ports, and are removed
after the drill. A synthetic integration rehearsal passed on October 1; restore
and application verification took about 17 seconds for that small fixture. That
timing is not an estimate for the production dataset.

The authorized production NAS drill passed on September 30, 2026 at 9:54 p.m.
America/Chicago (October 1 UTC). The database fingerprint matched; all 100 stored
files matched their recorded sizes and hashes; encrypted application records,
password/MFA sign-in and record pages passed. The successful attempt took 49.1
seconds for restore/application checks and 74.0 seconds including transfer. The
backup key came from s1, and the exact production image contents were imported
from s1: this did not simulate losing s1 or recovering the separately protected
backup key using the operator's passphrase. Docker assigned different image IDs
on import; the drill used the imported IDs through its existing image overrides.
All private backup/key/configuration/source copies and isolated Docker resources
were removed, with cleanup independently checked. The sanitized result is saved
in [data-recovery-drill-2026-09-30.json](data-recovery-drill-2026-09-30.json).

On an explicitly approved isolated host containing a verified recovery set and
the privately recovered backup key:

```sh
python3 scripts/recovery_restore_drill.py /private/recovery-set \
  --password-file /private/recovered-backup-key --report /private/drill-report.json
```

The existing SMB backup account cannot administer DSM snapshots, and no separate off-site
destination has been supplied. Snapshot/immutable and off-site protection are
therefore not claimed as configured. Use NAS Snapshot Replication with retention
outside the backup account's deletion authority, and a separately credentialed
encrypted off-site destination; test retrieval before reporting either as healthy.

The external monitor publishes sanitized recovery status to Operations once the
data-management schema is deployed on s1. Until then, publication is unavailable
and SMTP monitoring continues independently. Reports older than fifteen minutes
are labelled overdue in Operations.

Copy a completed NAS directory and its referenced protected key archive to an
isolated recovery host. Check `replica.json` hashes before decryption. Recover the
backup key with the independently saved passphrase using the native backup crypto
format; recover deployment configuration and application keys with that key.
Restore the database and uploaded-file archives using the recorded release image
identities/source and the application's native backup tooling. Do not expose the
recovery application publicly or enable email/inbound workers during a drill.
Verify encrypted records, administrator login, representative downloads and record
relationships before promoting a restored environment. Record elapsed recovery time.

Every scheduled run tests database restoration and file integrity before transfer,
and verifies identical bytes after transfer. Synthetic integration tests also
exercise concurrent writes and protected-key recovery. A complete replacement-host
restore from NAS, including login and deployment dependencies, passed in the
authorized Mac drill described above. Representative authenticated downloads and
independent production backup-key recovery remain manual recovery checks. Image
identities and source are preserved, but container image layers
are not exported: registry/base-image availability or a rebuild is still required.
The recovery target depends on successful ongoing runs and response to failures;
a schedule alone cannot guarantee it during an outage.
