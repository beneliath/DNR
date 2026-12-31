# MOED comprehensive PDF manual

## Theme shortcuts

The sun and moon buttons, the sidebar theme control and **Control + Command + L**
switch all MOED and MessageMonkey screens for this account in this browser.
**Shift + Control + Command + L** changes only the current screen.

## December 27, 2026 · Phone navigation

Chapter 1 explains how to find a page, change the three shortcuts and return
to the Dashboard using the MOED M. The phone walkthrough shows the open
menu.

## Giving periods and donor follow-up · Development update

Appendix A explains how to compare rolling periods, set net giving goals,
read the donor and gift breakdowns, and distinguish the number of thank-you
emails from the share of donors thanked. Pages 208–209 and the attached
README also cover the Gifts legend, **Segment Unthanked** and how the
three manual giving frequencies affect projections. **Annually** is
selected and **Include in Projections** is on by default.

## Giving Dashboard and Email Report · Development update

Appendix A includes the new README instructions for the Email Report
cards, delivery receipt percentages and donor filters. It also explains
the Giving Dashboard comparison switch, giving goals, donor groups and
thank-you follow-up. The manual retains its 141 existing figures.

## December 24, 2026 · MOED 3.3.6

Chapters 5 and 7 explain how to open **Financial Closeout** from an
engagement or the Work Queue. A draft leaves the standard task open.
Finalizing the report completes it automatically. The new 460 dpi
walkthrough shows the link under **Status** in the task editor.

Chapter 1 explains the archive badges in MessageMonkey search results
and the difference between archive status and email subscription status.
Appendix A includes the updated README. The 231-page manual has
141 figures, nine of which also appear in online help.

## Application overview · Development update

Appendix A now opens with an overview of MOED and MessageMonkey, from
booking and event expenses to audience outreach and donor history.
It also explains how to open a posted gift from the Giving Dashboard.
The verifier reads the full-width introduction before the two columns
below it when checking the English and Hebrew text against the README.

## December 23, 2026 · MOED 3.2.18

Chapter 1 introduced separate theme shortcuts for one screen and all screens.
Chapter 3 shows the Calendar link on the date, the creation buttons above
the landscape, and the reply task that opens its MessageMonkey Inbox message.
Chapters 5 and 7 show how the counts filter Engagements and Tasks.
The 229-page guide includes 140 figures. Eight also appear online.

Chapter 8 explains how to file incoming email in **Work → Mailroom**.
Audience conversations remain in **MessageMonkey → Inbox**. The sidebar
and filing examples were recaptured at 460 dpi. The two Mailroom figures
use a 1600-pixel viewport so the status labels fit.

## December 21, 2026 · MOED 3.2.15

Chapter 1 shows how to open a page with Quick Jump and where to search
for notes and email in MessageMonkey. The README appendix explains the
three Connection Profile badges and the default 90-day activity range.
The 229-page manual includes 140 figures. Seven also appear online.

To refresh the 460 dpi Quick Jump example in the disposable preview,
run `scripts/manual/capture.cjs` with `DNR_MANUAL_ONLY=quick-jump`.

## December 20, 2026 · MOED 3.2.4

Chapter 7 follows a reply task from MessageMonkey into My Tasks. It explains
who sees the assignment instructions, how the row opens the selected message,
how to edit task notes with the pencil and how the original message link
stays fixed. It also shows how to find the assignment note, follow a note
thread, filter the conversation and open the connection in a new tab.
Chapter 12 explains why Mattermost omits the connection name
and instructions. The 227-page manual includes 140 figures. Seven also
appear in the online manual.

