#!/bin/sh
set -eu

project_directory=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)

usage() {
    cat <<'EOF'
Usage:
  scripts/proton_bridge_cli.sh configure
  scripts/proton_bridge_cli.sh configure-correspondence
  scripts/proton_bridge_cli.sh start-correspondence
  scripts/proton_bridge_cli.sh status-correspondence
  scripts/proton_bridge_cli.sh status
  scripts/proton_bridge_cli.sh logs
  scripts/proton_bridge_cli.sh version

The configure command stops the Bridge and inbound worker, then opens Proton's
interactive CLI. Use "login", "updates autoupdates disable", "info", and
"exit". Copy only the generated Bridge IMAP password to secrets/imap_password.

For Audience correspondence, use configure-correspondence instead. It opens a
separate Bridge and never stops the gateway. Keep its generated IMAP password
in secrets/correspondence_imap_password and set DNR_CORRESPONDENCE_IMAP_USERNAME.
EOF
}

compose() {
    docker compose \
        -f docker-compose.yaml \
        -f docker-compose.mail.yaml \
        -f docker-compose.smtp.yaml \
        -f docker-compose.proton-bridge.yaml \
        "$@"
}

# Reuse the running release images. Never rebuild the production gateway to add a login.
running_image() {
    container_id=$(compose ps -q "$1")
    [ -n "$container_id" ] || { echo "Expected a running $1 service." >&2; exit 1; }
    docker inspect --format '{{.Config.Image}}' "$container_id"
}

correspondence_compose() {
    sh scripts/compose_with_provenance.sh production-ubuntu-proton-mattermost "$@"
}

command -v docker >/dev/null 2>&1 || {
    echo 'Docker is required.' >&2
    exit 1
}

cd "$project_directory"
case "${1:-}" in
    configure-correspondence|start-correspondence|status-correspondence)
        DNR_BRIDGE_IMAGE=$(running_image proton-bridge)
        DNR_APP_IMAGE=$(running_image web)
        DNR_INGRESS_IMAGE=$(running_image ingress)
        export DNR_BRIDGE_IMAGE DNR_APP_IMAGE DNR_INGRESS_IMAGE
        ;;
esac
case "${1:-}" in
    configure-correspondence)
        if [ -n "$(compose --profile correspondence ps -q correspondence-bridge)" ]; then
            echo 'The correspondence Bridge is already running. Do not open its cache twice.' >&2
            exit 1
        fi
        correspondence_compose --profile correspondence run --rm --no-deps --pull never correspondence-bridge --cli
        ;;
    start-correspondence)
        if ! correspondence_compose config --services | grep -qx 'correspondence-ingest'; then
            echo 'Configure the separate correspondence IMAP login first.' >&2
            exit 1
        fi
        correspondence_compose up -d --no-build --no-deps --wait correspondence-bridge
        correspondence_compose up -d --no-build --no-deps --wait correspondence-ingest
        ;;
    status-correspondence)
        correspondence_compose --profile correspondence ps correspondence-bridge correspondence-ingest
        ;;
    configure)
        compose stop mail-ingest proton-bridge
        compose build proton-bridge
        exec docker compose \
            -f docker-compose.yaml \
            -f docker-compose.mail.yaml \
            -f docker-compose.smtp.yaml \
            -f docker-compose.proton-bridge.yaml \
            run --rm --no-deps proton-bridge --cli
        ;;
    status)
        compose ps proton-bridge mail-ingest mail-dispatch
        ;;
    logs)
        compose logs --tail=200 proton-bridge mail-ingest mail-dispatch
        ;;
    version)
        compose run --rm --no-deps proton-bridge --version
        ;;
    *)
        usage >&2
        exit 2
        ;;
esac
