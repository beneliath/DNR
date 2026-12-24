# Background jobs and queue operations

Each account runs the same `audience-jobs` service against its own database. It
processes imports, exports, and bulk connection changes without an open browser.
The browser polls progress; the legacy `process_job` POST only acknowledges the
job. Each pass processes at most ten jobs, with forty rows per transaction.

Workers claim a job using `FOR UPDATE SKIP LOCKED` inside the batch transaction.
Concurrent workers skip an occupied claim. A stopped process loses its database
connection, rolling back the unfinished batch and releasing the claim. Committed
rows survive and are excluded from subsequent batches. Cancellation takes effect
between batches. A user must still be active and authorized when each batch runs;
deletes require an administrator. Resuming a failed job assigns the remaining
work to the resuming user, and a delete resume requires Admin Unlock again.

The worker uses the existing application database grants and only the private
backend network. There are no schema changes, additional static addresses, or
new outbound mail credentials. Compose, production account provisioning, local
provisioning, and release writer shutdown all include the new service. Existing
deployments must apply the current grant script (queue timestamp metadata only)
and start `audience-jobs` with the same qualified application image as their web
service. Source-bound local accounts use `update_local_development.py --apply`
for grant synchronization; check all accounts afterward with `--check`.

## Read the outcomes

The administrator's Operations page reads fresh queue outcomes directly from
that account's database. It covers account mail, task digests, correspondence,
reimbursement mail, MessageMonkey service mail, campaign recipients, bulk jobs,
and automation runs. The CLI equivalent is:

```sh
docker compose exec -T -u www-data web php /opt/dnr/bin/report_queue_health.php
```

Exit codes are 0 for healthy, 1 for attention required, and 2 for unavailable.
The JSON contains counts and fixed recovery guidance, without recipients,
message bodies, credentials, or encrypted payloads.

- Waiting and retry counts include only work due now. Future schedules and
  paused campaigns/automations do not trigger overdue warnings.
- Bulk jobs trigger attention after five minutes waiting or without progress.
- Due mail/automation work and processing delivery claims trigger attention
  after fifteen minutes. Check the worker, database, provider limits, and budget.
- Campaigns can have thousands of recipients due at once. Each send has its
  own 15-minute timer. A provider acceptance resets the timer for that send.
  A queued recipient triggers an alert when it has been due for 15 minutes
  and the same send has had no acceptances during those 15 minutes. The
  waiting count and oldest due time still show the actual backlog. Failed,
  uncertain and stalled deliveries are checked independently.
- Failures and completed jobs with row errors cover the previous 24 hours.
  Review their error details before retrying or importing corrected rows.
- Unreviewed uncertain deliveries remain actionable. An Admin can review the
  displayed campaign attempts on the delivery page with **Review Uncertain
  Sends**, confirming **Mark Reviewed — Outcome Unknown**. Those attempts remain
  uncertain in storage and in campaign reporting, but no longer fail queue health.
  New uncertain attempts still alert. The monitor never retries a delivery.

For task digests, an unrestricted administrator can use **Operations → Review
Task Notifications**. Match the displayed Message-ID to a provider receipt or
Sent-folder submission. **Provider acceptance confirmed** records `sent`, clears
the encrypted pending payload, and optionally saves the provider's UTC timestamp.
It does not claim recipient inbox delivery. **Reviewed — outcome remains unknown**
retains the uncertain state and acknowledges that specific alert. A later receipt
can resolve a reviewed unknown outcome; new uncertain notifications still alert.
Both actions preserve the attempt count, Message-ID, original send time and error,
record the actor and full evidence in the audit log, and never send or retry mail.
Changed attempts and stale review forms must be reloaded before reconciliation.

