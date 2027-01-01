# Security rollout and verification

Apply one qualified release to the primary account and every active member. The checks below describe release requirements. Passing local tests does not establish the state of a deployed account.

## Before upgrading

1. Record the account inventory and check the host with the release preflight. Check disk space, host routes and every Docker network, including stopped containers. Each backend /24 uses its lower /25 for dynamic allocation and reserves .254 for ingress. For custom networks set a matching `DNR_BACKEND_IP_RANGE` that excludes all static addresses. Correct existing conflicting pools during a planned maintenance window.
2. Budget 4 GiB for each additional ClamAV instance and 128 MiB for its queue worker. Allow signature downloads and reserve time for the initial receipt backlog. Keep the existing backup, writer pause, rehearsal and recovery safeguards.
3. Confirm the primary secrets directory is private (0700). The release stages two new random credentials after backup verification. To stage them in advance or for a local upgrade, run `python3 scripts/storage_worker_secrets.py secrets` from the project root. The helper preserves existing credentials. Sites with custom secret paths must provision the two configured files themselves. Each needs a distinct random alphanumeric value of at least 32 characters. For file-backed Compose secrets, keep the parent directory at 0700 and make each individually mounted file readable by the corresponding container user. Keep credentials out of Git, shell history and logs.
4. Use the qualified release workflow for production. For a local upgrade, take a verified backup first, recreate the database service with the two new secret mounts using the existing project's Compose files, run the canonical grants and migrations, then recreate both file services and the application containers. Retain the volumes. A missing credential stops upgrade. A previously deployed application image without the new Composer package also needs a rebuild to support keys.
5. Check readiness and the effective settings below for each account before restoring traffic. Keep the previous release and verified backups until the new release passes. A failed migration, scan or recovery gate requires investigation while writers stay paused.

## Mail delivery in development

Leave `DNR_MAIL_TRANSPORT=disabled` by default. For intentional test delivery use a development SMTP mode of `scripts/compose_with_provenance.sh`. It mounts `DNR_LOCAL_RECIPIENT_POLICY_FILE` read-only in web and dispatch. The default is `var/deployment/main-local/recipient-guard.json`. Use a separate, operator-approved file for each account. Recreate the senders after replacing a bind-mounted file.

The version 1 JSON contains `account_key`, positive integer `audience_id` and `segment_id`, `segment_name` equal to `testSegment`, four distinct approved addresses in `recipients` and a `reply_to` selected from them. An optional `expires_at` is an integer Unix timestamp. New approvals should set an expiry. Pre-existing files without one still require live membership checks on every send. Any non-Compose test sender must set `DNR_OUTBOUND_EMAIL_POLICY_REQUIRED=1` and point `DNR_OUTBOUND_EMAIL_POLICY_FILE` at the approved file inside its runtime.

SMTP and SES recheck the account, exact segment rules and active records at delivery. Missing policy, an expired approval, membership drift, an unapproved envelope or visible address, and a restore hold all stop delivery. Replies are pinned to the approved address. Review queued messages after a denial before retrying. Do not disable the guard to clear a queue.

## Uploaded documents and worker access

Production starts both `document-scanner` and `document-scans`. Verify both are healthy and that `DNR_DOCUMENT_SCANNING=1` is effective for web, downloads, receipt previews and the worker. Check the worker heartbeat, a successful signature probe, no signatures older than 72 hours, no unscanned legacy receipts and no pending job older than 15 minutes. A scanner outage should enqueue a retry and leave the previous approved version available. Investigate rejected receipts before relying on a reimbursement report. Continue enforcing existing type, storage and size checks.

| Job | Allowed work | Required secret |
| --- | --- | --- |
| File monitor | Bounded metadata and checksum checks, storage health and temporary chunk housekeeping | `dnr_mysql_file_monitor_password` |
| File migrator | Move existing file and portrait data into persistent storage | `dnr_mysql_file_migrator_password` |
| Maintenance | Separately authorized preview and pruning of unused files | Dedicated maintenance credential |

Neither file job needs the application password, MFA key, routing key or platform key. Inspect grants and mount names without printing secret values. Follow the [storage pruning procedure](storage-and-delivery-operations.md) for cleanup.

## Identity and unattended work

Sessions expire after 30 hours without a request using that session. Background polls restart the timer, so an unattended tab that keeps polling can stay signed in indefinitely. Sign out before leaving a shared device. There is no countdown or expiration dialog. Admin Unlock retains its separate five-minute window and existing extension rules. A role change, revoked authentication version or restore invalidates old access.

