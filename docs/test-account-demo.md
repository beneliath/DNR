# Test Account demonstration data

The live demonstration is at https://moed.beneliath.com/a/test-account on s1.
`TestAdmin`, `TestEditor`, and `TestReviewer` are ordinary Account Admin, Editor,
and Reviewer users with no platform identity. Their passwords are supplied
separately. Only these operator-pinned demo identities may sign in without MFA;
all other users continue to require it. The exception checks the private numeric
user ID, fixed account key, member mode, exact username, matching role, active
status, and absence of both SuperAdmin privilege and enrolled MFA. Changing
eligibility revokes the password-only session.

TestAdmin sees only itself under Users. Server-side guards block other user
profiles, password/MFA resets, lifecycle actions, bulk user deletion and invitations.
Its username and role stay fixed while personal profile fields remain editable.
Account Security is hidden and forbidden for every Test Account user, including
Editor, Reviewer, ordinary Admin, and linked SuperAdmin identities. Direct GET/POST
requests to password changes/recovery, MFA setup/recovery codes, and recovery-email
changes/verification are blocked in this Account. Authentication MFA challenges
still apply to users outside the three pinned demo exceptions. Account Settings
remains hidden and forbidden for TestAdmin, including direct GET/POST requests.
The operator's SuperAdmin login remains available with its existing MFA.
Mattermost is hidden on My Profile for every Test Account user, including linked
SuperAdmins. Direct page GET/POST and integration API access are also forbidden.
Other Accounts retain their normal Mattermost access.

The original synthetic fixture was anchored to October 12, 2026 and spans July
12, 2026 through July 12, 2027, with events in every intervening month. Its hosts,
contacts, speakers, titles, narratives, financial amounts, receipts, notes,
PowerPoint deck and avatars are fictional. Production was inspected in read-only
transactions for patterns, and its business-record hashes were recorded for a
before/after comparison. No production business records or assets are imported.
Email addresses use `example.invalid`, phone numbers use the reserved 555-01xx
range, and speaker web links point to `example.org`. Map pins are approximate
city centers, identified as such in the sample notes. Simulated correspondence
has no deliverable payload; seeding never queues SMTP messages or notifications.

## Coverage

The fixture includes 19 organizations, 35 contacts, four speakers and 15 engagements, with a smaller presentation/checklist set.
There are six active pipeline inquiries, eight visible inquiry records plus one
archived example, and only three overdue tasks at the initial anchor date. It covers:

- Every event type, confirmation status and lifecycle; single and multi-day
  schedules, upcoming/ongoing/completed events, a postponement linked to its
  replacement, cancellation, and an archived event.
- Calendar, dashboard, date filters, search, birthdays, map pins, standard event
  checklists, overdue and upcoming work, all task statuses/priorities, unassigned
  work and archived tasks.
- Every inquiry stage and intake source, linked next actions, stage history,
  booked inquiries and declined/archived examples.
- Host, on-site, travel, billing and materials contacts; multiple organization
  affiliations, an unaffiliated contact, archived contacts/organizations, and
  intentional duplicate-review/merge candidates.
- Speaker biographies, avatars, web/custom links, PDF notes, a real six-slide
  PowerPoint deck, QR downloads and illustrative link statistics.
- Chron histories, simulated incoming/outgoing correspondence, Mail Review and
  reply-follow-up work, without sending actual messages.
- Three final financial reports, a corrected report with revisions, a financial
  draft, confirmed zeros and amounts still awaiting confirmation.
- Eight owned expenses, seven generated PDF receipts, two simulated submitted
  reimbursement packages (one archived), a correction note, an editable draft,
  available/unreceipted expenses, and fictional reimbursement setup.

Admin features such as users, templates, settings, exports and archives are
available through the ordinary Account Admin permission set. Calendar tokens,
new invitations, AI Coach conversations and live integration activity are created
by the tester through their normal UI workflows. Immutable financial/submitted
records retain the application's normal deletion restrictions; the operator's
explicit demo refresh can replace the fictional baseline.

## Connected ministry workflows

