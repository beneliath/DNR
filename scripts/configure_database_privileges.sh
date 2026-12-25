#!/bin/sh
set -eu

case "${MYSQL_DATABASE:-}" in
    ''|*[!A-Za-z0-9_]*) echo "MYSQL_DATABASE contains unsupported characters" >&2; exit 1 ;;
esac
case "${MYSQL_USER:-}" in
    ''|*[!A-Za-z0-9_]*) echo "MYSQL_USER contains unsupported characters" >&2; exit 1 ;;
esac

geocoder_user=${MYSQL_GEOCODER_USER:-dnrgeocoder}
mail_ingest_user=${MYSQL_MAIL_INGEST_USER:-dnrmailingest}
mail_dispatch_user=${MYSQL_MAIL_DISPATCH_USER:-dnrmaildispatch}
case "$geocoder_user" in
    ''|*[!A-Za-z0-9_]*) echo "MYSQL_GEOCODER_USER contains unsupported characters" >&2; exit 1 ;;
esac
case "$mail_ingest_user" in
    ''|*[!A-Za-z0-9_]*) echo "MYSQL_MAIL_INGEST_USER contains unsupported characters" >&2; exit 1 ;;
esac
case "$mail_dispatch_user" in
    ''|*[!A-Za-z0-9_]*) echo "MYSQL_MAIL_DISPATCH_USER contains unsupported characters" >&2; exit 1 ;;
esac

root_password=${MYSQL_ROOT_PASSWORD:-}
if [ -n "${MYSQL_ROOT_PASSWORD_FILE:-}" ]; then
    root_password=$(cat "${MYSQL_ROOT_PASSWORD_FILE}")
fi
if [ -z "$root_password" ]; then
    echo "The database root password secret is required" >&2
    exit 1
fi

backup_user=${MYSQL_BACKUP_USER:-dnrbackup}
case "$backup_user" in
    ''|*[!A-Za-z0-9_]*) echo "MYSQL_BACKUP_USER contains unsupported characters" >&2; exit 1 ;;
esac
backup_password=${MYSQL_BACKUP_PASSWORD:-}
if [ -n "${MYSQL_BACKUP_PASSWORD_FILE:-}" ]; then
    backup_password=$(cat "${MYSQL_BACKUP_PASSWORD_FILE}")
fi
case "$backup_password" in
    ''|*[!A-Za-z0-9]*)
        echo "The backup database password secret must contain only letters and numbers" >&2
        exit 1
        ;;
esac
if [ "${#backup_password}" -lt 32 ]; then
    echo "The backup database password secret must be at least 32 characters" >&2
    exit 1
fi

maintenance_user=${MYSQL_MAINTENANCE_USER:-dnrmaintenance}
case "$maintenance_user" in
    ''|*[!A-Za-z0-9_]*) echo "MYSQL_MAINTENANCE_USER contains unsupported characters" >&2; exit 1 ;;
esac
maintenance_password=${MYSQL_MAINTENANCE_PASSWORD:-}
if [ -n "${MYSQL_MAINTENANCE_PASSWORD_FILE:-}" ]; then
    maintenance_password=$(cat "${MYSQL_MAINTENANCE_PASSWORD_FILE}")
fi
case "$maintenance_password" in
    ''|*[!A-Za-z0-9]*)
        echo "The maintenance password secret must contain only letters and numbers" >&2
        exit 1
        ;;
esac
if [ "${#maintenance_password}" -lt 32 ]; then
    echo "The maintenance password secret must be at least 32 characters" >&2
    exit 1
fi

geocoder_password=${MYSQL_GEOCODER_PASSWORD:-}
if [ -n "${MYSQL_GEOCODER_PASSWORD_FILE:-}" ]; then
    geocoder_password=$(cat "${MYSQL_GEOCODER_PASSWORD_FILE}")
fi
case "$geocoder_password" in
    ''|*[!A-Za-z0-9]*)
        echo "The geocoder password secret must contain only letters and numbers" >&2
        exit 1
        ;;
esac
if [ "${#geocoder_password}" -lt 32 ]; then
    echo "The geocoder password secret must be at least 32 characters" >&2
    exit 1
fi

mail_ingest_password=${MYSQL_MAIL_INGEST_PASSWORD:-}
if [ -n "${MYSQL_MAIL_INGEST_PASSWORD_FILE:-}" ]; then
    mail_ingest_password=$(cat "${MYSQL_MAIL_INGEST_PASSWORD_FILE}")
fi
case "$mail_ingest_password" in
    ''|*[!A-Za-z0-9]*)
        echo "The mail-ingest password secret must contain only letters and numbers" >&2
        exit 1
        ;;
esac
if [ "${#mail_ingest_password}" -lt 32 ]; then
    echo "The mail-ingest password secret must be at least 32 characters" >&2
    exit 1
fi

mail_dispatch_password=${MYSQL_MAIL_DISPATCH_PASSWORD:-}
if [ -n "${MYSQL_MAIL_DISPATCH_PASSWORD_FILE:-}" ]; then
    mail_dispatch_password=$(cat "${MYSQL_MAIL_DISPATCH_PASSWORD_FILE}")