Use the [shared Inbox examples](../message-monkey-user-guide/README.md#native-screenshot-workflow)
for the two new 460 dpi captures. After the `--inbox-examples` seed, check
that `reply-task` and `reply-task-edit` in `screenshots.json` use its task
ID. Run `scripts/manual/capture.cjs` with `DNR_MANUAL_ONLY=reply-task,reply-task-edit`.
The second figure frames the Task section with Original Message and Notes
visible together. Leave the form unsaved.

## December 19, 2026 · MOED 3.2.2

The 225-page manual includes 139 figures and six online examples at 460 dpi.
Chapter 1 explains saved light and dark preferences for each screen and
the seasonal display. Chapter 7 follows a MessageMonkey reply task from
assignment and notification through the linked email and task completion.
The mail and administration chapters distinguish the shared correspondence
mailbox from Chron routing and explain how to check recovery reports.
New captures show the theme switch, the linked reply task and Operations.

The README appendix explains the two Proton labels, Sent checks, automatic
matching and manual recovery. Use a fictional address in the source README.
Check both the printed appendix and the attached Markdown file before
publishing. The PDF contains a complete copy of the source.

## December 17, 2026 · MOED 3.1.4

Chapter 1 explains how to show sidebar tooltips with the pointer or Tab,
dismiss them with Esc and open Subsplash Sync with Control + Command + S
on a Mac. The updated dark mode figure shows a sidebar tooltip at 460 dpi.

## December 16, 2026 · MOED 3.1.0

The 221-page manual includes 138 figures and five online examples at 460 dpi.
Chapter 1 lists the Mac shortcuts and shows how to open and minimize AI Coach.
The manual and dark theme figures show the hints that appear when the pointer
rests on AI Coach or the sidebar theme button.
Chapter 2 covers Switch Account and Preview Access under Administration.
Chapter 5 follows a post from creation through sharing, filtering, archiving,
restoring and permanent deletion. Chapters 6 and 9 show how to compare speaker
statistics by source and find scheduled posts in cyan on the calendar.

In the disposable MessageMonkey guide preview, run `scripts/manual/seed-media.php`
after the MOED fixture has created the fictional Alex Morgan speaker. The script
expects an empty Media list. Capture the Media list, links, archive and both
statistics views at a desktop width of 1600, and the calendar at 1680.
`scripts/manual/capture.cjs` reuses the recorded viewport widths by default.
The `media-list` figure also supplies the online example.

## December 15, 2026 · Presentation Giving Response

The 210-page manual contains 129 figures and four online examples at 460 dpi.
Chapter 5 covers the expanded Files and QR Codes section, anonymous visit
locations, the two-hour Donate card and the account-wide donation filter.
The example shows $342.45 with the filter on and $392.45 with it off.

For the fictional records, follow the [shared giving fixture steps](../message-monkey-user-guide/README.md).
Set `DNR_MANUAL_RESPONSE_JSON` to the response seed output alongside the
usual fixture and extra files. Capture `presentations,donate-qr,presentation-giving`
with `scripts/manual/capture.cjs`. The last capture also supplies the online
example. The new figures show the locally bundled Inter interface font.

## December 14, 2026 · Violet theme and 460 dpi captures

All 127 figures and the three online examples were recaptured at 460 dpi.
The guide uses the workspace violet palette. Quick Jump stays light in
both online themes. The preview used the built-in OpenStreetMap option.
The role preview and network walkthroughs use a fictional SuperAdmin
on an isolated primary account.

The [shared guide settings](../../scripts/manual/guide-settings.json) apply
to all future help captures. Both manual verifiers compare browser dimensions,
PNG density, source checksums and the actual pixels in each embedded figure.
They also check the online examples. PNG prediction compresses large figures
without changing any pixels.

## December 13, 2026 · Themes and notifications

The guide shows the mountain M on the cover, sign-in screen, Dashboard,
sidebar and phone calendar. It explains the theme indicator, animation controls,
reduced motion, Daily Digest schedule and how to match a void notice to a
reimbursement request. The Dashboard examples use fictional tasks and a
confirmed visit. The screenshots show individual frames of the scenery.

After editing the in-app chapters, run `python3 scripts/manual/export-online.py`.
When the MOED logo changes, regenerate the artwork before building the PDF.
The cover uses the light SVG directly. Keep the original capture dates for
older walkthroughs that still illustrate the same steps.

## December 12, 2026 · Redesigned workspace

The in-app manual and PDF now cover Quick Jump, the password reveal control,
My Tasks date filters, Financial Closeouts, upcoming visit dates and form
shortcuts. The fictional dashboard examples include work due today and a
visit in the next 30 days. Set those dates in the disposable preview before
recapturing the dashboard. Figures marked `web_example` in `screenshots.json`
also produce a native-resolution PNG for the online manual under
`src/assets/docs/examples/`. Capture those examples before the manual itself.
The PDF uses the native print image. Specialized figures retained from earlier
previews keep their original capture dates.

The PDF follows the 14 chapters and light-theme palette of `src/help.php`, with
actual application screenshots, numbered walkthroughs, PDF bookmarks, a clickable
contents page, related-chapter links, an alphabetical topic finder, and page
navigation. Text remains searchable and selectable.

Reference text, the topic finder, and the README use two columns. Walkthrough
screenshots span the columns for legibility, with their numbered instructions in
two columns underneath. The cover draws the paths from `src/assets/dnr-logo.svg`
as native PDF vectors on a transparent background.
Screenshots retain the original browser pixels; optional `crop` bounds in
`screenshots.json` frame complete rows and form sections inside the PDF without
resampling the source. The builder embeds only the included pixels using lossless
PDF compression. The builder requires actual PNG image data and keeps captures
unsharpened. Source files remain intact. Use fresh captures at native high
resolution; enlarging old images cannot recover lost detail.
The PDF keeps only the copyright line wherever a captured
application footer appears. `omitted_regions` excludes decorative footer content
while preserving the sidebar and its profile controls in full-shell views.
Reference tables and paragraphs with long unbreakable references span the full
page width, then text resumes in two columns beneath them when space permits.
Automatic word splitting, hyphenation, and paragraph widows/orphans are disabled.
Verification rejects reference pages with only stray lines of content. The build checks table
cell widths and rejects forced word breaks; verification checks mixed-page
column boundaries and all full-width blocks.

Appendix A reproduces the complete current root `README.md`, with a section index
and bookmarks. The exact source bytes are embedded as a `README.md` PDF attachment
so operators can copy commands without line wrapping. The builder verifies the
snapshot checksum against the current README and refuses a stale snapshot.
Every appendix page uses white text on a solid black background, including code,
links, headings, and running navigation.

The downloadable copy is `src/assets/docs/moed-comprehensive-user-manual.pdf`.
The local authoring output is `output/pdf/moed-comprehensive-user-manual.pdf`.
`build-report.json` records page locations and `verification.json` records the
checks performed against the finished PDF.

The November 18 refresh recaptures all 120 figures at 435 DPI. Chromium captures
at 4.53125 device pixels per CSS pixel, and the receipt-report page is rendered
directly from the fictional report PDF at 435 DPI. The build preserves at least
435 effective DPI. Verification checks PNG density, capture checksums, and the
exact pixels embedded in the PDF.

The list figures for Engagements, Organizations, Contacts, Speakers, Expenses,
Reimbursement Requests, and the active, completed, and archived Tasks views use a
1600-pixel desktop viewport so the controls and table actions fit.

The new illustrations cover engagement cancellation, optional and duplicate
presentations, actual chunk-upload progress, and receipt-photo reduction. The
preview uses fictional records, a separate Docker network and volumes, log mail
transport, and no mail dispatch worker. No production data was changed.

## Earlier November editions

The **2.11.58** edition documents the red VOID badge and the read-only request
history. The request owner or an administrator can archive or delete a VOID
record. Its released expenses, receipts, and any replacement requests are kept.
Screenshots retain their original capture dates.

The November 30, 2026 edition documents application version **2.11.51**. It
updates background backup creation with the fresh-code confirmation dialog, verified
downloads with 24-hour retention,
disk-backed restore capacity, complete worker shutdown and restart, and target-Account
selection. The Expense Settings sidebar label and initially collapsed Change Recovery
Email form match the current UI. The backup and recovery-email figures are recaptured
from fictional records, with a new confirmation-dialog figure; unchanged figures retain
their recorded capture dates.

The November 28, 2026 edition uses application version **2.11.45**. It refreshes
the mobile navigation, email-template list, speaker links, expense filters, and
request filters from the UI consistency patch. Mobile navigation now provides
AI Coach without covering page controls. The guide retains the existing workflow
instructions and native 435 DPI screenshot quality.

The November 26, 2026 edition uses application version **2.11.42**. It
documents the single-pane email template editor, browser drafts for templates,
the Task and Scheduling panes, and the position of required-field notes on
forms with a Draft block. Updated screenshots use fictional preview records.

The November 24, 2026 edition applied to application version **2.11.35**.
Eight figures were recaptured, and four new figures show the New Engagement
toolbar, the venue replacement confirmation, restored draft highlights, and
the selected engagement task. The Work Queue guidance explains the difference
between opening a task from its title and editing it with the pencil action.
The toolbar groups the schedule, lifecycle, confirmation, and form actions.
Other figures retain their recorded capture dates.
The My Profile figure shows Account Security, Mattermost, and Calendar Subscriptions in the page header.
The engagement lifecycle uses Scheduled, Postponed, Canceled, and Completed.
Active and Archived describe record visibility; Engagements opens on Active visibility and Scheduled lifecycle.
Refreshed screenshots show Scheduled lifecycle wording and the current list controls.
The Engagements chapter documents the red lightning-bolt Cancel Engagement action,
Editor/Admin access, the required reason and exact `CANCEL` confirmation, and
archiving all associated tasks while preserving completed-task history.
The operator appendix documents the offline city database used for member profiles and Daily Audience Summary emails.
The Work Queue chapter explains which Standard Event Tasks complete when a
presentation is saved or restored and when a financial report is finalized.
The README appendix includes the closeout prerequisites.

The reimbursement email review now offers Reduce Photo Sizes for large receipt
photos. It prepares smaller email copies while preserving the original uploads,
then rechecks the 18 MB ZIP and 25 MB encoded email limits. Users download the
package to confirm receipt readability before submitting. New review illustrations show the size warning and the prepared smaller copies.

The operator appendix now documents Major.Minor.Patch versioning. The Inbox uses
a conversation list and content pane, with explicit selection before reading,
private drafts in the same layout, and archived reusable reply templates.
Screenshots retain their recorded capture dates; the version and operator
appendix were refreshed for this release.

The Tasks sidebar badge now counts only the signed-in user's assigned active
tasks that are overdue or due today, including Waiting tasks. Future-dated and
undated tasks, completed/canceled/archived work, and shared financial closeout
reminders are excluded. The badge is hidden at zero and capped at 99+. The
Dashboard's My Active Tasks card continues to show all active assignments.

This release adds an Admin Unlock dialog that preserves the current page, orange outlines for locked sensitive actions, review-count badges, and aligned action columns. Platform-only views and preview controls require SuperAdmin access. Reimbursement reports and emails use the Account Name from Account Settings. Refreshed screenshots show the Admin Unlock dialog and current reimbursement setup.

The financial closeout now requires Giving Received, Lodging Received, Travel Received, and Book Table Received before finalization. Drafts retain unknown amounts, confirmed zero remains explicit, and book-table amounts are included in totals and correction history. Existing finalized reports retain an unrecorded book-table amount until corrected.

The Organizations list shows Last Receipts and Lifetime Receipts, combining giving, lodging, travel, and book-table amounts. Last Receipts follows the latest finalized event by event date; Lifetime Receipts includes all finalized history. Sorting uses those same combined amounts, and drafts do not contribute.

The existing 14-chapter layout, topic index, PDF bookmarks, and separate operator
appendix remain useful. The opening task chooser now leads readers to common
jobs. New reference pages cover presentation Archive/Delete/restore, scoped QR
resets, planning cards, financial history, historical contacts, dashboard timing,
task bulk review and filters, browser drafts, duplicate acknowledgement and merge
undo limits, email reply follow-up, Inbox filing, pending map filters, network
windows, administrator unlock extension, and reimbursement selection, notes,
progress, CSV/receipt packages, and mail size checks.

75 refreshed or new illustrations show the current application using fictional
records in an isolated preview. The other 45 figures are retained for unchanged
controls or generated reports. No external email was sent. See
`refresh-coverage.json` for the feature-to-figure inventory and limitations.
The merge review documents the 90-day undo boundary. A completed merge/undo is not
represented as verified by this screenshot refresh.

Run `scripts/manual/export-online.py` before building to export the current sidebar
chapters without a database or user session. `release-supplements.json` supplies
additional exhaustive PDF references. The PDF retrieval index and application map
must be rebuilt after installing the PDF. Reimbursement procedures and form rules
use reviewed source hashes and cite the new manual topics; these are verified
instructions, not new interactive walkthroughs or model training. Existing approved
coach cases retain their normal revalidation requirements.

The September 24 refresh covers changes since the last PDF commit (`e7fd36ab`):
continuous desktop calendar scrolling with complete-month Previous/Next navigation
and Today reset; individual administrator deletion of ai coach requests; numbered
presentation sections and PDF/PowerPoint drop areas; and the recovery-email field
sequence. The sidebar manual keeps these instructions concise. Invitation and
administrator-unlock button spacing and network-column alignment do not change
those workflows, so their existing instructions are retained.

The calendar and presentation-file walkthroughs explain the current controls.
Their browser figures were retaken in November. No real localhost records were
included in the guide. The PDF retrieval index and static application-control map
are regenerated; the unchanged calendar-subscription procedure/form source hashes
are reverified. This is retrieval maintenance, not model training. Existing approved
coach cases require their normal revalidation when the guidance revision changes.

The preceding refresh added ten shared online/PDF topics for ai coach: conversational
questions, keyboard shortcuts, eight interactive walkthroughs, navigation while an
answer is being prepared, stopping or resetting the conversation, answer ratings,
missing-control reports, administrator request review, verified improvement cases,
request-log clearing, and troubleshooting. The new procedures name controls from
the current application source; no new ai coach screenshots were fabricated.
The alphabetical topic finder and PDF bookmarks include the new topics. Feature
availability is explicitly conditional on ai coach being enabled in the installation.

The administrator guidance distinguishes a user's rating, an administrator's
assessment, an approved reusable guidance case, and a development review. Feedback
does not directly train the model or publish changes. Approved cases need
revalidation after guidance changes. The documentation describes the queue without
implying that a local development automation is installed on every MOED deployment.

Presentation instructions now begin at the event's Presentations tab and Edit
Presentations. PowerPoint .ppt/.pptx files allow 500 MB per file; PDF notes remain
100 MB. The engagement editor uploads both formats in small chunks with visible
progress and retries, followed by a saving stage. The November captures show the
current file controls and an actual upload in progress. The event
creation procedure starts at Engagements, then + New Engagement, with organization
selection inside that form. Account Security also names the current Change Password
panel and its confirmation fields.

The earlier refresh documents persistent Save Changes/Cancel controls on Edit
Engagement, the relocated presentation statistics reset action, the Edit
Presentations button, gold financial closeouts and purple mail indicators, and
clickable record rows/cards. It replaces the obsolete instructions for saving
beside an individual presentation. The troubleshooting chapter explains how to
customize the shared Standard Event Tasks checklist, including the distinction
between a definition and an existing event copy and the required closeout task.

The two missing-file QR questions are consolidated into one presentation-file
entry with the current save workflow. The PowerPoint download question is
removed because that expected behavior is already explained in the presentation
chapter. The organization archive rule now includes active inquiries. The other
troubleshooting entries still describe current constraints or recovery steps.
The 2.2.3 deletion, account-control, and administrator-unlock guidance is retained.
The online manual now lists specific search results, highlights matching text,
opens relevant troubleshooting entries, and provides fixed Top/Bottom links.
The guide explains these controls and retains PDF-specific navigation guidance.

Ten figures were refreshed through CUA in the disposable September 22 preview:
manual, dashboard, dark, engagement-form, presentations, presentation-form,
presentation-files, presentation-file-pending, standard-tasks, and manual-search.
The manual-search figure now shows a specific topic result with highlighted words. The
manual figures are original 1265 by 712 browser captures; the other refreshed
images are original 1351 by 1309 browser captures. Crop bounds frame the relevant
controls; the engagement editing viewport also shows the persistent bottom bar
as the form continues beneath it. Decorative footers are excluded, preserving
the profile controls in the full-shell dark view. The unchanged mobile navigation
and other figures were retained after reviewing the changes since 2.2.3.

Alex Morgan, Jordan Parker, Avery Morgan, and the connected Cedar Grove records
are fictional. The September 22 Compose project has its own database, keyring,
and uploaded-file volumes, and binds only to loopback port 18132. Mail uses a
local log and Mattermost is unconfigured. CLI fixtures set up sample data and a
test PowerPoint. No record-edit forms were saved, no records or uploaded files
were deleted, and no email or invitations were sent during browser capture.
The pending-removal checkbox was cleared without saving. Temporary containers,
volumes, and preview credentials were removed after verification.

## Rebuild from the checked-in screenshots

For a requested s1 deployment that includes a changed Comprehensive Guide, finalize
the release `VERSION` before rebuilding. The installed PDF must identify the app
version it documents in that deployment across its cover, scope/edition notes,
appendix version reference, and metadata. Reconcile stale draft wording and include
the verified PDF and updated sources/reports in the release commit. Follow the
[s1 guide version requirement](../release-workflow.md#comprehensive-guide-version-for-s1).

Use Python with the dependencies in `scripts/manual/requirements.txt` and
Poppler for rendering and pixel verification:

```sh
python3 scripts/manual/build.py
python3 scripts/manual/verify.py
pdftoppm -r 90 -png output/pdf/moed-comprehensive-user-manual.pdf tmp/pdfs/manual-page
```

Inspect the rendered pages after any content or layout change. Then install the
verified download with `python3 scripts/manual/build.py --install`, and rerun
`verify.py`. Run `node scripts/build-asset-manifest.mjs` after installing the PDF
and include the updated asset manifest in the release so the download's cache
identity matches its contents. The builder uses Arial when installed and Helvetica otherwise.

Regenerate the AI Coach index after installing a changed PDF with
`python3 scripts/ai_help/index_comprehensive_manual.py`, and include
`src/data/ai-coach-comprehensive-manual.json` in the release. The Coach checks
the PDF checksum before using this index for guidance and page citations.

When the root README changes, refresh its Markdown snapshot before building.
Use Node with `marked` installed; set `MARKED_MODULE` to its module path if needed:

```sh
node scripts/manual/render-readme.cjs
```

`readme-appendix.json` retains the complete rendered Markdown plus the source size
and SHA-256. Verification checks every substantial README text fragment, all
section destinations, and the exact embedded source attachment.

## Refresh screenshots

Use a **disposable** local preview with current migrations and fictional data.
Do not point fixture scripts or capture automation at a production database.
Earlier editions used `dnr-rolling007-preview`. The September 15 refresh used
`dnr-manual-refresh-web` and `dnr-manual-refresh-db`, with current source bind
mounts, all migrations, and fictional Avery Morgan and Casey Taylor accounts.
The September 19 refresh used its own Compose project, database, and uploaded-file volume on port 18129. The PDF identifies the application version it documents.
All temporary services and disposable volumes were removed after verification.
Mail used a development log and Mattermost was unconfigured.

`scripts/manual/seed.php` creates the connected fictional records. It requires
`DNR_MANUAL_FIXTURE=disposable` and `DNR_MANUAL_USER` naming an existing preview
account, and refuses to overwrite an existing manual organization.
For the closeout example, keep the returned `closeout_task` ID in the
fixture JSON and capture with `DNR_MANUAL_ONLY=task-closeout`. Check that
the task is open and the **Financial Closeout** link appears under **Status**.
`scripts/manual/augment.php` adds a fictional finalized report, visit counts,
birthday, user, and manually confirmed map pin. Pass the seed's ID JSON as its
first argument. These scripts are CLI-only and never send mail.

For an individual manual capture, sign in and use the viewport and crop
described in `screenshots.json`. Capture lossless PNGs at
460 DPI using exactly `460 / 96` device pixels per CSS pixel.
Crop and omitted-region coordinates refer to source image pixels, so update them
when replacing a capture at a different resolution. Check the actual image format
instead of relying on its extension. Export each
`[data-manual-section]` element’s id, h2 text, inner HTML, and keywords to
`online-chapters.json`. Do not capture entered passwords or authentication codes.

The CLI capture utility waits for fonts and captures lossless PNGs at a native
460 DPI using the recorded CSS viewports. It can be run with
`node scripts/manual/capture.cjs`, supplying:

- `PLAYWRIGHT_MODULE`: installed Playwright module path, if not on Node's path.
- `CHROMIUM_EXECUTABLE`: compatible Chromium executable, if not installed by Playwright.
- `DNR_MANUAL_BASE_URL`: loopback preview URL.
- `DNR_MANUAL_SESSION`: local Playwright storage-state file for a preview admin.
- `DNR_MANUAL_CREDENTIALS`: local preview JSON containing `username`, `password`,
  and `totp_secret`, used only for sign-in and fresh administrator confirmation.
- `DNR_MANUAL_FIXTURE_JSON`: local seed result JSON.
- `DNR_MANUAL_EXTRA_JSON`: local augmentation result JSON.
- Optional `DNR_MANUAL_ONLY`: comma-separated screenshot IDs to refresh.
- Optional `DNR_MANUAL_VIEWPORT_WIDTH`: override the recorded desktop widths with
  a width from 1280 to 2560 CSS pixels. Mobile figures retain their phone viewports.
- `DNR_MANUAL_MAP_PROVIDER`: set this to the active deployment's provider
  (`amazon` for the current MOED release). Use the same map style in the preview.
  Capture requires a successful tile response and a rendered pin.
- Optional `DNR_MANUAL_WORK_DIR`: ignored directory for page snapshots and capture results.
- Optional `DNR_MANUAL_OUTPUT_DIR`: staging directory for PNGs and an updated manifest;
  omit to update the checked-in guide sources.
- Optional `DNR_MANUAL_SLIDEDECK_FILE`: sample PowerPoint for the unsaved replacement view.
- `DNR_MANUAL_LARGE_SLIDEDECK_FILE`: disposable PowerPoint large enough to
  demonstrate chunked upload progress.

The fixture ID JSON retains `org`, `contact`, `speaker`, `event`, `task`, `inquiry`,
and `mail`. The augmentation JSON supplies `past_event`, `target_user`, `link`,
`presentation`, and IDs for the newer figures: `expenses` (an array), `request`,
`submitted`, `duplicate_org`, `archived_inquiry`, `template`, and `standard`.
Prepare their fictional states in the disposable preview before capturing. Set
`photo_request` to a draft reimbursement with large fictional receipt photos for
the two photo-reduction figures. Seed at least two eligible inactive users for
the batch deletion review figures.
The utility reads the existing manifest to preserve titles and instructions,
captures separate anonymous sign-in views, and blocks business-changing POSTs.
Authentication and selection-review POSTs are allowed. It replaces old crop
bounds with the new capture's native pixel dimensions and records its viewport
and CSS clip separately. Review every replacement before rebuilding the PDF.

Set `"elevated": true` only for figures that show unlock-only controls,
a protected review or confirmation, or the unlock timer itself. The utility
checks the preview's administrator session before each figure and locks it for
all other signed-in views, including the initial Admin Unlock dialog.

Keep credentials, session cookies, enrollment keys, and raw captured page HTML
out of Git. Captures submit only account authentication when needed; they
do not send invitations, queue emails, reset statistics, or save record forms.
The screenshots and guide snapshot contain sample data. Map tiles retain their
in-screen attribution. No external PDF links or preview-dependent navigation
are required to read the manual.

## Content maintenance

`online-chapters.json` is the captured sidebar guide, and `screenshots.json`
records each illustrated view and its steps. `scripts/manual/build.py` renders
the shared chapter text, replaces two decorative-footer descriptions for the
PDF edition, and adds calendar, recovery-email, map-pin, presentation, and form
details. Reconcile these supplements with the
live source when updating the manual. Attach an illustrative PowerPoint to the
first fictional presentation before capturing its QR selector. Set a fictional
task due on the day after capture to illustrate Due tomorrow. For the selected
engagement task figure, keep the example task visible among the first active
cards. For the lifecycle figure, add an active engagement named Replacement
workshop for the fictional host organization. Include separate completed and
completed/archived tasks for the two queue figures. The Mattermost chapter describes the configured
plugin from the application guide; the preview screenshot explicitly shows the
unconfigured state rather than a simulated connected service.
