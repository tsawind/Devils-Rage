#!/usr/bin/env bash
# Devil's Rage: put the mapper image GitHub built on the server (28 Dec: the server doesn't build
# any more, so no 14 GB of free disk, no stopped SeAT, and the mapper is only away while its
# containers restart, about a minute).
#
# Run by gate.sh for the "Server" workflow's deploy-mapper. Reads one line from stdin:
#   <commit> <registry user> <registry token>
# The token is the workflow run's own: it ends with the run and is never written to disk here
# outside a folder that's removed at the end.
set -euo pipefail

STACK="$HOME/wormholesystems-containers"
REPO="$STACK/wormhole-systems"
SOURCE=ghcr.io/tsawind/devils-rage-mapper
IMAGE=wormhole-systems:production
PREVIOUS=wormhole-systems:previous
MIN_FREE_GB=4
C=(docker compose -f docker-compose.yml -f docker-compose.prod.yml -f docker-compose.discord.yml)

free_gb() { df --output=avail -BG / | tail -1 | tr -dc '0-9'; }

IFS=' ' read -r -t 20 COMMIT REGISTRY_USER REGISTRY_TOKEN || true
USER_LIKE='^[][A-Za-z0-9_.-]+$'
if ! [[ "${COMMIT:-}" =~ ^[0-9a-f]{40}$ && "${REGISTRY_USER:-}" =~ $USER_LIKE && -n "${REGISTRY_TOKEN:-}" ]]; then
    echo "!! No commit or pass came along: run this from the Server workflow."
    exit 1
fi

cd "$REPO" && git pull --ff-only | tail -n 1
cp devilsrage/mapper/docker-compose.discord.yml "$STACK/"

docker image prune -f >/dev/null
echo "== Free disk: $(free_gb) GB"
if [ "$(free_gb)" -lt "$MIN_FREE_GB" ]; then
    echo "!! Less than $MIN_FREE_GB GB free: not fetching the new image. The mapper runs on as it was."
    exit 1
fi

PASS_DIR="$(mktemp -d)"
trap 'rm -rf "$PASS_DIR"' EXIT
export DOCKER_CONFIG="$PASS_DIR"
printf '%s' "$REGISTRY_TOKEN" | docker login ghcr.io -u "$REGISTRY_USER" --password-stdin >/dev/null 2>&1 || { echo "!! GitHub's registry refused the pass."; exit 1; }
echo "== Fetching the image of ${COMMIT:0:7}"
docker pull -q "$SOURCE:$COMMIT"
rm -rf "$PASS_DIR"
unset DOCKER_CONFIG

cd "$STACK"
docker image inspect "$IMAGE" >/dev/null 2>&1 && docker tag "$IMAGE" "$PREVIOUS"
docker tag "$SOURCE:$COMMIT" "$IMAGE"
docker image rm "$SOURCE:$COMMIT" >/dev/null 2>&1 || true

echo "== Starting (it migrates the database as it starts)"
if ! "${C[@]}" up -d --no-build 2>&1 | tail -n 15; then
    echo "!! It didn't start. Putting the version before back."
    if docker image inspect "$PREVIOUS" >/dev/null 2>&1; then
        docker tag "$PREVIOUS" "$IMAGE"
        "${C[@]}" up -d --no-build 2>&1 | tail -n 15
    fi
    exit 1
fi
"${C[@]}" exec -T app php artisan migrate --force </dev/null | tail -n 5
# Locks a task held as the old scheduler stopped (they'd keep it waiting for up to a day). 29 Dec:
# killed once (137) while the scheduler was still starting: tried again, and it never ends the deploy.
cleared=no
for _ in 1 2 3 4 5 6; do
    if "${C[@]}" exec -T scheduler php artisan schedule:clear-cache </dev/null; then
        cleared=yes
        break
    fi
    sleep 10
done
echo "== Scheduler locks cleared: $cleared"

# The version before stays (docker tag wormhole-systems:previous wormhole-systems:production, then
# up -d); older ones go.
docker image prune -f >/dev/null
echo "== Mapper is on ${COMMIT:0:7}. PHP $("${C[@]}" exec -T app php -r 'echo PHP_VERSION;' </dev/null 2>/dev/null || echo unknown)"
echo "== Done. Free disk: $(free_gb) GB"