fi
case "$mail_dispatch_password" in
    ''|*[!A-Za-z0-9]*)
        echo "The mail-dispatch password secret must contain only letters and numbers" >&2
        exit 1
        ;;
esac
if [ "${#mail_dispatch_password}" -lt 32 ]; then
    echo "The mail-dispatch password secret must be at least 32 characters" >&2
    exit 1
fi

file_monitor_password=${MYSQL_FILE_MONITOR_PASSWORD:-}
if [ -n "${MYSQL_FILE_MONITOR_PASSWORD_FILE:-}" ]; then file_monitor_password=$(cat "$MYSQL_FILE_MONITOR_PASSWORD_FILE"); fi
case "$file_monitor_password" in
    ''|*[!A-Za-z0-9]*) echo "Invalid file_monitor database password" >&2; exit 1 ;;
esac
[ "${#file_monitor_password}" -ge 32 ] || { echo "Short file_monitor database password" >&2; exit 1; }
file_migrator_password=${MYSQL_FILE_MIGRATOR_PASSWORD:-}
if [ -n "${MYSQL_FILE_MIGRATOR_PASSWORD_FILE:-}" ]; then file_migrator_password=$(cat "$MYSQL_FILE_MIGRATOR_PASSWORD_FILE"); fi
case "$file_migrator_password" in
    ''|*[!A-Za-z0-9]*) echo "Invalid file_migrator database password" >&2; exit 1 ;;
esac
[ "${#file_migrator_password}" -ge 32 ] || { echo "Short file_migrator database password" >&2; exit 1; }

mysql_admin() {
    if [ -n "${DNR_PRIVILEGE_SQL_FILE:-}" ]; then
        cat > "$DNR_PRIVILEGE_SQL_FILE"
        return
    fi
    if [ -n "${DB_HOST:-}" ]; then
        MYSQL_PWD=$root_password mysql --protocol=tcp -h "$DB_HOST" -uroot "$@"
    else
        MYSQL_PWD=$root_password mysql --protocol=socket -uroot "$@"
    fi
}