The December 4, 2026 refresh adds `scripts/test_account_workflow_scenarios.php`
after the immutable-baseline restore and MessageMonkey setup. It models a
fictional teaching ministry with actual work to do: the Savannah weekend is
underway, the Mesa gathering needs final preparation, the Franklin forum needs
follow-up, Olive Branch is considering another visit, and Norfolk has a linked
postponement/replacement. Event descriptions, inquiry next actions, team tasks,
campaigns, Inbox conversations and reusable replies describe that work. Seven
people share their fictional identity/email across MOED and MessageMonkey.
The financial closeout draft, completed reports, expense receipts and submitted
reimbursement packages remain available in the original business workflow.

Try these paths as TestEditor (TestReviewer can inspect the readable records):

- Open the Mesa engagement, review its contacts and checklist, then find Casey's
  access feedback in MessageMonkey Inbox and prepare a reply.
- Follow Avery's Olive Branch inquiry to its next-action task; compare the
  completed Plano event, Avery's connection notes and regular gift history.
- Open Jamie Ellis's New Harbor profile and first gift. Compare the thank-you
  letter and Jamie's reply with Quinn Patel's first gift, which still needs a
  personal thank-you.
- Compare Taylor's decreased giving with Parker's lapsed history, and use their
  notes before deciding on a personal follow-up.
- Open Financial Closeouts, reconcile the draft categories and confirm all
  amounts before finalizing; compare with a completed report and expense package.

## MessageMonkey examples

The daily approved-baseline restore also rebuilds the fictional MessageMonkey
fixture in `scripts/test_account_message_monkey_samples.php`. It contains 24
connections covering all subscription statuses, VIP and archived examples, tags,
interest groups, custom fields, saved segments and notes; six simulated sent
campaigns and three editable/paused examples; reusable designs and review comments;
a 13-month campaign planner; all six form kinds with illustrative responses; four
inactive automation examples and completed history. The ten Inbox conversations
cover To Do, Needs Review, Done and Trash, an attachment, internal notes, a draft
reply and saved replies. Content → My files has six licensed, locally bundled sample photos;
Content → Brand Kit has two Test Account sample logos. Email/audience reports are
shared with the demo users. All 24 fictional connections show Interaction Location
examples for signup, confirmation, preference changes and unsubscribe, using
41 fictional events and documentation-only IP ranges. Nine recent examples show
city detail on connection profiles in Israel, Europe, Australia and Japan.
Analytics groups these interactions by country. Historical sends,
deliveries, opens, clicks and bounces are explicitly simulated; no mail was
sent. All sample addresses use `example.invalid`.

The donor-care examples contain **37 completed fictional gifts totaling $7,295.00 across
21 donors**: six manual entries and 31 processed import entries. Histories show
consistent, increasing, decreasing, first-time, major and lapsed giving, plus
donors who are non-subscribed, pending, unsubscribed, cleaned or archived. Giving
never changes email permission. A volunteer without gifts demonstrates a useful
relationship outside financial support. Personal donations remain separate from
MOED host receipts and reimbursements; no invented accounting link is implied.

Eleven additional saved segments cover giving rules, including gift
date, first/last gift, period/all-time totals, count, largest gift, changes and
no recorded gifts. Their date ranges move daily, and every segment has matching
active connections. The first-gift thank-you draft targets its saved segment;
draft automations show giving entry filters and a donor/guest conditional split.
The large-gift follow-up draft demonstrates a MOED task assigned to TestEditor.
It has no published revision and creates no tasks. Open Giving Response on
**Mesa gathering — reserve your seat** to compare donations after delivery
and after clicks on the Donate block.

In the same campaign’s **Email Report**, compare **Observed Clicks** with
**Delivery Receipts**. The percentage uses confirmed deliveries as its
denominator. Select **Observed Clicks** to open all matching connections,
including archived records. Try **Donors Only**, then **Show All Matches**.

The completed giving import retains 31 accepted gift rows, one duplicate skipped,
one pending gift skipped and one invalid-amount row for review. Its history is
dated two days before the Chicago anchor date, outside the queue monitor's
24-hour error window even during an early refresh or daylight-saving change.
The example error remains visible, and genuine recent import errors still alert.
The separate
three-row draft import is ready for mapping/review; its gifts are not counted
until a tester runs it. Only these completed/draft jobs are restored, with no
queued or processing jobs. Four shared reports cover email, audience growth,
forms and automations. Editors and admins can use **Analytics → Giving Dashboard** to compare donor
groups, inspect current recurring schedules and follow a gift to its connection.
Subsplash setup and synchronization remain disabled in Test Account.

