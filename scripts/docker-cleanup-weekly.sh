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

# Add an image ID to the keep set, skipping duplicates so each protected image
# is logged and counted once.
add_keep_id() {
    [ -n "$1" ] || return 0
    case " $keep_ids " in
        *" $1 "*) return 0 ;;
    esac
    keep_ids="$keep_ids $1"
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
# image with it. aviationwx:latest is fail-closed the same way: if it will not
# resolve, the run skips removal, because the edge does not pull from a
# registry and deleting the only local copy of the current image is
# unrecoverable.
#
# Running-container images are protected by the exact image ID each container
# runs (docker inspect), not by the ref docker ps prints. Compose uses a bare
# ref (image: aviationwx), and `docker images -q <bare ref>` returns every
# image in that repo, so head -1 can protect the wrong one.
#
# Overlap note (issue #485 review): this cron (Sunday 02:00 UTC) can overlap a
# deploy's cleanup step. Both protect the same invariant (current + newest
# rollback), and the daemon refuses to remove an image a running container
# references, so interleaving can delay a reclamation to the next run; it
# cannot take the current or rollback image.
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

# aviationwx:latest must resolve too. An empty lookup here means a transient
# daemon error or the tag is gone; either way we cannot confirm the current
# image is protected, and the edge does not pull from a registry, so skipping
# removal this run is the safe posture (issue #485).
latest_id=$(docker images -q "aviationwx:latest" 2>/dev/null | head -1 || true)
if [ "$skip_image_cleanup" = "false" ] && [ -z "$latest_id" ]; then
    skip_image_cleanup=true
    skip_reason="Could not resolve aviationwx:latest image ID"
fi

if [ "$skip_image_cleanup" = "true" ]; then
    log "⚠️  ${skip_reason}; skipping unused-image removal"
    log "⚠️  Removing images while the rollback image is unresolved risks breaking automatic rollback (issue #485)"
else
    keep_ids=""

    # Running containers: protect the exact image each one runs, resolved by
    # image ID via docker inspect. The ref docker ps prints can be a bare repo
    # name that maps to several images, so resolving it can protect the wrong
    # one; inspecting the container returns the image it actually runs.
    while read -r cid; do
        [ -n "$cid" ] || continue
        full_id=$(docker inspect -f '{{.Image}}' "$cid" 2>/dev/null || true)
        full_id=${full_id#sha256:}
        if [ -n "$full_id" ]; then
            short_id=${full_id:0:12}
            add_keep_id "$short_id"
            log "Keeping image (running container ${cid:0:12}): ${short_id}"
        else
            # Unexpected but not fatal: the daemon refuses to remove an image in
            # use by a running container, so it cannot be forced away this run.
            log "⚠️  Could not resolve image for running container ${cid:0:12}; the running container still blocks its removal"
        fi
    done < <(docker ps -q 2>/dev/null)

    # Current deploy image, kept even if the stack is stopped. latest_id is
    # already resolved and non-empty here, since the run skips otherwise.
    add_keep_id "$latest_id"
    log "Keeping image: aviationwx:latest ($latest_id)"

    # Newest rollback image, already verified to resolve above.
    if [ -n "$newest_rollback" ]; then
        rollback_id=$(docker images -q "aviationwx:${newest_rollback}" 2>/dev/null | head -1 || true)
        if [ -n "$rollback_id" ]; then
            add_keep_id "$rollback_id"
            log "Keeping image: aviationwx:${newest_rollback} ($rollback_id)"
        fi
    fi

    removed=0
    failed=0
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
            failed=$((failed + 1))
        fi
    done < <(docker images -q 2>/dev/null | sort -u)

    if [ "$failed" -gt 0 ]; then
        log "⚠️  Image cleanup finished: $removed removed, $failed could not be removed (see warnings above)"
    else
        log "✓ Image cleanup complete: $removed unused image(s) removed"
    fi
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
