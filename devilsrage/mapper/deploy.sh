#!/usr/bin/env bash
# Devil's Rage: rebuild and restart the mapper in one go.
#   bash ~/wormholesystems-containers/wormhole-systems/devilsrage/mapper/deploy.sh
# Pulls the code, clears old Docker images and build cache (the disk filled up once),
# stops if there still isn't room, then builds, starts and migrates.
# SeAT is stopped during the build (RAM) and started again afterwards, even if the build fails.
#
# Not enough room? Run it with --offline: the mapper is taken down and its old image deleted
# before the build (the new image needs about 14 GB while the old one is still on disk).
# The mapper is offline for the ~15 minute build. Databases (volumes) are never touched.
set -euo pipefail

OFFLINE=0
[ "${1:-}" = "--offline" ] && OFFLINE=1

STACK="$HOME/wormholesystems-containers"
REPO="$STACK/wormhole-systems"
MIN_FREE_GB=14
IMAGE=wormhole-systems:production
C=(docker compose -f docker-compose.yml -f docker-compose.prod.yml -f docker-compose.discord.yml)

free_gb() { df --output=avail -BG / | tail -1 | tr -dc '0-9'; }

echo "== Free disk before: $(free_gb) GB"
cd "$REPO" && git pull --ff-only
cp devilsrage/mapper/docker-compose.discord.yml "$STACK/"

# php2shell (CVE-2026-109618 / -109619, Oct 2026): the fix is the patched PHP in the base image
# (built with --pull below). On top, close the confirmed attack path in the php.ini every mapper
# container mounts: session upload progress off (the mapper doesn't use PHP's own sessions).
INI="$STACK/dockerfiles/common/frankenPHP/php.ini"
if [ -f "$INI" ] && ! grep -q 'session.upload_progress.enabled' "$INI"; then
    printf '\n; Devil'"'"'s Rage: php2shell hardening\nsession.upload_progress.enabled = Off\nexpose_php = Off\n' >> "$INI"
    echo "== php.ini: upload progress off, expose_php off"
fi

echo "== Clearing old images and build cache"
docker image prune -f >/dev/null
docker builder prune -af >/dev/null
echo "== Free disk now: $(free_gb) GB"
if [ "$(free_gb)" -lt "$MIN_FREE_GB" ] && [ "$OFFLINE" = 0 ]; then
    echo "!! Less than $MIN_FREE_GB GB free: not building."
    echo "!! Run it again with --offline (mapper down during the build, old image deleted first):"
    echo "   bash $REPO/devilsrage/mapper/deploy.sh --offline"
    exit 1
fi

SEAT="$HOME/seat-docker"
if [ -d "$SEAT" ]; then
    echo "== Stopping SeAT for the build"
    (cd "$SEAT" && docker compose stop >/dev/null)
    # Its web container is recreated too: after the mapper's Traefik restarts it loses the link
    # (SeAT showed "404 page not found" until front was recreated).
    trap 'echo "== Starting SeAT"; (cd "$SEAT" && docker compose up -d >/dev/null && docker compose up -d --force-recreate front >/dev/null)' EXIT
fi

cd "$STACK"
if [ "$OFFLINE" = 1 ]; then
    echo "== Taking the mapper down and deleting its old image (volumes stay)"
    "${C[@]}" down
    docker image rm "$IMAGE" >/dev/null 2>&1 || true
    docker image prune -f >/dev/null
    docker builder prune -af >/dev/null
    echo "== Free disk now: $(free_gb) GB"
fi
echo "== Building"
# --pull: always start from the newest base image (security fixes in PHP come with it).
"${C[@]}" build --pull app
echo "== Starting"
"${C[@]}" up -d
echo "== Migrating"
"${C[@]}" exec -T app php artisan migrate --force
"${C[@]}" exec -T scheduler php artisan schedule:clear-cache

docker image prune -f >/dev/null
# 19 Dec: the build leaves ~7 GB of cache behind (the disk sat at 5 GB free afterwards).
docker builder prune -af >/dev/null 2>&1 || true
echo "== PHP in the mapper: $("${C[@]}" exec -T app php -r 'echo PHP_VERSION;' 2>/dev/null || echo unknown)"
echo "== Done. Free disk: $(free_gb) GB"
