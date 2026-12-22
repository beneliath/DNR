#!/bin/sh
set -eu

mode=${1:-}
group=${2:-all}
case "$group" in
    all|database|storage) ;;
    *) echo "Unknown integration group: $group" >&2; exit 64 ;;
esac
if [ "$#" -gt 2 ]; then exit 64; fi

# These suites each create their own project. Keep all shared fixtures in
# the original order, and send newly discovered tests to the database job.
storage_suite() {
    case "$1" in
        'database_backup_integration_test.php'|'file_storage_maintenance_integration_test.php'|'persistent_file_storage_integration_test.php') return 0 ;;
        *) return 1 ;;
    esac
}
integration_test_files=$(
    find tests -maxdepth 1 -type f \
        \( -name '*_integration_test.php' -o -name 'integration_*_test.php' \) \
        -print \
        | LC_ALL=C sort \
        | awk '/\/speaker_deployment_integration_test.php$/ { initial = $0; next }
               { remaining = remaining $0 "\n" }
               END { if (initial != "") print initial; printf "%s", remaining }'
)

if [ "$group" != all ]; then
    integration_test_files=$(
        while IFS= read -r file; do
            lane=database
            if storage_suite "${file##*/}"; then lane=storage; fi
            if [ "$group" = "$lane" ]; then printf '%s\n' "$file"; fi
        done <<EOF
$integration_test_files
EOF
    )
fi

# The initial-import suite needs the freshly migrated, single-speaker directory.
# Run it before HTTP suites create additional speaker fixtures.

if [ -z "$integration_test_files" ]; then
    echo 'No integration test suites were found.' >&2
    exit 1
fi

if [ "$mode" = 'list' ]; then
    printf '%s\n' "$integration_test_files"
    exit 0
fi

if [ "$mode" != 'disposable' ]; then
    echo 'Refusing to run integration tests without the explicit disposable target.' >&2
    echo 'Usage: sh scripts/run_integration_tests.sh disposable [database|storage]' >&2
    exit 64
fi

if [ -z "${DNR_INTEGRATION_PROJECT:-}" ]; then
    if [ "$group" != all ]; then exec python3 scripts/integration_environment.py "$group"; fi
    exec python3 scripts/integration_environment.py
fi
python3 scripts/integration_environment.py verify

compose() {
    docker compose --env-file "$DNR_INTEGRATION_ENV_FILE" -p "$DNR_INTEGRATION_PROJECT" \
        -f docker-compose.yaml -f docker-compose.dev.yaml -f docker-compose.mail.yaml \
        -f "$DNR_INTEGRATION_OVERLAY" "$@"
}

isolated_project=
compose_isolated() {
    DNR_BACKEND_SUBNET="${DNR_BACKUP_TEST_SUBNET:?}" \
    DNR_BACKEND_IP_RANGE="${DNR_BACKUP_TEST_IP_RANGE:?}" \
    DNR_INGRESS_PROXY_IP="${DNR_BACKUP_TEST_PROXY_IP:?}" \
        docker compose --env-file "$DNR_INTEGRATION_ENV_FILE" -p "$isolated_project" \
            -f docker-compose.yaml -f docker-compose.dev.yaml "$@"
}

cleanup_isolated_backup() {
    if [ -n "$isolated_project" ]; then
        cleanup_attempt=1
        while [ "$cleanup_attempt" -le 3 ]; do
            if compose_isolated --profile '*' down --volumes --remove-orphans; then
                isolated_project=
                return 0
            fi
            echo "Disposable backup cleanup attempt $cleanup_attempt failed for $isolated_project." >&2
            sleep 3
            cleanup_attempt=$((cleanup_attempt + 1))
        done
        echo "Unable to remove disposable backup project $isolated_project; retaining its identity for cleanup." >&2
        return 1
    fi
}