Check environment overrides on existing deployments. Use `DNR_SESSION_IDLE_SECONDS=108000` and `DNR_SESSION_ABSOLUTE_SECONDS=0` for the rolling default. The idle setting accepts 300 through 108000 seconds. A positive absolute lifetime must be at least the idle window and expires the session even during activity. Session IDs rotate every 900 seconds by default. `DNR_SESSION_ROTATION_SECONDS` accepts 300 through 86400 seconds.

Primary and standalone administrators with two-factor authentication can register one user-verified [WebAuthn](https://www.w3.org/TR/webauthn-3/) passkey or hardware key in Account Security. Set the canonical HTTPS public origin and keep the per-account `passkeys` volume private to web replicas. Localhost HTTP is supported for development. Use the password and a fresh authenticator code to add, replace or remove a key. Sign-in offers a registered key after the password. If a device is lost, use an authenticator or unused recovery code, remove or replace the lost key, and follow the existing factor-reset process if the authenticator was lost too. Re-enroll after recovery or a credential change invalidates the binding. Keep the local [password blocklist](../src/app/Security/blocked-passwords.txt) under review with each release. It screens new passwords without changing verification of existing hashes.

## Test Account restrictions

TestAdmin, TestEditor and TestReviewer share these denials regardless of renamed profiles, role previews or role changes.

| Area | Always restricted |
| --- | --- |
| Users | Registering users, managing other users or their profile pictures, bulk user deletion |
| Administration | Account settings, task notification reconciliation and security settings |
| Delivery | Campaign and designer sends, inbox replies, flow activation and delivery configuration |
| Integrations | Mattermost linking and protected integration configuration |

Check the pinned numeric IDs in the Test Account profile after each approved baseline refresh. Password-only login additionally requires the exact expected username and role, an active ordinary member identity, and the expected MFA state. Verify that switching accounts restores the destination account's own policy. No refresh is required to install this release.

## Logs and release checks

Use the request ID, event code, HTTP status and source location for triage. Restrict access to Docker logs, backups, recovery reports and operator diagnostics. The Compose local log driver rotates at 10 MiB and keeps five files per configured service. Verify the effective driver after container recreation. Check external aggregators separately and expire older historical logs under the site's retention policy.

Run `python3 scripts/security_scans.py secrets` against the candidate Git index. Release CI scans immutable application, database, ingress, bridge and document-scanner images and writes inventory, vulnerability reports and CycloneDX SBOMs under `release/scans`. A fixable high or critical finding blocks the release. Each unfixed high or critical advisory needs an entry in [the advisory register](../operations/image-advisories.json) with `image` (exact inventory digest), `id`, `package`, `version`, `owner` and `review_by` (YYYY-MM-DD, UTC). Expired reviews block qualification. Release references and installed image IDs may differ. Review findings against the precise inventory for each run.

When a reviewed image must be rebuilt, [release image reviews](../operations/release-image-reviews.json) record the original digest, release version, Dockerfile checksum, OS version, package versions, advisory IDs, severities, owner and deadline. The final digest depends on the merge commit. At qualification the scanner checks the image ID against the scan, verifies the revision, version, repository and architecture, and writes the assignments with the exact new digest and installed image ID to `release/scans/image-advisories.json`. A changed advisory, severity, package version or available fix requires a new review or upgrade. Review dates are inclusive in UTC. Inspect the signed-off list and the scan results together.

### Reusing a current review for the next release

Before the preparation notice, the runner looks up the successful s1
deployment receipt and downloads its CI scan archive once. It verifies the
archive checksum, manifest, commit, run and five-image inventory. It matches
each CycloneDX SBOM to the recorded image ID, layers and release labels,
then checks it for new advisories with the pinned scanner. Missing or
inconsistent evidence and unreviewed high or critical findings without a
fix stop preparation. A fix available for an older installed package is
reported for upgrade. The exact rebuilt image must pass the final scan.

The early check, final scan and scheduled deployed-image check each try
Trivy first, using a new private database directory. If the downloaded
database is already due for refresh, or the download exhausts retries for
a transient network failure, the check selects Grype for the entire run.
Authentication, integrity and metadata errors stop the check. Once scanning
starts, a failure, expired database or finding cannot switch scanners.
The next run tries Trivy first again. Secret scanning still uses Trivy.

The [Grype fallback](../scripts/grype_scan.py) pins the scanner by digest
and requires a checksum-verified Anchore database less than 24 hours old.
The database updates inside a disposable container. Each scan runs offline
with the same read-only database and a private directory for expanded layers.
The early check also needs read access to the exact deployed GHCR image
digests if they are missing locally. Grype scans full Docker exports because
importing the Trivy CycloneDX files alone can miss source package mappings.
The image configuration and ordered layers must match the verified inventory.

Grype reports preserve native advisory IDs, severities, installed versions
and fixes. The same upgrade and review rules apply. Check each native
`*.grype.json` report alongside its `*.vulnerabilities.json` policy report
in the scan directory. Trivy still generates each CycloneDX inventory
offline from the same archive. A scan warning, missing coverage or an
unusable second database stops qualification. Never change review dates
or exempt findings to compensate for differences between scanners.

When preparing the target version, only records that still
match the deployed register, Dockerfile, repository, operating system,
architecture, exact package versions, severities, owner and deadline qualify.
The signed list, recorded assignments and the scan must agree. Only the
target version and the previously qualified image digest can change.

If the deployment receipt or the qualified archive is missing, recover the
verified evidence before starting a release. If a review cannot carry forward,
inspect the candidate and supply an explicit review for the target release.
The runner never extends a
deadline. Retrying a prepared version preserves existing target records.
The final build still scans all five immutable images. A fixable high or
critical issue blocks publication, as does an unassigned finding at either
severity. Never edit a deadline just to pass a build.

#### 3.3.26 image review, January 1, 2027 UTC

The [register](../operations/release-image-reviews.json) identifies the
verified 3.3.25 source digests and the 3.3.26 recipes. I compared each
remaining High or Critical ID, severity, package and version with the
rebuilt AMD64 images using Grype 0.124.0 and Anchore data built at
06:21:09 UTC. All 470 remaining matches were present on those source
digests. The review expires January 7 UTC with the existing owner.
The exact merged builds still require qualification. Resume review
immediately on any new fix, altered exposure or scanner discrepancy.
A return to fresh Trivy data can require a new assessment where its
package list or severity differs.

[PHP 8.6.1](https://www.php.net/releases/8_6_1.php) removed 16 findings
each in app and ingress. Pointing the unused Bridge launcher at the
patched engine removed 21. The Bridge CLI reported 3.25.0+dnr.1. Its
GNU coreutils implementation was already updated to 9.7-3ubuntu2.1
despite two lower-severity matches on the Ubuntu wrapper package.
[gosu 1.20](https://github.com/tianon/gosu/releases/tag/1.20) removed the
moby/sys/user finding. A disposable MySQL 8.4.13 instance started as
mysql with table encryption enabled and restored a synthetic campaign
row from a logical dump with byte-for-byte equality.

**Oracle Linux 9.9.** Grype reports seven High matches against epoch 10
RPMs in the security-validation channel. The database uses standard
x86_64 packages. The following standard advisories cover the same CVEs,
including the separate March GnuTLS fix. The installed OpenSSL and
openssl-libs release is `1:3.5.10-1.0.1.el9_9` and GnuTLS is
`3.8.10-10.el9_9`.

| Security-validation erratum | Installed standard fixes |
| --- | --- |
| [50075](https://linux.oracle.com/errata/ELSA-2026-50075.html) | [1473](https://linux.oracle.com/errata/ELSA-2026-1473.html) for 12 OpenSSL CVEs |
| [500448](https://linux.oracle.com/errata/ELSA-2026-500448.html) | [77396](https://linux.oracle.com/errata/ELSA-2026-77396.html) for one OpenSSL CVE |
| [500743](https://linux.oracle.com/errata/ELSA-2026-500743.html) | [111466](https://linux.oracle.com/errata/ELSA-2026-111466.html) for 13 OpenSSL CVEs |
| [50346](https://linux.oracle.com/errata/ELSA-2026-50346.html) | [20612](https://linux.oracle.com/errata/ELSA-2026-20612.html) for 14 GnuTLS CVEs and [4188](https://linux.oracle.com/errata/ELSA-2026-4188.html) for CVE-2025-14831 |

For these exact matches the policy report retains the incompatible RPM as
`OtherChannelFixedVersion` with `InstalledBaseOSErrata`. The native report
retains every original fix. The findings still require a current owner
and digest binding. A change to the matched RPM, channel, advisory,
severity, OS, architecture or sole fix invalidates this assessment.

**Open findings.** The [Debian tracker](https://security-tracker.debian.org/tracker/)
showed all 98 Debian IDs open on Trixie. The register includes 261 package
matches in app and 197 in ingress. The [Alpine 3.25 database](https://secdb.alpinelinux.org/v3.25/main.json)
listed no fixes for the scanner's two IDs across five packages. Retain the
following short-term decisions and recheck for distribution updates.

| Component | Exposure reviewed and remaining risk |
| --- | --- |
| curl (38 IDs) | Debian marks these minor. Integrations use individual HTTP(S) handles with bounded timeouts. No application use of FTP, SCP, TFTP, curl mail protocols, SSH defaults, multi callbacks, HTTP server push, Digest, persistent cookie jars or HSTS files was identified. HTTP response and TLS handling remain exposed to remote peers. Revisit before enabling proxies or shared handles. |
| OpenSSL, SASL and Kerberos | Neither custom CCM setup nor certificate callbacks accepting verification errors were identified. The PHP curl backend is OpenSSL. The DIGEST-MD5 plugin, Kerberos servers and Apache Kerberos authentication were absent. Recheck before changing authentication or trust settings. |
| OpenSSH | Only app supplies the client. The AI Coach tunnel uses configured credentials, pinned hosts and strict verification. The trusted peer and configured username remain relevant. Neither image supplies sshd. |
| Poppler, TIFF, qpdf and C++ runtime | Receipt PDFs reach native parsers. Thumbnail rendering has 12 seconds wall time, 10 CPU seconds and 256 MiB. Compatibility conversion has 20 seconds, 15 CPU seconds, 256 MiB and a 32 MiB output limit. These limits bound resource use but cannot prevent memory faults. Keep parser updates a priority. No tiffcrop or direct use of the affected C++ queue API was found. |
| libxml2 and Expat | The import limits and XML restrictions detailed below still apply. The parser retains risk on uploaded content. No direct Expat, Python binding or XInclude usage was identified. Apache has no DAV module enabled. |
| SQLite, Perl and utilities | No SQLite shell, application FTS5 or changeset workflow was found. No application input is passed to Perl module loading, CPAN metadata, POD, Archive::Tar, infocmp or TPM decryption. The Perl findings include two Critical IDs. |
| glibc, X11, ACL and util-linux | Only C, C.utf8 and POSIX locales were available. No display server, user-selectable locale catalog, privileged application ACL management, mounts or namespace joins were identified. Keep current container restrictions. |
| ClamAV scanner | BusyBox has no httpd applet and the scanner runs no CGI service. The OpenSSL issue involves accepting certificate verification errors. Keep signature update verification enabled and monitor download availability. |

#### 3.3.25 app and ingress review, December 31, 2026 UTC

The [review register](../operations/release-image-reviews.json) covers the
exact package versions and severities below through **January 7, 2027 UTC**.
The owner is unchanged. This is a seven-day risk review for the next patch.
The packages remain affected. Upgrade when a fix becomes available and
reassess earlier if the inputs, services or isolation controls change.

I checked the Debian Trixie tracker for all 45 advisory IDs and rescanned
the five verified inventories from [3.3.24 CI run 52776179730](https://github.com/beneliath/DNR/actions/runs/52776179730)
with the pinned Trivy scanner. The database was updated December 31 at
07:08 UTC. The archive checksum matched GitHub. The previous 188 package
records matched the existing reviews. The only additions were two records
for [CVE-2026-159452](https://security-tracker.debian.org/tracker/CVE-2026-159452).

| Image | High package records | Critical package records | Distinct advisories |
| --- | ---: | ---: | ---: |
| Application | 103 | 2 | 45 |
| Ingress | 84 | 1 | 34 |
| Database, bridge and document scanner | 0 | 0 | 0 |

The totals overlap across images. There were 43 distinct High and two
distinct Critical advisories, with no fixed versions reported at those
severities. Fresh scans of both complete linux/amd64 images matched the
inventories exactly. All 70 application layers and 22 ingress layers
matched the CI records. The reviewed digests refer to these 3.3.24 images.
Both recipes are unchanged. The five-inventory release check passed with
the new decisions. CI must still qualify the exact 3.3.25 builds.

**SQLite.** The new finding concerns FTS5 in `libsqlite3-0`
`3.46.1-7+deb13u2`. Debian classifies it as minor on Trixie. Both images
have SQLite support in PHP and an Apache SQLite driver package. In
read-only containers with networking disabled, neither image enabled
Apache DBD or configured a SQLite database. MOED uses [MySQL](../src/config.php#L23).
The packaged PHP application and ingress had no SQLite or FTS5 references.
The only Composer matches were two file extensions in a MIME type table.
Neither image provided the SQLite shell. No application path was identified
for opening SQLite databases, using FTS5 or applying SQLite changesets.
Review again before adding any of these features. The six related
advisories remain in scope for the same reasons.

**Existing decisions.** The table groups all 44 prior advisories by the
runtime capability reviewed. The Debian links record vendor status.
Libraries used for uploads and network access retain residual risk.

| Component and advisories | Basis for the short review period |
| --- | --- |
| SQLite · [CVE-2026-119373](https://security-tracker.debian.org/tracker/CVE-2026-119373), [CVE-2026-119374](https://security-tracker.debian.org/tracker/CVE-2026-119374), [CVE-2026-119379](https://security-tracker.debian.org/tracker/CVE-2026-119379), [CVE-2026-119586](https://security-tracker.debian.org/tracker/CVE-2026-119586), [CVE-2026-154739](https://security-tracker.debian.org/tracker/CVE-2026-154739), [CVE-2026-154740](https://security-tracker.debian.org/tracker/CVE-2026-154740) | The database, FTS5, changeset and shell checks above apply to both images. |
| libxml2 · [CVE-2026-6653](https://security-tracker.debian.org/tracker/CVE-2026-6653), [CVE-2026-74860](https://security-tracker.debian.org/tracker/CVE-2026-74860), [CVE-2026-86138](https://security-tracker.debian.org/tracker/CVE-2026-86138), [CVE-2026-86140](https://security-tracker.debian.org/tracker/CVE-2026-86140), [CVE-2026-86142](https://security-tracker.debian.org/tracker/CVE-2026-86142), [CVE-2026-86143](https://security-tracker.debian.org/tracker/CVE-2026-86143), [CVE-2026-86144](https://security-tracker.debian.org/tracker/CVE-2026-86144) | Uploaded XML is in scope. [XLSX](../src/audience_xlsx.php#L9) limits size, depth and node count and disables DTD loading, validation and entity substitution. [SVG](../src/audience_svg.php#L6) rejects declarations before parsing. [Slides](../src/presentation_slidedeck_helpers.php#L51) use non-network parsing and check document types after parsing. Those checks cannot rule out parser faults, including the Critical finding. No Python libxml2 package or application XInclude use was found. |
| Expat · [CVE-2026-113351](https://security-tracker.debian.org/tracker/CVE-2026-113351), [CVE-2026-115506](https://security-tracker.debian.org/tracker/CVE-2026-115506), [CVE-2026-117610](https://security-tracker.debian.org/tracker/CVE-2026-117610), [CVE-2026-118370](https://security-tracker.debian.org/tracker/CVE-2026-118370), [CVE-2026-137992](https://security-tracker.debian.org/tracker/CVE-2026-137992) | The reviewed import code uses XMLReader and DOM. No direct Expat parser use was found in application PHP. Recheck on changes to parsing libraries or Apache XML handling. |
| OpenSSH client · [CVE-2026-60002](https://security-tracker.debian.org/tracker/CVE-2026-60002), [CVE-2026-106583](https://security-tracker.debian.org/tracker/CVE-2026-106583) | The app uses SSH for the [AI Coach tunnel](../docker/ai-coach-tunnel.sh#L10). It runs unprivileged with a configured destination, pinned known hosts and strict checking. The Critical client issue remains relevant to trusted peer behavior. Reassess before changing that peer or allowing user-selected destinations. |
| OpenSSH server · [CVE-2026-59999](https://security-tracker.debian.org/tracker/CVE-2026-59999), [CVE-2026-60000](https://security-tracker.debian.org/tracker/CVE-2026-60000), [CVE-2026-106553](https://security-tracker.debian.org/tracker/CVE-2026-106553), [CVE-2026-106555](https://security-tracker.debian.org/tracker/CVE-2026-106555) | The application package is the client. Neither image runs or supplies sshd. |
| Kerberos · [CVE-2026-137717](https://security-tracker.debian.org/tracker/CVE-2026-137717), [CVE-2026-144713](https://security-tracker.debian.org/tracker/CVE-2026-144713), [CVE-2026-144715](https://security-tracker.debian.org/tracker/CVE-2026-144715) | The images contain client libraries. Neither provides the KDC or administration daemon. No Apache Kerberos module or application realm mapping was found. |
| curl · [CVE-2026-8458](https://security-tracker.debian.org/tracker/CVE-2026-8458), [CVE-2026-12064](https://security-tracker.debian.org/tracker/CVE-2026-12064) | Reviewed integrations use HTTP or HTTPS. No application use of Negotiate authentication or curl default SSH transfer protocols was found. |
| NSS and TIFF · [CVE-2026-149235](https://security-tracker.debian.org/tracker/CVE-2026-149235), [CVE-2026-52490](https://security-tracker.debian.org/tracker/CVE-2026-52490) | PHP curl uses OpenSSL. Poppler links NSS and libtiff. The [receipt renderer](../src/reimbursement_receipt_helpers.php#L45) runs in a subprocess bounded to 12 seconds, 10 CPU seconds and 256 MiB. A failed render may leave a missing preview. The app lacks tiffcrop. |
| X11 · [CVE-2026-88806](https://security-tracker.debian.org/tracker/CVE-2026-88806), [CVE-2026-88807](https://security-tracker.debian.org/tracker/CVE-2026-88807) | The application processes documents without an X server or configured display. Recheck before enabling graphical clients or display forwarding. |
| glibc · [CVE-2026-146838](https://security-tracker.debian.org/tracker/CVE-2026-146838) | Both images exposed only C, C.utf8 and POSIX locales. PHP used C.UTF-8. Recheck if adding locales or character conversion settings. |
| File access · [CVE-2026-54369](https://security-tracker.debian.org/tracker/CVE-2026-54369) | The repository's ACL provisioning runs on the host. No application workflow was found that applies privileged ACL changes to user-selected paths. |
| util-linux and systemd · [CVE-2026-76642](https://security-tracker.debian.org/tracker/CVE-2026-76642), [CVE-2026-78408](https://security-tracker.debian.org/tracker/CVE-2026-78408), [CVE-2026-78409](https://security-tracker.debian.org/tracker/CVE-2026-78409), [CVE-2026-78410](https://security-tracker.debian.org/tracker/CVE-2026-78410), [CVE-2026-16742](https://security-tracker.debian.org/tracker/CVE-2026-16742) | The images contain mount and namespace utilities. Reviewed application workflows do not perform mounts or join namespaces. Neither image supplies systemd-homed. Retain restricted capabilities. |
| Packaging and utilities · [CVE-2026-91094](https://security-tracker.debian.org/tracker/CVE-2026-91094), [CVE-2026-24882](https://security-tracker.debian.org/tracker/CVE-2026-24882), [CVE-2026-9538](https://security-tracker.debian.org/tracker/CVE-2026-9538), [CVE-2025-69720](https://security-tracker.debian.org/tracker/CVE-2025-69720) | No application workflow unpacks Debian source packages, uses TPM decryption, invokes Perl Archive::Tar or runs infocmp on user input. The application image lacks dpkg-source and tpm2daemon. |

The release policy still blocks unreviewed High or Critical findings and
requires upgrades when fixes are available. The compressed receipt test
passed on native ARM64 with the worker's configured limits. Rosetta could
not run the amd64 conversion under the same memory limit. The amd64 images
were scanned in full. Live production overrides were outside this review.

#### 3.3.20 app and ingress review, December 28, 2026 UTC

Both Dockerfiles now normalize file permissions on copied application files.
I reviewed fresh local linux/amd64 builds of both recipes, including the
updated Composer dependencies. The pinned scanner used the December 28
13:15 UTC database. The scanned image configurations and layers matched the
exported images. The app had 102 high and two critical package findings.
Ingress had 83 high and one critical. All affected packages, versions,
advisory IDs and severities matched the existing assignments, with no
available fixes reported at either severity.

The [review register](../operations/release-image-reviews.json) records
the candidate digests and recipe hashes. The owner and January 3, 2027
deadline remain unchanged. Final CI checks the exact merged images again.

#### 3.3.19 app and ingress review, December 28, 2026 UTC

The pinned scanner rechecked all five verified inventories from
[run 52189818809](https://github.com/beneliath/DNR/actions/runs/52189818809)
using the December 28, 01:20 UTC advisory database. The app had 102 high
and two critical package findings. Ingress had 83 high and one critical.
The other three images had none at either severity. All 44 distinct
advisories, affected packages, versions and severities matched the previous
assignments exactly. The scanner reported no available fixes.

Debian still lists the installed versions of
[libxml2](https://security-tracker.debian.org/tracker/CVE-2026-6653)
in both images and the
[OpenSSH client](https://security-tracker.debian.org/tracker/CVE-2026-60002)
in the app as vulnerable. This patch changes only profile photo styling
at runtime. Both image recipes and the XML and SSH code paths are unchanged.

The [approved renewal](../operations/release-image-reviews.json) keeps the
same owner and covers only the matching findings through January 3, 2027 UTC.
The rebuilt images must still pass the final scan.

#### 3.3.0 app and ingress review, December 23, 2026 UTC

The pinned scanner checked the verified Debian 13.8 inventories from
[run 51151071805](https://github.com/beneliath/DNR/actions/runs/51151071805)
with the December 23, 13:12 UTC advisory database. The app had 104 high or
critical package findings, up from 99. Ingress had 84, up from 80. All nine
new findings were HIGH and the scan reported no fixed versions. The image
IDs matched 29 app and four ingress containers on s1. Neither build recipe
changed.

- [CVE-2026-144715](https://access.redhat.com/security/cve/cve-2026-144715)
  affects the Kerberos administration daemon. Each inventory contains four
  [Kerberos libraries](https://security-tracker.debian.org/tracker/CVE-2026-144715).
  Neither image has `kadmind` or a KDC configuration.
- [CVE-2026-149235](https://access.redhat.com/security/cve/cve-2026-149235)
  concerns an NSS race that can crash a consuming process. Only the app
  contains [libnss3](https://security-tracker.debian.org/tracker/CVE-2026-149235).
  PHP and curl use OpenSSL. Apache has no enabled NSS module. Poppler links
  to NSS, so a receipt preview failure remains a possible risk. MOED renders
  a local PDF in a separate `pdftoppm` process with a 12-second timeout,
  10 CPU seconds and 256 MiB of address space. A failed render returns no
  thumbnail and preserves the original receipt.

The [review register](../operations/release-image-reviews.json) retains
the owner and December 27 UTC deadline for these exact packages. Reassess
before enabling Kerberos administration, using NSS for network traffic or
changing PDF processing. The final image scan still blocks available fixes.

#### 3.2.17 app and ingress review, December 22, 2026 UTC

The pinned scanner rechecked the verified inventories from
[run 50965698514](https://github.com/beneliath/DNR/actions/runs/50965698514)
using the December 22, 13:16 UTC advisory database. The app had 99 high or
critical package findings and ingress had 80. Each gained six HIGH findings
across two advisories. The scanner reported no fixed package versions.

- [CVE-2026-144713](https://security-tracker.debian.org/tracker/CVE-2026-144713)
  concerns cross-realm Kerberos principal mapping. Neither image had a Kerberos
  configuration, keytab or enabled Apache Kerberos authentication module in
  the runtime check. MOED does not configure Kerberos realm mapping.
- [CVE-2026-146838](https://security-tracker.debian.org/tracker/CVE-2026-146838)
  concerns CP1255 and CP1258 character conversion. Both images offered only
  `C`, `C.utf8` and `POSIX` locales. PHP used `C.UTF-8`.

The s1 check matched 29 app and four ingress containers to the verified image
IDs and found no relevant environment overrides or mounts. Neither build
recipe changed. The [review register](../operations/release-image-reviews.json)
retains its owner and December 27 UTC deadline. Reassess if locale or Kerberos
configuration changes. The final image scan still blocks available fixes.

#### 3.2.8 app and ingress review, December 21, 2026 UTC

The pinned scanner rechecked all five verified inventories from
[run 50688325012](https://github.com/beneliath/DNR/actions/runs/50688325012)
using the December 20, 19:07 UTC advisory database. The app had 93 high or
critical package findings and ingress had 74. The 40 distinct advisories,
package versions and severities matched the previous assignments exactly.
The scanner reported no fixed version for those packages and no high or
critical findings for the other three images.

Debian still lists the installed versions of
[libxml2](https://security-tracker.debian.org/tracker/CVE-2026-6653)
in both images and the
[OpenSSH client](https://security-tracker.debian.org/tracker/CVE-2026-60002)
in the app as vulnerable. This patch adds no new XML parser or SSH client
calls. The [approved review](../operations/release-image-reviews.json)
retains the same owner and covers only the matching findings through
December 27, 2026 UTC. The rebuilt images must pass the final scan.

#### 3.1.10 app and ingress review, December 19, 2026 UTC

The pinned scanner reproduced two HIGH findings on the verified Debian 13.8
inventories from [run 50444469165](https://github.com/beneliath/DNR/actions/runs/50444469165).
[CVE-2026-154739](https://security-tracker.debian.org/tracker/CVE-2026-154739)
and [CVE-2026-154740](https://security-tracker.debian.org/tracker/CVE-2026-154740)
affect SQLite full-text search (FTS5). The scanner reported no fixed version
for the installed [Debian package](https://packages.debian.org/trixie/libsqlite3-0).

PHP has SQLite support in both images. The application uses MySQL. Review of
the application source and enabled Apache configuration found no use of SQLite
or FTS5. Reassess before introducing SQLite queries or opening SQLite files.

The approved [temporary exceptions](../operations/release-image-reviews.json)
cover only those two findings on `libsqlite3-0` version `3.46.1-7+deb13u2` in
the app and ingress images through December 20, 2026 UTC. The owner and deadline
remain unchanged. A fixable finding still requires an upgrade.

#### 3.1.7 app and ingress review, December 18, 2026 UTC

The pinned scanner rechecked the verified Debian 13.8 inventories from
[run 50261073522](https://github.com/beneliath/DNR/actions/runs/50261073522).
Both reported [CVE-2026-146838](https://security-tracker.debian.org/tracker/CVE-2026-146838)
for `libc-bin` and `libc6` at `2.41-12+deb13u6`, with no Debian 13 fix.
The affected conversion uses CP1255 in the `yi_US` locale or CP1258, which
has no corresponding glibc locale. The image IDs on s1 matched the scans.
Both had only `C`, `C.utf8` and `POSIX`. PHP used `C.UTF-8` for character
handling. None of the 28 app or four ingress containers had locale overrides
or locale mounts. The release changes neither image recipe nor locale selection.

The affected locale is unavailable in this deployment. Reassess before adding
locales or custom character conversion settings. The register retains the
existing owner and December 20 deadline. The refreshed high and critical
findings no longer included CVE-2026-137717 for either inventory.

#### 3.1.1 app and ingress review, December 16, 2026 UTC

The pinned scanner reproduced [CVE-2026-137717](https://security-tracker.debian.org/tracker/CVE-2026-137717)
on the two Debian 13.8 images from [run 49899854747](https://github.com/beneliath/DNR/actions/runs/49899854747).
The advisory concerns the Kerberos Key Distribution Center (KDC). The scanner
flagged four shared libraries at version `1.21.3-5+deb13u2` and reported no
fixed version for Debian 13. Inspection of every verified filesystem layer
found neither the `krb5kdc` daemon nor KDC configuration in either image.

The [review register](../operations/release-image-reviews.json) covers those
four packages at that version and retains the existing owner and December 20
deadline. Reassess before adding a KDC or changing either image recipe.

#### 3.0.2 app and ingress review, December 16, 2026 UTC

The pinned scanner reproduced two additional high findings on the Debian 13.8
images from [run 49718503731](https://github.com/beneliath/DNR/actions/runs/49718503731).
The scan reported no fixed package versions. Inspection of both exported filesystems
and installed package lists found neither affected command-line tool.

- [CVE-2026-91094](https://security-tracker.debian.org/tracker/CVE-2026-91094) concerns unpacking Debian source packages. Both images contain `dpkg` 1.22.22 and lack `dpkg-source`, `dpkg-dev` and the `Dpkg/Source` Perl modules.
- [CVE-2026-119586](https://security-tracker.debian.org/tracker/CVE-2026-119586) concerns the SQLite shell's recovery command. Both images contain `libsqlite3-0` 3.46.1-7+deb13u2 and lack the `sqlite3` shell.

The [review register](../operations/release-image-reviews.json) retains the
existing owner and December 20 deadline. Reassess before adding either tool or
changing the image recipes.

On the deployment host, run `python3 scripts/security_scans.py deployed` under the deployment operator. Check the named Compose projects and optional services in the inventory under `~/.local/state/moed-scans/`. Install the [operator cron entries](../operations/security-checks.cron) only after checking the host paths, project name, time zone, backup window, Docker access and alert forwarding for `moed-security`. These schedule daily rescans of the installed image IDs and a weekly isolated NAS restore. Retain the evidence in restricted storage and review failures promptly.

## Recovery drill

After a fresh backup, use `python3 scripts/verify_nas_recovery.py --report /private/operator/path/drill.json` with a new protected report path on the operator host. The drill checks account coverage, reads back the encrypted off-host key copy and verifies its checksum, then uses the matching key to restore the database, files, source and configuration in isolation. For a separate operator recovery exercise, supply `--recovery-key-file` pointing to an independently recovered copy on private temporary storage. Check `independent_key_used` and securely dispose of the temporary key after the exercise. The scheduled check uses the installed key. A matching encrypted copy alone cannot prove that an operator still has the recovery passphrase.

Review per-account snapshot age, elapsed time, checksums, session revocation, disabled outbound networking, mail hold and total fleet time. The initial limits follow existing backup freshness and timeout settings of 4½ hours and 20 minutes per account. Snapshot age bounds potential data loss. It does not measure lost records. Confirm objectives with operations before rollout. Keep mail held after any actual recovery until an authorized operator has reconciled provider receipts, uncertain sends, subscription changes and consent since the snapshot. Follow the [recovery procedure](storage-and-delivery-operations.md) before any explicit release of the hold.

## Local qualification

Run the repository PHP and Python suites, including `tests/session_rotation_test.php`, the four PHPStan configurations, and the `passkey` browser test. Use `python3 scripts/integration_environment.py` with each of `backups-http`, `scanning` and `recovery` in turn. These create disposable infrastructure, use synthetic data and avoid real recipients. Keep the synthetic timings separate from deployment recovery evidence.
