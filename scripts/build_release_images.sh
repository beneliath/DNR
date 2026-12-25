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
    printf '%s\n' "$output" >&2
    # One interrupted layer upload can be resumed only while the commit tag is absent.
    case "$output" in
        'failed to copy: failed to do request: Put "https://ghcr.io/v2/'"$registry_repository/$kind/blobs/upload"*': use of closed network connection') ;;
        *) return 1 ;;
    esac
    sleep 3
    if python3 scripts/ci_fetch.py docker manifest inspect "$image" > /dev/null; then
        echo "Refusing to overwrite an existing image: $image" >&2
        return 1
    else
        [ "$?" -eq 44 ] || return 1
    fi
    echo "Retrying interrupted layer upload for $image" >&2
    docker push "$image"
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
        [ "$?" -eq 44 ] || exit 1
        docker build --platform linux/amd64 --file "$dockerfile" --tag "$image" \
            --label "org.opencontainers.image.revision=$GITHUB_SHA" \
            --label "org.opencontainers.image.version=$version" \
            --label "org.opencontainers.image.source=https://github.com/$GITHUB_REPOSITORY" \
            --build-arg "DNR_BUILD_COMMIT=$GITHUB_SHA" \
            --build-arg "DNR_BUILD_TIMESTAMP=$build_timestamp" .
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
failed=0
wait "$bridge_pid" || failed=1
wait "$core_pid" || failed=1
[ "$failed" -eq 0 ] || exit 1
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