### Correspondence, reply tasks and nearby donors

Use TestEditor or TestAdmin for these examples. Sending stays disabled.

- Search MessageMonkey for **Harbor reading circle**. Open a note, a letter and
  the newsletter conversation. Jamie Ellis's profile has three correspondence
  entries and material for a Connection Briefing. Filter Activity to gifts and
  thank-you emails, then reverse the order.
- In **Analytics → Giving Dashboard**, apply **Last 90 Days**. Under
  **Donor Statistics and Appreciation**, select **Thank You Emails**.
  Eight simulated letters cover seven fictional donors. Avery Lawson has two.
  The card counts each donor once and shows their share of all donors in the
  period. Three incoming replies appear on profiles and do not count as sent
  letters. Switching to **Last 30 Days** leaves seven letters.
- Select **Needs a Thank-You** beside the email total to find donors with a
  posted gift and no recorded thank-you email in the selected period. Use the
  circled **i** on a donor card to check its definition and the diagonal arrow
  to open matching connections.
- In TestEditor's active tasks, open Jamie's high-priority reply due today or
  Finley Ross's reply due tomorrow. Follow the link to the original Inbox
  message and expand the internal note thread. Try drafting an answer to
  Finley without changing the non-subscribed status.
- Under **Inbox → Needs Review**, Quinn Patel matches an existing connection.
  Robin Blake is new and can be added as non-subscribed.
- Ask Analytics **Show the 7 closest donors to Rockford, IL with giving history**.
  Sixteen active sample connections have fictional mailing areas. The results
  include Illinois and Wisconsin.

### Presentation giving and Subsplash

In **Engagements**, open yesterday’s event and select **Presentations**.
On the **Donate** card, open **Giving Response**. The two-hour window for
**History, Memory, and Respectful Dialogue** shows 17 fictional visits across
five cities. **Questions from the Audience** shows 12 visits across five cities.
Try **6 Hours** and press **Apply** to see more locations and gifts.
Most visits come from the host city and nearby towns around the end of
the talk. A few people follow the link later, so some hours are quiet.
The report counts new visits by minute. If an older hourly total overlaps
only part of the window, the report shows those visits separately as
possible visits. Donation times are recorded individually.

On giving days, turn off **Hide Non-First Recurring Gifts** in the second report
to include an earlier donor’s next installment. Each refresh generates visits
and independent account gifts for all 24 active scheduled presentations. The
48-hour window includes next-day visits. Upcoming reports show results only after their scheduled start,
as the sample visits and gifts fall due. Locations cannot identify donors.

**Audience → Subsplash Sync** shows Editors and Admins 90 Chicago calendar days
of simulated donations. The daily refresh fills **API Activity** with 24 hours
of fictional requests, including failures, rate limits and successful retries.
Counts decrease as the examples leave the rolling 24-hour window. Sync stays
disabled and unavailable **Last Completed Sync** results appear as dashes.

The daily refresh runs `scripts/test_account_subsplash_samples.php`
after the donor-care examples. It adds fictional gifts with varied amounts,
busier Sundays, monthly peaks and occasional quiet days. The next refresh
fills in the previous day and drops the oldest day. The base gift history stays
consistent for completed dates. Presentation gifts move with their events.

Two years of history support comparisons with prior periods and prior years.
On the **Giving Dashboard**, compare **Last 90 Days** with **Last 365 Days**.
At each reset the longer period has four times the donations and net giving
of the shorter period, including the 37 donor-care gifts. The refresh adjusts
older one-time gifts to maintain that ratio. Tester edits can change the totals.
The fixture uses 180 fictional archived, non-subscribed donors, 18 schedules
and five funds including two sub-funds. It covers split gifts, gross amounts,
fees, net receipts, amount changes, donor regions and four schedule statuses.
The original 24 sample connections, their giving histories and active segment
memberships remain intact. The fixture creates no live profiles, external API calls,
sync jobs, credentials, notifications or deliveries. Each rehearsal checks
the schedules, allocations, fee arithmetic and the app's
90 daily counts and amounts before the refresh can replace live data.