mysql_admin <<SQL
REVOKE ALL PRIVILEGES, GRANT OPTION FROM '${MYSQL_USER}'@'%';
GRANT SELECT ON \`${MYSQL_DATABASE}\`.schema_migrations TO '${MYSQL_USER}'@'%';
GRANT SELECT, UPDATE ON \`${MYSQL_DATABASE}\`.account_profile TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.platform_accounts TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.platform_inbound_mail TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.platform_access_tickets TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, DELETE ON \`${MYSQL_DATABASE}\`.platform_api_nonces TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.platform_login_routes TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.platform_login_claims TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.platform_login_reservations TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.account_directory_outbox TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.platform_recovery_requests TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.account_recovery_receipts TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.account_login_handoffs TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, DELETE ON \`${MYSQL_DATABASE}\`.account_service_nonces TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.users TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.stored_files TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.user_email_tokens TO '${MYSQL_USER}'@'%';
GRANT INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.email_outbox TO '${MYSQL_USER}'@'%';
GRANT SELECT (token_id, status, claim_token, next_attempt_at, processing_started_at, created_at, updated_at) ON \`${MYSQL_DATABASE}\`.email_outbox TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.user_recovery_codes TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT ON \`${MYSQL_DATABASE}\`.security_audit_log TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.marketing_sending_domains TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.marketing_sending_addresses TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.marketing_delivery_setup_jobs TO '${MYSQL_USER}'@'%';
GRANT SELECT (id,user_id,notification_type,digest_date,status,attempts,smtp_message_id,delivery_started_at,sent_at,last_error,next_attempt_at,processing_started_at,created_at,updated_at,reconciled_at,reconciled_by,reconciled_by_label,reconciliation_outcome,reconciliation_note), UPDATE (status,sent_at,payload_ciphertext,reconciled_at,reconciled_by,reconciled_by_label,reconciliation_outcome,reconciliation_note) ON \`${MYSQL_DATABASE}\`.notification_outbox TO '${MYSQL_USER}'@'%';
GRANT SELECT, UPDATE ON \`${MYSQL_DATABASE}\`.marketing_ses_settings TO '${MYSQL_USER}'@'%';
GRANT SELECT (audience_id), UPDATE (credential_ciphertext) ON \`${MYSQL_DATABASE}\`.marketing_ses_credentials TO '${MYSQL_USER}'@'%';
GRANT SELECT ON \`${MYSQL_DATABASE}\`.marketing_ses_usage TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT ON \`${MYSQL_DATABASE}\`.marketing_ses_notifications TO '${MYSQL_USER}'@'%';
GRANT SELECT (id,audience_id,state,created_at), INSERT ON \`${MYSQL_DATABASE}\`.marketing_ses_inbox TO '${MYSQL_USER}'@'%';
GRANT SELECT, UPDATE ON \`${MYSQL_DATABASE}\`.marketing_delivery_policy TO '${MYSQL_USER}'@'%';
GRANT SELECT ON \`${MYSQL_DATABASE}\`.marketing_relay_usage TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.marketing_service_mail TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.marketing_audience_notification_state TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, DELETE ON \`${MYSQL_DATABASE}\`.marketing_notification_dismissals TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, DELETE ON \`${MYSQL_DATABASE}\`.marketing_notification_history TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.marketing_notification_history_state TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.marketing_consent_challenges TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.marketing_flows TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, DELETE ON \`${MYSQL_DATABASE}\`.marketing_flow_revisions TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.marketing_flow_runs TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.marketing_flow_steps TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT ON \`${MYSQL_DATABASE}\`.marketing_message_events TO '${MYSQL_USER}'@'%';
GRANT UPDATE (details_json) ON \`${MYSQL_DATABASE}\`.marketing_message_events TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.marketing_campaign_deliveries TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.marketing_campaign_recipients TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, DELETE ON \`${MYSQL_DATABASE}\`.marketing_email_optouts TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.marketing_contacts TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.marketing_collection_resources TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, DELETE ON \`${MYSQL_DATABASE}\`.marketing_collection_revisions TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, DELETE ON \`${MYSQL_DATABASE}\`.marketing_collection_responses TO '${MYSQL_USER}'@'%';
GRANT UPDATE (contact_id,payload_ciphertext) ON \`${MYSQL_DATABASE}\`.marketing_collection_responses TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, DELETE ON \`${MYSQL_DATABASE}\`.marketing_collection_visits TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.marketing_collection_limits TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.marketing_tags TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, DELETE ON \`${MYSQL_DATABASE}\`.marketing_contact_tags TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.marketing_segments TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.marketing_contact_events TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.marketing_audiences TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.marketing_fields TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.marketing_group_categories TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.marketing_group_options TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, DELETE ON \`${MYSQL_DATABASE}\`.marketing_contact_groups TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.marketing_notes TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.marketing_donations TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.marketing_subsplash_settings TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.marketing_subsplash_state TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.marketing_subsplash_profiles TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.marketing_subsplash_gifts TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.marketing_giving_funds TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.marketing_giving_schedules TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.marketing_subsplash_requests TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT ON \`${MYSQL_DATABASE}\`.marketing_deleted_emails TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.marketing_jobs TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.marketing_job_items TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.marketing_design_revisions TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.marketing_design_comments TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.marketing_design_library TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.marketing_campaign_plans TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.marketing_campaign_touchpoints TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.marketing_campaign_publications TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.marketing_email_templates TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.marketing_campaigns TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.marketing_campaign_folders TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.authentication_rate_limits TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, DELETE ON \`${MYSQL_DATABASE}\`.network_performance_samples TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.ai_coach_requests TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.ai_coach_jobs TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.ai_coach_improvements TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT ON \`${MYSQL_DATABASE}\`.ai_coach_feedback_reviews TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.inbound_email_messages TO '${MYSQL_USER}'@'%';
GRANT SELECT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.inbound_email_quarantine TO '${MYSQL_USER}'@'%';
GRANT SELECT ON \`${MYSQL_DATABASE}\`.inbound_mailbox_state TO '${MYSQL_USER}'@'%';
GRANT SELECT ON \`${MYSQL_DATABASE}\`.inbound_mail_reconciliation TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.calendar_subscriptions TO '${MYSQL_USER}'@'%';
GRANT SELECT ON \`${MYSQL_DATABASE}\`.calendar_feed_revision TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.organizations TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.engagements TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.booking_inquiries TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, DELETE ON \`${MYSQL_DATABASE}\`.booking_inquiry_stage_history TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.booking_inquiry_chron_entries TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.engagement_contacts TO '${MYSQL_USER}'@'%';
GRANT SELECT ON \`${MYSQL_DATABASE}\`.engagement_contact_history TO '${MYSQL_USER}'@'%';
GRANT SELECT ON \`${MYSQL_DATABASE}\`.engagement_financial_revisions TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.record_creation_operations TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.record_merge_journal TO '${MYSQL_USER}'@'%';
GRANT SELECT ON \`${MYSQL_DATABASE}\`.data_management_health TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.engagement_financial_reports TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.engagement_financial_drafts TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT ON \`${MYSQL_DATABASE}\`.engagement_email_messages TO '${MYSQL_USER}'@'%';
GRANT UPDATE (follow_up_task_id, organization_id) ON \`${MYSQL_DATABASE}\`.engagement_email_messages TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.email_message_templates TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.reimbursement_cost_centers TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.reimbursement_expenses TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.reimbursement_receipts TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.reimbursement_requests TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.reimbursement_email_deliveries TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.reimbursement_request_items TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.reimbursement_submissions TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT ON \`${MYSQL_DATABASE}\`.reimbursement_events TO '${MYSQL_USER}'@'%';
GRANT SELECT, UPDATE ON \`${MYSQL_DATABASE}\`.reimbursement_setup TO '${MYSQL_USER}'@'%';
GRANT INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.engagement_email_deliveries TO '${MYSQL_USER}'@'%';
GRANT SELECT (
    id, message_id, contact_id, recipient_name, recipient_email, recipient_type,
    recipient_roles_json, status, attempts, next_attempt_at,
    processing_started_at, sent_at, last_error, created_at, updated_at, claim_token, smtp_message_id
) ON \`${MYSQL_DATABASE}\`.engagement_email_deliveries TO '${MYSQL_USER}'@'%';
GRANT SELECT ON \`${MYSQL_DATABASE}\`.engagement_map_geocodes TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.engagement_map_geocode_queue TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.engagement_map_pins TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.engagement_chron_entries TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.contact_chron_entries TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.organization_chron_entries TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.presentations TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.speakers TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.media_posts TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.short_links TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT ON \`${MYSQL_DATABASE}\`.short_link_qr_images TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.presentation_slidedecks TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.document_scan_jobs TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.presentation_notes TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.short_link_stats TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.short_link_stats_archive TO '${MYSQL_USER}'@'%';
GRANT SELECT ON \`${MYSQL_DATABASE}\`.short_link_report_stats TO '${MYSQL_USER}'@'%';
GRANT SELECT ON \`${MYSQL_DATABASE}\`.notes_cache_purge_queue TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.contacts TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.contact_organizations TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.follow_up_tasks TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.standard_event_tasks TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.mattermost_link_codes TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.mattermost_user_links TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.mattermost_idempotency_keys TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.mattermost_reply_notifications TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.mattermost_post_reaction_notifications TO '${MYSQL_USER}'@'%';
GRANT EXECUTE ON PROCEDURE \`${MYSQL_DATABASE}\`.prune_security_audit_log TO '${MYSQL_USER}'@'%';

CREATE USER IF NOT EXISTS '${backup_user}'@'%' IDENTIFIED BY '${backup_password}';
ALTER USER '${backup_user}'@'%' IDENTIFIED BY '${backup_password}';
REVOKE ALL PRIVILEGES, GRANT OPTION FROM '${backup_user}'@'%';
GRANT SELECT ON \`${MYSQL_DATABASE}\`.account_profile TO '${backup_user}'@'%';
GRANT SELECT ON \`${MYSQL_DATABASE}\`.* TO '${backup_user}'@'%';

CREATE USER IF NOT EXISTS '${geocoder_user}'@'%' IDENTIFIED BY '${geocoder_password}';
ALTER USER '${geocoder_user}'@'%' IDENTIFIED BY '${geocoder_password}';
REVOKE ALL PRIVILEGES, GRANT OPTION FROM '${geocoder_user}'@'%';
GRANT SELECT ON \`${MYSQL_DATABASE}\`.account_profile TO '${geocoder_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.engagement_map_geocodes TO '${geocoder_user}'@'%';
GRANT SELECT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.notes_cache_purge_queue TO '${geocoder_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.engagement_map_geocode_queue TO '${geocoder_user}'@'%';

-- Native Inbox uses account-local storage and existing restricted workers.
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.marketing_inbox_settings TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.marketing_inbox_threads TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.marketing_inbox_routes TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT ON \`${MYSQL_DATABASE}\`.marketing_inbox_route_receipts TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.marketing_inbox_messages TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT ON \`${MYSQL_DATABASE}\`.marketing_inbox_forwards TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT ON \`${MYSQL_DATABASE}\`.marketing_inbox_reply_tasks TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.marketing_inbox_drafts TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.marketing_inbox_attachments TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.marketing_inbox_labels TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.marketing_inbox_thread_labels TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.marketing_inbox_templates TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.marketing_inbox_read_state TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.marketing_inbox_user_settings TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.marketing_inbox_notifications TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.marketing_inbox_preferences TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.marketing_inbox_optout_tokens TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.marketing_inbox_presence TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.marketing_inbox_inbound_parts TO '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.marketing_inbox_delivery_events TO '${MYSQL_USER}'@'%';

CREATE USER IF NOT EXISTS '${mail_ingest_user}'@'%' IDENTIFIED BY '${mail_ingest_password}';
ALTER USER '${mail_ingest_user}'@'%' IDENTIFIED BY '${mail_ingest_password}';
REVOKE ALL PRIVILEGES, GRANT OPTION FROM '${mail_ingest_user}'@'%';
GRANT SELECT ON \`${MYSQL_DATABASE}\`.account_profile TO '${mail_ingest_user}'@'%';
GRANT SELECT ON \`${MYSQL_DATABASE}\`.platform_accounts TO '${mail_ingest_user}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.platform_inbound_mail TO '${mail_ingest_user}'@'%';
GRANT SELECT (id, username, verified_email, account_status, role)
    ON \`${MYSQL_DATABASE}\`.users TO '${mail_ingest_user}'@'%';
GRANT SELECT ON \`${MYSQL_DATABASE}\`.contacts TO '${mail_ingest_user}'@'%';
GRANT SELECT ON \`${MYSQL_DATABASE}\`.contact_organizations TO '${mail_ingest_user}'@'%';
GRANT SELECT ON \`${MYSQL_DATABASE}\`.organizations TO '${mail_ingest_user}'@'%';
GRANT SELECT ON \`${MYSQL_DATABASE}\`.engagements TO '${mail_ingest_user}'@'%';
GRANT SELECT ON \`${MYSQL_DATABASE}\`.booking_inquiries TO '${mail_ingest_user}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.inbound_email_messages TO '${mail_ingest_user}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.inbound_email_quarantine TO '${mail_ingest_user}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.inbound_mailbox_state TO '${mail_ingest_user}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.inbound_mail_reconciliation TO '${mail_ingest_user}'@'%';
GRANT SELECT, INSERT ON \`${MYSQL_DATABASE}\`.inbound_email_import_receipts TO '${mail_ingest_user}'@'%';
-- MySQL requires an UPDATE privilege for the locking receipt read. Limit it
-- to the import timestamp; the worker cannot erase purge or ignore evidence.
GRANT UPDATE (imported_at) ON \`${MYSQL_DATABASE}\`.inbound_email_import_receipts TO '${mail_ingest_user}'@'%';
GRANT SELECT, INSERT ON \`${MYSQL_DATABASE}\`.engagement_chron_entries TO '${mail_ingest_user}'@'%';
GRANT SELECT, INSERT ON \`${MYSQL_DATABASE}\`.booking_inquiry_chron_entries TO '${mail_ingest_user}'@'%';
GRANT SELECT, INSERT ON \`${MYSQL_DATABASE}\`.contact_chron_entries TO '${mail_ingest_user}'@'%';
GRANT SELECT, INSERT ON \`${MYSQL_DATABASE}\`.organization_chron_entries TO '${mail_ingest_user}'@'%';
GRANT SELECT ON \`${MYSQL_DATABASE}\`.engagement_email_messages TO '${mail_ingest_user}'@'%';
GRANT SELECT ON \`${MYSQL_DATABASE}\`.engagement_email_deliveries TO '${mail_ingest_user}'@'%';
GRANT SELECT ON \`${MYSQL_DATABASE}\`.mattermost_user_links TO '${mail_ingest_user}'@'%';
GRANT INSERT ON \`${MYSQL_DATABASE}\`.mattermost_reply_notifications TO '${mail_ingest_user}'@'%';

GRANT SELECT ON \`${MYSQL_DATABASE}\`.marketing_inbox_settings TO '${mail_ingest_user}'@'%';
GRANT SELECT ON \`${MYSQL_DATABASE}\`.marketing_inbox_routes TO '${mail_ingest_user}'@'%';
-- Match genuine MessageMonkey replies without access to frozen mail, credentials or sending.
GRANT SELECT (id,audience_id,kind,state,contact_id,recipient_hash,provider_region,provider_message_id) ON \`${MYSQL_DATABASE}\`.marketing_service_mail TO '${mail_ingest_user}'@'%';
GRANT SELECT (id,audience_id,state,contact_id,email_hash,message_id,provider,provider_region,provider_message_id) ON \`${MYSQL_DATABASE}\`.marketing_campaign_recipients TO '${mail_ingest_user}'@'%';
GRANT SELECT, INSERT ON \`${MYSQL_DATABASE}\`.marketing_inbox_route_receipts TO '${mail_ingest_user}'@'%';
GRANT SELECT ON \`${MYSQL_DATABASE}\`.marketing_inbox_thread_labels TO '${mail_ingest_user}'@'%';
GRANT SELECT (id) ON \`${MYSQL_DATABASE}\`.marketing_audiences TO '${mail_ingest_user}'@'%';
GRANT SELECT (id,audience_id,email,first_name,last_name,email_status,deleted_at,is_archived) ON \`${MYSQL_DATABASE}\`.marketing_contacts TO '${mail_ingest_user}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.marketing_inbox_threads TO '${mail_ingest_user}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.marketing_inbox_messages TO '${mail_ingest_user}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.marketing_inbox_attachments TO '${mail_ingest_user}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.marketing_inbox_preferences TO '${mail_ingest_user}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.marketing_inbox_notifications TO '${mail_ingest_user}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.marketing_inbox_inbound_parts TO '${mail_ingest_user}'@'%';

CREATE USER IF NOT EXISTS '${mail_dispatch_user}'@'%' IDENTIFIED BY '${mail_dispatch_password}';
ALTER USER '${mail_dispatch_user}'@'%' IDENTIFIED BY '${mail_dispatch_password}';
REVOKE ALL PRIVILEGES, GRANT OPTION FROM '${mail_dispatch_user}'@'%';
GRANT SELECT ON \`${MYSQL_DATABASE}\`.account_profile TO '${mail_dispatch_user}'@'%';
GRANT SELECT, UPDATE ON \`${MYSQL_DATABASE}\`.marketing_ses_settings TO '${mail_dispatch_user}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.marketing_ses_alert_outbox TO '${mail_dispatch_user}'@'%';
GRANT SELECT ON \`${MYSQL_DATABASE}\`.marketing_ses_credentials TO '${mail_dispatch_user}'@'%';
GRANT SELECT, INSERT ON \`${MYSQL_DATABASE}\`.marketing_ses_usage TO '${mail_dispatch_user}'@'%';
GRANT SELECT (id,name,settings_json) ON \`${MYSQL_DATABASE}\`.marketing_audiences TO '${mail_dispatch_user}'@'%';
GRANT SELECT, INSERT ON \`${MYSQL_DATABASE}\`.marketing_ses_notifications TO '${mail_dispatch_user}'@'%';
GRANT SELECT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.marketing_ses_inbox TO '${mail_dispatch_user}'@'%';
GRANT SELECT ON \`${MYSQL_DATABASE}\`.marketing_sending_domains TO '${mail_dispatch_user}'@'%';
GRANT SELECT ON \`${MYSQL_DATABASE}\`.marketing_sending_addresses TO '${mail_dispatch_user}'@'%';
GRANT SELECT, UPDATE ON \`${MYSQL_DATABASE}\`.marketing_delivery_setup_jobs TO '${mail_dispatch_user}'@'%';
GRANT SELECT, UPDATE (last_permit_at,blocked_until,block_reason) ON \`${MYSQL_DATABASE}\`.marketing_delivery_policy TO '${mail_dispatch_user}'@'%';
GRANT SELECT, INSERT ON \`${MYSQL_DATABASE}\`.marketing_relay_usage TO '${mail_dispatch_user}'@'%';
GRANT SELECT, UPDATE ON \`${MYSQL_DATABASE}\`.marketing_service_mail TO '${mail_dispatch_user}'@'%';
GRANT SELECT ON \`${MYSQL_DATABASE}\`.marketing_consent_challenges TO '${mail_dispatch_user}'@'%';
GRANT SELECT, INSERT ON \`${MYSQL_DATABASE}\`.marketing_message_events TO '${mail_dispatch_user}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.marketing_campaign_deliveries TO '${mail_dispatch_user}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.marketing_campaign_recipients TO '${mail_dispatch_user}'@'%';
GRANT SELECT (id,audience_id,name,status,deleted_at,version), UPDATE (status,sent_at,version) ON \`${MYSQL_DATABASE}\`.marketing_campaigns TO '${mail_dispatch_user}'@'%';
GRANT SELECT, UPDATE (first_name,last_name,custom_json,language,timezone,email_status,is_archived,version) ON \`${MYSQL_DATABASE}\`.marketing_contacts TO '${mail_dispatch_user}'@'%';
GRANT SELECT (id,contact_id,actor_type,event_type,details_json,created_at), INSERT ON \`${MYSQL_DATABASE}\`.marketing_contact_events TO '${mail_dispatch_user}'@'%';
GRANT SELECT, INSERT ON \`${MYSQL_DATABASE}\`.marketing_email_optouts TO '${mail_dispatch_user}'@'%';
GRANT SELECT ON \`${MYSQL_DATABASE}\`.marketing_deleted_emails TO '${mail_dispatch_user}'@'%';
-- Giving flow eligibility and the explicitly configured MOED task action.
GRANT SELECT (id,contact_id,donated_at,amount,source,version,created_at,subsplash_id,designations,payment_method,gross_cents,fee_cents) ON \`${MYSQL_DATABASE}\`.marketing_donations TO '${mail_dispatch_user}'@'%';
GRANT SELECT (audience_id,contact_id,remote_id,published,fresh,status,started_at,changed_at,previous_cents,amount_cents) ON \`${MYSQL_DATABASE}\`.marketing_giving_schedules TO '${mail_dispatch_user}'@'%';
GRANT SELECT (audience_id,stats_json,managed) ON \`${MYSQL_DATABASE}\`.marketing_subsplash_state TO '${mail_dispatch_user}'@'%';
GRANT SELECT (audience_id,remote_id,contact_id) ON \`${MYSQL_DATABASE}\`.marketing_subsplash_profiles TO '${mail_dispatch_user}'@'%';
GRANT SELECT (audience_id,run_key,profile_id,remote_id,source_status,payment_method,donated_at,amount,gross_cents,fee_cents,reason) ON \`${MYSQL_DATABASE}\`.marketing_subsplash_gifts TO '${mail_dispatch_user}'@'%';
GRANT INSERT (title,details,status,priority,due_date,waiting_on,subject_type,engagement_id,organization_id,contact_id,inquiry_id,assigned_to,created_by,completed_by,completed_at) ON \`${MYSQL_DATABASE}\`.follow_up_tasks TO '${mail_dispatch_user}'@'%';
GRANT SELECT, UPDATE (cursor_json) ON \`${MYSQL_DATABASE}\`.marketing_flows TO '${mail_dispatch_user}'@'%';
GRANT SELECT ON \`${MYSQL_DATABASE}\`.marketing_flow_revisions TO '${mail_dispatch_user}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.marketing_flow_runs TO '${mail_dispatch_user}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.marketing_flow_steps TO '${mail_dispatch_user}'@'%';
GRANT SELECT ON \`${MYSQL_DATABASE}\`.marketing_fields TO '${mail_dispatch_user}'@'%';
GRANT SELECT ON \`${MYSQL_DATABASE}\`.marketing_tags TO '${mail_dispatch_user}'@'%';
GRANT SELECT (id,audience_id,name,filters_json) ON \`${MYSQL_DATABASE}\`.marketing_segments TO '${mail_dispatch_user}'@'%';
GRANT SELECT, INSERT, DELETE ON \`${MYSQL_DATABASE}\`.marketing_contact_tags TO '${mail_dispatch_user}'@'%';
GRANT SELECT ON \`${MYSQL_DATABASE}\`.marketing_group_categories TO '${mail_dispatch_user}'@'%';
GRANT SELECT ON \`${MYSQL_DATABASE}\`.marketing_group_options TO '${mail_dispatch_user}'@'%';
GRANT SELECT, INSERT, DELETE ON \`${MYSQL_DATABASE}\`.marketing_contact_groups TO '${mail_dispatch_user}'@'%';
GRANT SELECT (id,audience_id,resource_id,contact_id) ON \`${MYSQL_DATABASE}\`.marketing_collection_responses TO '${mail_dispatch_user}'@'%';
GRANT SELECT (id,audience_id,kind) ON \`${MYSQL_DATABASE}\`.marketing_collection_resources TO '${mail_dispatch_user}'@'%';

GRANT UPDATE (checked_at,authenticated_at,checks_json) ON \`${MYSQL_DATABASE}\`.marketing_sending_domains TO '${mail_dispatch_user}'@'%';
GRANT SELECT, UPDATE ON \`${MYSQL_DATABASE}\`.email_outbox TO '${mail_dispatch_user}'@'%';
GRANT SELECT, UPDATE ON \`${MYSQL_DATABASE}\`.user_email_tokens TO '${mail_dispatch_user}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.notification_outbox TO '${mail_dispatch_user}'@'%';
GRANT SELECT, UPDATE ON \`${MYSQL_DATABASE}\`.engagement_email_deliveries TO '${mail_dispatch_user}'@'%';
GRANT SELECT, UPDATE ON \`${MYSQL_DATABASE}\`.reimbursement_email_deliveries TO '${mail_dispatch_user}'@'%';
GRANT SELECT (id, created_at, snapshot_ciphertext, record_ciphertext), UPDATE (snapshot_ciphertext, record_ciphertext) ON \`${MYSQL_DATABASE}\`.reimbursement_submissions TO '${mail_dispatch_user}'@'%';
GRANT SELECT ON \`${MYSQL_DATABASE}\`.stored_files TO '${mail_dispatch_user}'@'%';
GRANT SELECT (
    id, username, first_name, email, email_verified_at, role,
    auth_version, account_status, task_digest_enabled,
    task_digest_time, task_digest_days, display_timezone
) ON \`${MYSQL_DATABASE}\`.users TO '${mail_dispatch_user}'@'%';
GRANT SELECT (
    id, title, status, priority, due_date, waiting_on, assigned_to, is_archived,
    subject_type, engagement_id, organization_id, contact_id, inquiry_id, template_key
) ON \`${MYSQL_DATABASE}\`.follow_up_tasks TO '${mail_dispatch_user}'@'%';
-- Digest financial-closeout deadlines read the generated task or its template.
GRANT SELECT (template_key, due_anchor, due_offset_days)
    ON \`${MYSQL_DATABASE}\`.standard_event_tasks TO '${mail_dispatch_user}'@'%';
GRANT SELECT (
    id, organization_id, event_title, event_start_date, event_end_date,
    confirmation_status, presentation_not_required,
    event_address_line_1, event_address_line_2, event_city, event_state,
    event_zipcode, event_country, is_deleted, lifecycle_status
) ON \`${MYSQL_DATABASE}\`.engagements TO '${mail_dispatch_user}'@'%';
GRANT SELECT (id, title, archived_at)
    ON \`${MYSQL_DATABASE}\`.booking_inquiries TO '${mail_dispatch_user}'@'%';
GRANT SELECT (id, organization_name, is_deleted)
    ON \`${MYSQL_DATABASE}\`.organizations TO '${mail_dispatch_user}'@'%';
GRANT SELECT (engagement_id)
    ON \`${MYSQL_DATABASE}\`.engagement_financial_reports TO '${mail_dispatch_user}'@'%';
GRANT SELECT (engagement_id, is_archived)
    ON \`${MYSQL_DATABASE}\`.presentations TO '${mail_dispatch_user}'@'%';
GRANT SELECT (engagement_id, contact_id)
    ON \`${MYSQL_DATABASE}\`.engagement_contacts TO '${mail_dispatch_user}'@'%';
GRANT SELECT (id, organization_id, contact_first_name, contact_last_name, is_deleted)
    ON \`${MYSQL_DATABASE}\`.contacts TO '${mail_dispatch_user}'@'%';
GRANT SELECT ON \`${MYSQL_DATABASE}\`.contact_organizations TO '${mail_dispatch_user}'@'%';
GRANT SELECT (status)
    ON \`${MYSQL_DATABASE}\`.inbound_email_messages TO '${mail_dispatch_user}'@'%';

GRANT SELECT ON \`${MYSQL_DATABASE}\`.marketing_inbox_settings TO '${mail_dispatch_user}'@'%';
GRANT SELECT ON \`${MYSQL_DATABASE}\`.marketing_inbox_threads TO '${mail_dispatch_user}'@'%';
GRANT SELECT ON \`${MYSQL_DATABASE}\`.marketing_inbox_messages TO '${mail_dispatch_user}'@'%';
GRANT SELECT ON \`${MYSQL_DATABASE}\`.marketing_inbox_forwards TO '${mail_dispatch_user}'@'%';
GRANT SELECT ON \`${MYSQL_DATABASE}\`.marketing_inbox_preferences TO '${mail_dispatch_user}'@'%';
GRANT SELECT ON \`${MYSQL_DATABASE}\`.marketing_inbox_user_settings TO '${mail_dispatch_user}'@'%';
GRANT SELECT, UPDATE (email_checked_at,email_mail_id) ON \`${MYSQL_DATABASE}\`.marketing_inbox_notifications TO '${mail_dispatch_user}'@'%';
GRANT SELECT, INSERT ON \`${MYSQL_DATABASE}\`.marketing_inbox_delivery_events TO '${mail_dispatch_user}'@'%';
GRANT INSERT ON \`${MYSQL_DATABASE}\`.marketing_service_mail TO '${mail_dispatch_user}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${MYSQL_DATABASE}\`.marketing_audience_notification_state TO '${mail_dispatch_user}'@'%';

CREATE USER IF NOT EXISTS '${maintenance_user}'@'%' IDENTIFIED BY '${maintenance_password}';
ALTER USER '${maintenance_user}'@'%' IDENTIFIED BY '${maintenance_password}';
REVOKE ALL PRIVILEGES, GRANT OPTION FROM '${maintenance_user}'@'%';
GRANT SELECT ON \`${MYSQL_DATABASE}\`.account_profile TO '${maintenance_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.* TO '${maintenance_user}'@'%';
GRANT EXECUTE ON PROCEDURE \`${MYSQL_DATABASE}\`.prune_security_audit_log TO '${maintenance_user}'@'%';
GRANT EXECUTE ON PROCEDURE \`${MYSQL_DATABASE}\`.prune_operational_mail_history TO '${maintenance_user}'@'%';
CREATE USER IF NOT EXISTS 'dnrfilemonitor'@'%' IDENTIFIED BY '$file_monitor_password';
ALTER USER 'dnrfilemonitor'@'%' IDENTIFIED BY '$file_monitor_password';
REVOKE ALL PRIVILEGES, GRANT OPTION FROM 'dnrfilemonitor'@'%';
GRANT SELECT (storage_key,filename,content_type,size,checksum) ON \`${MYSQL_DATABASE}\`.stored_files TO 'dnrfilemonitor'@'%';
CREATE USER IF NOT EXISTS 'dnrfilemigrator'@'%' IDENTIFIED BY '$file_migrator_password';
ALTER USER 'dnrfilemigrator'@'%' IDENTIFIED BY '$file_migrator_password';
REVOKE ALL PRIVILEGES, GRANT OPTION FROM 'dnrfilemigrator'@'%';
GRANT SELECT (storage_key,filename,content_type,size,checksum) ON \`${MYSQL_DATABASE}\`.stored_files TO 'dnrfilemigrator'@'%';
GRANT INSERT (storage_key,filename,content_type,size,checksum), UPDATE (storage_key) ON \`${MYSQL_DATABASE}\`.stored_files TO 'dnrfilemigrator'@'%';
GRANT SELECT (presentation_id,speaker_id,pdf,filename,storage_key,size,sha256), UPDATE (storage_key,pdf) ON \`${MYSQL_DATABASE}\`.presentation_notes TO 'dnrfilemigrator'@'%';
GRANT SELECT (id,profile_picture,profile_picture_thumbnail,profile_picture_key,profile_picture_thumbnail_key,profile_picture_mime,profile_picture_thumbnail_mime), UPDATE (profile_picture,profile_picture_thumbnail,profile_picture_key,profile_picture_thumbnail_key) ON \`${MYSQL_DATABASE}\`.users TO 'dnrfilemigrator'@'%';
GRANT SELECT (id,contact_photo,contact_photo_thumbnail,contact_photo_key,contact_photo_thumbnail_key,contact_photo_mime,contact_photo_thumbnail_mime), UPDATE (contact_photo,contact_photo_thumbnail,contact_photo_key,contact_photo_thumbnail_key) ON \`${MYSQL_DATABASE}\`.contacts TO 'dnrfilemigrator'@'%';
GRANT SELECT (id,photo,photo_thumbnail,photo_key,photo_thumbnail_key,photo_mime,photo_thumbnail_mime), UPDATE (photo,photo_thumbnail,photo_key,photo_thumbnail_key) ON \`${MYSQL_DATABASE}\`.speakers TO 'dnrfilemigrator'@'%';
FLUSH PRIVILEGES;
SQL
