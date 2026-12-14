#!/bin/bash
# Docker cleanup script for production server
# Removes old Docker images, build cache, and unused resources
# Safe to run manually or via cron

set -euo pipefail

# Configuration
BUILD_CACHE_RETENTION_HOURS=${BUILD_CACHE_RETENTION_HOURS:-24}  # Keep build cache for 24 hours
IMAGE_RETENTION_HOURS=${IMAGE_RETENTION_HOURS:-168}  # Keep old images for 7 days (168 hours)
DRY_RUN=${DRY_RUN:-false}

echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"
echo "Docker Cleanup Script"
echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"
echo ""

# Show current disk usage
echo "Current Docker disk usage:"
docker system df
echo ""

if [ "$DRY_RUN" = "true" ]; then
    echo "⚠️  DRY RUN MODE - No changes will be made"
    echo ""
fi

# Function to run cleanup command (with dry-run support)
run_cleanup() {
    local description=$1
    local command=$2
    
    echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"
    echo "$description"
    echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"
    
    if [ "$DRY_RUN" = "true" ]; then
        echo "Would run: $command"
        # For dry-run, show what would be removed
        case "$description" in
            *"build cache"*)
                docker builder du 2>/dev/null || echo "Build cache info not available"
                ;;
            *"dangling images"*)
                docker images -f "dangling=true" -q | wc -l | xargs echo "Dangling images:"
                ;;
            *"unused images"*)
                docker images --format "{{.Repository}}:{{.Tag}}" | grep -v "<none>" || true
                ;;
            *"unused volumes"*)
                docker volume ls -f "dangling=true" -q | wc -l | xargs echo "Unused volumes:"
                ;;
        esac
    else
        eval "$command" || {
            echo "⚠️  Warning: Cleanup command failed (this may be expected if nothing to clean)"
        }
    fi
    echo ""
}

# Remove anchor containers left by prior runs. Each anchor pins one image, so a
# stale anchor keeps that image's layers on disk: rmi only untags a
# container-pinned image and image prune skips it, so the space is not reclaimed
# until the container is removed. Safe in DRY_RUN: announces without removing.
sweep_rollback_anchors() {
    local anchor_prefix="$1"
    local stale_names
    stale_names=$(docker ps -a --filter "name=^${anchor_prefix}" --format '{{.Names}}' 2>/dev/null || true)
    if [ -n "$stale_names" ]; then
        while read -r stale; do
            [ -n "$stale" ] || continue
            if [ "$DRY_RUN" = "true" ]; then
                echo "Would remove stale anchor: $stale"
            elif docker rm "$stale" >/dev/null 2>&1; then
                echo "Removed stale anchor: $stale"
            else
                echo "⚠️  Warning: Could not remove stale anchor: $stale"
            fi
        done <<< "$stale_names"
    fi
}

# Tracks whether rollback protection failed. When true, step 3's destructive
# prune is skipped, so a failed protection can never delete the rollback image
# it was supposed to protect (issue #485).
rollback_protection_failed=false

