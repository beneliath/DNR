#!/bin/sh
set -eu

project_directory=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)

usage() {
    cat <<'EOF'
Usage:
  scripts/compose_with_provenance.sh development [COMPOSE_ARGUMENTS...]
  scripts/compose_with_provenance.sh development-mail [COMPOSE_ARGUMENTS...]
  scripts/compose_with_provenance.sh development-smtp [COMPOSE_ARGUMENTS...]
  scripts/compose_with_provenance.sh development-smtp-ca [COMPOSE_ARGUMENTS...]
  scripts/compose_with_provenance.sh development-mail-smtp [COMPOSE_ARGUMENTS...]
  scripts/compose_with_provenance.sh development-mail-smtp-ca [COMPOSE_ARGUMENTS...]
  scripts/compose_with_provenance.sh development-mattermost [COMPOSE_ARGUMENTS...]
  scripts/compose_with_provenance.sh production [COMPOSE_ARGUMENTS...]
  scripts/compose_with_provenance.sh production-mail [COMPOSE_ARGUMENTS...]
  scripts/compose_with_provenance.sh production-smtp [COMPOSE_ARGUMENTS...]
  scripts/compose_with_provenance.sh production-smtp-ca [COMPOSE_ARGUMENTS...]
  scripts/compose_with_provenance.sh production-mail-smtp [COMPOSE_ARGUMENTS...]
  scripts/compose_with_provenance.sh production-mail-smtp-ca [COMPOSE_ARGUMENTS...]
  scripts/compose_with_provenance.sh production-mattermost [COMPOSE_ARGUMENTS...]
  scripts/compose_with_provenance.sh production-ubuntu [COMPOSE_ARGUMENTS...]
  scripts/compose_with_provenance.sh production-ubuntu-mattermost [COMPOSE_ARGUMENTS...]
  scripts/compose_with_provenance.sh production-ubuntu-proton [COMPOSE_ARGUMENTS...]
  scripts/compose_with_provenance.sh production-ubuntu-proton-mattermost [COMPOSE_ARGUMENTS...]
  scripts/compose_with_provenance.sh --print-metadata

With no arguments, development builds locally; production requires DNR_APP_IMAGE and uses --no-build.
EOF
}

build_commit=${DNR_BUILD_COMMIT:-}
build_timestamp=${DNR_BUILD_TIMESTAMP:-}

if [ -n "$build_commit" ] || [ -n "$build_timestamp" ]; then
    if [ -z "$build_commit" ] || [ -z "$build_timestamp" ]; then
        echo "DNR_BUILD_COMMIT and DNR_BUILD_TIMESTAMP must be supplied together." >&2
        exit 1
    fi
else
    command -v git >/dev/null 2>&1 || {
        echo "Git is required when build provenance is not supplied by the environment." >&2
        exit 1
    }
    git -C "$project_directory" rev-parse --is-inside-work-tree >/dev/null 2>&1 || {
        echo "The project must be a Git worktree when build provenance is not supplied." >&2
        exit 1
    }
    if [ -n "$(git -C "$project_directory" status --porcelain --untracked-files=normal)" ]; then
        echo "Refusing to build with uncommitted files because the footer commit would be misleading." >&2
        echo "Commit or stash the changes, or supply explicit DNR_BUILD_COMMIT and DNR_BUILD_TIMESTAMP values in CI." >&2
        exit 1
    fi
    build_commit=$(git -C "$project_directory" rev-parse --verify HEAD)
    build_timestamp=$(
        TZ=UTC git -C "$project_directory" show -s \
            --date='format-local:%Y-%m-%dT%H:%M:%SZ' \
            --format='%cd' HEAD
    )
fi

printf '%s\n' "$build_commit" | grep -Eq '^[0-9A-Fa-f]{40}$' || {
    echo "DNR_BUILD_COMMIT must be a complete 40-character Git commit hash." >&2
    exit 1
}
printf '%s\n' "$build_timestamp" | grep -Eq '^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z$' || {
    echo "DNR_BUILD_TIMESTAMP must use UTC format YYYY-MM-DDTHH:MM:SSZ." >&2
    exit 1
}

