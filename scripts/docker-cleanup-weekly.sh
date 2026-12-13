#!/bin/bash
# Weekly Docker cleanup script for production server (host-level)
# Aggressively removes unused Docker resources, but protects the two images
# automatic rollback needs: the current image and the newest rollback image
# Deployed via CD to /etc/cron.d/ for weekly execution
#
# This is the "suspenders" to the CD workflow's "belt" cleanup:
# - CD cleanup: Runs conditionally (disk > 40%) during deployments
# - This script: Runs weekly regardless, removes everything unused except the
#   current image and the newest rollback image (issue #485)
#
# Safe to run manually: sudo /home/aviationwx/aviationwx/scripts/docker-cleanup-weekly.sh

set -euo pipefail

LOG_PREFIX="[docker-cleanup-weekly]"
TIMESTAMP=$(date '+%Y-%m-%d %H:%M:%S')

log() {
    echo "${TIMESTAMP} ${LOG_PREFIX} $1"
}

log "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"
log "Weekly Docker Cleanup - Removing unused resources"
log "Keeping current image + newest rollback image"
log "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"

# Show disk usage before cleanup
log "Disk usage before cleanup:"
df -h / | head -2

log ""
log "Docker disk usage before cleanup:"
docker system df 2>/dev/null || log "Could not retrieve Docker disk usage"

log ""
log "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"
log "Step 1: Removing stopped containers, unused networks, build cache and dangling images"
log "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"

# Without -a this prunes stopped containers, unused networks, build cache,
# and dangling images, but leaves every tagged image alone. Tagged images
# are handled in step 2, which protects the rollback image. --volumes is
# kept for parity with the previous command.
if docker system prune -f --volumes 2>&1; then
    log "✓ Docker system prune completed successfully"
else
    log "⚠️  Docker system prune encountered issues (may be expected if nothing to clean)"
fi

log ""
log "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"
log "Step 2: Removing unused images (keeping current + newest rollback)"
log "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"

# Issue #485: the rollback image must survive this cleanup or automatic
# rollback silently falls through to the broken image. Keep:
# - images used by running containers (the current deploy)
# - aviationwx:latest (the current deploy image, even if the stack is stopped)
# - the newest aviationwx:rollback-* image (the one automatic rollback uses)
# Everything else is unused and goes.
# A failed rollback query is reported as such, never as "no images": removing
# images without knowing the rollback tag could delete it, so the run skips
# image removal and retries next week. The rollback tag itself must also resolve
# to an image ID; an unresolvable tag is treated the same way, because the tag
# came from the daemon's own image list and an empty lookup means a transient
# error or a tag removed in between. Deleting blind could take the rollback
# image with it.
skip_image_cleanup=false
skip_reason=""
if rollback_tags=$(docker images --filter "reference=aviationwx:rollback-*" --format '{{.Tag}}' 2>/dev/null); then
    newest_rollback=$(printf '%s\n' "$rollback_tags" | sort -r | head -1 || true)
else
    newest_rollback=""
    skip_image_cleanup=true
    skip_reason="Could not query rollback images"
fi

if [ "$skip_image_cleanup" = "false" ] && [ -n "$newest_rollback" ]; then
    if [ -z "$(docker images -q "aviationwx:${newest_rollback}" 2>/dev/null | head -1 || true)" ]; then
        skip_image_cleanup=true
        skip_reason="Could not resolve rollback image ID for aviationwx:${newest_rollback}"
    fi
fi

if [ "$skip_image_cleanup" = "true" ]; then
    log "⚠️  ${skip_reason}; skipping unused-image removal"
    log "⚠️  Removing images while the rollback image is unresolved risks breaking automatic rollback (issue #485)"
else
    keep_refs=$(
        {
            docker ps --format '{{.Image}}' 2>/dev/null || true
            echo "aviationwx:latest"
            if [ -n "$newest_rollback" ]; then
                echo "aviationwx:${newest_rollback}"
            fi
        } | sort -u
    )

    keep_ids=""
    while read -r ref; do
        [ -n "$ref" ] || continue
        img_id=$(docker images -q "$ref" 2>/dev/null | head -1 || true)
        if [ -n "$img_id" ]; then
            keep_ids="$keep_ids $img_id"
            log "Keeping image: $ref ($img_id)"
        fi
    done <<< "$keep_refs"

    removed=0
    while read -r img_id; do
        [ -n "$img_id" ] || continue
        case " $keep_ids " in
            *" $img_id "*) continue ;;
        esac
        # -f is required for images carrying multiple tags (e.g. an old rollback
        # tag plus another tag on the same image); the daemon refuses a bare rmi
        # with "referenced in multiple repositories". -f still refuses images in
        # use by running containers, so the live deploy cannot be forced away.
        if rmi_out=$(docker rmi -f "$img_id" 2>&1); then
            log "Removed unused image: $img_id"
            removed=$((removed + 1))
        else
            log "⚠️  Could not remove image: $img_id ($rmi_out)"
        fi
    done < <(docker images -q 2>/dev/null | sort -u)

    log "✓ Image cleanup complete: $removed unused image(s) removed"
fi

log ""
log "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"
log "Cleanup complete"
log "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"

# Show disk usage after cleanup
log ""
log "Disk usage after cleanup:"
df -h / | head -2

log ""
log "Docker disk usage after cleanup:"
docker system df 2>/dev/null || log "Could not retrieve Docker disk usage"

log ""
log "✓ Weekly Docker cleanup finished at $(date '+%Y-%m-%d %H:%M:%S')"