# Protect the rollback image automatic rollback depends on (issue #485).
#
# Step 3 runs `docker image prune -af --filter until=<retention>`, which removes
# unused tagged images. The rollback image is tagged but no container references
# it, so once it falls outside the retention window prune removes it and the
# rollback safety net silently fails. `image prune` has no exclusion filter, so
# we anchor the newest rollback image with a created (never-started) container:
# prune skips any image a container references regardless of age, and a created
# container has no runtime cost.
#
# Order matters: query the rollback state first, sweep stale anchors second.
# Sweeping first would destroy a prior run's anchor on a transient query
# failure, throwing away the only protection that exists at the moment nothing
# can confirm or replace it.
#
# Known narrow race, accepted without a lock (issue #485 review): the query,
# sweep, and anchor are separate steps, so a deploy or the weekly cron
# (Sunday 02:00 UTC) interleaving here can anchor or sweep an image that is
# one query stale. Both scripts protect the same invariant (current + newest
# rollback), and the daemon refuses to remove an image a container references,
# so the window can at worst delay a reclamation to the next run; it cannot
# take the rollback image. A flock would close the window but costs more than
# the failure it prevents.
protect_rollback_image() {
    local anchor_prefix="aviationwx-rbk-"

    echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"
    echo "Protecting rollback image for automatic rollback"
    echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"

    # Automatic rollback uses only the newest rollback tag, so that is the image
    # worth anchoring. Tags are rollback-YYYYMMDD-HHMMSS, so sort -r is newest first.
    # A failed query is reported as such, never as "no images": the run must flag
    # protection as failed and skip the destructive step 3 prune, not delete blind.
    local images_out latest_tag latest_id
    if ! images_out=$(docker images --filter "reference=aviationwx:rollback-*" --format '{{.Tag}}' 2>/dev/null); then
        echo "⚠️  Warning: Could not query rollback images; skipping protection"
        rollback_protection_failed=true
        echo ""
        return 0
    fi
    latest_tag=$(printf '%s\n' "$images_out" | sort -r | head -1 || true)
    if [ -z "$latest_tag" ]; then
        # Nothing to anchor. Sweep anchors left by prior runs so they do not pile up.
        sweep_rollback_anchors "$anchor_prefix"
        echo "No rollback images present; nothing to protect."
        echo ""
        return 0
    fi
    local id_out
    if ! id_out=$(docker images --filter "reference=aviationwx:${latest_tag}" --format '{{.ID}}' 2>/dev/null); then
        echo "⚠️  Warning: Could not query image ID for aviationwx:${latest_tag}; skipping protection"
        rollback_protection_failed=true
        echo ""
        return 0
    fi
    latest_id=$(printf '%s\n' "$id_out" | head -1 || true)
    # Strip a digest prefix if the engine prints the full sha256: form, so the
    # anchor name stays a valid container name either way.
    latest_id=${latest_id#sha256:}
    if [ -z "$latest_id" ]; then
        echo "Could not resolve image ID for aviationwx:${latest_tag}; skipping protection."
        rollback_protection_failed=true
        echo ""
        return 0
    fi

    # Sweep anchors from prior runs now that the query succeeded. A stale anchor
    # pins an old image, and neither rmi nor image prune reclaims its disk: rmi
    # only untags a container-pinned image, and prune skips any image a container
    # references. Sweeping after the query, not before, means a failed query
    # leaves any prior anchor in place instead of destroying the only protection.
    sweep_rollback_anchors "$anchor_prefix"

    local anchor="${anchor_prefix}${latest_id:0:12}"
    if [ "$DRY_RUN" = "true" ]; then
        echo "Would anchor aviationwx:${latest_tag} (${latest_id:0:12}) as container ${anchor}"
    elif docker create --name "$anchor" "aviationwx:${latest_tag}" >/dev/null 2>&1; then
        echo "✓ Anchored aviationwx:${latest_tag} as ${anchor}; step 3 prune will skip it"
    else
        echo "⚠️  Warning: Could not create anchor ${anchor}; skipping the step 3 prune"
        rollback_protection_failed=true
    fi
    echo ""
}

# 1. Clean up build cache (keep recent for faster builds)
run_cleanup "1. Cleaning build cache (keeping last ${BUILD_CACHE_RETENTION_HOURS} hours)" \
    "docker builder prune -f --filter \"until=${BUILD_CACHE_RETENTION_HOURS}h\""

# 2. Remove dangling images (untagged images from previous builds)
run_cleanup "2. Removing dangling images" \
    "docker image prune -f"

# Anchor the rollback image before step 3's `image prune -af --filter until=...`
# can delete it (issue #485). Step 2 only touches untagged images, so this
# belongs here.
protect_rollback_image

# 3. Remove old unused images (keep images from last N hours, keep currently used images)
# Skipped when rollback protection failed: this prune deletes unreferenced tagged
# images, so running it without a confirmed anchor could delete the rollback
# image itself (issue #485).
if [ "$rollback_protection_failed" = "true" ]; then
    echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"
    echo "3. Removing old unused images - SKIPPED"
    echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"
    echo "⚠️  Rollback image could not be protected, so this prune did not run."
    echo "    Old unused images stay on disk; the next deploy retries."
    echo ""
else
    run_cleanup "3. Removing old unused images (keeping last ${IMAGE_RETENTION_HOURS} hours)" \
        "docker image prune -af --filter \"until=${IMAGE_RETENTION_HOURS}h\""
fi

# 4. Remove unused volumes (be careful - only removes volumes not used by any container)
run_cleanup "4. Removing unused volumes" \
    "docker volume prune -f"

# 5. Final cleanup: remove any remaining unused resources (networks, etc.)
run_cleanup "5. Final cleanup of unused resources" \
    "docker system prune -f --filter \"until=${IMAGE_RETENTION_HOURS}h\""

# Show disk usage after cleanup
if [ "$DRY_RUN" != "true" ]; then
    echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"
    echo "Docker disk usage after cleanup:"
    echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"
    docker system df
    echo ""
    
    # Show space reclaimed (approximate)
    if [ "$rollback_protection_failed" = "true" ]; then
        echo "✓ Cleanup finished with step 3 skipped (rollback image not protected)"
    else
        echo "✓ Cleanup complete"
    fi
else
    echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"
    echo "Dry run complete - no changes were made"
    echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"
fi