Each reset restores the original immutable baseline and then regenerates these
examples using that day's Chicago anchor. Campaign history, form activity, inbox
messages, custom event dates, report ranges and planning dates move with the reset.
The planner spans three calendar months before through nine after, including
month-end/leap-day clamping. MessageMonkey tester edits, saved reports, sample
photos and the two demo logos reset; audience identity, other Brand Kit fields,
other settings, user preferences, SES secrets and existing demo permissions remain
protected. The refresh rejects enabled/configured
SES and sendable jobs, and checks the staged/live MessageMonkey tables match.
Forms remain drafts and automations remain draft or paused.

Test Account's ordinary mail uses the shared non-delivering `log` transport. Its
SMTP endpoint settings are blank and the SMTP password is not mounted in its mail
worker. This lets testers explore composition without external delivery. The
operator `scripts/test_account_disable_outbound_mail.py` makes this change with a
verified backup while retaining the qualified application image, networks and AI
configuration; the saved member runtime carries it through subsequent releases.
The nightly refresh refuses to proceed if web or mail-dispatch has regained an
outbound transport. MessageMonkey SES remains unconfigured and account-wide
sending/setup restrictions remain enforced. External AI stays enabled: Admin and
Editor can use writing assistance, and Reviewer can use analytics assistance.

## Rebuild and refresh

A request to refresh Test Account uses the approved immutable baseline at
`/home/dgilmore/moed/var/backups/test-account-demo-baseline/20261013T002933Z-9522b69c/`,
captured on October 12, 2026 in Chicago. Its original date anchor is `2026-10-12`.
Use the then-current `America/Chicago` date as the new anchor and remap dates to
span three calendar months before through nine calendar months after, clamping
month ends and leap days. Preserve linked schedules, reimbursement snapshots and
generated documents consistently with the remapped dates.

Preserve current TestAdmin/Admin, TestEditor/Editor, and TestReviewer/Reviewer
identities, passwords, active status, pinned 2FA exemptions, and existing access
restrictions. Account Security stays unavailable to every user while in Test
Account. Preserve the operator identity and current account settings/secrets;
restore only the approved business data and assets. Keep the current shared app
release. Never use the full snapshot to overwrite live users or authentication
state, and never replay integration deliveries. Verify a fresh before-change
backup, stage the restore/remapping in an isolated database, and validate the
result before replacing live Test Account business records.

Assign all task assignees, engagement callers, inquiry owners, reimbursement
expense owners and reimbursement request owners to the current pinned TestEditor
identity after a restore. Update the owner details in saved reimbursement packages
consistently. The guarded CLI operator `scripts/test_account_set_owner.php` plans
this by default; `--apply` performs it, and `--apply --rollback` rehearses its
database transaction in an isolated copy with copied files. Use a fresh verified
backup and pause Test Account writers first.
Per-user calendar examples and historical actor attribution retain their existing
identities. Keep the original baseline unchanged.

After baseline ownership normalization, run `scripts/test_account_task_samples.php`
with `--apply` and the refresh anchor. It adds six fictional general tasks, three
each for the existing TestAdmin and TestReviewer identities, so TestEditor's
All Active Tasks and My Active Tasks cards differ. This is an addition after
the restore; it does not change the immutable snapshot or any user's access.
The same operator ensures dashboard Financial Closeouts contains at least one
ended event without a finalized report. If none remains, it adds a fictional
event ending the day before the refresh anchor, assigned to TestEditor with a
receipt draft ready to review. Existing eligible events and finalized reports
are preserved. The standalone `scripts/test_account_closeout_samples.php --apply`
operator supports this addition without a full refresh. Verify TestEditor can
open the dashboard closeout link after every refresh.

Read the baseline's `README.md`, `receipt.json`, `date-remap-manifest.json`, and
`SHA256SUMS.json` before restoring. A second verified copy is at
`output/test-account/snapshots/20261013T002933Z-9522b69c/` in the local workspace.
The private s1 bundle's `refresh-policy.json` identifies this approved baseline.
The standing [baseline refresh rule](../.cursor/rules/test-account-baseline-refresh.mdc)
applies to future requests; keep the baseline unchanged unless the user explicitly
chooses a replacement.