export DNR_BUILD_COMMIT=$build_commit
export DNR_BUILD_TIMESTAMP=$build_timestamp

if [ "${1:-}" = "--print-metadata" ]; then
    printf 'DNR_BUILD_COMMIT=%s\nDNR_BUILD_TIMESTAMP=%s\n' \
        "$DNR_BUILD_COMMIT" "$DNR_BUILD_TIMESTAMP"
    exit 0
fi

mode=${1:-}
if [ -z "$mode" ]; then
    usage >&2
    exit 2
fi
shift
if [ "$#" -eq 0 ]; then
    case "$mode" in
        production*|prod*)
            case "${DNR_APP_IMAGE:-}" in *@sha256:*) ;; *) echo 'Production requires a qualified image digest.' >&2; exit 1 ;; esac
            set -- up -d --no-build ;;
        *) set -- up -d --build ;;
    esac
fi

command -v docker >/dev/null 2>&1 || {
    echo "Docker is required." >&2
    exit 1
}

printf 'DNR build provenance: %.7s at %s\n' "$DNR_BUILD_COMMIT" "$DNR_BUILD_TIMESTAMP"
cd "$project_directory"
# Prepared once by the operator; retained across every later production release.
# An explicitly selected missing overlay is an error, never a silent fallback.
account_overlay=${DNR_ACCOUNT_PRIMARY_OVERLAY_FILE:-$project_directory/var/deployment/account-production/primary.compose.json}
case "$mode" in
    production*|prod*)
        if [ -n "${DNR_ACCOUNT_PRIMARY_OVERLAY_FILE:-}" ] && [ ! -s "$account_overlay" ]; then
            echo 'The configured Account overlay is missing.' >&2; exit 1
        fi
        if [ -s "$account_overlay" ]; then
            if [ -s "${DNR_CLOUDFLARE_PURGE_TOKEN_FILE:-$project_directory/secrets/cloudflare_purge_token}" ]; then
                account_cache_overlay=$(dirname "$account_overlay")/notes-cache.compose.json
                [ -s "$account_cache_overlay" ] || { echo 'Account notes-cache overlay is missing.' >&2; exit 1; }
                set -- -f "$account_cache_overlay" "$@"
            fi
            set -- -f "$account_overlay" "$@"
        fi
        ;;
esac
# A provisioned key opts this host into worldwide lookups on every deployment.
# The secret stays in its file; only the worker receives the Compose mount.
geocoder_provider=${DNR_GEOCODER_PROVIDER:-auto}
geoapify_key_file=${DNR_GEOAPIFY_API_KEY_FILE:-$project_directory/secrets/geoapify_api_key}
case "$geocoder_provider" in
    auto)
        if [ -s "$geoapify_key_file" ]; then geocoder_provider=geoapify; fi
        ;;
    geoapify|nominatim) ;;
    *) echo 'DNR_GEOCODER_PROVIDER must be geoapify, nominatim, or auto.' >&2; exit 1 ;;
esac
if [ "$geocoder_provider" = geoapify ]; then
    [ -s "$geoapify_key_file" ] || { echo 'A nonempty Geoapify key file is required.' >&2; exit 1; }
    set -- -f docker-compose.geoapify.yaml "$@"
fi
# A browser-restricted Amazon Location key opts this host into Amazon maps.
map_provider=${DNR_MAP_PROVIDER:-auto}
amazon_map_key_file=${DNR_MAP_AMAZON_API_KEY_FILE:-$project_directory/secrets/amazon_location_api_key}
case "$map_provider" in
    auto)
        if [ -s "$amazon_map_key_file" ]; then map_provider=amazon; fi
        ;;
    amazon|openstreetmap) ;;
    *) echo 'DNR_MAP_PROVIDER must be amazon, openstreetmap, or auto.' >&2; exit 1 ;;
esac
if [ "$map_provider" = amazon ]; then
    [ -s "$amazon_map_key_file" ] || { echo 'A nonempty Amazon Location map key file is required.' >&2; exit 1; }
    set -- -f docker-compose.amazon-maps.yaml "$@"
