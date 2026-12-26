#!/bin/sh
set -eu
# This job may publish candidates; only its successful CI artifact qualifies them.
: "${GITHUB_REPOSITORY:?}" "${GITHUB_SHA:?}"
[ "$(git rev-parse HEAD)" = "$GITHUB_SHA" ]
registry_repository=$(printf '%s' "$GITHUB_REPOSITORY" | tr '[:upper:]' '[:lower:]')
version=$(cat VERSION)
build_timestamp=$(python3 scripts/release_timestamp.py "$(git show -s --format=%cI "$GITHUB_SHA")")
mkdir -p release
push_candidate() {
    if output=$(docker push --quiet "$image" 2>&1); then
        printf '%s\n' "$output"
        return 0
    fi
    # Avoid echoing registry upload URLs with their query parameters.
    if ! printf '%s\n' "$output" | python3 scripts/ci_fetch.py --interrupted-layer "$registry_repository/$kind"; then
        echo "Image upload failed for $image. No safe layer retry." >&2
        return 1
    fi
    sleep 3
    if python3 scripts/ci_fetch.py docker manifest inspect "$image" > /dev/null; then
        echo "Refusing to overwrite an existing image: $image" >&2
        return 1
    else
        case "$?" in 44) ;; 75) return 75 ;; *) return 1 ;; esac
    fi
    echo "Retrying interrupted layer upload for $image" >&2
    if output=$(docker push --quiet "$image" 2>&1); then
        printf '%s\n' "$output"
        return 0
    fi
    echo "Image upload failed for $image after one retry." >&2
    if printf '%s\n' "$output" | python3 scripts/ci_fetch.py --interrupted-layer "$registry_repository/$kind"; then
        return 75
    fi
    return 1
}

build_image() {
    kind=$1
    image="ghcr.io/$registry_repository/$kind:$GITHUB_SHA"
    case "$kind" in
        app) dockerfile=Dockerfile ;;
        ingress) dockerfile=docker/ingress.Dockerfile ;;
        bridge) dockerfile=docker/proton-bridge.Dockerfile ;;
        database) dockerfile=docker/mysql.Dockerfile ;;
        scanner) dockerfile=docker/document-scanner.Dockerfile ;;
    esac
    if python3 scripts/ci_fetch.py docker manifest inspect "$image" > /dev/null; then
        echo "Reusing $image"
    else
        # Only an explicit missing-manifest result permits building this tag.
        case "$?" in 44) ;; 75) exit 75 ;; *) exit 1 ;; esac
        docker build --platform linux/amd64 --file "$dockerfile" --tag "$image" \
            --label "org.opencontainers.image.revision=$GITHUB_SHA" \
            --label "org.opencontainers.image.version=$version" \
            --label "org.opencontainers.image.source=https://github.com/$GITHUB_REPOSITORY" \
            --build-arg "DNR_BUILD_COMMIT=$GITHUB_SHA" \
            --build-arg "DNR_BUILD_TIMESTAMP=$build_timestamp" . || exit 1
        push_candidate
    fi
    python3 scripts/ci_fetch.py docker pull "$image"
    identity=$(docker inspect --format '{{index .Config.Labels "org.opencontainers.image.revision"}} {{index .Config.Labels "org.opencontainers.image.version"}} {{.Os}}/{{.Architecture}}' "$image")
    [ "$identity" = "$GITHUB_SHA $version linux/amd64" ] || { echo "Unexpected image identity for $kind" >&2; exit 1; }
    docker inspect --format '{{index .RepoDigests 0}}' "$image" > "release/$kind.digest"
}

# The Bridge build takes about as long as the other four combined. Keep two
# workers on this runner and require both before writing a shared inventory.
build_image bridge &
bridge_pid=$!
(for target in app ingress database scanner; do build_image "$target"; done) &
core_pid=$!
bridge_status=0
core_status=0
wait "$bridge_pid" || bridge_status=$?
wait "$core_pid" || core_status=$?
case "$bridge_status/$core_status" in
    0/0) ;;
    75/0|0/75|75/75)
        # Explicit evidence for one operator-initiated retry. Never infer it from a log substring.
        echo "Temporary registry transfer failure for $GITHUB_SHA" >&2
        exit 1 ;;
    *) exit 1 ;;
esac
python3 - "$registry_repository" <<'PY'
import json
import re
import sys
from pathlib import Path
p = Path('release')
images = {kind: (p / (kind + '.digest')).read_text().strip() for kind in ('app', 'ingress', 'bridge', 'database', 'scanner')}
for kind, image in images.items():
    if not re.fullmatch(re.escape(f'ghcr.io/{sys.argv[1]}/{kind}') + '@sha256:[0-9a-f]{64}', image):
        raise ValueError('Unexpected repository or digest for ' + kind)
(p / 'images.json').write_text(json.dumps(images, indent=2) + '\n')
with open('release/images.env', 'w') as env:
    for kind, image in images.items(): env.write(f'DNR_{kind.upper()}_IMAGE={image}\n')
PY