### Daily baseline refresh on s1

The s1 user crontab runs the approved baseline restore every morning at **02:00
America/Chicago**. It follows CST/CDT automatically. Debian cron runs the skipped
02:00 job shortly after the spring-forward change and avoids duplicate fixed-time
runs during clock changes. The managed block is `MOED TEST ACCOUNT BASELINE REFRESH`;
other cron entries remain intact.

The installed runner is
`/home/dgilmore/.local/lib/moed-test-account-refresh/v1/test_account_baseline_refresh.py`.
It links to the deployed checkout under `/home/dgilmore/moed/scripts/`.
The job resolves its helpers there and loads the current operator after acquiring
the deployment lock. Keep every helper in `OPERATOR_FILES` so the release
rehearsal, installed links and nightly integrity check cover the same files.
Maintain these files in source control. Editing a linked file directly changes
the deployed checkout.

It restores the immutable October 12 baseline, using that morning's Chicago date
and a window from three calendar months before through nine after. Monthly events
clamp month ends and leap days; event durations, presentation offsets, linked task
deadlines, inquiry next actions, historical timestamps, receipts and submitted
reimbursement packages are remapped consistently. It normalizes ownership to
TestEditor, adds the six team tasks, ensures an available Financial Closeout, and
rebuilds the date-relative MessageMonkey examples and connected ministry workflows,
including the giving ledger, safe import history, segments and reports.
After the Subsplash examples create the sample address field,
`scripts/test_account_correspondence_samples.php` builds the conversations,
letters, notes and two TestEditor reply tasks in isolation. The restore replaces
the task links together with their messages and tasks. It never imports tester
links, notifications, forwarded mail or delivery jobs.

The same refresh also runs `scripts/test_account_media_samples.php` in the
isolated database. **Schedule → Media** has 28 active posts and 24 archived
posts across the four fictional speakers and six platforms. Both tabs have two
pages at 20 rows per page. Search for `Demo` or filter by speaker and platform.
The 48 past posts have fictional visits. Three upcoming posts appear on the
calendar two, four and six days after the Chicago refresh date. One active post
has no publication date yet. Each post has eight short links with QR codes for
Test Account and example.org destinations. The daily reset replaces edited
examples, tester posts and their traffic, so use the freshly generated QR codes
after a reset.

Each run first restores/remaps/validates in a network-isolated disposable database.
Only after that passes does it pause Test Account's ingress and workers, make a
fresh encrypted restore-verified backup, and transactionally replace the explicit
business-table allowlist. The two demo Brand Kit logos are restored; users,
passwords, MFA pins, other account settings, calendar subscriptions, secrets and
the shared app release are preserved. Pending business
deliveries/queues referring to discarded tester data are cleared, never replayed.
It verifies data/assets and the demo policy and makes a verified final snapshot
before resuming the saved services without recreating containers.

The job shares the deployment lock and has its own overlap lock. It waits up to
30 minutes for each busy lock, allowing a rehearsal or deployment to finish, and
then reads the current date, deployment metadata and qualified images. A lock
timeout is recorded as a failed attempt in `status.json` and the system journal,
so an earlier success cannot mask a skipped refresh. It upgrades the
disposable baseline copy using Test Account's frozen qualified migration files,
then requires the migration ledger and column definitions to match the live schema.
The live schema/ledger and immutable baseline remain unchanged. Cleanup includes
the per-message `marketing_inbox_inbound_parts` and `marketing_inbox_route_receipts`
records for replaced inbound mail; MessageMonkey business data and its queues are reset using the reviewed allowlists;
marketing configuration and secrets are preserved (saved reports are business data). Unknown dependencies into restored or cleared tables still block
refresh for review. Every schema change must update/requalify this compatibility
path before the next scheduled run. A busy deployment, incompatible migration or
member encryption keys, failed validation/backup, or less than 2 GiB free disk
causes it to fail safely; it never downgrades the
application. If replacement has started and a later check fails, it leaves Test
Account paused for operator recovery and retains its before-change backup.