fi
# A provisioned purge token opts the host into managed speaker-note caching.
# Never enable edge caching without the worker's zone ID and durable retries.
cloudflare_token_file=${DNR_CLOUDFLARE_PURGE_TOKEN_FILE:-$project_directory/secrets/cloudflare_purge_token}
cloudflare_zone_file=${DNR_CLOUDFLARE_ZONE_ID_FILE:-$project_directory/secrets/cloudflare_zone_id}
if [ -s "$cloudflare_token_file" ]; then
    [ -s "$cloudflare_zone_file" ] || { echo 'Cloudflare caching requires the zone ID file.' >&2; exit 1; }
    export DNR_CLOUDFLARE_PURGE_TOKEN_FILE=$cloudflare_token_file
    export DNR_CLOUDFLARE_ZONE_ID_FILE=$cloudflare_zone_file
    set -- -f docker-compose.cloudflare.yaml "$@"
fi
# A provisioned tunnel identity opts this host into ai coach on every release.
# The key is never mounted into web or database workers.
coach_compose_environment=$(docker compose -f docker-compose.yaml config --environment)
case "$mode" in
    production-ubuntu-proton*|prod-ubuntu-proton*)
        # A second login opts in only on the host that owns the correspondence account.
        correspondence_user=$(printf '%s\n' "$coach_compose_environment" | sed -n 's/^DNR_CORRESPONDENCE_IMAP_USERNAME=//p')
        donor_file=$(printf '%s\n' "$coach_compose_environment" | sed -n 's/^DNR_DONOR_CORRESPONDENCE_FILE=//p')
        if [ -n "$donor_file" ]; then
            [ -n "$correspondence_user" ] || { echo 'Donor mail requires the correspondence Bridge.' >&2; exit 1; }
            [ -s "$donor_file" ] || { echo 'The private donor correspondence file is missing or empty.' >&2; exit 1; }
            set -- -f docker-compose.donor-correspondence.yaml "$@"
        fi
        if [ -n "$correspondence_user" ]; then
            set -- --profile correspondence "$@"
        fi
        ;;
esac
coach_key_file=$(printf '%s\n' "$coach_compose_environment" | sed -n 's/^DNR_AI_COACH_SSH_KEY_FILE=//p')
coach_hosts_file=$(printf '%s\n' "$coach_compose_environment" | sed -n 's/^DNR_AI_COACH_KNOWN_HOSTS_FILE=//p')
unset coach_compose_environment
coach_key_file=${DNR_AI_COACH_SSH_KEY_FILE:-${coach_key_file:-$project_directory/secrets/ai_coach_ssh_key}}
coach_hosts_file=${DNR_AI_COACH_KNOWN_HOSTS_FILE:-${coach_hosts_file:-$project_directory/secrets/ai_coach_known_hosts}}
if [ -s "$coach_key_file" ]; then
    [ -s "$coach_hosts_file" ] || { echo 'ai coach requires pinned SSH known hosts.' >&2; exit 1; }
    export DNR_AI_COACH_SSH_KEY_FILE=$coach_key_file
    export DNR_AI_COACH_KNOWN_HOSTS_FILE=$coach_hosts_file
    set -- --profile coach -f docker-compose.ai-coach.yaml "$@"
fi
# Reimbursement receipt previews are part of every production application release.
case "$mode" in
    production*|prod*)
        export DNR_DOCUMENT_SCANNING=1
        export DNR_OUTBOUND_EMAIL_POLICY_DEFAULT=0
        set -- --profile reimbursements --profile scanning "$@" ;;
esac
case "$mode" in
    development*"-smtp"*|dev*"-smtp"*) set -- -f docker-compose.dev-smtp.yaml "$@" ;;