SMTP waits up to ten minutes for the final reply after transmitting DATA, as
recommended by [RFC 5321 §4.5.3.2.6](https://www.rfc-editor.org/rfc/rfc5321.html#section-4.5.3.2.6).
`DNR_SMTP_FINAL_ACK_TIMEOUT_SECONDS` defaults to `600` in the SMTP Compose overlay
and accepts 1–900 seconds; reducing it below 600 can recreate ambiguous sends.
The wait has an overall monotonic deadline, including fragmented replies. During
that wait the dispatch worker renews its current claim every 15 seconds, preserving
the original send timestamp. A renewable 30-second health allowance covers this
active wait without claiming a completed pass. An abandoned claim still expires
under the existing ten-minute lease. A timeout, disconnect or lost claim after
DATA remains uncertain and is never replayed automatically.

Structured `SMTP final acknowledgement` logs include the stable `smtp_message_id`,
`outcome` (`accepted`, `timeout`, `disconnect`, `read_error`, `invalid_response`,
`rejected`, `data_write_failure`, or `progress_failure`), `status_code`, measured
`acknowledgement_ms`, and `timeout_seconds`. They contain no body, recipient or
credentials. Match their Message-ID to the queue record and provider evidence.

Release this recovery feature with `20261208_reconcile_task_notifications.sql`,
the corresponding column-level web grants, and the updated Test Account baseline
operator. Apply the same qualified release to all active production accounts.
The nightly operator clears task notifications and their reconciliation metadata
before restoring examples, and rejects a partially installed reconciliation schema.

Worker container health continues to measure liveness. Successful heartbeats
cannot hide these separate delivery failures or stalled-job warnings.

## Campaign sending rate

The delivery page refreshes every 20 seconds. **Messages/sec** is the number
of messages SES accepted for this campaign in the preceding 60 seconds divided
by 60. The average can be low during the first minute or just after a pause.
The progress bar also counts recipients who reached a final processing state
without an acceptance. Use **Delivery Receipts** to check confirmed delivery.

The mail worker checks operational and service mail before each campaign pass.
It starts up to 100 recipients per pass and checks an eight-second deadline
before taking more work. It then finishes recording outstanding responses.
Recipients are claimed in due-time order, with recipient ID breaking ties.
One pass can reuse a reviewed newsletter and its prepared images. Changes to
the delivery invalidate that copy. Each recipient still gets an individual
consent check, personalized message, SES request and receipt.

Campaigns and service mail share the account's SES permit clock and rolling
24-hour allowance. The worker reads the configured region's SES rate. At
14 recipients per second the ceiling is 840 single-recipient requests per
minute. It counts local reservations even if AWS usage reports lag, and
waits after a throttle. Up to eight campaign requests can await responses at
once. Large MIME messages above 1 MiB and automation steps wait for their
individual response. A pause or cancellation stops new starts. Previously
submitted requests can still receive receipts. An unconfirmed request remains
uncertain and is never automatically replayed.

The SES client allows 10 seconds to connect within a 20-second total request
limit. For an unknown outcome, find the worker's `ses.failed` event by
`recipient_id` (campaign) or `service_mail_id`. The `attempt_fingerprint` is
the first 24 hex characters of SHA-256 over the stored `ses_correlation` tag.
The worker can share one `request_id` across many sends.

Check `outcome` for an invalid receipt or a receipt storage failure. For
transport errors, compare the exception type and cURL number with the
cumulative seconds to DNS lookup, TCP connection, TLS handshake and first
response byte (`namelookup_time`, `connect_time`, `appconnect_time` and
`starttransfer_time`). A reused connection can have zero setup times.
`total_time` measures the SDK call in seconds and `duration_ms` measures the
worker's elapsed time. The SDK can flag `connection_error` even after a
request body was sent. Check `size_upload` and `size_download` for the byte
counts. Uploaded bytes alone cannot establish SES acceptance.
Use the HTTP status, AWS error code and AWS request ID when available, and
check for a later signed SES event before drawing conclusions.

For a local benchmark run
`DNR_SES_BENCHMARK_PASSES=8 python3 scripts/integration_environment.py audience-ses`.
The disposable suite uses a 7,233-recipient newsletter, a restricted worker
and simulated provider responses with a typical 276 ms delay. It checks
the claim index, database transfer size, request spacing, receipt matching,
throttling and manual pause. The benchmark includes the final responses
in each pass. Live AWS latency, incoming events and other mail can reduce
production throughput.

Temporary DNS or AWS connection-check failures hold campaign sending while the
worker retries verification once per minute. They do not claim recipients or
permanently pause the approved campaign. Sending continues automatically after
a successful check. A genuinely missing/invalid domain policy or other setup
failure still pauses delivery for review, and automatic recovery never resumes
a manually paused campaign. A DNS lookup failure is reported as unavailable,
not as evidence that the domain's records are missing. Persistent interruptions
remain visible through the queue's overdue check. Ambiguous send outcomes retain
their existing uncertain status and are never retried by this recovery path.

Campaign uncertainty reviews record the Admin and timestamp on each attempt and
in the audit log. The action changes only review metadata; it preserves attempt
counts, original diagnostics, receipts and dispatch state. The confirmation is
limited to the attempts displayed when the dialog was opened. A concurrent or
later verified provider receipt can still resolve an acknowledged outcome.
The delivery page separates **Uncertain** (needs review) from **Reviewed — Outcome
Unknown**; reviewed attempts are never labelled Cancelled by this action.
Historical operator closures made before this action existed remain unchanged.

The Test Account baseline operator retires explicitly simulated failed
correspondence during isolated staging so the same fictional failure does not
reappear as a new operational incident each night. It requires the known demo
label, fictional recipient domain, exact simulation error, and no payload,
claim, start, or sent timestamp; any nonmatching sibling delivery preserves the
whole message. Chronology entries remain, and the immutable baseline is kept.
Real delivery failures continue to alert normally.

## External alerts

`scripts/queue_monitor.py` discovers all active accounts through the primary directory,
checks each account independently, verifies report identity, and sends alerts
directly through the existing verified-TLS SMTP connection. It does not enqueue
alerts in the application. Missing accounts, unavailable services, and query
failures produce attention reports. Disabled and not-yet-provisioned accounts
are excluded without suppressing checks for active accounts. Backup coverage
retains its existing stricter discovery policy. A private SMTP cache allows alerts when the
application mail worker is stopped. Docker metadata probes time out after thirty
seconds so an unresponsive engine cannot indefinitely prevent the alert or its
cached SMTP fallback.

Alerts identify the account, affected queue, counts, and recovery action. A new
condition alerts immediately; unchanged failures repeat after six hours; a
cleared condition sends one recovery notice. Alert state is saved only after
SMTP acceptance, independently for each account. The default recipient is the
existing recovery-monitor administrator; `--recipient` overrides it.

For an authorized deployment, install the reviewed helper bundle containing
`queue_monitor.py`, `install_queue_monitor.py`, `deployment_monitoring.py`, and their existing recovery helper
dependencies at `/home/dgilmore/.local/lib/moed-recovery/v1/`. Then:

```sh
python3 ~/.local/lib/moed-recovery/v1/queue_monitor.py --check-only
python3 ~/.local/lib/moed-recovery/v1/install_queue_monitor.py
```

The installer preserves unrelated cron entries, saves the previous schedule,
and installs a once-per-minute check. State is private under `~/.local/state/moed-queues/`;
syslog uses `moed-queue-monitor`. `--check-only` never sends mail or writes alert
state. Source changes alone do not install this production schedule.

On December 15, 2026, s1 received a temporary read-only campaign progress
check so the newsletter could continue on 3.0.1. The installed monitor uses
`queue-progress-3.0.1.php` alongside `queue_monitor.py` only for the original
3.0.1 reporter and helper hashes. Other images use their bundled reporter.
Include the progress check in the next application release. Once all active
accounts run that release, verify the standard monitor with `--check-only`,
restore the standard helper bundle, and retire the temporary PHP file.
The previous monitor and installation record are under
`~/.local/state/moed-queues/helper-backups/newsletter-progress-20261215T2142/`.

[Gatus monitoring](gatus-monitoring.md) covers the deployed workers and host
jobs, automatically enrolls newly deployed containers, and activates its queue
outcome check when this independent monitor is scheduled. A missing first report
then fails the check rather than leaving an installed monitor unobserved.
During a deployment, expected pauses are recorded but do not send email;
delivery failures and pre-existing queue problems continue to alert. See
[deployment notifications](gatus-monitoring.md#deployment-notifications).

## Focused verification

`python3 scripts/integration_environment.py queue-workers` creates an isolated
database and verifies bounded processing, concurrent claims, cancellation,
permission revocation, forced process termination and recovery, queue metrics
under actual web grants, and HTTP imports/exports without a processing POST.
External-alert tests mock SMTP and exercise deduplication, recovery, discovery
failures, identity mismatches, and per-account acknowledgement. No live messages
are sent by these tests.