When the nightly refresh resumes services, it waits for the document
scanner to finish loading its signatures before starting the scan worker.
The worker can then complete its first pass. Each startup group has a
ten-minute limit. A failed health check leaves the refresh marked failed.
Inspect both the data receipt and the service logs before attempting recovery.
A completed data restore and a failed worker restart do not call for another
replacement of the account's records.

State, receipts and the saved original crontab are private under
`/home/dgilmore/.local/state/moed-test-account-refresh/`. Inspect `status.json`,
`latest-receipt.json` and `run.log`; a failed scheduled run also emits a
`moed-test-account-refresh` error to the system journal. Backups remain under
`var/backups/test-account-demo-before/` and `test-account-demo-pitstop/`.

Run the installed runner without `--apply` for a rehearsal, optionally with
`--as-of=YYYY-MM-DD` to verify another date. This does not replace live data.
For initial setup, rehearse `scripts/test_account_baseline_refresh.py` from
the deployed checkout. Run `scripts/install_test_account_refresh_schedule.py`
from that checkout within 24 hours. It verifies the rehearsed files and live app,
links the installed files to that release, checks the host's
Chicago timezone and running cron service, saves the original crontab, and rejects
duplicate managed blocks. Deployments check the schedule without rewriting it.

Gatus checks `status.json` for a successful live run completed within 27 hours.
An isolated rehearsal or deployment leaves that result unchanged. After a live
refresh, confirm that the latest `moed-host-test-account-refresh` result in Gatus
is successful and newer than the job's `completed_at`.

### Original seed regeneration (only when explicitly requested)

The existing `test_account_refresh.py` rebuilds the original synthetic seed. It
does not restore the captured baseline, so it is not the default operator for a
Test Account refresh under the standing policy above.

The saved s1 bundle is `/home/dgilmore/moed/var/demo/test-account/`. It contains
the seed, asset generator, original generated assets, pristine reference data and refresh operator. The
encrypted before-change and pitstop database/file snapshots live under
`var/backups/test-account-demo-before/` and `var/backups/test-account-demo-pitstop/`.
Their password is the existing member backup password, never a public login
password. `latest-receipt.json` records the exact snapshot paths and fixture
window. The native snapshot tool decrypts/restores the SQL into a disposable
network-isolated database and verifies every referenced file before reporting
`restore_verified=true`.

Preview a refresh on s1 without changing any records:

```sh
python3 var/demo/test-account/test_account_refresh.py --replace
```

When a refresh has been requested, rebuild for the then-current Chicago date:

```sh
python3 var/demo/test-account/test_account_refresh.py --apply --replace
```

Use `--as-of=YYYY-MM-DD` for an explicitly chosen anchor. Month-end and leap-day
anchors are clamped to the final valid day of the destination calendar month.
The operator checks the exact member/database identity, holds the deployment
lock, withdraws only Test Account's ingress, pauses its workers, makes a fresh
encrypted restore-verified backup, clears only an explicit business-table
allowlist, seeds the relative window, verifies consistency, makes a new verified
pitstop snapshot, and resumes the saved member services. Users, passwords, MFA and account settings are preserved. Original demo task
templates and cost centers are restored from the saved pristine reference fixture. A new
foreign-key relationship from an unlisted table blocks refresh for review.
An incomplete reset/seed leaves the member paused with its prior backup retained.
Do not point this operator at the primary account or alter its identity guards.

The asset generator uses Python `reportlab`, `python-pptx` and Pillow:

```sh
python3 scripts/test_account_assets.py output/test-account/assets
php scripts/test_account_seed.php --as-of=2026-10-12
```

The seed is a read-only plan by default. `--apply` additionally requires the
running member's environment and matching database profile, an active ordinary
TestAdmin, readable assets, and empty business tables. The seed writes all its
business records in one transaction and fails unless every data-consistency
count is zero. Never rerun `test_account_create_user.php` as part of a refresh;
it creates the login once and refuses to overwrite existing credentials.

Save `test_account_calendar_samples.php` alongside the seed and refresh scripts in
the private s1 fixture bundle. Refreshes preserve all three demo logins and their
operator-pinned authentication settings, and regenerate the calendar examples.
