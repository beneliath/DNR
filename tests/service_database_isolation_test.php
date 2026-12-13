<?php

declare(strict_types=1);
require_once __DIR__ . '/support/source_modules.php';


function expectServiceDatabaseIsolation(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "Service database isolation test failed: {$message}\n");
        exit(1);
    }
}

$root = dirname(__DIR__);
$compose = file_get_contents($root . '/docker-compose.yaml');
foreach (['monitor', 'migrator'] as $job) {
    $service = explode("\n\n", explode("\n  file-{$job}:\n", $compose, 2)[1], 2)[0];
    expectServiceDatabaseIsolation(str_contains($service, "MYSQL_USER: dnrfile{$job}")
        && str_contains($service, "secrets: [dnr_mysql_file_{$job}_password]")
        && !preg_match('/app-environment|dnr_mysql_app_password|dnr_2fa|inbound_routing/', $service),
        "File {$job} must have only its own scoped database identity.");
}
$mail = file_get_contents($root . '/docker-compose.mail.yaml');
$smtp = file_get_contents($root . '/docker-compose.smtp.yaml');
$smtpCa = file_get_contents($root . '/docker-compose.smtp-ca.yaml');
$grants = file_get_contents($root . '/scripts/configure_database_privileges.sh');
$emailHelpers = file_get_contents($root . '/src/email_helpers.php');
$notificationHelpers = file_get_contents($root . '/src/notification_helpers.php');
$inboundEmailHelpers = readModuleSource($root . '/src/inbound_email_helpers.php');
$smtpWebSection = explode("\n  mail-dispatch:", $smtp, 2)[0];
$baseWebSection = explode("\nservices:", $compose, 2)[0];
$webGrantSection = explode("CREATE USER IF NOT EXISTS '\${geocoder_user}'", $grants, 2)[0];
$webNotificationGrants = array_values(array_filter(
    explode("\n", $webGrantSection),
    static fn(string $line): bool => str_contains($line, '.notification_outbox TO')
));
$backupGrantSection = explode(
    "CREATE USER IF NOT EXISTS '\${geocoder_user}'",
    explode("CREATE USER IF NOT EXISTS '\${backup_user}'", $grants, 2)[1] ?? '',
    2
)[0];
$mailIngestGrantSection = explode(
    "CREATE USER IF NOT EXISTS '\${mail_dispatch_user}'",
    explode("CREATE USER IF NOT EXISTS '\${mail_ingest_user}'", $grants, 2)[1] ?? '',
    2
)[0];
$mailDispatchGrantSection = explode(
    "CREATE USER IF NOT EXISTS '\${maintenance_user}'",
    explode("CREATE USER IF NOT EXISTS '\${mail_dispatch_user}'", $grants, 2)[1] ?? '',
    2
)[0];
$inboundTargetValidationSection = explode(
    'function processInboundEmailMessage',
    explode('function inboundEmailActiveTargetIds', $inboundEmailHelpers, 2)[1] ?? '',
    2
)[0];

expectServiceDatabaseIsolation(
    str_contains($compose, 'MYSQL_USER: dnruser')
        && str_contains($compose, 'MYSQL_USER: dnrgeocoder')
        && str_contains($mail, 'MYSQL_USER: dnrmailingest')
        && str_contains($smtp, 'MYSQL_USER: dnrmaildispatch'),
    'the web, geocoder, inbound-mail, and outbound-mail services should use distinct identities.'
);
expectServiceDatabaseIsolation(
    str_contains($smtpCa, 'DNR_SMTP_CA_FILE: /run/secrets/dnr_smtp_ca')
        && str_contains($smtpCa, 'DNR_SMTP_PEER_NAME: ${DNR_SMTP_PEER_NAME:-}')
        && substr_count($smtpCa, '- dnr_smtp_ca') === 1
        && !str_contains($smtpWebSection, 'dnr_smtp_ca')
        && !str_contains($baseWebSection, 'DNR_SMTP_CA_FILE'),
    'only the outbound-mail worker should receive an optional custom SMTP trust anchor.'
);
expectServiceDatabaseIsolation(
    str_contains($grants, '.engagement_map_geocodes')
        && str_contains($grants, "TO '\${geocoder_user}'@'%'")
        && str_contains($grants, '.inbound_email_messages')
        && str_contains($grants, "TO '\${mail_ingest_user}'@'%'")
        && str_contains($grants, '.email_outbox')
        && str_contains($grants, '.notification_outbox')
        && str_contains($grants, "TO '\${mail_dispatch_user}'@'%'")
        && !str_contains($grants, "GRANT ALL PRIVILEGES"),
    'worker grants should be table-scoped and should never grant all privileges.'
);
expectServiceDatabaseIsolation(
    str_contains($smtp, 'DNR_SMTP_PASSWORD_FILE: /run/secrets/dnr_smtp_password')
        && substr_count($smtp, '- dnr_smtp_password') === 1
        && !str_contains($smtpWebSection, 'dnr_smtp_password')
        && !str_contains($baseWebSection, 'DNR_SMTP_'),
    'only the outbound-mail worker should receive the SMTP password secret.'
);
expectServiceDatabaseIsolation(
    str_contains($grants, 'GRANT SELECT (token_id, status, claim_token, next_attempt_at, processing_started_at, created_at, updated_at)')
        && str_contains($grants, 'task_digest_enabled')
        && str_contains($grants, '.follow_up_tasks')
        && !str_contains($grants, 'GRANT SELECT, INSERT, UPDATE, DELETE ON `${MYSQL_DATABASE}`.email_outbox TO'),
    'the web account should not read encrypted payloads, and the mail worker should receive only scoped reminder data and user state.'
);
$notificationReviewGrants = [];
$columnScopedReview = count($webNotificationGrants) === 1
    && preg_match('/^GRANT SELECT \(([^)]+)\), UPDATE \(([^)]+)\) ON /', trim($webNotificationGrants[0]), $notificationReviewGrants) === 1;