run_integration_suite() {
    test_file=$1
    test_name=$(basename "$test_file")
    echo "Running ${test_name}"
    if [ "$test_name" = 'audience_job_worker_integration_test.php' ] \
        || [ "$test_name" = 'outbound_email_policy_integration_test.php' ]; then
        # Only the disposable driver can launch the worker or loopback SMTP fixture.
        compose exec -T -u www-data -e DNR_INTEGRATION_TEST=1 -e DNR_INTEGRATION_TARGET=disposable \
            -e DNR_TEST_SOURCE_DIR=/var/www/html web php \
            -d disable_functions=exec,passthru,shell_exec,system,popen "/opt/dnr/${test_file}" </dev/null
        return
    fi
    if [ "$test_name" = 'audience_http_integration_test.php' ]; then
        compose up -d --no-build --wait audience-jobs </dev/null
        status=0
        compose exec -T -u www-data -e DNR_INTEGRATION_TEST=1 -e DNR_INTEGRATION_TARGET=disposable \
            -e DNR_TEST_SOURCE_DIR=/var/www/html web php "/opt/dnr/${test_file}" </dev/null || status=$?
        compose stop audience-jobs </dev/null
        if [ "$status" -eq 0 ]; then
            compose exec -T -u www-data -e DNR_INTEGRATION_TEST=1 -e DNR_INTEGRATION_TARGET=disposable \
                web php /opt/dnr/tests/audience_ses_alert_admin_fixture.php </dev/null
            # Match the audience-ses suite: synthetic production recipients, injected fake SES client.
            compose run --rm --no-deps --entrypoint php \
                -e DNR_INTEGRATION_TEST=1 -e DNR_INTEGRATION_TARGET=disposable \
                -e DNR_OUTBOUND_EMAIL_POLICY_REQUIRED=0 \
                -e MYSQL_USER=dnrmaildispatch -e MYSQL_PASSWORD_FILE=/run/secrets/test_dispatch_password \
                -v "${DNR_MYSQL_MAIL_DISPATCH_PASSWORD_FILE:?Disposable dispatch password required}:/run/secrets/test_dispatch_password:ro" \
                web /opt/dnr/tests/audience_delivery_worker_privileges_test.php </dev/null
        fi
        return "$status"
    fi
    if [ "$test_name" = 'record_merge_privileges_integration_test.php' ]; then
        # Key rotation supplies fixture cleanup privileges and the application key;
        # business actions use the real web grants.
        compose run --rm --no-deps --entrypoint php \
            -e DNR_INTEGRATION_TEST=1 -e DNR_INTEGRATION_TARGET=disposable \
            -e DNR_TEST_SOURCE_DIR=/var/www/html \
            -e DNR_TEST_WEB_PASSWORD_FILE=/run/secrets/test_web_password \
            -v "${PWD}/src:/var/www/html:ro" \
            -v "${DNR_MYSQL_APP_PASSWORD_FILE:-${PWD}/secrets/mysql_app_password}:/run/secrets/test_web_password:ro" \
            key-rotation "/opt/dnr/${test_file}" </dev/null
        return
    fi
    if [ "$test_name" = 'reimbursement_workflow_http_integration_test.php' ] \
        || [ "$test_name" = 'reimbursement_account_name_integration_test.php' ]; then
        # Receipts created by the fixture must have the same filesystem identity as Apache.
        # Only this CLI fixture may launch the bounded receipt preview subprocess.
        compose exec -T -u www-data \
            -e DNR_INTEGRATION_TEST=1 -e DNR_INTEGRATION_TARGET=disposable \
            -e DNR_TEST_SOURCE_DIR=/var/www/html \
            web php -d disable_functions=passthru,shell_exec,system,popen "/opt/dnr/${test_file}" </dev/null
        return
    fi
    if [ "$test_name" = 'review_improvements_integration_test.php' ] || [ "$test_name" = 'data_management_integration_test.php' ] || [ "$test_name" = 'data_maintenance_integration_test.php' ] || [ "$test_name" = 'financial_tracking_integration_test.php' ]; then
        compose run --rm --no-deps --entrypoint php \
            -e DNR_INTEGRATION_TEST=1 -e DNR_INTEGRATION_TARGET=disposable \
            -e DNR_TEST_SOURCE_DIR=/var/www/html -v "${PWD}/src:/var/www/html:ro" \
            key-rotation "/opt/dnr/${test_file}" </dev/null
        return
    fi
    if [ "$test_name" = 'ai_coach_worker_integration_test.php' ]; then
        compose up -d --no-build --no-deps ai-coach-worker </dev/null
        compose exec -T -u www-data -e DNR_INTEGRATION_TEST=1 -e DNR_INTEGRATION_TARGET=disposable -e DNR_TEST_SOURCE_DIR=/var/www/html web php "/opt/dnr/${test_file}" </dev/null
        compose stop ai-coach-worker </dev/null
        return
    fi
    if [ "$test_name" = 'inbound_mailbox_sync_integration_test.php' ]; then
        # Maintenance creates/cleans fixtures; synchronization uses a separate
        # connection with the exact restricted mail-worker grants.
        compose run --rm --no-deps --entrypoint php \
            -e DNR_INTEGRATION_TEST=1 -e DNR_INTEGRATION_TARGET=disposable \
            -e DNR_TEST_SOURCE_DIR=/var/www/html \
            -e DNR_TEST_MAIL_INGEST_PASSWORD_FILE=/run/secrets/test_mail_ingest_password \
            -v "${PWD}/src:/var/www/html:ro" \
            -v "${DNR_MYSQL_MAIL_INGEST_PASSWORD_FILE:-${PWD}/secrets/mysql_mail_ingest_password}:/run/secrets/test_mail_ingest_password:ro" \
            maintenance "/opt/dnr/${test_file}" </dev/null
        return
    fi
    if [ "$test_name" = 'inbound_worker_filing_integration_test.php' ]; then
        # The fixture driver creates records as web, but files every message
        # through a separate connection using the real restricted worker account.
        compose run --rm --no-deps --entrypoint php \
            -e DNR_INTEGRATION_TEST=1 -e DNR_INTEGRATION_TARGET=disposable \
            -e DNR_TEST_SOURCE_DIR=/var/www/html \
            -e DNR_TEST_MAIL_INGEST_PASSWORD_FILE=/run/secrets/test_mail_ingest_password \
            -v "${DNR_MYSQL_MAIL_INGEST_PASSWORD_FILE:-${PWD}/secrets/mysql_mail_ingest_password}:/run/secrets/test_mail_ingest_password:ro" \
            web "/opt/dnr/${test_file}" </dev/null
        return
    fi
    if [ "$test_name" = 'presentation_slidedeck_http_integration_test.php' ]; then
        # Exercise real ingress routing, shared login sessions and the dedicated download pool.
        compose exec -T -u www-data \
            -e DNR_INTEGRATION_TEST=1 -e DNR_INTEGRATION_TARGET=disposable \
            -e DNR_TEST_SOURCE_DIR=/var/www/html -e DNR_TEST_BASE_URL=http://ingress \
            web php "/opt/dnr/${test_file}" </dev/null
        return
    fi
    if [ "$test_name" = 'ai_coach_http_integration_test.php' ] \
        || [ "$test_name" = 'restore_session_http_integration_test.php' ] \
        || [ "$test_name" = 'audience_ai_terminal_http_integration_test.php' ] \
        || [ "$test_name" = 'audience_notification_history_http_integration_test.php' ] \
        || [ "$test_name" = 'audience_notes_http_integration_test.php' ] \
        || [ "$test_name" = 'audience_workspace_performance_http_integration_test.php' ] \
        || [ "$test_name" = 'audience_public_security_http_integration_test.php' ] \
        || [ "$test_name" = 'bulk_delete_http_integration_test.php' ] \
        || [ "$test_name" = 'admin_user_profile_http_integration_test.php' ] \
        || [ "$test_name" = 'mandatory_two_factor_http_integration_test.php' ] \
        || [ "$test_name" = 'email_templates_http_integration_test.php' ] \
        || [ "$test_name" = 'standard_task_generation_http_integration_test.php' ] \
        || [ "$test_name" = 'short_links_http_integration_test.php' ] \
        || [ "$test_name" = 'presentation_slidedeck_http_integration_test.php' ] \
        || [ "$test_name" = 'calendar_subscription_content_http_integration_test.php' ] \
        || [ "$test_name" = 'presentation_stats_reset_http_integration_test.php' ] \
        || [ "$test_name" = 'network_statistics_reset_http_integration_test.php' ] \
        || [ "$test_name" = 'media_http_integration_test.php' ] \
        || [ "$test_name" = 'speaker_custom_links_http_integration_test.php' ] \
        || [ "$test_name" = 'speaker_http_integration_test.php' ] \
        || [ "$test_name" = 'engagement_contacts_http_integration_test.php' ] \
        || [ "$test_name" = 'contact_affiliation_http_integration_test.php' ] \
        || [ "$test_name" = 'inquiry_relationship_search_http_integration_test.php' ] \
        || [ "$test_name" = 'uiux_workflow_http_integration_test.php' ] \
        || [ "$test_name" = 'task_archiving_http_integration_test.php' ] \
        || [ "$test_name" = 'parent_archived_tasks_http_integration_test.php' ] \
        || [ "$test_name" = 'booking_inquiry_archive_http_integration_test.php' ] \
        || [ "$test_name" = 'record_workspace_integration_test.php' ] \
        || [ "$test_name" = 'review_regressions_http_integration_test.php' ]; then
        # CLI fixtures share Apache's session directory and filesystem identity.
        compose exec -T -u www-data \
            -e DNR_INTEGRATION_TEST=1 -e DNR_INTEGRATION_TARGET=disposable \
            -e DNR_TEST_SOURCE_DIR=/var/www/html -e DNR_TEST_BASE_URL=http://127.0.0.1 \
            web php "/opt/dnr/${test_file}" </dev/null
        return
    fi
    if [ "$test_name" = 'mail_worker_bootstrap_integration_test.php' ]; then
        # Allow the disposable test driver to launch PHP; child workers retain
        # the image's normal disabled-functions policy.
        compose exec -T \
            -e DNR_INTEGRATION_TEST=1 -e DNR_INTEGRATION_TARGET=disposable \
            web php -d disable_functions= "/opt/dnr/${test_file}" </dev/null
        return
    fi
    if storage_suite "$test_name"; then
        isolated_project="dnr-backup-test-$(date +%s)-$$"
        trap cleanup_isolated_backup EXIT HUP INT TERM

        compose_isolated up -d --wait db </dev/null
        compose_isolated run --rm --no-deps migrator </dev/null
        compose_isolated run --rm --no-deps --entrypoint php \
            -e DNR_INTEGRATION_TEST=1 \
            -e DNR_INTEGRATION_TARGET=disposable \
            -e DNR_DESTRUCTIVE_BACKUP_TEST=isolated-restore \
            -e DNR_TEST_SOURCE_DIR=/var/www/html \
            -v "${PWD}/src:/var/www/html:ro" \
            maintenance "/opt/dnr/${test_file}" </dev/null
        if [ "$test_name" = 'database_backup_integration_test.php' ]; then
            # Exercise streamed export and disk-backed restore above the former 2 GiB cap.
            set --
            if [ -n "${DNR_INTEGRATION_BACKUP_WORK:-}" ]; then
                set -- -v "$DNR_INTEGRATION_BACKUP_WORK:/var/lib/dnr/backup-work"
            fi
            compose_isolated run --rm --no-deps --entrypoint php "$@" \
                -e DNR_INTEGRATION_TARGET=disposable \
                -e DNR_DESTRUCTIVE_BACKUP_TEST=isolated-restore -e DNR_LARGE_BACKUP_TEST=1 \
                -e TMPDIR=/var/lib/dnr/files \
                -e DNR_TEST_SOURCE_DIR=/var/www/html \
                -v "${PWD}/src:/var/www/html:ro" \
                maintenance /opt/dnr/tests/large_backup_capacity_test.php </dev/null
        fi
        cleanup_isolated_backup
        trap - EXIT HUP INT TERM
        return
    fi
    if [ "$test_name" = 'task_notification_reconciliation_integration_test.php' ]; then
        # The administrator HTTP fixture shares Apache's session ownership;
        # delivery fixtures use only the separate disposable dispatch identity.
        compose exec -T -u www-data \
            -e DNR_INTEGRATION_TEST=1 -e DNR_INTEGRATION_TARGET=disposable \
            -e DNR_TEST_SOURCE_DIR=/var/www/html \
            -e DNR_TEST_MAIL_DISPATCH_PASSWORD_FILE=/run/secrets/test_dispatch_password \
            web php "/opt/dnr/${test_file}" </dev/null
        return
    fi
    if [ "$test_name" = 'task_notifications_integration_test.php' ]; then
        # Fixtures use maintenance; scheduling exercises the restricted mail account.
        compose run --rm --no-deps --entrypoint php \
            -e DNR_INTEGRATION_TEST=1 -e DNR_INTEGRATION_TARGET=disposable \
            -e DNR_TEST_SOURCE_DIR=/var/www/html \
            -e DNR_TEST_MAIL_DISPATCH_PASSWORD_FILE=/run/secrets/test_mail_dispatch_password \
            -v "${PWD}/src:/var/www/html:ro" \
            -v "${DNR_MYSQL_MAIL_DISPATCH_PASSWORD_FILE:-${PWD}/secrets/mysql_mail_dispatch_password}:/run/secrets/test_mail_dispatch_password:ro" \
            maintenance "/opt/dnr/${test_file}" </dev/null
        return
    fi
    if [ "$test_name" = 'notes_cache_http_integration_test.php' ] \
        || [ "$test_name" = 'notes_cache_integration_test.php' ] \
        || [ "$test_name" = 'map_retry_http_integration_test.php' ] \
        || [ "$test_name" = 'email_outbox_worker_integration_test.php' ] \
        || [ "$test_name" = 'engagement_email_integration_test.php' ] \
        || [ "$test_name" = 'operational_retention_integration_test.php' ]; then
        compose run --rm --no-deps --entrypoint php \
            -e DNR_INTEGRATION_TEST=1 \
            -e DNR_INTEGRATION_TARGET=disposable \
            -e DNR_TEST_SOURCE_DIR=/var/www/html \
            -v "${PWD}/src:/var/www/html:ro" \
            maintenance "/opt/dnr/${test_file}" </dev/null
        return
    fi
    if [ "$test_name" = 'geocoder_worker_integration_test.php' ]; then
        compose run --rm --no-deps --entrypoint php \
            -e DNR_INTEGRATION_TEST=1 \
            -e DNR_INTEGRATION_TARGET=disposable \
            -e DNR_TEST_SOURCE_DIR=/var/www/html \
            geocoder "/opt/dnr/${test_file}" </dev/null
        return
    fi

    compose exec -T \
        -e DNR_INTEGRATION_TEST=1 \
        -e DNR_INTEGRATION_TARGET=disposable \
        -e DNR_TEST_SOURCE_DIR=/var/www/html \
        web php "/opt/dnr/${test_file}" </dev/null
}

# Run each suite with fail-fast semantics, but collect failures across suites so
# one regression does not hide the remaining release blockers.
failed_suites=
while IFS= read -r test_file; do
    set +e
    (set -e; run_integration_suite "$test_file")
    suite_status=$?
    set -e
    if [ "$suite_status" -ne 0 ]; then
        failed_suites="$failed_suites $(basename "$test_file")"
        echo "FAILED: $(basename "$test_file")" >&2
    fi
done <<EOF
$integration_test_files
EOF
if [ -n "$failed_suites" ]; then
    echo "Integration suites failed:$failed_suites" >&2
    exit 1
fi

# Shared-fixture checks run once in the database job or the complete local run.
if [ "$group" = storage ]; then exit 0; fi
# Verify the real parser identity has only the account columns routing needs.
compose run --rm --no-deps --entrypoint php \
    -e DNR_INBOUND_PRIVILEGE_TEST=1 -e DNR_INTEGRATION_TARGET=disposable \
    -e DNR_TEST_SOURCE_DIR=/var/www/html -v "${PWD}/tests:/opt/dnr/tests:ro" \
    mail-ingest /opt/dnr/tests/inbound_email_privileges_test.php