esac
case "$mode" in
    development|dev)
        exec docker compose \
            -f docker-compose.yaml \
            -f docker-compose.dev.yaml \
            "$@"
        ;;
    development-mail|dev-mail)
        exec docker compose \
            -f docker-compose.yaml \
            -f docker-compose.dev.yaml \
            -f docker-compose.mail.yaml \
            "$@"
        ;;
    development-smtp|dev-smtp)
        exec docker compose \
            -f docker-compose.yaml \
            -f docker-compose.dev.yaml \
            -f docker-compose.smtp.yaml \
            "$@"
        ;;
    development-smtp-ca|dev-smtp-ca)
        exec docker compose \
            -f docker-compose.yaml \
            -f docker-compose.dev.yaml \
            -f docker-compose.smtp.yaml \
            -f docker-compose.smtp-ca.yaml \
            "$@"
        ;;
    development-mail-smtp|dev-mail-smtp)
        exec docker compose \
            -f docker-compose.yaml \
            -f docker-compose.dev.yaml \
            -f docker-compose.mail.yaml \
            -f docker-compose.smtp.yaml \
            "$@"
        ;;
    development-mail-smtp-ca|dev-mail-smtp-ca)
        exec docker compose \
            -f docker-compose.yaml \
            -f docker-compose.dev.yaml \
            -f docker-compose.mail.yaml \
            -f docker-compose.smtp.yaml \
            -f docker-compose.smtp-ca.yaml \
            "$@"
        ;;
    development-mattermost|dev-mattermost)
        exec docker compose \
            -f docker-compose.yaml \
            -f docker-compose.dev.yaml \
            -f docker-compose.mattermost.yaml \
            "$@"
        ;;
    production|prod)
        exec docker compose -f docker-compose.yaml "$@"
        ;;
    production-mail|prod-mail)
        exec docker compose \
            -f docker-compose.yaml \
            -f docker-compose.mail.yaml \
            "$@"
        ;;
    production-smtp|prod-smtp)
        exec docker compose \
            -f docker-compose.yaml \
            -f docker-compose.smtp.yaml \
            "$@"
        ;;
    production-smtp-ca|prod-smtp-ca)
        exec docker compose \
            -f docker-compose.yaml \
            -f docker-compose.smtp.yaml \
            -f docker-compose.smtp-ca.yaml \
            "$@"
        ;;
    production-mail-smtp|prod-mail-smtp)
        exec docker compose \
            -f docker-compose.yaml \
            -f docker-compose.mail.yaml \
            -f docker-compose.smtp.yaml \
            "$@"
        ;;
    production-mail-smtp-ca|prod-mail-smtp-ca)
        exec docker compose \
            -f docker-compose.yaml \
            -f docker-compose.mail.yaml \
            -f docker-compose.smtp.yaml \
            -f docker-compose.smtp-ca.yaml \
            "$@"
        ;;
    production-mattermost|prod-mattermost)
        exec docker compose \
            -f docker-compose.yaml \
            -f docker-compose.mattermost.yaml \
            "$@"
        ;;
    production-ubuntu|prod-ubuntu)
        exec docker compose \
            -f docker-compose.yaml \
            -f docker-compose.ubuntu.yaml \
            "$@"
        ;;
    production-ubuntu-mattermost|prod-ubuntu-mattermost)
        exec docker compose \
            -f docker-compose.yaml \
            -f docker-compose.ubuntu.yaml \
            -f docker-compose.mattermost.yaml \
            "$@"
        ;;
    production-ubuntu-proton|prod-ubuntu-proton)
        exec docker compose \
            -f docker-compose.yaml \
            -f docker-compose.mail.yaml \
            -f docker-compose.smtp.yaml \
            -f docker-compose.proton-bridge.yaml \
            -f docker-compose.ubuntu.yaml \
            "$@"
        ;;
    production-ubuntu-proton-mattermost|prod-ubuntu-proton-mattermost)
        exec docker compose \
            -f docker-compose.yaml \
            -f docker-compose.mail.yaml \
            -f docker-compose.smtp.yaml \
            -f docker-compose.proton-bridge.yaml \
            -f docker-compose.ubuntu.yaml \
            -f docker-compose.mattermost.yaml \
            "$@"
        ;;
    *)
        usage >&2
        exit 2
        ;;
esac