$reviewSelect = explode(',', $notificationReviewGrants[1] ?? '');
$reviewUpdate = explode(',', $notificationReviewGrants[2] ?? '');
expectServiceDatabaseIsolation(
    $columnScopedReview
        && array_diff($reviewSelect, explode(',', 'id,user_id,notification_type,digest_date,status,attempts,smtp_message_id,delivery_started_at,sent_at,last_error,next_attempt_at,processing_started_at,created_at,updated_at,reconciled_at,reconciled_by,reconciled_by_label,reconciliation_outcome,reconciliation_note')) === []
        && array_diff($reviewUpdate, explode(',', 'status,sent_at,payload_ciphertext,reconciled_at,reconciled_by,reconciled_by_label,reconciliation_outcome,reconciliation_note')) === []
        && str_contains($mailDispatchGrantSection, 'GRANT SELECT, INSERT, UPDATE ON')
        && str_contains($mailDispatchGrantSection, '.notification_outbox TO')
        && str_contains($mailDispatchGrantSection, "TO '\${mail_dispatch_user}'@'%';"),
    'only dispatch may schedule task mail; web reconciliation must use narrow columns without reading payloads or claim tokens.'
);
expectServiceDatabaseIsolation(
    str_contains(
        $mailDispatchGrantSection,
        'subject_type, engagement_id, organization_id, contact_id'
    )
        && str_contains(
            $mailDispatchGrantSection,
            'event_title, event_start_date, event_end_date'
        )
        && str_contains($mailDispatchGrantSection, 'confirmation_status')
        && str_contains(
            $mailDispatchGrantSection,
            'event_address_line_1, event_address_line_2, event_city, event_state'
        )
        && str_contains($mailDispatchGrantSection, 'event_zipcode, event_country')
        && str_contains($mailDispatchGrantSection, 'id, title, archived_at')
        && str_contains($mailDispatchGrantSection, 'GRANT SELECT (engagement_id, is_archived)')
        && str_contains($mailDispatchGrantSection, '.presentations TO')
        && str_contains($mailDispatchGrantSection, 'GRANT SELECT (engagement_id, contact_id)')
        && str_contains($mailDispatchGrantSection, '.engagement_contacts TO')
        && str_contains(
            $mailDispatchGrantSection,
            'GRANT SELECT (id, organization_id, contact_first_name, contact_last_name, is_deleted)'
        )
        && str_contains($mailDispatchGrantSection, '.contacts TO')
        && str_contains($mailDispatchGrantSection, 'GRANT SELECT (status)')
        && str_contains($mailDispatchGrantSection, '.inbound_email_messages TO')
        && !str_contains($mailDispatchGrantSection, 'body_text')
        && !str_contains(
            $mailDispatchGrantSection,
            'GRANT SELECT ON `${MYSQL_DATABASE}`.inbound_email_messages'
        ),
    'the outbound-mail identity should read only the Dashboard fields needed to assemble linked digests.'
);
expectServiceDatabaseIsolation(
    str_contains($backupGrantSection, "GRANT SELECT ON \`\${MYSQL_DATABASE}\`.*")
        && !str_contains($backupGrantSection, 'INSERT')
        && !str_contains($backupGrantSection, 'UPDATE')
        && !str_contains($backupGrantSection, 'DELETE')
        && !str_contains($backupGrantSection, 'WITH GRANT OPTION'),
    'the backup identity should see the complete schema without receiving mutation or delegation privileges.'
);
expectServiceDatabaseIsolation(
    str_contains($mailIngestGrantSection, '.engagements')
        && str_contains($mailIngestGrantSection, '.engagement_chron_entries')
        && str_contains($mailIngestGrantSection, 'GRANT SELECT, INSERT ON')
        && !str_contains($mailIngestGrantSection, 'DELETE ON')
        && !str_contains($inboundTargetValidationSection, 'FOR UPDATE'),
    'the inbound-mail identity should validate targets read-only and append Engagement Chron entries without delete access.'
);
expectServiceDatabaseIsolation(
    is_string($emailHelpers)
        && is_string($notificationHelpers)
        && str_contains($emailHelpers, 'FOR UPDATE OF outbox SKIP LOCKED')
        && str_contains($notificationHelpers, 'FOR UPDATE OF outbox SKIP LOCKED'),
    'outbound workers should lock only writable outbox rows, not joined read-only account tables.'
);

echo "Service database isolation tests passed.\n";
