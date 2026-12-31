# DNR: MOED מוֹעֵד

DNR (MOED מוֹעֵד) is a web application that helps speakers and their teams plan
engagements, stay in touch with hosts and audiences, and track giving.

Teams can turn an inquiry into a booking, coordinate speakers, venues and
travel, and assign follow-up tasks. Each host organization’s history brings
together its contacts, correspondence and past engagements. Speakers can
share presentation notes and slides by QR code. After an event, the team
can record receipts and submit expenses for reimbursement.

**MessageMonkey** connects audience outreach with donor records. Teams can
collect signups, send targeted email campaigns, automate follow-up and
manage replies in a shared inbox. They can also compare campaign results,
sync donations from Subsplash and review recurring giving. From the Giving
Dashboard, they can open an individual gift in the donor’s history.

Under active development.

Open **User Manual** in the sidebar for day-to-day help. Both the
[MOED Comprehensive Guide](src/assets/docs/moed-comprehensive-user-manual.pdf)
and the [MessageMonkey User Guide](src/assets/docs/message-monkey-comprehensive-user-guide.pdf)
are available as PDFs. This README covers installation, workflows,
configuration, operations, and development.

- [Getting started and deployment](#getting-started-and-deployment)
- [Application workflows](#application-workflows)
- [Email and integrations](#email-and-integrations)
- [Configuration reference](#configuration-reference)
- [Security and operations](#security-and-operations)
- [Development and contributing](#development-and-contributing)
- [License](#license)

For a release or upgrade, start with the [release and recovery workflow](docs/release-workflow.md).
For database recovery, use the [exact restore runbook](#exact-database-restore-runbook).

## Getting started and deployment

### Installation

To set up the project on your local machine, follow these steps:

1. **Clone the repository**

   Copy the clone URL from the repository's **Code** menu and replace `<repository-url>` below:

   ```sh
   git clone '<repository-url>' DNR
   ```

2. **Navigate to the project directory**
   ```
   cd DNR
   ```
3. **Create deployment secrets**

   ```sh
   cp .env.example .env
   install -d -m 700 secrets backups
   umask 077
   openssl rand -hex 32 > secrets/mysql_root_password
   openssl rand -hex 32 > secrets/mysql_app_password
   openssl rand -hex 32 > secrets/mysql_backup_password
   openssl rand -hex 32 > secrets/mysql_maintenance_password
   openssl rand -hex 32 > secrets/mysql_file_monitor_password
   openssl rand -hex 32 > secrets/mysql_file_migrator_password
   openssl rand -hex 32 > secrets/mysql_geocoder_password
   openssl rand -hex 32 > secrets/mysql_mail_ingest_password
   openssl rand -hex 32 > secrets/mysql_mail_dispatch_password
   openssl rand -base64 32 > secrets/dnr_2fa_encryption_key
   openssl rand -base64 32 > secrets/dnr_inbound_routing_key
   openssl rand -hex 32 > secrets/deployment_backup_password
   : > secrets/backup_password
   chmod 600 secrets/*
   # Only the individual files are mounted in unprivileged storage workers.
   chmod 444 secrets/mysql_file_monitor_password secrets/mysql_file_migrator_password
   ```

   Store protected offline copies of `dnr_2fa_encryption_key` and `deployment_backup_password` separately from database backups. Do not rotate these keys casually: enrolled factors and encrypted deployment archives depend on them. The separate empty `backup_password` file is populated only for a one-shot browser-format restore and is removed afterward.

4. **Build and run the application using Docker Compose**

   ```sh
   # Load the images.env from the qualified release artifact first.
   set -a
   . /path/to/release/images.env
   set +a
   ./scripts/compose_with_provenance.sh production
   ```

   Production mode requires HTTPS from a trusted reverse proxy and uses only
   source code baked into the immutable image. For local HTTP development, run
   `./scripts/compose_with_provenance.sh development`
   and browse to `http://localhost:8080`. The published port binds to
   `127.0.0.1` even when the production `DNR_BIND_ADDRESS` is configured for a
   LAN interface. Exposing plaintext development mode remotely requires both a
   non-loopback `DNR_DEV_BIND_ADDRESS` and `DNR_DEV_ALLOW_REMOTE_HTTP=1`; use
   that opt-in only on an explicitly trusted network, never as production ingress.
   A one-shot migrator applies the baseline and every forward migration before
   the web or worker services can start, so no separate fresh-install migration
   command is required.

5. **Create the first administrator on a fresh database**

   ```sh
   docker compose exec web dnr-create-admin admin
   ```

   The command securely prompts for a password. The administrator must enroll an authenticator during the first login. DNR no longer installs accounts with known default passwords.

   A server administrator can securely reset an existing account password from the container console:

   ```sh
   docker compose exec web dnr-set-password USERNAME
   ```

### Upgrading an existing database

Follow the [release and recovery workflow](docs/release-workflow.md). On s1, `scripts/deploy_s1.sh` pauses writers, creates and restore-verifies a fresh encrypted database backup, and only then advances the application checkout, database image and schema. Manual upgrades must enforce the same [backup-before-upgrade directive](.cursor/rules/backup-before-database-upgrade.mdc). Verify the recovery copy before changing any active version; a successful dump command alone is not a restore test.

For the one-time upgrade from a legacy installation that still exposes database
passwords through container environment variables, run:

```sh
# Production deployment (default)
sh scripts/secure_existing_deployment.sh

# Local development deployment
DNR_COMPOSE_MODE=development sh scripts/secure_existing_deployment.sh
```

The helper makes a timestamped database backup, generates private database
credentials, writes the ignored `.env` with mode `600`, rotates the root account
and six service-specific MySQL accounts,
applies tracked migrations and grants, and rebuilds the services with
immutable footer provenance. An existing `.env` is accepted only when it has
the two recognized legacy MySQL password variables. The file is never sourced:
only an explicit allowlist of non-secret application settings is copied to the
replacement. Deprecated password and calendar-token values are discarded. The
helper refuses an already-secured, unrecognized, or partially migrated setup.
This legacy credential-conversion helper is not the release deployment command. Before using it for a structural or database-version upgrade, complete the fresh, restore-verified backup procedure in the runbook; do not rely on its unverified SQL dump alone.

The migration runner obtains database-administrator access only in the isolated migrator/database services. It holds a MySQL advisory lock, records `applying`, `applied`, or `failed` state plus each filename and SHA-256 checksum, and refuses to guess after interrupted DDL. Fresh installs and upgrades both start with `migrations/20260813_baseline.sql` and then follow the same ordered forward migrations. Add a new migration instead of editing an applied file. All account roles must enroll 2FA after their next successful password login before accessing application data.

If the upgraded database predates password hashing and still contains plaintext user passwords, run the one-time CLI migration. It leaves recognized password hashes unchanged, invalidates sessions for migrated accounts, and requires those users to choose a new password after login:

```sh
docker compose exec web php /opt/dnr/bin/migrate_passwords.php
```

There is intentionally no browser-accessible password migration page.

The audit-log and Chron-entry migrations use the database administrator account because they install triggers; MySQL requires elevated privileges for that operation when binary logging is enabled. The application continues to connect with the restricted `dnruser` account. The migrations record successful logins, security events, and row-level inserts, updates, and deletes for users, organizations, contacts, engagements, Chron entries, and presentations. Administrators can review this history from **Users → Audit Log**. Audit entries identify the actor, affected record, IP address, and UTC timestamp without storing passwords, authentication secrets, recovery codes, Chron contents, or before/after field values.

### Ubuntu 24.04 deployment with Proton Mail

The Linux deployment is supported on the existing Ubuntu 24.04 host; it does not require an Ubuntu
release upgrade. Proton Bridge runs as a non-root, headless sidecar built from Proton's checksum-
verified official Debian package. Only `mail-ingest` shares its network namespace, so Bridge's IMAP
listener remains on `127.0.0.1` and is never published to the host, LAN, or Internet. Its account,
keychain, and generated credentials persist in the `proton_bridge_data` volume.

Outbound mail should use a Proton [SMTP submission token](https://proton.me/support/smtp-submission)
directly at `smtp.protonmail.ch:587` with STARTTLS. This keeps `mail-dispatch` independent of Bridge
and leaves Bridge responsible only for inbound IMAP.

The Ubuntu ingress also differs from the Docker Desktop deployment: it publishes no host port.
Traefik and MOED share a dedicated `/24` network with a restricted dynamic pool, while Cloudflared
receives one stable address on the existing proxy network. DNR trusts those exact hops. Do not replace the exact Cloudflared
address with the entire shared proxy subnet; another container on that subnet could otherwise
present forged Cloudflare client headers.

Prepare the network and merge the tracked proxy overlay with the existing Traefik stack.
Replace `/path/to/traefik` with that stack's directory:

```sh
docker network create --driver bridge --subnet 172.29.255.0/24 \
  --gateway 172.29.255.1 --ip-range 172.29.255.128/25 moed_edge
install -m 600 deploy/traefik-moed-edge.yaml \
  /path/to/traefik/docker-compose.moed-edge.yml
cd /path/to/traefik
docker compose -f docker-compose.yml -f docker-compose.moed-edge.yml config --quiet
docker compose -f docker-compose.yml -f docker-compose.moed-edge.yml up -d traefik cloudflared
```

Use both Traefik Compose files for every future update to that stack. The overlay pins Traefik to
`172.29.255.2` on `moed_edge` and Cloudflared to `172.18.0.254` on `proxy`; the matching defaults are
already in `.env.example`. If either subnet conflicts on another host, change all matching values
together before creating the network.

The dynamic pool allocates `172.29.255.128` through `172.29.255.254`. Keep Traefik, primary
ingress (`172.29.255.3`), and any static primary control address outside that pool. This protects
their addresses while those containers are stopped, regardless of Account startup order; a static
Compose address alone does not reserve it during downtime. See [Docker restart allocation
guidance](https://docs.docker.com/reference/cli/docker/network/connect/#network-implications-of-stopping-pausing-or-restarting-containers).

An existing network without this IP range must be replaced during planned maintenance; rerunning
`docker network create` will not update its IPAM configuration. Preserve connected services and
network aliases, and recreate Traefik from both Compose files after replacing the network: a stopped
container can retain the deleted network ID. Verify MOED and every Account route after reconnecting.
Cloudflared must retain `172.18.0.254` on `proxy`; check that separate network's allocation policy
before changing it.

Run `python3 tests/edge_network_allocation_test.py --local-docker` to exercise multiple Account
pairs starting before Traefik, repeated stop/start cycles, and allocation while static services are
stopped. The test uses a disposable labelled network and an already-installed BusyBox image; it
does not restart Docker or the host.

Those commands preserve the current MOED host layout. For a separate deployment, merge
`deploy/traefik-edge.yaml` instead and set the same `DNR_EDGE_NETWORK`, Traefik address, and
Cloudflared address in both Compose projects; its defaults match the generalized Ubuntu overlay.

Create the normal database/application secrets, an empty mode-`600` IMAP password file, and a mode-
`600` SMTP token file. Copy `.env.example` to `.env`, set the public URL and mail identities, and
leave `DNR_TRAEFIK_ENABLE=false` during staging. Native Linux Compose mounts local secrets with
their host ownership, while MOED deliberately drops the capability that would bypass file modes.
Run `./scripts/prepare_linux_secrets.sh` after creating or replacing any secret. It keeps the host
directory private and grants read-only ACLs only to the container root and `www-data` identities;
do not make the secret files world-readable. For Proton SMTP Submission, set:

```dotenv
DNR_MAIL_FROM=dnr@example.org
DNR_SMTP_HOST=smtp.protonmail.ch
DNR_SMTP_PORT=587
DNR_SMTP_ENCRYPTION=starttls
DNR_SMTP_USERNAME=dnr@example.org
DNR_SMTP_PASSWORD_SECRET_FILE=./secrets/smtp_password
DNR_IMAP_USERNAME=
DNR_IMAP_PASSWORD_FILE=./secrets/imap_password
DNR_TRAEFIK_ENABLE=false
```

Put the SMTP token—not the Proton account password—in `secrets/smtp_password`. Then initialize the
Bridge volume and sign in interactively:

```sh
./scripts/proton_bridge_cli.sh configure
```

At the Bridge prompt run `login`, complete Proton authentication, run
`updates autoupdates disable`, and run `info`. Put the generated IMAP username in
`DNR_IMAP_USERNAME` and its generated password in `secrets/imap_password`; do not use the Proton
account password. Exit the prompt and start the staged stack:

```sh
./scripts/compose_with_provenance.sh production-ubuntu-proton up -d --build
./scripts/proton_bridge_cli.sh status
./scripts/proton_bridge_cli.sh logs
```

Before cutover, restore and verify the encrypted DNR backup on Ubuntu and confirm Traefik can reach
the staged ingress with `docker exec traefik wget -qO- http://172.29.255.3/health.php`. The final
cutover has two coordinated changes: remove the old `moed-router` and `moed-service` entries from
Traefik's file-provider configuration, then set `DNR_TRAEFIK_ENABLE=true` and recreate the Ubuntu
`ingress` service. Keeping the label disabled until that moment prevents the staged router from
competing with the live Mac route. Rollback is the reverse: disable the label and restore the old
file-provider route.

Database initialization uses only the ordered files under `migrations/`. The Compose `migrator`
service applies the minimal baseline and every forward migration, records immutable checksums and
state, and then applies the single privilege manifest. There is no independent schema snapshot to
drift from the upgrade path.

### Deploying the tracked MOED release to s1

Follow [Release and recovery workflow](docs/release-workflow.md) to prepare the version, merge through the six protected checks, qualify immutable images, and verify main and the release tag on both remotes. Then deploy the exact final commit:

```sh
./scripts/deploy_s1.sh "$(git rev-parse HEAD)"
```

The deployment user needs stable Docker Compose 2.30.0 or newer. Check the active
plugin with `docker compose version --short` under that user's login. See the
[Compose checks and recovery procedure](docs/release-workflow.md#compose-startup-recovery).

The command targets the configured s1 deployment and uses the complete
`production-ubuntu-proton-mattermost` topology.
It creates and restore-verifies a fresh encrypted database backup before changing the checkout,
database image/schema, or application version. This is a standing [deployment directive](.cursor/rules/backup-before-database-upgrade.mdc), including for manual structural/version upgrades.

Configure the private s1 backup password file first (`DNR_S1_BACKUP_PASSWORD_FILE`, default
`secrets/deployment_backup_password` under the deployment's project directory). Deployment holds a host lock through backup,
migration and public readiness; it uses CI-qualified digests with rebuilding disabled and retains
an explicit recovery record. `DNR_S1_USER`, `DNR_S1_HOST`, `DNR_S1_PROJECT_DIR` and
`DNR_S1_PUBLIC_BASE_URL` can override the deployment user, host, project directory, and public URL.

### Build provenance

Use `scripts/compose_with_provenance.sh` instead of invoking a Compose build directly. It derives
the checked-out commit and UTC commit timestamp, validates both values, exports them as Docker build
arguments, and then runs Compose. It refuses a dirty worktree because a footer commit would not
accurately identify uncommitted source files.

```sh
# Local HTTP development
./scripts/compose_with_provenance.sh development

# Production behind the configured HTTPS proxy
./scripts/compose_with_provenance.sh production

# Production with the inbound IMAP worker
./scripts/compose_with_provenance.sh production-mail

# Local HTTP development with the inbound IMAP worker
./scripts/compose_with_provenance.sh development-mail

# Production with encrypted queued SMTP delivery
./scripts/compose_with_provenance.sh production-smtp

# Production SMTP with a private pinned trust anchor
./scripts/compose_with_provenance.sh production-smtp-ca

# Production with both inbound IMAP and outbound SMTP workers
./scripts/compose_with_provenance.sh production-mail-smtp

# Ubuntu production with private Traefik ingress and headless Proton Bridge
./scripts/compose_with_provenance.sh production-ubuntu-proton

# Production IMAP and SMTP with a private pinned SMTP trust anchor
./scripts/compose_with_provenance.sh production-mail-smtp-ca

# Local equivalents
./scripts/compose_with_provenance.sh development-smtp
./scripts/compose_with_provenance.sh development-smtp-ca
./scripts/compose_with_provenance.sh development-mail-smtp
./scripts/compose_with_provenance.sh development-mail-smtp-ca

# Forward a specific Compose command or service selection
./scripts/compose_with_provenance.sh development up -d --build web ingress

# Display the metadata without running Docker
./scripts/compose_with_provenance.sh --print-metadata
```

For CI source archives without `.git`, export a complete 40-character `DNR_BUILD_COMMIT` and a UTC
`DNR_BUILD_TIMESTAMP` in `YYYY-MM-DDTHH:MM:SSZ` format before invoking the wrapper. Both values must
be supplied together.

## Application workflows

### Phone navigation

Tap the **MOED M** in the bottom bar or at the top of the open menu to return
to the Dashboard. Use **Menu → Find a page** for destinations available to
your role. Use the top search control for records. **Mail** opens MessageMonkey
Home and **People** opens Connections.

To customize the three middle shortcuts, open **Menu → Edit**, remove a
shortcut with the minus sign, choose its replacement and tap **Done**.
The browser stores choices per user, account and workspace. The M and Menu
stay in place. Desktop navigation and keyboard shortcuts are unchanged.

### Search and saved records

Use **Search All Records** to search MOED and MessageMonkey together. Enter at least
two characters and choose a record type to narrow the results. MessageMonkey search
also includes MOED results. Correspondence is available to editors and administrators.

Select **Favorite** on a record to save it. Open **Favorites and Recently Viewed** on
the dashboard or search page for up to 20 favorites and 10 recent records. This list
is specific to your browser, account and sign-in. Only record identifiers are saved
in the browser. You can remove individual favorites or clear recent records.

### Daily operations dashboard

The application root and completed sign-ins open **Dashboard**, a role-aware daily operations
view. It combines scheduled engagements in the configured upcoming window, the signed-in user's active and overdue
work, event-readiness gaps, and ended events that still need a financial closeout. Readiness flags
identify unconfirmed events, missing venue addresses, missing required presentations, and events
without an assigned contact. Select **No Presentation Required** on an engagement to confirm it
without adding a presentation and clear its presentation warning in the dashboard and Daily Digest. The greeting uses the signed-in user's first name when it is
available. Administrators and editors also see inbound messages awaiting routing
review and quick actions for creating engagements and tasks; reviewers receive the same operational
context without write controls.

In **Upcoming Engagements** and **Event Readiness**, **Confirmation** opens the top of
the engagement page. **Venue Address**, **Presentations** and **Contacts** take you
directly to their sections.

### Event Day Mode

Choose **Event Day** on the dashboard or **Event Day Mode** on the engagement.
The schedule brings together presentation times, speakers, files and QR codes.
Use the venue link for Google Maps directions or select a contact to call or email.
Editors and administrators can open the attendance, expense, mileage and follow-up
forms from this view. **Full Engagement** returns to the complete record, where
you can expand **Email Routing Marker** to copy the marker.

### Inquiry and booking pipeline

Potential events begin as first-class **Inquiries** instead of incomplete Engagements. The Booking
Pipeline organizes active records across **New**, **Contacted**, **Qualified**, **Awaiting Details**,
and **Proposal Sent**, with separate **Booked** and **Declined** outcomes. Each Inquiry can retain an
optional Organization and primary Contact, preferred and alternate date ranges, request and location
details, source, owner, priority, next action, Chron, outbound correspondence, stage history, and
linked follow-up work. Declining requires a reason and remains reversible until the Inquiry is booked.

Create inquiries with **New Inquiry** in the Booking Pipeline. Inquiry email templates cover the initial response, request for details,
date options, and proposal follow-up. Messages use the existing isolated delivery worker and add a
signed Inquiry reply marker; matching replies return to the active Inquiry Chron. Delivery history is
visible on the Inquiry and is also recorded on the selected Contact and Organization when present.

**Review booking** validates the required Organization, title, and preferred dates; surfaces
overlapping active Engagements and qualified Inquiries; and lets the user choose which open Inquiry
tasks should move. Acknowledged warnings do not become unexplained hard blocks. Conversion runs in
one transaction: it creates the Engagement, assigns the primary Contact as Primary host when
available, moves selected tasks, generates the standard event checklist, marks the Inquiry Booked,
and preserves the Inquiry as a read-only source record linked to the new Engagement.

Administrators and editors can select **Archive Inquiry** on a declined Inquiry or a booked
Inquiry that has been converted to an Engagement. Archived inquiries leave every Booking Pipeline
view and its Dashboard count. **Archived Inquiries** provides search, filters, export, and read-only
access to the retained details, outcome, history, correspondence, tasks, and Engagement link.
**Restore Inquiry** returns the record to its previous outcome; restore a declined inquiry before
editing or reopening it. Archiving an Inquiry does not archive its Engagement or follow-up tasks.

### Work queue and standard event tasks

Authenticated users can open **Work Queue** to review assignable follow-up work. Tasks may be
general or linked to one inquiry, engagement, organization, or contact. Each task supports an owner,
due date, priority, notes, and the states **Open**, **In progress**, **Waiting**, **Completed**,
and **Canceled**. The queue provides personal, overdue, due-today, next-seven-days, waiting,
unassigned, completed, and all-active views. Reviewers can inspect tasks; administrators and
editors can create, edit, assign, and complete them; permanent deletion remains limited to
administrators.

Archiving an engagement or inquiry hides its associated tasks from active Work Queue views,
counts, reminders, calendars, and digests without changing any task fields. Restoring the parent
returns its **Open**, **In progress**, and **Waiting** tasks automatically. Completed, canceled,
and individually archived tasks remain outside active work. Task history stays available, and
archiving an inquiry does not affect tasks already moved to its engagement.

The navigation badge and the **My reminders** panel summarize only the signed-in user's actionable
work: overdue, due today, next seven days, and waiting tasks. Administrators and editors also see
their open financial closeouts. Each count links to the matching personal queue. Users with a
verified email address can enable the optional daily email version under **My Profile →
Notifications**.

Engagement, organization, and contact detail pages show their open follow-up work. Active
engagements also offer an optional, idempotent standard checklist covering location, travel,
presentations, materials, host reconfirmation, post-event thanks, outcome capture, and financial
closeout. Every active standard item is automatically added and assigned to the creator when a new
engagement is saved; re-running **Add missing checklist tasks** on an older engagement only adds
missing active items. Open **Standard event tasks** from the Work Queue to add, view, or edit the
reusable task content, priority, event-relative due rule, and order. Archived definitions are
excluded from future checklists and may be restored;
administrators can permanently delete archived definitions after fresh authentication. Editing,
archiving, or deleting a definition does not rewrite tasks already generated for events.
The built-in **Complete the event financial closeout** definition is fixed.
The task is due seven days after the event ends and stays linked to the engagement.
Choose **View Financial Closeout** in the Work Queue or **Financial Closeout**
under **Status** when editing the task. Finalizing the report completes the
open task automatically. Saving a draft leaves it open. A bulk **Complete**
update skips it until the report is final.

Saving or restoring a presentation completes the generated
**Populate event record with one or more presentations** task.
When one active presentation has a saved topic, date, and time, **Confirm presentation topics, dates, and times** also completes.
If the activity has already happened when its checklist task is added, the task starts completed.

### Task-backed follow-up and recoverable drafts

Inquiry next actions are linked Tasks. Editing their title, owner, due date, or status updates the
pipeline summary; completing or archiving the task clears the active next action. Inquiry editing
can designate another active linked task. Clearing the next-action fields removes the designation
without deleting the task. Booking can carry the same task forward or resolve it with a reason.
Existing active inquiry next actions are migrated into tasks and included in task totals.

In either email composer, **Create a Task to Review the Reply** creates a waiting task assigned to
the sender with a chosen follow-up date. The Tasks page and outbound message show **Awaiting reply**
or **Reply received — review needed**. Reply detection requires a processed message filed to the
same record, from an outbound recipient, with matching In-Reply-To or References headers. A reply
never completes the task automatically; forwarded messages without those headers require manual review.

Tasks supports bulk reassignment, due-date changes, and completion with a preview. Each task is
checked again on Apply; changed, archived, or completed tasks are skipped and reported. Clearing a
bulk due date removes dates, and manual due-date changes override checklist rescheduling. An open
engagement task title opens that task on the engagement’s **Tasks** tab. Use the pencil icon to edit directly. Selection
buttons affect only the current page. Administrative bulk deletion retains its separate review and unlock.

Engagement, inquiry, and email forms offer **Save Draft**, **Restore Draft**, and **Discard Draft**.
Drafts are scoped to the signed-in user in this browser, expire after 30 days, and are cleared after
a successful save or send. Changed record versions block automatic restoration and expose saved values
for manual recovery. Uploaded files must be selected again; values from removed or newly added repeat
rows are retained for manual recovery when matching controls are unavailable. The engagement forms group these controls in a collapsible draft panel and highlight restored fields for review. Drafts do not save records
or send mail, and browser storage must be available for recovery.

New Contact and New Organization forms warn about likely existing records by name, email, and phone.
Choose **Use Existing** or acknowledge that the matches are different records. The server repeats the
check on Save; shared contact details do not cause automatic merging.

### Event contacts and roles

Engagement create and edit forms can assign multiple contacts with one or more event-specific roles:
**Primary host**, **On-site contact**, **Billing**, **Travel**, and **Materials**. Search the contact
directory to add existing people, or use **Add new contact** repeatedly without leaving the event.
New people and additional organization affiliations are saved together with the event; validation
errors leave the draft available for correction.

A contact can belong to several organizations, each with its own role or title. Contact forms retain
a primary organization and allow additional affiliations, such as Pastor at one church and Chairman
at a research center. Organization contact lists, event pickers, searches, and event exports use the
matching affiliation. Removing an affiliation clears only the event assignments that depended on it;
assignments at other organizations remain intact. Deleting an organization retains shared contacts
and promotes a remaining affiliation to primary.

PDF exports
carry the configured digest-email wordmark on a white masthead for consistent graphical branding.
They include only active work linked to the exported event and mirror the Work Queue's labeled
overdue and due-today colors and semantic edge.

### Engagement lifecycle

Engagements track operational lifecycle separately from planning confirmation. Lifecycle states are
**Scheduled**, **Postponed**, **Canceled**, and **Completed**; confirmation remains **Work in
progress**, **Under review**, or **Confirmed**. Canceling an engagement requires a reason, and a
postponed or canceled engagement may link to a replacement event from the same organization.
Replacement links cannot point to the same event or form a cycle.

Canceling an engagement also cancels its open, in-progress, and waiting follow-up tasks while
preserving completed work. Postponed and canceled events cannot receive a new standard checklist or
financial closeout. Finalizing the first financial report marks a scheduled event completed, and an
event with a final report cannot be moved back to another lifecycle state. Engagement lists,
exports, maps, calendar feeds, and detail screens expose lifecycle and confirmation independently;
daily operational queues default to scheduled events so postponed, canceled, and completed records do
not appear as current work.

### Speaker records

Under **Relationships → Speakers**, all signed-in users can view speakers; administrators and
editors can add and edit their name, email address, telephone number, and optional bio. The bio
uses the same six-row text field and safe link rendering as Contact Notes. Telephone numbers
use the Contacts country picker and formatting and are stored in E.164 format.
Speakers also have optional website, bio, donation, connection, blog, and books URLs.
These accept HTTP/HTTPS links up to 2,048 characters and appear on the speaker detail page.
Speaker photos can be uploaded, replaced, or removed with the same JPEG/PNG/WebP validation,
5 MB limit, resized originals, and thumbnails as contact photos. The Speakers directory shares
the Contacts theme, search/sort controls, view/edit icons, and upper/lower pagination rules.
Speakers cannot be archived. Administrators can delete unused speakers individually or in bulk after admin unlock; references from presentations, short links, notes, and slide decks prevent deletion.
Presentation forms select a saved speaker from a dropdown. Edits to a speaker apply to all
associated presentations, including their calendar entries and exports.

The `20260907_add_speakers.sql` migration creates an initial speaker record and assigns **every existing presentation**,
including archived records, to that speaker. It then replaces the old free-text speaker name
with a required foreign key. Apply it through the normal backed-up migration workflow together
with the application changes. The application database account receives SELECT, INSERT, UPDATE, and DELETE rights for speakers. The `20260921_add_speaker_delete_audit.sql` migration audits speaker deletion; restrictive foreign keys preserve linked history. The offline exact-restore account retains its recovery access.

### Individual and bulk deletion

Administrators can keep using individual Delete actions, or select checkboxes on the
Organizations, Contacts, Speakers, Engagements, Tasks, and Users lists and choose **Delete selected**.
**Select all on this page** selects only the displayed items (up to 100); changing pages or filters
starts a new selection. Only inactive or invited users other than yourself can be selected.
The review page lists the selected records and related data that deletion removes. Selections
survive admin unlock and expire after 30 minutes. User deletion additionally requires typing
**DELETE USERS** for a batch or **DELETE USER** for an individual account.

Every deletion rechecks administrator access and the existing five-minute unlock on the server.
Deactivating or deleting a user keeps the original unlock deadline; it does not restart the timer
or lock the administrator out early. Active accounts, your own account, and referenced speakers
remain protected. Each selected record is processed independently, with deleted and failed counts
reported on return to the original list and filters. Permanent deletion cannot be undone.

### Presentation QR codes

See [Presentation QR Codes](docs/qr-code-system.md) for generated speaker links, public notes downloads, statistics, and country-detection configuration.

### Financial closeout and receipt history

Editors and administrators can close an active event from its detail page by finalizing the actual
Giving, Lodging, Travel, and Book Table amounts received. Every category requires an explicit
amount: enter zero when nothing was received; a blank draft amount remains unknown. These actual
receipts are stored separately from the anticipated travel, lodging, and compensation fields used
during planning. Leave the financial closeout task open for MOED to complete when you
finalize. If you canceled it and it is due on or before the last dated presentation,
reopen it first. Complete all other tasks due by that date, including canceled tasks.
Later and undated tasks do not hold the closeout.
Corrections preserve the original closer and close timestamp. The app rejects stale corrections,
and the database audit log records each finalization and correction.

Organization detail pages calculate lifetime giving, latest-event giving, average giving per closed
event, and aggregate lodging, travel, and book-table receipts from finalized reports only.
“Latest event” follows the event end date, even if its report was entered later, and archived events remain part of the
historical totals. The organization list shows **Last Receipts** and **Lifetime Receipts**, combining
all four receipt categories, for quick review.

### Map and venue locations

Authenticated users can open **Map** in the primary navigation to view engagements on an interactive,
zoomable map. The initial view contains scheduled lifecycle records; lifecycle, confirmation, and date
filters can include other records when needed. Scheduled pins use confirmation colors, while
postponed, canceled, and completed pins display their lifecycle state. Selecting a pin opens the
event summary and a link to the full engagement. Events without an address are counted but cannot
be placed.

The web request never calls the geocoder. New or changed addresses enter a database queue; the dedicated egress-enabled worker resolves them at no more than one request per 1.1 seconds and caches results by normalized address, so events at the same address share one result. The initial map window and result count are bounded. The tile URL and attribution are supplied by the selected deployment profile; geocoding uses its separately allowlisted worker endpoint.

### Calendar and private subscriptions

Users signed in directly to an Account can open **Calendar** to create, label, copy, and revoke
private subscription URLs per device. SuperAdmins who switch into another Account can use its
interactive calendar. Private subscription URLs issued to those switched identities are unavailable.
The feed includes non-archived engagements in the configured
bounded calendar window, regardless of lifecycle. Entries are all-day events covering the event
date range and include lifecycle, confirmation, organization, title, type, and location. Canceled
events use the calendar-standard `CANCELLED` status; postponed and canceled entries are marked
transparent, and their descriptions include any cancellation reason and replacement event.
Calendar clients choose their own refresh schedule, so database changes may not appear immediately.

When creating a link, choose any combination of **Events**, **Presentations**, **My Active Work**,
**All Active Work**, and **Birthdays (from Contacts)**. Select at least one category. Each link
keeps its own content settings, displayed beneath its label. All Active Work disables My Active
Work and includes everyone's active work, including unassigned tasks. My Active Work uses the
subscription owner's assignments. Open, in-progress, and waiting tasks with a due date appear as
transparent all-day reminders within the feed window; completed, canceled, and undated tasks do
not appear. Task changes invalidate cached feeds. Existing links retain events, presentations,
and birthdays without adding work automatically.

Each subscription URL contains a revocable bearer token and does not use a browser login. Treat it as a password; revoke only the affected device token if it is disclosed. DNR stores only a SHA-256 token digest and redacts all query strings from Apache access logs. Depending on the selected content, a feed can include contact names and birthdays or work titles, due dates, status, and priority. Contact details, task details, chronological notes, travel, lodging, and compensation remain excluded.

## Email and integrations

### Outbound email and task digests

Invitation, verification, and recovery messages use an encrypted transactional outbox. Creating a
token and its queued message is one database change; a dedicated `mail-dispatch` worker owns the
SMTP credential and the only SMTP egress path. The web service never connects to SMTP. A previous
single-use link remains valid while its replacement is pending and is invalidated only after the
relay accepts the new message. Failed deliveries retry with bounded exponential backoff, and the
encrypted payload is erased after success or terminal failure.

#### Daily digests

Verified users receive a daily work digest by default on weekdays at 7:00 a.m. under
**My Profile → Notifications**. Each user can disable it, choose a different local delivery time,
or select any combination of days; weekday, weekend, and every-day presets are available. After the
selected time on a selected day, the same worker queues at most one message
per user and business date with a light-only HTML snapshot of the Dashboard: upcoming engagements,
My Work, event readiness, financial closeouts, and, for administrators and editors, inbound mail
awaiting review. Overdue and due-today rows retain the Dashboard's semantic highlighting, and every
record includes the same role-appropriate navigation link as the Dashboard. A matching plain-text
alternative is included for clients that do not render HTML. Digests use a separate encrypted
`notification_outbox` so account-token delivery remains isolated; messages are discarded if the
recipient opts out, changes their email, becomes inactive, no longer has a verified address, or
removes the queued day from their schedule. Sent and terminal payloads are erased.
`php scripts/generate_daily_digest_preview.php` renders both `docs/daily-digest-preview.html`
and `docs/daily-audience-summary-preview.html` using sample data and the production templates.
After changing the shared landscape artwork, run `node scripts/render_daily_email_landscape.cjs`
and `npm run build:manifest` to refresh the static email banners. The Daily Digest and
reimbursement emails use the daylight scene. The Daily Audience Summary uses the night scene.
MessageMonkey Inbox alerts and reply task notifications use daylight before 6 p.m. and the night scene from 6 p.m. until
midnight in the recipient’s **Display Timezone**. The worker checks the preference at delivery.
With no selection, the scenery follows the application time zone (Chicago for MOED).

The sun and moon buttons, the sidebar theme control and **Control + Command + L**
switch all MOED and MessageMonkey screens to the opposite of the current theme.
This replaces individual screen choices for the signed-in user in this account
and browser, including open tabs. **Shift + Control + Command + L** changes only
the current screen. Inbox panels and Analytics sections can each have their own
theme. Filters, page numbers and record IDs share the screen’s setting.
Without a saved choice, the app uses the browser’s earlier choice or system preference.
The app theme does not change email artwork.

The MOED mountain forms the M. Keep the lighter OED lettering beside it and use the mountain
alone for the favicon. The sidebar uses pale lettering in both themes, with an orange sun in
light mode and a white moon in dark mode. Email mastheads use the daylight logo on white.
Run `node scripts/render_moed_logo.cjs` to regenerate the SVGs and transparent 2× email PNG,
then rebuild the email previews, the MOED guide and its AI Coach index, and the asset manifest.
When publishing new artwork, update `emailBrandLogoQuery()` so email clients fetch the new logo.

Administrators with fresh elevation can also manage any user’s digest enablement, delivery time,
and delivery days from **Users → Edit User**.

#### Reusable email templates

Email Templates in the sidebar lets editors and administrators create and edit reusable engagement email
subjects and messages, suggest event contact roles, and set the display order. The five original templates
are seeded into the library and can be edited, archived, or restored. Archived templates are excluded from
both the web and Mattermost composers. Administrators can permanently delete an archived template after
confirming their access. Reviewers can view the library. **Custom message** remains available for writing
from scratch. Template names and reviewed content are retained with sent messages even if a template is
later edited or deleted; overlapping edits are rejected instead of overwriting newer changes.

Templates support `{{event_name}}`, `{{organization_name}}`, `{{event_dates}}`, `{{event_start_date}}`,
`{{event_end_date}}`, `{{event_location}}`, `{{speaker_names}}`, and `{{presentation_schedule}}` (message only).
Use the editor’s **Personalize with event fields** buttons to insert them. Values are filled when composing;
the sender can still edit the subject, message, and recipients before sending. The engagement routing
marker is added automatically. Apply `20260910_add_email_message_templates.sql` and the corresponding
application-table grant before deploying this feature.

#### Tracked engagement correspondence

Editors and administrators can also send tracked plain-text correspondence from an active
Engagement. The composer provides booking-confirmation, travel/lodging, final-reconfirmation,
presentation-schedule, post-event thank-you, and custom starting templates. Recipients are selected
from the Engagement's assigned Primary host, On-site contact, Billing, Travel, and Materials roles,
plus speakers assigned to its active presentations. Speakers are optional and unchecked by default;
select their recipient cards or use the Speaker shortcut to include them. Each speaker appears once,
even when assigned to multiple presentations, and can also receive a message without any event contacts.
Choose To, Cc, or Bcc for each selected recipient, and optionally Cc or Bcc the signed-in
user’s account email. To and Cc addresses are visible in the email headers; Bcc addresses are hidden.
Every unique address receives an independent delivery, and conflicting types for a shared address
must be resolved before queuing. Saved recipient types and headers are preserved on retries. The authoritative Engagement marker is appended to the subject automatically, allowing a
reply that preserves the subject to return through the normal inbound-mail routing workflow when
`DNR_INBOUND_ADDRESS` is configured. In that mode, tracked Engagement messages set the shared
inbound mailbox as their `Reply-To` address; other application email keeps the ordinary sender.

The optional share-safe event brief contains only the public event schedule, location, description,
and presentations. It deliberately excludes Chron entries, internal notes, compensation, giving,
and financial-closeout data. Queuing a message creates linked source entries in the Engagement and
Organization Chron logs and in each selected Contact's Chron log. The retained correspondence record
stores the reviewed plain-text subject and body as business history, consistent with Chron and
retained inbound mail. The separate SMTP delivery payload is sealed with the application key while
pending and erased after successful or terminal delivery. Each recipient retries independently with
bounded exponential backoff; editors and administrators can explicitly reconstruct and re-queue a
terminal failed delivery from the retained source record.

#### SMTP setup

Create `secrets/smtp_password`, configure the sender and relay in `.env`, and use
`production-smtp` or `development-smtp`. Combine inbound and outbound mail with
`production-mail-smtp` or `development-mail-smtp`.

SMTP relays with a private or self-signed certificate can be pinned without disabling TLS
verification. Put only the relay's public certificate in `secrets/smtp_ca.pem`, set
`DNR_SMTP_PEER_NAME` to a name or IP address covered by that certificate, and use the matching
`*-smtp-ca` Compose mode. The trust anchor is mounted only into `mail-dispatch`; the web and other
workers cannot read it. If the relay rotates its certificate, delivery fails closed until the
pinned certificate is replaced.

For Proton Mail Bridge on Docker Desktop, use the Bridge-generated username and password—not the
Proton account password—and keep Bridge bound to the host loopback interface. Bridge's exported
public TLS certificate covers `127.0.0.1`, while the container reaches the same-Mac listener through
`host.docker.internal`, so a typical combined configuration is:

```dotenv
DNR_SMTP_HOST=host.docker.internal
DNR_SMTP_PORT=1025
DNR_SMTP_ENCRYPTION=starttls
DNR_SMTP_PEER_NAME=127.0.0.1
DNR_SMTP_CA_SECRET_FILE=./secrets/smtp_ca.pem
```

Export Bridge's TLS files under **Settings → Advanced → Export TLS certificates**, retain the
private key outside DNR, and copy only the public certificate to `secrets/smtp_ca.pem`. Start both
mail workers with `./scripts/compose_with_provenance.sh production-mail-smtp-ca`. Do not publish the
Bridge IMAP or SMTP ports to the LAN or Internet.

### Finding connection notes and correspondence

In **Search MessageMonkey**, enter a name or address to find active and
archived connections. The **Archived** badge also marks archived campaigns
and flows, which open in their reports. When both lists have matches, use
the **View Active** and **View Archived** links to keep searching in either list.

Enter a phrase and choose **Notes** to find a saved note. Editors and
administrators can search **Correspondence** by subject or message text.
Each conversation links to its latest matching message. **Archived Connection**
beside a note or message describes the linked profile. Use **Audience → Notes**
to search by author and the profile’s **Correspondence** tab for conversations in Trash.

The badge beside **Connection Profile** shows **Active** or **Archived**.
Check **Subscription Status** separately. A connection can still show
**Subscribed** while archived and excluded from campaigns.

On **Connection Profile**, the **Notes**, **Correspondence** and **Giving**
badges count saved notes, linked conversations and individual donations.
**Overview** opens with **All Activity** for the **Last 90 Days**, newest
first. Changing the filters only changes the timeline and its event count.
Gift cards use the donation date. Select an amount to highlight that gift
in **Giving**.

### Reading a campaign’s Email Report

In **Campaigns**, choose **View Report** for a sent email. In **Email Report**,
**Delivery Receipts** counts confirmed deliveries and shows how many are
pending. Each other card counts unique messages with that event and divides
by delivery receipts. For example, 7 observed opens divided by 11 receipts
is 63.64%.
Percentages appear after the first receipt. A missing receipt alone does
not establish a failed delivery. Clicks count as opens, so the cards overlap.

Select any card to open matching **Connections** in a new tab. The list
includes active and archived connections, including people who have never
given. **Donors Only** keeps people with a posted gift at any time.
**Show All Matches** restores the full list for that event.

### Reading the Giving Dashboard

Editors and administrators can open **Analytics → Giving Dashboard**.
The default is **Last 90 Days**. Each rolling period includes today and
covers 7, 30, 60, 90, 180, or 365 days. To compare the past week with
the week before it, select **Last 7 Days** and **Previous Period**, then
choose **Apply**. Check the dates and time zone below the controls.

Select the circled **i** on a card to check its definition and dates.
Green arrows point up for increases and red arrows point down for decreases.
Donor retention changes use percentage points (pp). Check **Posted net**,
**Pending ACH** and the last successful sync before interpreting the totals.

In **Giving Over Selected Time**, the bars count donations. The solid line shows
giving, and the dashed line compares the earlier period. **Show Comparison**
starts on each time the page loads or reloads. Turning it off hides the
comparison on this chart only. **Net** and **Gross** switch both charts together.

Below the period controls, open **Set Giving Goals** or **Edit Giving Goals**.
Enter monthly or annual USD targets and choose **Save Goals**. To remove a
target, clear its field and save. These goals apply to the whole audience.
Like **Month to Date** and **Year to Date**, they use net giving including
pending ACH through today, regardless of the report dates. The projection
extends the daily average through the end of the month or year.

**Donor History** counts each donor once. **Gift Type** shows how much
each type contributed to net giving. In **Net Gift Size**, the longest
bar marks the most common gift range. Each percentage uses all gifts.
**Hour of Day** opens with noon in the middle. Scroll to see other hours.

### Reviewing individual gifts

On **Analytics → Giving Dashboard**, select a bar in **Giving Over Selected Time**
to see the gifts for that day or month. Use the arrows beside the date
or the left and right arrow keys to step through the selected range,
including days without gifts. For ranges longer than 120 days, the arrows
move one month at a time. The totals and **Segment Unthanked** follow the
displayed period. Press **Esc** to return to that bar on the chart.

A filled **r** marks an automatic recurring gift. An outlined **m**,
**q** or **a** shows the donor’s most
frequent manual giving pattern (monthly, quarterly or annual). These
badges stay the same when you change the projection settings.

In **Connections** and on each **Connection Profile**, editors and
administrators can see a badge beside the email address or name. A filled
**r** means the connection has an active automatic schedule in the latest
sync. If a donor cancels a schedule, earlier automatic gifts keep their
**r**. The outlined **m**, **q** and **a** use the
[manual giving rules](#estimating-recurring-giving).
An active schedule takes precedence. Otherwise, only the most frequent
qualifying pattern appears. Each connection uses its own giving history,
even when two connections are linked for thank-you matching.

An envelope means [this gift has a matching thank-you](#how-messagemonkey-matches-a-thank-you-to-a-gift).
An amber crossed-out envelope means **No Email Address**. This takes
precedence if an address has since been removed. Select **Segment Unthanked**
to see connections with an outstanding posted gift in the displayed
period. Opening the list sends no email.

Select a linked row to open the donor’s **Giving** tab in a new browser
tab with the posted gift highlighted. **Lifetime Giving** includes posted
net gifts across all dates and excludes pending ACH payments.

MessageMonkey checks the name and email on each processed gift alongside
the corresponding Subsplash People profile. A profile marked `gdpr` can
still supply a donor name and valid email. If those details later become
unavailable, MessageMonkey keeps the established Connection, its saved
contact details, email preferences and gift links. Refunds and other
donation corrections still sync. A local deletion blocks automatic
recreation. If the donor signs up again and confirms the same email
address after deletion, sync can match processed gifts to that new
Connection. The deletion record and email preferences stay intact.

Gifts without a verified link show the reason in muted text, such as
**Subsplash Profile Unavailable** or **Permanently Deleted Email**. The amount
still counts when **Hide Non-Attributable Gifts** is off. After a profile merge, the sync checks each donation ID again.
It reconnects only the gifts Subsplash assigns to a verified profile.

Editors and administrators can review processed gifts at
`audience.php?view=analytics&section=giving&review=unmatched` by direct
URL. Choose **Show All Dates** for the full history or **View Gifts** for
one profile. Only administrators with Subsplash access can see and search
provider IDs. The review is read-only.

### Estimating recurring giving

Under **Recurring Gifts**, **Manually Recurring Donors** starts with
**Annually** selected and **Include in Projections** on. The frequency
is a minimum. Each qualifying donor counts once. The periods end on the
last day of the previous month, regardless of the dashboard date range.

- **Monthly** requires a posted one-time gift in each of the last 12 months.
- **Quarterly** includes everyone who gave in each of four consecutive
  three-month periods, including monthly donors.
- **Annually** includes the quarterly group plus donors who gave in both
  of the last two 12-month periods. A single gift alone does not qualify.

An active automatic schedule or a recurring payment in the qualifying
period excludes a donor. For donors with complete gross amounts, the
**Annual Projection** adds the last 12 complete months of one-time gifts
before fees to eligible active schedules. **Monthly Projection** adds
one twelfth of that giving. Turn the switch off to see scheduled gifts
alone. The switch leaves the donor list and net goal estimates unchanged.

### Opening donor segments from the Giving Dashboard

Cards with a diagonal arrow open **Connections** in a new tab. For example,
**Donor Retention** opens the list of donors who gave in both periods.

- Select **Gifts** to see the donors for the selected period. A person
  who gave three times adds three gifts to the card and one row to the list.
- In **Gifts by Payment Method**, hover over a label or slice to highlight
  both. Select either one to see donors who used that method during the
  period. With a keyboard, tab to the label and press Enter. **Gross**
  includes only gifts with recorded gross amounts and fees. **Net** also
  includes gifts without fee details. Both include matching pending ACH gifts.
- Under **Recurring Gifts**, select **Recurring Donors** to see connections
  with at least one posted recurring payment in the selected period. The
  **Recurring Payment Date** filter includes both dates in the dashboard
  time zone. Donors who later canceled still count. Pending payments and
  schedules without a payment in the period do not qualify.
- Select the count on **Manually Recurring Donors** to open connections
  matching the chosen frequency. In **Edit Filters**, check the minimum
  frequency, **As of Date** and time zone before saving the segment.

Each matching connection appears once, including archived connections.
Unmatched gifts and schedules can contribute to totals but have no connection
to open. Use **Edit Filters** to adjust the criteria or **Save as Segment**
to reuse them. A saved segment follows the rules as records change. Email
consent, archive status and delivery checks still apply.

### Following up with donors

Expand **Donor Statistics and Appreciation** or choose **View All Donors**.
Compare **New Donors**, **Retained Donors**, **Reactivated Donors** and
**Lapsed Donors**. Reactivated donors gave before the comparison period, skipped it and gave
again. Lapsed donors gave in the comparison period only. Their share uses
the prior donor count.

#### How MessageMonkey matches a thank-you to a gift

**A sent thank-you covers every earlier posted gift from that donor.**
This applies across days, months and reporting periods. The envelope records
a sent thank-you. It cannot establish delivery or what the donor read.

1. MessageMonkey looks for a posted gift on a connection in this audience.
   One-time, automatic and manually recurring gifts follow the same rule.
   Pending ACH payments and unmatched gifts stay outside follow-up. When a
   gift posts or becomes linked, the original gift timestamp applies.
2. Only sent letters imported through
   [donor thank-you correspondence](#donor-thank-you-correspondence) count.
   The import verifies the sender alias and recipient. Copies of the same
   message count once. Incoming replies, ordinary Inbox messages, campaign
   emails and queued mail do not qualify.
3. MessageMonkey finds the latest qualifying email sent through the present
   on the gift's connection or its [approved donor link](#review-duplicate-connections).
   It compares the gift and send times in UTC, including fractional seconds.
   The mail importer uses the mailbox receipt time if the sent time is missing,
   invalid or later than receipt.
4. A gift receives an envelope only when the email was sent **strictly after**
   the gift. Every earlier gift qualifies, regardless of amount or payment
   method. A gift made at the same instant as the email, or later, needs
   another thank-you.

| Event | Result |
| --- | --- |
| Dec 4, 9:00 AM · $25 gift | The gift needs a thank-you. |
| Dec 5, 3:00 PM · $50 gift | Both gifts need a thank-you. |
| Dec 7, 10:00 AM · One thank-you | Both gifts receive envelopes. The donor leaves the follow-up list for Dec 4–5. |
| Dec 7, 10:00 AM · $40 gift at exactly the send time | The $40 gift still needs a thank-you. |
| Dec 8, 11:00 AM · $20 gift | The $40 and $20 gifts need a later email. |

**Earlier reports show current status.** The selected dates and time zone
determine which gifts you see. The December 7 email counts toward coverage
even when viewing December 4 alone. A newer gift cannot remove an older
gift's envelope. Switching between Net and Gross leaves matching unchanged.

**What the dashboard counts**

- **Thank You Emails** counts qualifying letters sent within the selected
  dates, including repeats. **Received Thank You Email(s)** lists those
  recipients. In the example, December 7 counts one email even though it
  covers two gifts. December 4–5 counts zero sent emails.
- The **unique donors thanked** count and percentage include a donor once
  all their posted gifts in the selected period have a match. The percentage
  uses all donors in the period. Each donor group uses its own total.
  The **Lapsed Donors** card uses gifts from the comparison period.
- **Needing Thank-You** counts each donor once if any posted gift
  in the period still needs a letter. **Segment Unthanked** narrows this to the
  displayed day or month and the selected Net or Gross view. In Connections,
  use **Gifts Needing a Thank-You** to save a filter that updates as new
  letters arrive. **Thank You Email Sent Date** answers a different question
  about when messages were sent.
- **Hide No Email Address** and **Hide Cleaned** both start on whenever the
  dashboard loads or reloads. Each switch excludes connections with that
  status from the **Needing Thank-You** count, its list and the linked
  Connections segment. Both percentages still use all donors in the period
  as their base. A **Cleaned** address is excluded from campaign email,
  usually after a hard bounce (a permanent delivery failure). Turn either
  switch off to include those donors for follow-up by phone or mail.
  Neither switch changes gift history, thank-you matches or email permissions.
- **Unmatched/pending** covers donors whose gifts in the period are all
  unmatched or pending ACH. A linked connection with **No Email Address**
  can still need a thank-you. Personal calls and handwritten notes are
  outside this email-based calculation.

Select the envelope beside a matched gift to see when the thank-you was sent,
whether it went to a linked connection and where to review the correspondence.
The match is inferred from the connection and timestamps. MessageMonkey
does not read the subject or body to decide which gift the writer meant.
If the result looks unexpected, compare **Giving** and **Correspondence** on the donor’s
profile and check that the latest gift and sent letter have both arrived.

#### Review Duplicate Connections

On **Analytics → Giving Dashboard**, administrators can select **Review
Duplicate Connections** at the bottom left of **Donor Statistics and
Appreciation**. The review opens in a new tab. Use this when giving
history and thank-you correspondence belong to the same donor but appear
on different connections. The review includes all dates in the current
audience, including archived connections.

1. Select **Compare** beside a possible duplicate. Suggestions require a
   gift on one record and sent donor correspondence on the other. A shared
   name needs matching phone or mailing information, or a past gift record
   matching a posted gift on the other connection by timestamp and net
   amount. A historical gift match plus a shared phone or address can also
   surface a pair whose names differ. Suggestions never create links.
2. Select either name to open that connection’s profile in a new tab.
   Compare the two profiles, original correspondence, giving histories
   and proposed changes. Family members and organizations may share
   contact details. Leave uncertain pairs separate.
3. If both profiles represent the same donor, enter a reason, confirm the
   identity and choose **Approve Donor Link**. An administrator's approval
   applies to past and future thank-you matching in both directions. A
   connection can have one link at a time. Changes to the reviewed records
   may require a fresh preview.
4. Under **Approved Donor Links**, select **Review Link** to see which
   gifts would need thanks again. Give a reason, confirm and choose
   **Remove Donor Link** to restore independent matching. Deleting either
   connection also stops shared matching. **Recent Decisions** shows the
   administrator, time, action and reason.

After approval, both profiles show a **Linked Connection** banner on every
tab. Select the linked name to open the other profile in a new tab. Its
email and Active or Archived status help distinguish identical names.
Administrators can also select **Review Link** to inspect the pair.
The banner disappears when the link is removed or either profile is deleted.

Links send no mail and leave Subsplash ownership, giving totals, actual
recipients, correspondence, notes, subscriptions and archive status intact.
The sent-email list still shows the original recipient once per message.
The follow-up count and saved gift filters use the updated coverage.

#### Tagging a group of donors

To tag a group from **Connections**, select the rows and choose **Actions → Add Tag**. Pick an
existing tag or choose **+ New Tag**, enter a name and select **Create & Apply
Tag**. To paste addresses, use **Audience → Tags → Bulk Tag** and enter one
address per line. If the name matches an existing tag, choose **Apply Existing Tag**. Restore an archived
tag before assigning it again. Other tags on each connection stay in place.

### Sharing and assigning MessageMonkey email

In **MessageMonkey → Inbox**, open a conversation outside Trash linked to an
audience connection with an email address. Editors and
administrators with unrestricted sending access can use either action with MOED SMTP
and the mail dispatch worker configured. You can select a received or sent
message in an email, direct message, contact form or survey conversation.
Internal notes stay with the team.

- **Forward Email** sends a separate copy with the original attachments to each of
  up to 25 active users with verified addresses in the account. **Note to Recipients**
  adds up to 4,000 characters above each copy. The note stays out of the conversation.
- **Assign Reply Task** creates one open MOED task for an active editor or administrator
  with a verified address. Select the message, owner, optional **Due Date** and **Urgency**
  (Low, Normal, High or Urgent). Normal is the default. **Assign Task** queues one
  email with the task link, deadline, urgency and optional **Note to Assignee**.
  It also adds an **Internal Note** to the conversation showing the assignee
  and any note you entered. The same text starts the task’s editable
  **Notes** field. Editing it leaves the original Internal Note and email intact.
  Open the task row to go directly to the selected message, or use the pencil
  to edit the task. The original message link stays fixed. Complete the task
  separately after replying.

Conversation history opens newest first. **Reply** moves focus to the reply box.
You can reply to a **Non-Subscribed** connection in a conversation where they
sent a message. Replying leaves their marketing status unchanged. Starting a
new conversation with **Compose Message** still requires a subscribed connection.
Inbox checks the recipient again before delivery and respects opt-outs and
address suppressions.

In linked conversations, Inbox collapses quotes attributed to the configured
team mailbox when a reply arrives through that mailbox or MessageMonkey’s
campaign reply address. Select the three dots to read or hide the quote.
Searches and forwarded copies keep the full text.
New one-to-one messages and replies omit the automatic opt-out footer.
Existing delivery restrictions and campaign unsubscribe controls still apply.

**View Connection** opens the profile in a new tab and leaves the conversation
and unsent text in the Inbox tab. **Hide Internal Notes** shows the email
exchange. **Hide Emails** shows the team discussion. The badges count each
type across the conversation, even when the current page has none. The selected
switch stays on across history pages. Turn it off to show both types again.

Use **Add an Internal Note** in the toolbar to start a standalone team note.
This keeps any note text you typed and clears the previous reply target.
Use **Reply to Note** on a card to continue that discussion. The dated
**Re Internal Note on** link takes you to the original note.
Hover over an internal note to highlight related notes on the same page.
The left margin shows only that thread’s connecting lines while you hover.
Unrelated notes and messages between the linked notes shrink to one line.
Move the pointer away to restore the full conversation.
**Internal note by** identifies the original author. Only that person or an
administrator can use **Edit Note** and **Delete Note**. Editing preserves
the author’s name. Deleting a note keeps its replies in the conversation.
Changes to an assignment note in the conversation leave the task and its email intact.

In Done, **Reopen Selected** moves checked conversations to To Do. In Trash,
**Restore Selected** returns each checked conversation to its previous folder.
**Select All Shown** covers the current page only.

### Filing personal email from Proton Mail

The team reads its shared **info mailbox** in Proton Mail. MessageMonkey lets
the team handle selected correspondence and replies to tracked mail together
in **Inbox**. Proton keeps the originals. Use `info@example.invalid` as a
placeholder throughout this guide. Keep the actual address, login details and
the account-specific filter out of shared documentation and screenshots.

The primary account has its own Proton Mail Bridge login for this mailbox.
The correspondence worker reads two Proton labels and, for linked conversations,
selected replies in **Sent**. It never opens the mailbox’s ordinary Inbox.
The separate [inbound gateway](#inbound-email-to-chron) still handles signed
Engagement mail and Chron routing. Other MOED accounts keep their own routing.

#### How a message reaches the team

- **MOED Correspondence** is the label a team member applies to an original
  message in Proton. Use it for a personal inquiry, older mail or a reply that
  did not appear automatically. The shared address must appear in **To** or
  **Cc**. Label the original so MessageMonkey can check the sender and thread
  headers. Forwarding it changes that evidence.
- **MessageMonkey Replies** is the label a Proton filter applies to possible
  replies to tracked mail. MessageMonkey checks the sender and delivery before
  it retrieves the body or attachments. The label alone does not authorize import.
- **Sent** supplies a copy of a reply already sent from Proton in a verified
  conversation started with **MOED Correspondence**. Use Proton’s **Reply**
  from the shared address to the connection alone, without Cc or Bcc. Leave
  the sent message unlabeled. Its reply headers must identify exactly one
  linked conversation. The copy appears as **Sent via Proton Mail**. It does
  not resend mail, mark incoming messages read or reopen Trash.

For manual filing, a verified sender matching one active connection links to
that profile. If the original also matches a tracked delivery, MessageMonkey
files it with that conversation. For other senders, check the address in
**Inbox → Needs Review → Review Sender**. Use **Link Matching Connection**
for an existing profile or **Add to Audience as Non-Subscribed** for a new
sender. Linking moves the conversation to **To Do**. The importer skips
automatic responses, mail from the shared address and messages already marked
for other MOED routes. Filing preserves subscription and one-to-one opt-outs.

Open **Connection Profile → Correspondence** to see linked messages, including
conversations in Trash. The copy includes message text and supported attachments.
Check Proton for the full original if a long message was shortened or a file
was omitted. Import alerts stay in MOED. Removing a label leaves the copy in
place. Applying both labels or reapplying a label does not create a second
copy. Permanently deleting a conversation removes its profile link and leaves
the original in Proton.

#### Sending and matching replies

Use **Reply** and **Send Reply** in MessageMonkey to keep the thread together.
In a campaign, **From → Name** controls the display name readers see.
Use a person or organization name and check the address in a test message.
Changing the display name leaves reply routing unchanged.
Amazon SES delivers outgoing MessageMonkey mail. When the verified SES sender
matches the configured correspondence address, new Inbox messages and
newsletters use that address for both **From** and **Reply-To**. A connection
can reply directly to the shared mailbox. Previously delivered mail keeps its
original reply address. Enable **Connect Email Replies** for newsletters and
flows or turn on Inbox tracking for the individual campaign before sending.

The Proton [Sieve filter](https://proton.me/support/sieve-advanced-custom-filters)
skips spam, mail from the shared address and mail with additional recipients.
It labels a direct reply to an SES message ID in `In-Reply-To`. If that header
is absent, `References` must contain both an SES ID and a MessageMonkey
tracking reference. A reply to unrelated SES mail can therefore get the
Proton label without appearing in MessageMonkey.

Automatic linking requires a [verified Proton sender](#proton-sender-authentication-incident-fix-and-verification)
(internal mail or external mail that passed DMARC) matching exactly one active
connection. It checks the original SES delivery ID against a tracked send
accepted by SES for that same connection. The route must still be enabled.
When the MessageMonkey reference is present it must match the delivery.

Some mail apps drop that extra reference. A single, explicit `In-Reply-To`
can still identify exactly one accepted delivery. An old ID buried in a
quoted thread, the subject, a familiar display name or a conflicting reference
cannot establish a match. Unrelated and ambiguous candidates stay out of Inbox.

When Proton reports an SPF pass and a DMARC result of `none`, a direct
campaign reply can appear separately in **Needs Review**. The sender address,
regional SES parent ID and tracking reference must all match one accepted
campaign send to an active connection. Check the suggested name, address
and campaign before choosing **Confirm & Link**. This files the reply on the
profile and moves it to **To Do**. The sender remains unverified. No email is
sent and subscription preferences stay unchanged. Older unverified messages
without this evidence still use **Review Sender**.

A verified incoming reply moves the original conversation to **To Do**, even
from **Done** or **Trash**. The first reply to a tracked newsletter delivery
starts an **Email Reply** conversation. Further replies to that delivery join
it. To assign follow-up, see [Sharing and assigning MessageMonkey email](#sharing-and-assigning-messagemonkey-email).

#### Set up the correspondence mailbox

1. Copy `deployments/moed/application.yaml` to the Git-ignored
   `secrets/moed-application.yaml` on the host. Set
   `DNR_CONFIG_FILE_HOST=./secrets/moed-application.yaml` in the private `.env`.
   Only in that private profile, set `inbound_email.proton_correspondence_account`
   to the owning primary account and `inbound_email.proton_correspondence_recipient`
   to the shared address. Leave both empty to disable this source. Verify the
   matching sender in SES. Keep the shared address out of source files and tests.
2. In Proton Mail, create the **MOED Correspondence** and **MessageMonkey
   Replies** labels. Check what is already labeled before enabling imports.
   The first check includes existing labeled messages. The first eligible
   Sent check also considers earlier replies.
3. On the primary host, run `scripts/proton_bridge_cli.sh configure-correspondence`
   in a private terminal. Run `updates autoupdates disable`, then `login` for
   the shared mailbox. Use `info` privately to get the generated IMAP settings.
   Allow the first sync to finish and use `exit` to retain the login.
4. Put only the second Bridge’s generated IMAP password in the mode-`600` file
   `secrets/correspondence_imap_password`. Give worker UID 33 read access
   using the host’s secret ACL procedure. Leave `secrets/imap_password` for
   the existing gateway. Set `DNR_CORRESPONDENCE_IMAP_USERNAME` in the host’s
   private `.env` to the second Bridge’s IMAP username.
5. Run `scripts/proton_bridge_cli.sh start-correspondence`, then
   `scripts/proton_bridge_cli.sh status-correspondence`. These commands target
   the separate `correspondence-bridge` and `correspondence-ingest` services.
   In **MessageMonkey → Inbox → Manage Sources**, confirm **Email Routing**.
6. For an upgrade, deploy the updated worker before replacing the filter.
   In **Manage Sources → Set Up Automatic Reply Tracking**, copy the generated
   filter directly into **Proton Mail → Settings → All settings → Filters**.
   Add or replace the MessageMonkey Sieve filter for **new mail**. Keep the
   manual label separate. The generated rule contains the real address.

Bridge maintains its own [encrypted cache](https://proton.me/support/comprehensive-guide-to-bridge-settings)
in `proton_correspondence_data`. Allow disk space for the entire mailbox.
The worker opens the [label folders](https://proton.me/support/labels-in-bridge)
and Sent read-only with independent checkpoints. It preserves read flags.
It checks manually labeled originals before looking in Sent, and only fetches
the content of a sent reply after its headers identify a verified thread.

#### Verify tracking and investigate a missing reply

The worker waits **30 seconds by default** between idle checks
(`DNR_INBOUND_IDLE_SECONDS`). Proton sync, a backlog or a disconnected Bridge
can add time. In **Manage Sources**, check the last successful time for each
label. **Sent** checks start once there is a verified, linked personal thread.

1. Test with a connection you control. Reply to a tracked message after moving
   the conversation to **Done**. Confirm that Proton applies **MessageMonkey
   Replies** and that **To Do** shows the new reply once in the same conversation.
   Check the profile’s **Correspondence** tab. Test a newsletter separately.
2. If the original is in Proton without the label, check its recipients, spam
   status and reply headers. Confirm the filter is enabled for new mail.
   If a label’s check time is stale, check the exact label name, Email Routing,
   Bridge sync and `scripts/proton_bridge_cli.sh status-correspondence`.
3. If the check is current, search **All Conversations** and clear any unread,
   source or label filters. Check the sender’s connection and whether the
   original send was tracked. For a legitimate message that could not be
   matched, apply **MOED Correspondence** to the original in Proton and
   check **Needs Review**. Keep sender verification enabled.

#### Donor thank-you correspondence

An optional login on the correspondence Bridge reads **Sent**, **Inbox** and
**All Mail** for the Proton account that owns the donor thank-you alias.
The first scan of each folder includes existing messages. Subsequent checks
pick up new mail. No label, campaign tracking or previous message is required.

- **Sent** and **All Mail** look for the exact alias in **From** and a single
  recipient in **To** who matches one active audience connection. This includes
  letters filed in custom folders. The outbound **All Mail** scan skips drafts
  and messages flagged for deletion. It starts with the existing history even
  if the inbound scan is already caught up. Both outbound scans use the same
  Message-ID receipts, so moving a letter between folders does not import it
  twice. Unmatched sent mail stays in Proton.
- **Inbox** and **All Mail** capture messages addressed solely to the exact
  alias in **To**, including replies filed outside the Inbox. A message that
  appears in both folders is imported once. A sender verified by Bridge who
  matches one active connection goes directly to that profile.
  Unmatched or unverified senders appear in **Inbox → Needs Review**. Check
  the sender before linking a matching connection or choosing **Add to Audience
  as Non-Subscribed**. The letter then opens on the profile and leaves the
  Inbox. A new connection records **Donor correspondence** as its source.
- Open **Connection Profile → Correspondence** and select a **Donor
  Correspondence** entry to read the message from the top of the profile.
  **Sent by** shows the From address used for that letter. MessageMonkey imports
  the text only. Open the original in Proton to view images and attachments.
  Each sent or received email has its own read-only entry. Matched letters
  generate no Inbox alerts or tasks and leave subscription settings unchanged.
  Continue sending donor thank-you mail in Proton.

The worker searches by alias and checks the headers before fetching the full
message. It skips other aliases, personal mail, group messages, automatic
replies and ambiguous headers. It opens folders read-only and preserves read
flags. Each scan has its own checkpoint. Donor receipts are separate from
those used for the shared mailbox and gateway. Moving or removing a message
in Proton does not remove an imported copy. Bridge itself can cache the full
account, so secure the host and plan for the additional disk space.

**Private setup for the primary account**

1. Keep the existing correspondence login, its two labels and confirmed
   routing in place. After the release is installed, arrange a short pause
   for the correspondence services. Stop only `correspondence-ingest` and
   `correspondence-bridge` using the host's production Compose configuration.
   Run `scripts/proton_bridge_cli.sh configure-correspondence` in a private
   terminal. Use `login` to add the account that owns the alias. Leave the
   original account signed in. Use [combined addresses mode](https://proton.me/support/difference-combined-addresses-mode-split-addresses-mode)
   for the donor account. Check `info` privately for its IMAP settings and
   use `exit` after the initial Bridge sync.
2. In the Git-ignored `secrets/donor-correspondence.json`, set `account` to
   the owning MOED account key, `username` to the new Bridge IMAP login,
   `alias` to its thank-you address, and `password` to its generated **Bridge
   IMAP password**. Never store the Proton sign-in password or a two-factor
   code here. Use mode `600` and grant worker UID 33 read access with the
   host secret ACL procedure. This example uses fictional values.

   ```json
   {
     "account": "example-account",
     "username": "owner@example.invalid",
     "alias": "gratitude@example.invalid",
     "password": "generated-bridge-password"
   }
   ```

3. Set `DNR_DONOR_CORRESPONDENCE_FILE=./secrets/donor-correspondence.json`
   in the primary host’s private `.env`. Only the correspondence worker
   receives this file. Run `scripts/proton_bridge_cli.sh start-correspondence`
   and `scripts/proton_bridge_cli.sh status-correspondence`. Check all four donor
   timestamps (Sent, Inbox, All Mail and All Mail outbound) and the regular
   labels in **Inbox → Manage Sources**.
   If **All Mail** is unavailable, check the [Show All Mail setting in Bridge](https://proton.me/support/comprehensive-guide-to-bridge-settings).
   Sent and Inbox checks continue while All Mail is hidden.
   Use **Operations** to check for backlogs or failures. Confirm a known
   exchange on the intended profile. The initial history can take several
   passes to finish.
4. To disable donor checks, remove only the donor file setting and recreate
   the correspondence worker using the same release configuration. Existing
   profile history and the shared mailbox settings remain intact.

### Inbound email to Chron

DNR can poll a dedicated IMAP mailbox and turn messages copied to it into Contact, Organization, and
Engagement Chron entries. It uses exact email-address rules plus an explicit Engagement marker; it
does not send message content to an AI service.

The routing policy is deliberately conservative:

- The sender must uniquely match an active DNR user with a verified email address, an active Contact,
  or an active Organization.
- DNR considers the message's `From`, `To`, and `Cc` addresses, excluding the configured gateway
  address and recognized internal users. A unique Contact match adds the message to that Contact and
  the Contact's Organization. A direct Organization email match adds it to the Organization.
- Put the exact signed marker shown on the Engagement page in the subject or plain-text body to route
  the message. In the tracked MOED deployment profile its shape is
  `[MOED#123.<signed-token>]` for Engagement 123. A valid signed marker routes automatically only when
  the visible sender also uniquely matches an active DNR user, Contact, or Organization. Unknown
  senders, unsigned or altered markers, unknown or archived Engagements, and messages containing
  multiple different markers require review. Participant mismatches route only to the signed
  Engagement; clean exact-address matches retain the usual Contact and Organization routes too.
- Duplicate delivery of the same RFC Message-ID is idempotent. Without a valid signed marker,
  all messages remain in **Mailroom** for review; ambiguous senders, shared email addresses,
  unknown senders, and messages with no matched target go
  to **Mailroom** for an administrator or editor to review. Reviewers may choose any active
  Engagement from the searchable selector, in addition to approving matched Contact and Organization
  routes. If an address is missing from DNR, update the record and use **Retry routing**.
- The Chron entry contains the normalized headers, subject, timestamps, plain-text body, attachment
  names, and a link to the retained inbound record. Attachment contents are not stored. When an
  HTML body is available, it is converted to inert text, retaining HTTP(S) link destinations next
  to their labels. Otherwise the plain-text body is used. Retained web URLs are clickable in both
  Mailroom and the activity entry; email HTML itself is never rendered.
- Automatic routing requires authenticated sender results by default. The bundled Proton Bridge
  adapter supplies signed assertions from Proton's API metadata for internal mail and external
  mail that passed DMARC, as described in [Proton sender authentication](#proton-sender-authentication-incident-fix-and-verification). For other IMAP providers, list the exact trusted
  mailbox `authserv-id` values in `DNR_INBOUND_TRUSTED_AUTH_SERVERS`; until then, messages remain in
  **Mailroom** for review. The topmost `Authentication-Results` header must come from a listed
  server and report an aligned `dmarc=pass` for the visible `From` domain. Missing, forged, failing,
  or mismatched results fail closed. Set `DNR_INBOUND_REQUIRE_AUTHENTICATED_FROM=0` only as an
  explicit compatibility exception for a trusted mailbox that cannot expose provider-generated
  results. DNR intentionally does not trust a later sender-supplied `Authentication-Results` header.

#### Worker setup and retained mail

An Engagement marker is a signed routing capability, so do not expose it outside the intended
correspondence. Unsigned legacy markers intentionally require review after this upgrade. Exact
address matching remains a routing aid, not proof of sender identity, and inbound entries are always
attributed to the Email Gateway rather than the visible `From` identity. The mailbox provider should
still enforce its normal spam and SPF/DKIM/DMARC checks.

Both `Cc` and `Bcc` delivery to the configured `DNR_INBOUND_ADDRESS` work. A Bcc delivery normally omits the
gateway address from the stored message headers, which is expected; DNR routes using the remaining
participants. For example, mail from a verified DNR user to a unique Contact routes to the Contact
and its Organization, while a reply from that Contact is recognized from `From`.

Apply the tracked database migration before enabling the worker. Then create the ignored IMAP
password secret, set the inbound variables in `.env`, and start a mail-enabled Compose mode:

```sh
install -m 600 /dev/null secrets/imap_password
# Put the exact IMAP/Bridge password in secrets/imap_password without committing it.
./scripts/compose_with_provenance.sh production-mail
```

For local development, use `development-mail`. The worker discovers new messages by IMAP UID,
regardless of their read/unread flags. It saves a mailbox checkpoint identified by the server,
account, folder, and UIDVALIDITY. Each bounded batch fetches with `BODY.PEEK[]`, leaving the source
message and its flags unchanged. Durable storage and the checkpoint commit in the same database
transaction; a failed fetch or storage write is retried without skipping that message. Routing then
uses the existing retryable queue. Oversized or unparseable messages advance the checkpoint only
after an `inbound_email_quarantine` entry is stored, so they cannot starve later messages.

Content-free import receipts survive source purges and retention cleanup. The migration seeds
receipts from currently retained mail, but cannot reconstruct records purged before the upgrade.
Consequently, the **first mailbox scan**, and any later **UIDVALIDITY reset**, hold unknown existing
messages for explicit reconciliation instead of automatically importing them. Known receipts prevent
reimport; new arrivals beyond that initial snapshot enter the normal queue automatically. The
Operations page shows the last successful mailbox check/import, failures, and counts of historical
and quarantined messages awaiting review. The mailbox remains a recoverable source of record.

After starting the upgraded worker, list historical candidates from the running mail-ingest service
(append the deployment's usual Compose override files as needed):

```sh
docker compose -f docker-compose.yaml -f docker-compose.mail.yaml exec -T mail-ingest \
  php /opt/dnr/bin/reconcile_inbound_mail.php --list
```

The listing contains at most 100 pending candidates, each with sender, subject, sent time, UID and
UIDVALIDITY. Review that metadata against retained mail/Chron history. To import one selected
message, or deliberately leave it out, use exactly one of these commands with the listed values:

```sh
# Replace the example numbers with the UID and UIDVALIDITY from the listing
docker compose -f docker-compose.yaml -f docker-compose.mail.yaml exec -T mail-ingest \
  php /opt/dnr/bin/reconcile_inbound_mail.php --import=13 --uid-validity=112563446
docker compose -f docker-compose.yaml -f docker-compose.mail.yaml exec -T mail-ingest \
  php /opt/dnr/bin/reconcile_inbound_mail.php --ignore=13 --uid-validity=112563446
```

Import rechecks the message fingerprint and sends it through normal routing/authentication rules.
Ignore saves a content-free receipt so redelivery stays ignored. Re-run the listing after decisions
to see any remaining candidates; there is intentionally no bulk-import command. Both reconciliation
and the worker acquire the same mailbox lock. Neither changes IMAP read flags, moves mail, or sends
email. Apply the migration and refreshed database grants before starting the upgraded worker.

An administrator with a recent elevated session can purge an individual retained mail entry from
its **Mailroom** detail view. Purging removes the DNR mail card and its retained source content,
but preserves every associated Contact, Organization, and Engagement Chron Log entry; only the
source-email link on those Chron entries is cleared. The original message in the IMAP mailbox is not
deleted or moved.

The permanent receipt retains only the message fingerprint and import/purge/ignore timestamps;
it cannot reconstruct deleted message content. Restoring a database backup also restores its
mailbox checkpoints and receipts. A mailbox reset after restoration uses the same reconciliation
process described above.

Proton Mail accounts require [Proton Mail Bridge](https://proton.me/support/imap-smtp-and-pop3-setup)
and a paid Proton plan. Configure DNR with the IMAP hostname, port, username, and generated password
shown by Bridge—not the Proton account password. Bridge uses a local, self-signed IMAP endpoint and
is designed for clients on the same computer. Set `DNR_IMAP_VERIFY_PEER=0` only for that local or
tightly isolated Bridge connection; keep certificate verification enabled for any remote IMAP
server. Because a Docker container may not be able to reach a Bridge listener bound only to the
host's loopback interface, confirm network reachability from the `mail-ingest` service before using
the production mail mode. If Bridge cannot be made reachable without exposing it, run the worker
beside Bridge or use a dedicated standards-compliant IMAP mailbox rather than publishing Bridge to
an untrusted network. Proton documents the local-only design in its
[Bridge overview](https://proton.me/support/why-you-need-bridge) and
[Bridge CLI guide](https://proton.me/support/bridge-cli-guide).

#### Proton sender authentication: incident, fix, and verification

**Issue identified on September 6, 2026 (application 1.11.23).** An incoming message had a valid
signed Engagement marker and uniquely matched an active user's verified email address, but Routing
details reported: “The visible sender does not have a trusted aligned DMARC pass from the mailbox
provider.” The message had arrived successfully; the missing evidence prevented automatic Chron
filing. That warning did not establish that the sender had failed DMARC or was spoofed.

Two independent conditions explained the behavior. Production's `DNR_INBOUND_TRUSTED_AUTH_SERVERS`
was empty, so no ordinary `Authentication-Results` header could satisfy the original authentication
gate. In addition, the inspected message was internal, end-to-end encrypted Proton mail. Its retained
headers included `X-Pm-Origin: internal` and `X-Pm-Content-Encryption: end-to-end`, but no
`Authentication-Results` header. Adding a trusted server name alone could not fix this internal-mail
case. The 22-character signature in `[MOED#123.<signed-token>]` authenticates the routing capability;
it does not authenticate the person named in `From`.

**Implementation.** The Proton sidecar retains the checksum-pinned official 3.25.0 package and uses
a narrowly adapted backend built from the separately checksum-pinned 3.25.0 source archive. The
adapter lives in `docker/proton-bridge-auth/`; its installation script inserts one call at the end of
upstream `getMessageHeader()`. The backend reports `3.25.0+dnr.1`. Only the authenticated
Proton API's `MessageMetadata.Flags` and `Sender` can establish sender verification.

- A received message marked both **Internal** and **E2E** gets an `internal` assertion.
- Other received messages marked **DMARCPass** get a `dmarc` assertion.
- For eligible external mail, the Bridge also checks the leading Proton
  authentication results in the API headers before the MIME merge. Explicit
  SPF pass and DMARC none for the sender domain can produce a signed
  `spf-review` hint. This hint never grants sender verification or automatic
  linking. The app requires the updated Bridge for new suggestions.
- Imported mail, messages with **DMARCFail**, and messages flagged as spam or phishing get an
  `unverified` assertion, even if other flags claim success. Drafts and sent-only items also remain
  unverified. SPF failure alone does not override a DMARC pass, because DKIM can satisfy DMARC.

Release qualification also found fixable high-severity vulnerabilities in the upstream source's
older Go dependency graph. The checked-in `dependencies.patch` pins `golang.org/x/crypto` 0.55.0,
`golang.org/x/net` 0.57.0, `golang.org/x/text` 0.41.0, and gRPC 1.83.1, plus their required transitive
updates and verified Go checksums. It is applied strictly to the pinned source; the image does not
resolve floating `latest` versions. Message, IMAP-service, and synchronization-service tests run
against that patched graph before the backend is built. Release scans remain mandatory.

With the Compose-provided key setting present, the adapter replaces every existing
`X-Dnr-Sender-Authentication` field with its own result. Even
when authentication or the key is unavailable, it installs a failure value so the upstream decrypted
MIME-header merge cannot reintroduce a forged assertion. The result is bound to the normalized
sender address and RFC Message-ID and authenticated with a full HMAC-SHA256. A versioned,
domain-separated key is derived from the existing inbound routing key; event-tag signatures cannot
be reused as authentication assertions. No private key or message content is exposed in the header.

`src/app/Security/InboundBridgeAuthentication.php` verifies that assertion, its signature, sender,
and Message-ID. Duplicate, malformed, modified, or mismatched assertions fail closed. A failed
Bridge assertion never falls back to ordinary DMARC headers. The existing topmost-header,
exact-trusted-server, aligned-DMARC policy remains available for generic IMAP providers and retained
messages without a Bridge assertion. Raw `X-Pm-Origin` and encryption headers alone never authorize
processing. Successful Routing details now identify **Verified by Proton (internal message)** or
**DMARC verified by Proton**; missing evidence and configuration failures have distinct explanations.

This fixes both Proton cases without turning off `DNR_INBOUND_REQUIRE_AUTHENTICATED_FROM`: the
Proton API assertion supplies authenticated evidence directly, so an empty generic trusted-server
list does not block verified Bridge mail. A recognized active sender and a valid, unambiguous signed
marker for an active Engagement are still required. Existing participant routing, Email Gateway
attribution, duplicate-delivery protection, and manual approval remain in force.

**Rollout requirements.** This change includes the Bridge image, Compose secret mount, and PHP
application. Deploy all of them through the normal release workflow; updating PHP alone cannot
create authentication evidence that an older Bridge never supplied. There is no database migration.
Before the first rollout, run `scripts/prepare_linux_secrets.sh` on the Linux host (with
`DNR_INBOUND_ROUTING_KEY_FILE` set explicitly if a nondefault host path is used). It grants UID 10001
read access to only the inbound routing key, while retaining the existing root/www-data ACLs.
`docker-compose.proton-bridge.yaml` mounts that key read-only into Bridge. The entrypoint refuses
to start if the configured key cannot be read or is not a base64-encoded 32-byte key. Bridge does not
receive database or outbound SMTP credentials. Keep the existing key; do not generate a replacement
as part of this fix. Rotation invalidates previously issued event tags and retained Bridge assertions.

Keep Bridge's automatic updates disabled as described in its setup instructions, so an upstream
binary cannot silently replace the adapter. Upgrading Bridge requires updating both pinned source
and package, reviewing the metadata flags and header-merge behavior, and rerunning adapter tests.
Generic IMAP installations continue to configure their real provider's exact `authserv-id` values;
do not guess a server name or disable authentication to suppress a warning.

**Validation and operational check.** The Bridge image build runs the upstream message package
tests plus `dnr_auth_test.go`. Adapter cases cover internal and external DMARC passes, unverified
external mail, imports, drafts, missing encryption, spam, phishing, contradictory pass/fail flags,
forged duplicate headers, and unavailable keys. PHP's `inbound_bridge_authentication_test.php`
checks the same fixed cross-language HMAC fixture and rejects changed senders, Message-IDs,
signatures, versions, duplicates, body-only assertions, and fallback attempts. The disposable
`inbound_email_integration_test.php` suite exercises parsing, storage, automatic processing, actual
Engagement Chron writes, and deduplication with an empty trusted-server list. It also verifies that
unknown senders, altered tags, and invalid assertions remain in review. These tests use synthetic
mail and do not send messages or modify the production mailbox.

Local implementation validation passed `composer check`, the disposable inbound integration suite,
production Compose configuration validation, and the Linux/amd64 Bridge image build (including the
upstream and adapter tests). A network-disabled container reported **Proton Mail Bridge
3.25.0+dnr.1**; a separate startup check correctly refused an unreadable authentication key. The
disposable database was removed after testing. These results do not constitute a production rollout.

After deployment, check new internal Proton mail and new external DMARC-passing mail from known
senders carrying a valid event tag. Confirm the authentication method in Routing details, a final
**Processed** status, and exactly one matching Engagement Chron entry. This live delivery check is
separate from local automated tests and is not implied by a successful image build. Existing retained
messages and Bridge-cached messages may lack the new assertion: the update does not invent evidence,
reset mailbox state, refetch old mail, or automatically retry the review queue. Review those messages
manually. Already processed messages remain terminal and are not filed again.

Primary implementation references: Proton's pinned
[message metadata flags](https://github.com/ProtonMail/go-proton-api/blob/6bf7f5a61eb8/message_types.go),
[Bridge header construction](https://github.com/ProtonMail/proton-bridge/blob/v3.25.0/pkg/message/build.go),
and [sender verification explanation](https://proton.me/support/digital-signature).

#### Follow-up: automatic Chron filing permissions

After deploying 1.11.24, a new Proton test message passed sender authentication and its signed
Engagement route, but automatic filing failed with `UPDATE command denied` on
`contact_chron_entries`. **Retry Routing** then succeeded because that action uses the web
application's database account. The background worker uses `dnrmailingest`, which intentionally
has only `SELECT` and `INSERT` access to Contact, Organization, Engagement, and Inquiry Chron.

The filing queries used `ON DUPLICATE KEY UPDATE id = id` to avoid duplicate Chron entries.
MySQL requires `UPDATE` permission for that clause when preparing the statement, including a
first delivery and even when the Contact target list is empty. The error therefore occurred before
the intended Engagement entry could be inserted. The transaction rolled back, retaining the source
message for retry. This was a filing-permission defect after successful authentication.

Filing now uses `INSERT ... SELECT ... WHERE NOT EXISTS` for all four Chron tables. The existing
`FOR UPDATE` lock on the inbound source row serializes filing attempts for that message throughout
the transaction. Existing entries are skipped without changing their text, attribution, or timestamps;
the unique source/target indexes remain in place, and other database errors still abort the transaction.
This requires no additional worker grants or schema migration. Processed messages remain terminal.

`tests/inbound_worker_filing_integration_test.php` reproduces the old permission denial and verifies
the fix through a real `dnrmailingest` connection in a disposable database. It confirms that Chron
updates remain forbidden, tests an Engagement-only message with no Contact match, covers all four
Chron destinations, preserves pre-existing entries, and checks duplicate delivery and completed-message
protection. Fixture setup and cleanup use the web account; filing always uses the restricted worker.
Both ordinary integration CI and exact-release-image qualification run this regression. Previously,
filing integration used the web account, while worker-privilege tests only checked account-column
access, which allowed the mismatch to escape testing.

### Mattermost plugin

The installable server plugin under `mattermost-plugin/` exposes private daily
summaries, engagement search/cards, editor/admin channel bindings, and
role-checked follow-up buttons while keeping MOED authoritative. It uses
single-use account-link codes and a deployment secret; it never connects to the
database directly. Linking requires a direct sign-in to that MOED Account. Existing links
issued to SuperAdmins who switched in from the primary Account are unavailable.
Build it with `make -C mattermost-plugin dist` and follow
the complete deployment, installation, verification, and rotation guide in
[`docs/mattermost-plugin.md`](docs/mattermost-plugin.md). End-user behavior is
documented in the in-app **User Manual → Mattermost** chapter.

## Configuration reference

### PHP runtime requirements

For installations outside Docker, Composer validates the PHP runtime used by
the application. Install the cURL, Fileinfo, GD, mbstring, mysqli, OpenSSL, and
Sodium extensions before running `composer install`.

### Deployment configuration profiles

Non-secret deployment identity and business defaults live in a validated YAML profile. Compose
mounts `DNR_CONFIG_FILE_HOST` read-only and exposes it inside PHP as `DNR_CONFIG_FILE`. The tracked
MOED profile is [`deployments/moed/application.yaml`](deployments/moed/application.yaml); copy
[`deployments/example/application.yaml`](deployments/example/application.yaml) when preparing an
independent deployment. Do not put passwords, encryption keys, SMTP tokens, or other secrets in
these files.

The profile controls:

- display, native, mail, calendar, and authenticator names plus light/dark logo assets;
- default speaker, country, telephone country code, and business timezone;
- emitted and accepted inbound-email marker prefixes, allowing old replies to remain routable after
  a deployment rename;
- tile provider URL/attribution and bounded dashboard, task, map, calendar, and PDF windows;
- an explicit initial standard-task seed list.

Logo paths are relative to the public application directory and must name files included under
`src/assets/` before the image is built.

Configuration precedence is built-in safe defaults, then deployment YAML, then a small set of
documented environment overrides. Unknown YAML keys and invalid types, URLs, asset paths, marker
prefixes, ranges, and timezones fail application startup. Validate a profile without connecting to
the database:

```sh
DNR_CONFIG_FILE=deployments/example/application.yaml php scripts/check_config.php
```

Standard tasks are database-managed after import. Migrations never re-read YAML, and normal
container startup never reconciles administrator edits. After migrations, explicitly insert missing
profile tasks and apply only required-task policy with:

```sh
docker compose exec web php /opt/dnr/bin/seed_standard_tasks.php
```

Existing titles, notes, priorities, schedules, and sort order are not overwritten. Tasks absent from
the profile are not deleted or archived. Historical product-default tasks came from immutable
migrations, so a new deployment should archive any unwanted baseline definitions in **Standard
event tasks** after running its profile seed.

### Environment variables

Configure these values as needed:

#### Deployment identity and workflow defaults

- `DNR_CONFIG_FILE_HOST`: host path to the selected non-secret deployment YAML; defaults to the tracked MOED profile for backward compatibility.
- `DNR_BRAND_DISPLAY_NAME`, `DNR_TOTP_ISSUER`, `DNR_CALENDAR_NAME`, `DNR_INBOUND_MARKER_PREFIX`, and `DNR_INBOUND_ACCEPTED_MARKER_PREFIXES`: optional highest-precedence identity overrides. The accepted marker value is a comma-separated list and must include the emitted prefix.
- `DNR_DEFAULT_SPEAKER`: optional name used to preselect a matching saved speaker record for new presentations; otherwise the first-created speaker is selected. The legacy `DEFAULT_SPEAKER` name remains accepted during migration.
- `DNR_DEFAULT_COUNTRY`, `DNR_DEFAULT_PHONE_COUNTRY_CODE`, and `DNR_TIMEZONE`: optional overrides for the corresponding profile defaults. Invalid values fail startup.
- `DNR_DASHBOARD_UPCOMING_DAYS`, `DNR_TASK_UPCOMING_DAYS`, `DNR_CALENDAR_PAST_DAYS`, `DNR_CALENDAR_FUTURE_DAYS`, `DNR_PDF_MAX_CHRON_ENTRIES`, and `DNR_PDF_MAX_TASKS`: optional overrides for validated workflow windows and PDF export limits normally read from YAML.

#### Networking, HTTPS, and sessions

See [security rollout and verification](docs/security-hardening.md) before upgrading existing installations. It covers the two new storage credentials, production scanner capacity, session limits, passkeys and recovery drills.

- `PORT`: published HTTP port; defaults to `8080`.
- `DNR_BIND_ADDRESS`: address on which Docker publishes the HTTP port; defaults to `127.0.0.1`.
- `DNR_DEV_BIND_ADDRESS` and `DNR_DEV_ALLOW_REMOTE_HTTP`: separate development-mode publish controls. Development ignores `DNR_BIND_ADDRESS`, binds to `127.0.0.1` by default, and refuses a non-loopback address unless the plaintext remote-access opt-in is exactly `1`.
- `DNR_PUBLIC_BASE_URL`: externally visible HTTPS origin used to construct calendar, invitation, verification, recovery, and task-digest links.
- `DNR_REQUIRE_HTTPS`: rejects non-HTTPS requests in production; defaults to `1`. The development Compose override sets it to `0` for loopback-only HTTP.
- `DNR_SESSION_IDLE_SECONDS` defaults to 108000 (30 hours). Each request using the session, including a background poll, restarts the idle timer. `DNR_SESSION_ABSOLUTE_SECONDS` defaults to 0 (no fixed deadline). `DNR_SESSION_ROTATION_SECONDS` defaults to 900 (15 minutes).
- `DNR_TRUSTED_PROXY_IPS`: comma-separated reverse-proxy IP addresses or CIDR networks whose `X-Forwarded-For` hops DNR may trust; defaults to Docker Desktop's published-port proxy at `192.168.65.1`. DNR walks the forwarding chain from the nearest hop outward, skips only configured proxies, and uses the first untrusted address so a client-controlled leftmost value cannot override audit or throttling attribution. Other deployments can set an explicit proxy address or use `docker-gateway` to resolve the container's default route dynamically. If the published port is reachable beyond the reverse proxy, restrict it with a firewall and ensure the proxy replaces client-supplied forwarding headers, including `X-Forwarded-Proto`.
- `DNR_BACKEND_SUBNET` and `DNR_INGRESS_PROXY_IP`: private backend network and fixed address of the localhost ingress proxy. The defaults are `172.30.255.0/24` and `172.30.255.254`. Override both together if that subnet conflicts with another Docker network. Only the fixed proxy address is added to the application's trusted proxy list; the web container remains on the internal backend without an outbound route.
- `DNR_TRUSTED_CLOUDFLARE_PROXY_IPS`: comma-separated IP addresses or CIDR networks used by the trusted Cloudflare tunnel hop in `X-Forwarded-For`; defaults to this deployment's `172.18.0.0/24` private proxy network so container address changes do not break client-IP detection. On that route DNR records Cloudflare's `CF-Connecting-IP` value instead of the tunnel container address.

#### Database and protected secrets

MessageMonkey looks up public interaction IPs locally with [DB-IP City Lite](https://db-ip.com/db/download/ip-to-city-lite).
The shared web and mail-dispatch image contains a monthly snapshot, pinned by SHA-256 in the Dockerfile. To refresh it for a release,
update the edition and compressed-file hash in the Dockerfile and the edition in `docker/dbip-city-NOTICE`.
A newer verified DB-IP file can also be placed at `geoip/dbip-city-lite.mmdb` in the web service’s
read-only `/run/dnr/deployment` mount. Mount that same directory read-only at `/run/dnr/deployment/geoip`
on the mail worker. Publish the file by atomic rename so both services see a complete edition.
The optional `docker-compose.geoip.yaml` overlay accepts an operator-supplied MMDB via `DNR_GEOIP_DATABASE_FILE` for the web service.
If using that override, give mail-dispatch the same read-only file and `DNR_GEOIP_DATABASE` container path.
Interaction Locations analytics counts recorded countries. Member profiles and Daily Audience Summary emails
can also show a labeled current estimate from the saved IP alongside an incomplete recorded location.

- `DNR_MYSQL_ROOT_PASSWORD_FILE`, `DNR_MYSQL_APP_PASSWORD_FILE`, `DNR_MYSQL_BACKUP_PASSWORD_FILE`, `DNR_MYSQL_MAINTENANCE_PASSWORD_FILE`, `DNR_MYSQL_GEOCODER_PASSWORD_FILE`, `DNR_MYSQL_MAIL_INGEST_PASSWORD_FILE`, and `DNR_MYSQL_MAIL_DISPATCH_PASSWORD_FILE`: host paths to independent secret files. The isolated `backup` service uses the read-only full-schema backup identity after independently checking the administrator’s current role, password, and fresh 2FA or recovery code; the everyday `web` service has no backup credential; ordinary web requests, geocoding, inbound parsing, outbound delivery, migration, and destructive maintenance retain separate identities with only their required privileges.
- `DNR_BACKUP_PASSWORD_FILE`: host path to the temporary file containing the exact password of the backup being restored. It is mounted only in the maintenance profile and should be emptied or removed immediately after the restore is verified.
- `DNR_2FA_KEY_FILE`: host path to the Docker secret containing the base64-encoded 2FA encryption key; defaults to `./secrets/dnr_2fa_encryption_key`.
- `DNR_DATABASE_BACKUP_MAX_BYTES`: optional maximum uncompressed serialized backup size. The default `0` uses available disk capacity; an explicit limit must be at least 1 MiB. Export and restore share this setting. Remove an old explicit `2147483648` value or set it to `0` when adopting background exports, unless a 2 GiB policy limit is intentional.
- `DNR_DATABASE_BACKUP_FREE_RESERVE_BYTES`: free disk space that export/restore must preserve; defaults to 1 GiB. The exporter checks before starting and during writes. Keep enough host storage for retained archives and concurrent account activity. Do not rely on compression estimates to guarantee capacity.
- The isolated `backup` service runs a worker and internal API. It streams compressed encrypted archives to its private `backup_jobs` volume with a 1.5 GiB container memory limit and 64 MiB `/tmp`; it never stages a plaintext export. A job is limited to six hours, independent of browser timeouts. Completed downloads expire after 24 hours. Retention cleanup runs in the worker and defers deletion while a download is active. Back up valuable archives elsewhere before expiry; this staging volume is not disaster-recovery storage.
- The CLI-only `maintenance` service stages decrypted input in `backup_restore_work`, outside the web/exporter mounts, with a 1 GiB memory limit and 64 MiB `/tmp`. Provision disk for the uncompressed archive plus restored uploaded files. Use host disk encryption. Normal completion/failure removes plaintext; an interrupted restore is cleaned on the next CLI restore after acquiring the database lock. Operators should remove leftover `dnr-decrypted-backup-*` files from this private volume after an abandoned restore, with all maintenance processes stopped.

- `DB_HOST`, `MYSQL_DATABASE`, `MYSQL_USER`, and `MYSQL_PASSWORD_FILE`: runtime database connection settings for non-Compose deployments. `MYSQL_BACKUP_USER` and `MYSQL_BACKUP_PASSWORD_FILE` configure the isolated exporter’s read-only connection. Keep them out of the everyday web process. Non-Compose web deployments must set `DNR_BACKUP_SERVICE_URL` to their private exporter endpoint; do not publish that service on the Internet. Compose uses the fixed `dnr` database with restricted `dnruser` and `dnrbackup` accounts.

#### Outbound mail

- `DNR_MAIL_TRANSPORT`: `smtp` enables account and task-digest email delivery; the secure default is `disabled`. `log` acknowledges messages without logging their bearer links and is intended only for automated tests.
- `DNR_MAIL_FROM`: validated sender address for outbound email. The sender display name comes from `brand.mail_name`; `DNR_MAIL_FROM_NAME` remains an optional highest-precedence override.
- `DNR_SMTP_HOST`, `DNR_SMTP_PORT`, and `DNR_SMTP_ENCRYPTION`: SMTP relay connection. Encryption accepts `starttls` (the default), implicit `tls`, or `none` for a trusted internal relay.
- `DNR_SMTP_FINAL_ACK_TIMEOUT_SECONDS`: final DATA acknowledgement deadline, default `600` seconds (accepted range 1–900). External relays should receive at least ten minutes. Active queue claims and worker health are renewed during this bounded wait; missing acknowledgements remain uncertain and are never automatically resent. See [queue operations](docs/queue-operations.md) for diagnostics and administrator reconciliation.
- `DNR_SMTP_USERNAME` and `DNR_SMTP_PASSWORD_SECRET_FILE`: optional SMTP authentication and the host path mounted by the SMTP overlay. The dedicated `mail-dispatch` service receives it as `DNR_SMTP_PASSWORD_FILE`; the web service remains backend-only and cannot reach the relay.
- `DNR_SMTP_CA_SECRET_FILE` and `DNR_SMTP_PEER_NAME`: optional pinned SMTP trust anchor and expected certificate name. The certificate is mounted as `DNR_SMTP_CA_FILE` only by an `*-smtp-ca` mode; peer and chain verification remain enabled.
- `DNR_EMAIL_OUTBOX_BATCH_SIZE` and `DNR_EMAIL_OUTBOX_IDLE_SECONDS`: bounded outbound messages per worker cycle and idle polling interval. Defaults are 20 messages and 15 seconds.
- `DNR_NOTIFICATION_OUTBOX_BATCH_SIZE`: bounded task-digest messages claimed per worker cycle; defaults to 20.
- `DNR_ENGAGEMENT_EMAIL_OUTBOX_BATCH_SIZE`: bounded Engagement-recipient deliveries claimed per worker cycle; defaults to 20.
- `DNR_NOTIFICATION_SCHEDULE_INTERVAL_SECONDS`: interval between checks for newly due task digests; defaults to 300 seconds.

#### Inbound mail

- `DNR_INBOUND_ADDRESS`: required dedicated mailbox address copied on messages when a mail-ingest Compose mode is enabled.
- `DNR_INBOUND_ROUTING_KEY_FILE`: host path to the independent base64-encoded 32-byte key used to sign Engagement reply-routing markers and derive a separate HMAC key for the bundled Bridge's sender-authentication assertions. Generate it with `scripts/ensure_inbound_routing_key.sh`, back it up securely, and do not rotate it while issued reply markers or retained assertions are still in use.
- `DNR_INBOUND_MAX_BYTES`, `DNR_INBOUND_BATCH_SIZE`, and `DNR_INBOUND_IDLE_SECONDS`: maximum raw message size, bounded messages per polling cycle, and idle polling interval. Defaults are 10 MiB, 20 messages, and 30 seconds.
- `DNR_INBOUND_REQUIRE_AUTHENTICATED_FROM` and `DNR_INBOUND_TRUSTED_AUTH_SERVERS`: fail-closed automatic-routing gate. It defaults on. The bundled Bridge supplies signed assertions from Proton's internal-mail or DMARC metadata. Other IMAP providers require a topmost `Authentication-Results` header from a listed trusted `authserv-id` with an aligned DMARC pass. An empty trusted-server list blocks that generic path but does not block valid Bridge assertions. Set the gate to `0` only as an explicit compatibility exception for a trusted mailbox that cannot expose provider authentication results. See [Proton sender authentication](#proton-sender-authentication-incident-fix-and-verification) for incident and rollout notes.
- `DNR_IMAP_HOST`, `DNR_IMAP_PORT`, and `DNR_IMAP_SECURITY`: inbound mailbox endpoint. Security accepts `starttls` (the default), implicit `tls`, or `none` only for a trusted isolated connection.
- `DNR_IMAP_USERNAME`, `DNR_IMAP_PASSWORD_FILE`, and `DNR_IMAP_MAILBOX`: mailbox credentials and selected folder. The mail Compose overlay mounts the password as a Docker secret; `DNR_IMAP_PASSWORD` is accepted only for simple non-Compose or development execution.
- `DNR_IMAP_VERIFY_PEER`: verifies the IMAP server certificate by default. Disable it only for a local Proton Bridge endpoint using Bridge's self-signed certificate.

#### Maps and geocoding

- `DNR_GEOCODER_BASE_URL` and `DNR_GEOCODER_ALLOWED_HOSTS`: public HTTPS endpoint and explicit hostname allowlist used only by the background geocoder worker.
- `DNR_GEOCODER_USER_AGENT`: identifying user agent sent to the configured geocoder. Set this to the deployment name and a contact URL or email. When omitted, DNR identifies itself with its version and repository URL.
- `DNR_GEOCODER_BATCH_SIZE`, `DNR_GEOCODER_IDLE_SECONDS`, `DNR_GEOCODER_LEASE_SECONDS`, and `DNR_GEOCODER_MAX_ATTEMPTS`: bounded worker throughput, polling, stale-job lease, and retry policy.
- `DNR_MAP_PAST_DAYS`, `DNR_MAP_FUTURE_DAYS`, and `DNR_MAP_MAX_EVENTS`: optional overrides for the bounded map window and result cap normally read from YAML.
- `DNR_MAP_TILE_URL`, `DNR_MAP_ATTRIBUTION_TEXT`, `DNR_MAP_ATTRIBUTION_URL`, and `DNR_MAP_MAXIMUM_ZOOM`: optional overrides for the validated map provider. The tile origin is also used to construct the page's Content Security Policy.

#### Mattermost and build metadata

- `DNR_MATTERMOST_TOKEN_SECRET_FILE` and `DNR_MATTERMOST_INSTANCE_ID`: host path to the shared Mattermost plugin token and stable identifier for the authorized Mattermost server. They are mounted only when a `*-mattermost` Compose mode is selected. See `docs/mattermost-plugin.md`.
- `DNR_GITHUB_REPOSITORY`, `DNR_BUILD_COMMIT`, and `DNR_BUILD_TIMESTAMP`: repository link and immutable build provenance displayed in the footer. The Compose wrapper derives the full hash and UTC commit timestamp automatically. CI builds from source archives without `.git` may export both values explicitly. Page rendering never calls GitHub or another third-party API.

### Worldwide address lookup with Geoapify

Use the optional `docker-compose.geoapify.yaml` overlay for Geoapify geocoding.
Create a project at <https://myprojects.geoapify.com>, then save its API key in
`secrets/geoapify_api_key` (excluded from Git). The overlay mounts the key only
into the egress-enabled geocoder worker; PHP pages, browser scripts, and map
payloads never receive it. The existing map renderer and tile provider remain
independently configurable. Geoapify attribution is shown with its results.

After applying current migrations, activate it in the local preview with:

```sh
docker compose -f docker-compose.yaml -f docker-compose.dev.yaml \
  -f docker-compose.geoapify.yaml up -d --no-deps web geocoder
```

The deployment wrapper automatically includes this overlay when a nonempty
key file is provisioned on the host, so subsequent s1 releases retain Geoapify.
Provision the secret separately before deployment. On Linux, keep the file
owner-only and grant the container worker (UID 33) read access with a file ACL,
as for the other worker secrets. Set `DNR_GEOCODER_PROVIDER=nominatim` when
invoking the wrapper to explicitly opt out, or `geoapify` to require the key.
`DNR_GEOAPIFY_API_KEY_FILE` can override the host secret path. Never commit the
key, place it in a tile URL, or paste it into a command argument. Configure key
restrictions for the worker's outgoing IP if desired; browser referrer-only
restrictions do not work for background requests.

Lookups retain provider, confidence, match type, and matched-address metadata.
Automatic Geoapify pins require a building or amenity result with at least 0.85
provider confidence, matching the requested house number and explicit country
code when present. Confidence is a provider score, not a guarantee of accuracy.
Broad or uncertain results remain unresolved instead of placing a city-center
pin. Searches preserve street directions and the stored address. US lookups
can expand a street suffix of `Fwy` to `Freeway` while keeping the venue name.
Other fallbacks remove a venue prefix or normalize US highway wording. Provider
errors are retried by the worker and never cached as address misses.

**Show missing addresses** filters for records needing address details;
**Retry lookup** explicitly requeues a missed or failed lookup without resetting
active jobs or their backoff. Empty results show guidance and a return action.
Editors can also use **Set map pin** to click, drag, or enter coordinates and
explicitly confirm the venue. Confirmed pins are stored per engagement, take
priority over worker results, and apply only while the address hash still
matches. **Use automatic lookup** removes the override. Both actions require
CSRF and editing access, reject stale addresses, and record an audit event.

## Security and operations

### Two-factor authentication

Recovery-email changes are separate from ordinary profile edits. They require the current password and a fresh authenticator code when enabled. The old verified address remains active until the new address is verified, an old-address notice is queued, and successful promotion revokes existing sessions.

- TOTP authenticator codes use a 30-second time step and tolerate one neighboring time step for clock drift.
- A successful code cannot be reused.
- Five failed password or second-factor attempts temporarily lock that factor for 15 minutes.
- Recovery codes are single-use. DNR stores only a keyed HMAC lookup value, never the code itself.
- Every account type (Administrator, Editor, and Reviewer) must use 2FA. Accounts without it are guided through authenticator setup after their next successful password login or invitation acceptance, before accessing application data. Existing password-only sessions must sign in again. Users cannot disable 2FA; an administrator can reset another user’s factor, requiring enrollment at the next login.
- SuperAdmins can change accounts under **Administration → Switch Account** in the MOED sidebar. To open **Preview Access**, hold Control and click **Administration**, or focus it and press Control + Enter. Choose Administrator, Editor, or Reviewer and select **Apply**. Changes during a preview affect live data under the SuperAdmin's identity. The preview banner shows the active role. Choose **Return to SuperAdmin** to end the preview. **Switch Account** also ends the preview. **Network**, **AI Coach Requests**, and **Guidance Improvements** require SuperAdmin access.
- An administrator can reset another user's 2FA from **Manage Users**. Resetting or replacing a factor invalidates that user's other sessions.
- An administrator can set a temporary password for another user from **Manage Users**. The control appears only during a five-minute sensitive-action window opened with the administrator's password plus a fresh authenticator or recovery code. The route rechecks that elevation, invalidates the target user's sessions, and forces the target to choose a private password after login.
- Users can change their own password from **Account Security**; doing so invalidates their other sessions.

### Password recovery

- The login page links to a self-service password recovery flow.
- Recovery links are sent only to the unique verified email address of an active account. Responses do not reveal whether an address belongs to an account.
- Recovery links are random, single-use bearer tokens. Only their SHA-256 digests are stored, and they expire after one hour.
- A successful recovery requires a new password of at least 12 characters, invalidates every existing session, records a security audit event, and returns the user to sign-in so normal 2FA requirements still apply.
- Account passwords must contain at least 12 characters and no more than 72 UTF-8 bytes; the upper bound prevents bcrypt from silently ignoring part of a password.
- Accounts without a verified email address require another administrator to set a temporary password from **Manage Users**, or a server administrator to run `docker compose exec web dnr-set-password USERNAME`.

### User lifecycle and invitations

- Administrators can edit any user's first and last name, phone number, profile picture, account access, and daily digest settings from **Manage Users → Edit**. Saves require a recent administrator unlock and record the acting administrator in the audit log. Recovery email changes use the user's verification flow in **My Profile**.
- Freshly invited accounts cannot authenticate. The seven-day invitation link lets the recipient choose a private password, verifies the invited email address, and activates the account.
- A self-service email change retains the current verified address while a new 24-hour verification link is pending. Successful verification promotes the new address and revokes existing sessions. Only verified addresses can receive password-recovery links.
- Deactivation retains the user and every audit reference while incrementing the authentication version, revoking all calendar subscriptions, invalidating outstanding email links, removing task assignments, and making any session-held administrator elevation unusable.
- Reactivation restores sign-in access only. Revoked calendar links and prior task assignments are intentionally not restored.

### Database encryption at rest

The Compose database image loads MySQL’s `component_keyring_file` before InnoDB starts. Application tables (including full-text indexes), the `mysql` system tablespace, new redo/undo log pages, and new binary/relay logs use native encryption. The migrator encrypts existing application tables, sets the schema encryption default, and blocks startup if verification fails. New tables inherit encryption; the everyday application account cannot disable it. Temporary query tables/files use memory-backed `/tmp`.

The persistent `db_keyring` volume is separate from `db_data`, readable only by MySQL, and never mounted in application containers. Preserve it across container recreation and back up its contents separately with encryption and restricted access. Never delete, replace, or regenerate a keyring for an existing encrypted database. Physical recovery needs the original keys; verified logical backups can be restored into a fresh encrypted database with a new keyring. The existing deployment backup performs a logical restore check using the database image, including its keyring initialization.

Before the first conversion, create and restore-verify a fresh encrypted backup, pause all application writers (including `backup`), and allow time and disk space for table rebuilds. Start the new database image, run the migrator, then verify encryption and restart the application. Existing redo/undo log pages are not retroactively encrypted; they remain in their earlier format until MySQL recycles them. Retained binary logs created **before** encryption remain plaintext until retired; inspect `SHOW BINARY LOGS` and securely archive them before purging, preserving any replication or recovery dependencies. Never downgrade MySQL or delete its volume as an upgrade rollback.

This protects database files taken without their keys. It does not prevent a running application, an authorized database connection, or an attacker with host/root access and the local keyring from reading data. It also does not encrypt the entire host filesystem or database network traffic. Protect physical snapshots together with separately controlled keys; stronger protection from host compromise requires an external key-management system or encrypted storage with independent key custody.

### Health and operations

- `/health.php` is a dependency-free liveness response.
- `/ready.php` verifies database connectivity and every migration filename/checksum before reporting ready.
- Application errors are logged as structured JSON with a request ID. Public error responses omit database and exception details and include the request ID for correlation.
- Administrators can inspect [queue outcomes](docs/queue-operations.md) in Operations. [Gatus monitoring](docs/gatus-monitoring.md) covers deployed workers, host services, and scheduled-job freshness.

Every DNR Compose service opts out of host-wide Watchtower polling. Production images are built and qualified by CI on the final merged commit, then promoted by digest through the [guarded deployment workflow](docs/release-workflow.md).
The opt-out prevents Watchtower from treating Compose's local `project-service:latest` image names
as Docker Hub repositories or trying to update dependencies outside the reviewed deployment path.

<a id="usage"></a>

### Persistent uploaded files

Uploaded speaker-note PDFs and user, contact, and speaker portraits (including thumbnails) live
in the Docker `uploaded_files` volume at `/var/lib/dnr/files`, outside the web document root.
`stored_files` contains each immutable storage key, filename, content type, byte size, and SHA-256
checksum; the owning database row holds the key. Downloads retain the existing authentication,
public-note link rules, cache headers, and PDF byte-range support. Small generated QR assets
remain in the database and are included in the database portion of the backup.

The `web` and `maintenance` services have read/write access; the isolated `backup` service mounts
the volume read-only. Non-Compose installations must set `DNR_FILE_STORAGE_PATH` to an absolute,
private persistent directory owned by the PHP user and share it with the exporter and restore
process. Use encrypted host/volume storage for encryption at rest: these files are outside
MySQL's encrypted tablespaces. Never put this directory under a public document root or in the
container's temporary filesystem, and do not remove the volume with `docker compose down -v`.

On an upgrade, take a verified backup and stop application writers before running migrations.
The SQL migration adds file metadata and nullable storage keys without deleting existing bytes.
The `file-migrator` service then copies each legacy BLOB, verifies its checksum, and commits the
storage key and removal of the BLOB together, one row at a time. It runs before web/backup startup
and can be safely rerun after a failure:

```sh
docker compose run --rm migrator
docker compose run --rm --no-deps file-migrator
```

A failed conversion blocks startup; correct the storage/space problem and rerun it. Legacy BLOB
columns remain nullable for this resumable transition; ordinary uploads now write only file
keys and metadata to the database. File contents are immutable, and replacements/removals detach
the previous key. Old registered files are retained and included in backups; automatic file
pruning is deliberately disabled so a concurrent snapshot or rollback cannot lose its files.
Unregistered files left by interrupted transactions are not included in admin backups. Do not
manually prune the volume while backups, restores, or writers are running.

### Encrypted database backups

Administrators can open **Database** in the primary navigation to download a DNR database backup.
Export requires the administrator's password, a fresh authenticator or recovery code, and a new
backup password. That password is required to restore the file and is never stored by DNR. The
complete `.dnrbackup` archive is encrypted with a key derived by Argon2id using libsodium's
moderate resource profile and authenticated with XChaCha20-Poly1305 secretstream. New backup
passwords must contain at least 16 characters. The versioned reader retains support for older
`DNRBACKUP-ENC-1` and `DNRBACKUP-ENC-2` archives. New exports use `DNRBACKUP-ENC-3`:
each 64 KiB data chunk is gzip-compressed before encryption, with the format identifier
authenticated alongside each encrypted frame. Compression and restore use bounded memory;
restore authenticates each frame before decompressing it and enforces both the per-chunk
and total uncompressed size limits. Native server backups already compress their SQL and
file archives before encryption and retain their existing `DNRBACKUP-ENC-2` envelope. Backups contain
every application table, including user authentication and audit data, plus all registered
persistent uploaded files. Version 3 archives stream file chunks and verify each file against its
stored size and SHA-256 checksum. Missing or damaged files cause export to fail rather than
producing an incomplete backup. The configured size limit and page estimate include the
uncompressed serialized database and files; the compressed download size depends on the contents.
Treat encrypted files as
secrets, use a strong unique backup password, and keep the password separately in a password
manager. A forgotten backup password cannot be recovered.

Backup creation runs independently of the browser. The page polls short status requests and
recovers its job when reopened in the same signed-in browser. Once ready, **Download Backup**
streams from a separate download pool with byte-range resume and retry support. The archive's
SHA-256 is shown for comparison with the saved file. A ready state confirms archive creation and
verification, not that a browser finished saving it. Signing out, losing that session, or revoking
administrator access removes access to its downloads; create a fresh backup after signing in again.

The exporter checks current role, account, password and a fresh second factor before enqueueing.
Its private queue contains only a short-lived derived key sealed with a purpose-specific key from
the application encryption key; it never stores either password or the authentication code. The
sealed key is removed when work starts and on failure. Encryption streams directly to disk, then
the worker authenticates/decompresses the result and compares its complete plaintext digest before
publishing it. A restart or six-hour timeout fails an interrupted snapshot and removes partial files;
it never continues a snapshot across database transactions. Start a new job with fresh credentials.
The normal web/download pools hold no full-schema database credential and cannot mount job storage.
There is one active backup job per account. No database schema migration is required.

When releasing this change, rebuild the application image and recreate `backup` for every active
account so the worker and private volumes exist; update the ingress/download configuration as part
of the same qualified release. A source bind mount alone does not start the worker. Monitor backup
service health, free disk space and failed job messages. Keep the existing native, restore-verified
deployment backup procedure for scheduled/off-host recovery copies. Qualify changes with
`python3 scripts/integration_environment.py backups`: it uses disposable accounts, checks authentication
and resumable HTTP delivery, and restores a synthetic archive larger than 2 GiB.

Restore verifies the original archive schema fingerprint and compares it with the target schema.
The reader recognizes historical contact notes and photo column order, the two contact index
positions and the original MySQL key names on contacts, engagements and presentations. It binds
values by the archive's column names. Column types, index contents, foreign-key targets and
actions must still match. Install the matching schema and run its migrations before restoring.
Restore replays the saved notes cache purge queue after the links, preserving pending jobs and
removing work generated solely by the restore. Leave all triggers enabled. The data replacement is
transactional and automatically rolls back on failure. Restore first validates the complete archive,
then installs and verifies its immutable files before changing database rows. Existing files are
never overwritten or deleted, so a failed restore preserves the old database and its files; it
may leave harmless unreferenced files. A successful restore invalidates all
existing sessions and requires everyone to sign in again. Restore is not exposed by HTTP: it runs
in a one-shot, non-egress maintenance container using a database credential that the web and
geocoder containers never receive. Database backups do not contain the
separate `DNR_2FA_ENCRYPTION_KEY`, so keep a secure copy of that key with the backup set. For full
disaster recovery, initialize and migrate an empty DNR deployment, restore the `.dnrbackup` from
the maintenance profile, and restore the same two-factor encryption key.

### Audit-log retention

The application keeps the audit log append-only during normal use. An administrator can open
**Users → Audit Log**, enter the number of days to keep in the **Retention** panel, and preview the
exact UTC cutoff and affected row count. Pruning then requires a recent administrator password and
fresh 2FA confirmation, the literal `PRUNE` phrase, and a final themed in-app confirmation. The web
database identity still has no direct delete permission; it can invoke only the migration-installed,
definer-secured retention procedure, which validates the retention range and performs the deletion
in 1,000-row transactions. Every committed batch writes its own audit entry atomically, so an
interrupted multi-batch run retains a complete record of the deletions that finished. One invocation
removes at most 50,000 rows so maintenance cannot create an unbounded transaction; if more expired
entries remain, the UI asks for another reviewed run.

Deployment operators can use the equivalent preview-first terminal workflow. This example keeps
the most recent 365 days:

```sh
./scripts/prune_audit_log.sh 365
```

After reviewing the preview, repeat the command with the literal confirmation word:

```sh
./scripts/prune_audit_log.sh 365 PRUNE
```

Both workflows accept retention periods from 1 through 36500 days, delete only entries strictly
older than the displayed cutoff, and add an `audit_log_pruned` event with the cutoff and deleted
count. If no entries qualify, they make no change. Take and retain any required backup before
pruning; deleted audit entries cannot be recovered from the application.

### Operational mail retention

Terminal account-email and digest outbox rows, plus processed, rejected, or failed inbound source
messages, can be previewed and pruned with a separate bounded maintenance command. Pending,
processing, retrying, human-review, and inbound records with an undelivered Mattermost reply alert
are never eligible. Removing an inbound source message preserves its Chron Log text while its
source link is cleared by the existing foreign key.

```sh
./scripts/prune_mail_history.sh 365
./scripts/prune_mail_history.sh 365 PRUNE
```

The command accepts 30 through 36500 retention days and removes at most 10,000 rows per category
per invocation. Review the preview and retain any required backup before confirming; source mail
and terminal queue history cannot be recovered from the application.

### Exact database restore runbook

The following procedure restores both database rows and persistent files for the Docker Compose deployment.
For an older archive, restore it using its matching older release first, then upgrade and run the
file migration to move its embedded BLOBs into persistent storage. Run every step from the
repository root. The example deliberately renames the selected archive to
`backups/restore.dnrbackup`, so the commands can be copied without shell globs or unresolved path
variables.

Select the target Account's Compose project, environment file, and complete enabled override
set before starting. Use that same selection for every command below; the bare `docker compose`
examples assume the selected deployment's normal Compose configuration. Do not run a member
Account restore against the primary Account's database or volumes.

The maintenance container runs as `www-data`. Its configured database secrets, backup password,
and archive must be readable by that identity. A host-owned mode-`600` file may not be readable
through a Linux bind mount; retain private ownership or ACLs that allow only the operator and
the maintenance identity. Check the identity with
`docker compose --profile maintenance run --rm --no-deps --entrypoint id maintenance`.
Resolve any permission failure before running the restore; do not make secrets world-readable.

Restore uses the private `backup_restore_work` disk volume for the complete decrypted archive.
Allow space for that uncompressed data, uploaded-file installation, and the configured free-space
reserve (1 GiB by default). A small compressed download can require substantially more disk space.
Normal success and failure remove decrypted staging; a later restore removes staging left by
an interrupted process after acquiring the account's restore lock.

MySQL also uses the database container's private `/tmp` for the transaction's binary log cache.
The default `DNR_MYSQL_TMPFS_SIZE=2g` limits memory used by this mount. Verify the effective
mount and available host and container memory before restoring a larger database. Allow for
deleting existing rows as well as inserting the snapshot. Changing the mount requires recreating
the database container with its existing data and keyring volumes during planned maintenance.

1. Use the DNR release that created the backup or a compatible maintenance patch with the
   same migrations. For archives from installations predating the baseline, use the patched
   reader that recognizes historical key names. Restore the matching
   `secrets/dnr_2fa_encryption_key`; create or restore the independent root, application,
   backup-reader, maintenance, geocoder, inbound-mail, and outbound-mail database secret files;
   create an empty mode-`600` `secrets/backup_password`; and confirm `.env` points to those nine
   secret files.
   Then build every image used by the procedure:

   ```sh
   install -d -m 700 secrets backups
   install -m 600 /dev/null secrets/backup_password
   ./scripts/compose_with_provenance.sh production build maintenance web geocoder ingress
   ```

   Do not generate a new 2FA key: without the original key, authenticator secrets in the restored
   database cannot be decrypted. If the database service and its volume already exist, start the
   database and one-shot migrator:

   ```sh
   docker compose up -d db migrator --wait
   ```

   For disaster recovery with no database volume, the same command builds the empty `dnr`
   database entirely from the baseline and forward migrations and installs the restricted service
   accounts. The restore refuses a schema mismatch before deleting or inserting data.

2. Copy the selected encrypted backup into the ignored `backups/` directory under the fixed name
   and protect it. Replace `/absolute/path/to/selected.dnrbackup` with the actual source path:

   ```sh
   install -m 600 /absolute/path/to/selected.dnrbackup backups/restore.dnrbackup
   ```

3. Put the exact backup encryption password in `secrets/backup_password` with no added newline.
   `read -s` keeps it off the screen and `printf` preserves the value exactly:

   ```sh
   umask 077
   IFS= read -r -s DNR_RESTORE_PASSWORD
   printf '%s' "$DNR_RESTORE_PASSWORD" > secrets/backup_password
   unset DNR_RESTORE_PASSWORD
   chmod 600 secrets/backup_password
   ```

   Before proceeding, verify access using the same maintenance identity as the restore:

   ```sh
   docker compose --profile maintenance run --rm -T --no-deps --entrypoint sh maintenance -ec '
     test -r /backups/restore.dnrbackup
     test -r "$DNR_BACKUP_PASSWORD_FILE"
     test -r "$MYSQL_PASSWORD_FILE"
     test -r "$MYSQL_BACKUP_PASSWORD_FILE"
     test -w "$DNR_DATABASE_BACKUP_TEMP_PATH"
   '
   ```

   A failed check means file ownership, private ACLs, configured paths, or restore-volume access
   must be corrected before continuing. This check does not print secret contents.

4. Before stopping the application, make an independent plaintext SQL safety dump of the current
   database. This file is the rollback point and contains secrets, so retain mode `600` and store it
   only on the deployment host. Keep the existing `uploaded_files` volume intact: the SQL dump
   contains storage keys, not file bytes, and is not a standalone disaster-recovery backup.
   Before any destructive volume operation, download a complete admin `.dnrbackup` as well:

   ```sh
   docker compose exec -T db sh -c 'MYSQL_PWD="$(cat "$MYSQL_ROOT_PASSWORD_FILE")" mysqldump --single-transaction --routines --triggers --no-tablespaces -uroot dnr' > backups/pre-restore-safety.sql
   chmod 600 backups/pre-restore-safety.sql
   ```

5. Stop every application pool and worker. Leave `db` running. If inbound/outbound mail or
   cache overlays are enabled, stop `mail-ingest`, `mail-dispatch` and `notes-cache` through
   that same overlay set as well:

   ```sh
   docker compose stop ingress web downloads backup audience-jobs geocoder file-monitor data-maintenance ai-coach-worker receipt-previews document-scans
   docker compose ps
   ```

   Verify that every previously enabled application pool/worker shows `Exited` and `db` shows
   `Up (healthy)` before continuing. Keep the account isolated throughout recovery.

6. Run the one-shot restore with the literal confirmation word `RESTORE`:

   ```sh
   docker compose --profile maintenance run --rm --no-deps maintenance /backups/restore.dnrbackup RESTORE
   ```

   Success prints the restored row, table, and file counts. Uploaded files are restored automatically
   into the shared `uploaded_files` volume; no separate extraction command is required. A fresh
   deployment starts with an empty volume. Retain an existing volume when restoring over a deployment.
   The command authenticates and decrypts the
   complete archive, checks its size, format, schema fingerprint, declared row counts, content hash,
   and trailing data, verifies every file size/checksum, installs the files, replaces all tables in
   one transaction, verifies every restored table count,
   records `database_restored`, rotates an account-local session generation outside the backup,
   revokes private-calendar links and outstanding sign-in handoffs, quarantines pending outbound
   mail, and pauses campaigns/flows. Outbound email stays held until operator reconciliation.
   The private `.restore-security.json` in the account's uploaded-files volume is recovery control
   state: never delete it or replace it from an older filesystem snapshot. Registered-file backups
   deliberately exclude it. A wrong password, damaged archive,
   schema mismatch, missing/corrupted file, storage write failure, insertion error, or count mismatch
   leaves the original database unchanged (or rolls its transaction back). Once a validated restore
   starts, its session revocation and mail hold remain active even if the database transaction fails.

7. If step 6 failed, do not run the remaining success steps. Because the restore transaction was
   rolled back, restart the stopped services. If you will not immediately correct the problem and
   retry, empty the password secret and remove the working copy before investigating the printed
   error:

   ```sh
   docker compose up -d --wait web downloads backup audience-jobs geocoder file-monitor data-maintenance ingress
   install -m 600 /dev/null secrets/backup_password
   rm -f backups/restore.dnrbackup
   ```

8. After a successful restore, apply any still-pending migrations, reassert table-specific runtime
   grants and the isolated maintenance grant, then restart the application services:

   ```sh
   docker compose run --rm migrator
   docker compose run --rm --no-deps file-migrator
   docker compose up -d --wait web downloads backup audience-jobs geocoder file-monitor data-maintenance ingress
   ```

   In both the failure and success paths, also restart every previously enabled mail, cache, AI,
   receipt-preview, or document worker stopped in step 5, through the same override set. Do not
   enable services that were disabled before recovery. Check their health before reopening access.

9. Wait for the health check, inspect service status, and run the schema health check directly:

   ```sh
   docker compose ps
   docker compose exec web php /opt/dnr/bin/check_schema.php
   ```

   Do not declare the restore complete until `ingress`, `web`, `backup`, `geocoder`, and `db` are running;
   `ingress`, `web`, and `db` are healthy; and the schema command exits successfully.

10. Sign in with an administrator account that exists in the restored backup. Verify at least one
    known engagement, organization, contact, and user; open **Users → Audit Log** and verify the
    `database_restored` event. Open an uploaded PDF and full-size/thumbnail portraits to verify
    persistent file recovery. Also verify 2FA decryption by completing a fresh authenticator check.
    All pre-restore browser sessions must require sign-in again. Calendar subscriptions must be
    replaced after recovery; restored URLs remain revoked. Restart only the optional workers that
    were enabled before recovery, using their original overlays. Mail workers may run while held,
    but they will not claim or deliver pending work.

    Before allowing any new outbound email, reconcile the post-snapshot provider receipts,
    unsubscribes, complaints and deleted-address suppression state using the safety dump and
    independent provider/recovery evidence. The restore cannot reconstruct missing external
    events from the old snapshot. Inspect the current hold and its generation:

    ```sh
    docker compose --profile maintenance run --rm --no-deps --entrypoint php maintenance /opt/dnr/bin/restore_security.php status
    ```

    Only after verification and reconciliation, release that exact generation (replace `GENERATION`
    with the value printed by `status`):

    ```sh
    docker compose --profile maintenance run --rm --no-deps --entrypoint php maintenance /opt/dnr/bin/restore_security.php resume GENERATION RECONCILED
    ```

    Release is serialized with database restore and records an audit event. It also quarantines
    pending mail created while held and pauses campaigns/flows again; it never implicitly resends
    a restored selection. Create fresh invitations/verification messages and reviewed deliveries
    afterward. Recreate private-calendar subscriptions after this step.

11. Empty the temporary restore password and remove the extra working copy only after verification. Keep
    the original encrypted backup and password in their approved long-term locations. Retain the SQL
    safety dump until the restored deployment has passed operational verification, then securely
    dispose of it according to the deployment's retention policy:

    ```sh
    install -m 600 /dev/null secrets/backup_password
    rm -f backups/restore.dnrbackup
    ```

If step 6 succeeded but later verification reveals incorrect data, stop every pool and worker
as in step 5, prepare a fresh recovery generation, import the safety dump, rerun migrations and privilege
configuration, and restart the services:

```sh
docker compose stop ingress web downloads backup audience-jobs geocoder file-monitor data-maintenance ai-coach-worker receipt-previews document-scans
docker compose --profile maintenance run --rm --no-deps --entrypoint php maintenance /opt/dnr/bin/restore_security.php prepare
docker compose exec -T db sh -c 'MYSQL_PWD="$(cat "$MYSQL_ROOT_PASSWORD_FILE")" mysql -uroot dnr' < backups/pre-restore-safety.sql
docker compose exec -T db sh -c 'MYSQL_PWD="$(cat "$MYSQL_ROOT_PASSWORD_FILE")" mysql -uroot dnr -e "UPDATE users SET auth_version = auth_version + 1"'
docker compose run --rm migrator
docker compose up -d --wait web downloads backup audience-jobs geocoder file-monitor data-maintenance ingress
docker compose exec web php /opt/dnr/bin/check_schema.php
```

For any direct SQL/native recovery instead of the authenticated `.dnrbackup` restore command,
run `restore_security.php prepare` through the maintenance service **before** importing SQL.
Keep its control file and account storage volume in place, then follow the same verified recovery
and `resume GENERATION RECONCILED` procedure above. The generation revokes sessions independently
of authentication-version values restored by SQL; the release revokes restored calendar/handoff
credentials and quarantines pending mail. Replacing a complete volume requires preparing the new
volume before serving the restored database.

The external recovery generation prevents sessions from either restore from becoming valid again;
the additional `auth_version` increment also invalidates restored user email tokens. Repeat steps 9 through 11 after the
rollback, using the safety-dump data for the representative-record checks. Once the approved
retention period ends, remove the plaintext rollback dump with
`rm -f backups/pre-restore-safety.sql`; filesystem-level secure erasure must follow the host's
encrypted-storage and media-disposal policy.

## Development and contributing

### Front-end assets

The application serves committed minified CSS and JavaScript while retaining readable source files in `src/assets`. After changing a source asset, rebuild the production files with:

```sh
npm ci
npm run build:assets
```

Page heads and asset cache keys are generated by `renderPageHead()` and `assetUrl()`. The asset build also emits a deterministic PHP fingerprint manifest, allowing OPcache-backed requests to avoid hashing large bundles; development falls back to direct hashing for files not yet present in the manifest. Page-specific source styles live in `src/assets/css/pages`. Browser behavior is composed by `src/assets/js/page-actions.js` for MOED and `src/assets/js/audience.js` for MessageMonkey, with feature modules in their `moed/` and `message-monkey/` subdirectories. Build entry points and bundle settings live in `scripts/frontend-assets.mjs`. Inline executable scripts and style attributes are intentionally avoided so the application can enforce a strict content security policy. The map alone permits runtime inline positioning because MapLibre GL requires it.

### Architecture and quality checks

See [MOED and MessageMonkey internals](docs/internal-architecture.md) for the module boundaries, compatibility entry points, and verification workflow.

HTTP entry points load `src/bootstrap.php`, which initializes Composer/local autoloading, structured request logging, database configuration, and shared application helpers. Reusable validation and reference data live under `src/app/Domain`; create and edit routes use the same normalizers. PHPStan checks migrated request/controller routes at level 3, the remaining HTTP surface at level 0, the legacy helper layer at level 5, and the typed domain/runtime layer at level 6 so newly extracted code can move progressively into the stricter configurations.

Telephone numbers are validated with libphonenumber metadata and stored in canonical E.164 form. National and international formatting is applied only when values are rendered or returned to an edit form.

Install dependencies and the pinned browser runtimes, then run the local quality gate before opening a pull request:

```sh
composer install
npm ci
npx playwright install chromium webkit firefox
composer validate --strict --no-check-publish
composer audit --no-interaction
npm audit --audit-level=high
npm run verify
```

`composer check` runs PHP syntax checks, PHPStan level 6 on the typed domain/runtime layer, PHPStan level 5 on the legacy helper layer, level 3 on migrated request/controller routes, level 0 on the remaining HTTP surface, and all unit/feature tests. `npm test` rebuilds every committed production asset and runs JavaScript syntax and behavior tests. GitHub Actions runs the PHP checks on PHP 8.4 and 8.5 while frontend checks, locked-dependency audits, plugin checks, and integration checks run once in parallel. Dependency audits have bounded retries so an advisory-service outage fails promptly without weakening the security threshold, and superseded runs for the same branch or pull request are cancelled. CI also validates every Compose overlay combination and starts a disposable Docker/MySQL environment through the documented automatic-migration path before exercising HTTP and database behavior. Dependabot proposes weekly Composer, npm, Docker, and pinned GitHub Actions updates.

`npm run verify` runs PHP, JavaScript, Python, Mattermost Go, desktop/mobile browser checks, disposable database/HTTP suites, and packaged browser workflows. Docker must be running. It compares generated assets with their contents before the build, so stale bundles fail even in a dirty checkout; review the rebuilt files and rerun. `python3 scripts/verify_project.py --quick` omits only the Docker checks and explicitly reports that omission. `npm run test:browser` runs the same layout/interaction gate used by frontend CI.

Database integration suites are discovered automatically from `tests/*_integration_test.php` and `tests/integration_*_test.php`. Use `python3 scripts/integration_environment.py` to create, verify, and remove their disposable environment; the runner sends destructive backup/restore coverage to an isolated maintenance container. Teardown includes stopped profile services before removing test images.

MessageMonkey imports, exports, and bulk changes run in the `audience-jobs` service for each account. They continue after the browser closes, commit bounded batches, and resume remaining rows after a restart. See [queue operations](docs/queue-operations.md) for health thresholds, failure recovery, and independent per-account alerts.

`VERSION` is the single source of release-version metadata. DNR uses SemVer
`[major].[minor].[patch]` = `x.y.z`: a major release is `(x+1).0.0`, a minor release is
`x.(y+1).0`, and a patch release is `x.y.(z+1)` (for example,
`1.10.3` becomes `1.10.4`). Update it once when preparing a release; runtime responses, fallback asset cache keys, the
footer, backups, and container images read that value automatically.

### Contributing

Database integration tests must run only against a disposable database created for that test run.
They refuse to start unless `DNR_INTEGRATION_TARGET=disposable` is set. The database-backup
integration additionally requires `DNR_DESTRUCTIVE_BACKUP_TEST=isolated-restore` because it
deletes and restores every application table. Never set either acknowledgement against a
development or production database; dispose of the isolated container and volume afterward.

Keep work from different development computers on separate remote branches. Codex-assisted
MacBook work uses `codex/macbook/<topic>` and home-computer work uses
`codex/home/<topic>`. Use the same Git author identity on both computers, and add these trailers
to every workstation-specific commit so its origin remains searchable after it is pushed:

```text
Development-Host: MacBook
Codex-Client: Desktop
```

Push each branch with an upstream (`git push -u origin <branch>`) and merge it through a pull
request. When continuing on a different computer, fetch the remote branch and create a new branch
with that computer's prefix instead of committing directly to the first computer's branch.
Application versions describe released behavior, not the computer that produced a commit; do not
bump the version for each workstation commit. Version positions follow
`[major].[minor].[patch]`: major increments `x` and resets `y` and `z`, minor increments
`y` and resets `z`, and patch increments `z`.

Contributions to the DNR project are welcome. To contribute:

- fork the repository
- create a new branch for your feature or bug fix
- commit your changes with descriptive messages
- push your branch to your forked repository
- submit a pull request to the main repository

Please ensure that your contributions adhere to the project's coding standards and include appropriate tests.

### Maintaining the user documentation

Update `src/help.php` when an application workflow changes, then refresh the
Comprehensive Guide using [the manual build instructions](docs/user-manual/README.md).
The PDF includes the current README as an appendix and an exact embedded attachment;
refresh its Markdown snapshot after changing this file. Review rendered PDF pages for
screenshot boundaries, readable examples, and isolated lines before installing the download.

## License

This project is licensed under the MIT License. See [LICENSE](LICENSE) for details.

## Storage and delivery hardening

See [Storage and delivery operations](docs/storage-and-delivery-operations.md) for isolated integration tests, retained-file cleanup, storage integrity monitoring, encrypted native backups, production disk-encryption checks, the separate download pool, and handling uncertain email delivery.

### Large presentation uploads

The engagement editor uploads PPT/PPTX and PDF files in 10 MiB requests before saving the
form, supporting PowerPoint files up to 500 MiB and PDFs up to 100 MiB without sending the whole file through
Cloudflare in one request. The progress panel shows transfer percentage and then
“Saving changes”. Transient chunk failures retry twice; selecting Save Changes
again on the same page reuses acknowledged chunks. Keep the page open until the
save completes. JavaScript is required for chunked uploads.

Staging files live outside the document root on the existing uploaded-files volume.
Upload references are scoped to the authenticated session, user, engagement, and
presentation form row. The final save validates the assembled file and records
it through the normal storage and audit flow. Successful saves delete staging files;
the file-monitor worker removes abandoned uploads after 24 hours. Each session may
reserve at most 1 GiB across ten pending files. Deploy the updated web assets and
file-monitor worker together; no database migration or Cloudflare plan change is needed.

Run the isolated HTTP upload/save and ranged-download regression with
`python3 scripts/integration_environment.py uploads`. It creates and removes its own
labelled Docker project and verifies a 331 MiB upload without using a live database.
