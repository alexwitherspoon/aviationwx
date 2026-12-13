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

# Remove anchor containers left by prior runs. Each anchor pins one image, so
# a stale anchor makes docker rmi fail in the deploy's 3-tag retention loop and
# the old tag leaks. Safe in DRY_RUN: announces without removing.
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

# Protect the rollback image automatic rollback depends on (issue #485).
#
# Step 3 runs `docker image prune -af`, which deletes tagged images no container
# references. The rollback image is tagged but unreferenced, so prune removes it
# and the rollback safety net silently fails. `docker image prune` has no
# exclusion filter, so we anchor the newest rollback image with a created
# (never-started) container: prune skips any image a container references, and a
# created container has no runtime cost.
#
# Order matters: query the rollback state first, sweep stale anchors second.
# Sweeping first would destroy a prior run's anchor on a transient query
# failure, leaving step 3 free to prune the rollback image with nothing
# protecting it.
protect_rollback_image() {
    local anchor_prefix="aviationwx-rbk-"

    echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"
    echo "Protecting rollback image for automatic rollback"
    echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"

    # Automatic rollback uses only the newest rollback tag, so that is the image
    # worth anchoring. Tags are rollback-YYYYMMDD-HHMMSS, so sort -r is newest first.
    # A failed query is reported as such, never as "no images": a silent skip here
    # would leave step 3 free to delete the rollback image.
    local images_out latest_tag latest_id
    if ! images_out=$(docker images --filter "reference=aviationwx:rollback-*" --format '{{.Tag}}' 2>/dev/null); then
        echo "⚠️  Warning: Could not query rollback images; skipping protection"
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
        echo ""
        return 0
    fi
    latest_id=$(printf '%s\n' "$id_out" | head -1 || true)
    # Strip a digest prefix if the engine prints the full sha256: form, so the
    # anchor name stays a valid container name either way.
    latest_id=${latest_id#sha256:}
    if [ -z "$latest_id" ]; then
        echo "Could not resolve image ID for aviationwx:${latest_tag}; skipping protection."
        echo ""
        return 0
    fi

    # Sweep anchors from prior runs now that the query succeeded. They pin older
    # images, which would make the retention loop's docker rmi fail and leak
    # disk. Sweeping after the query, not before, means a failed query leaves
    # any prior anchor in place instead of destroying the only protection.
    sweep_rollback_anchors "$anchor_prefix"

    local anchor="${anchor_prefix}${latest_id:0:12}"
    if [ "$DRY_RUN" = "true" ]; then
        echo "Would anchor aviationwx:${latest_tag} (${latest_id:0:12}) as container ${anchor}"
    elif docker create --name "$anchor" "aviationwx:${latest_tag}" >/dev/null 2>&1; then
        echo "✓ Anchored aviationwx:${latest_tag} as ${anchor}; step 3 prune will skip it"
    else
        echo "⚠️  Warning: Could not create anchor ${anchor}; step 3 may prune the rollback image"
    fi
    echo ""
}

# 1. Clean up build cache (keep recent for faster builds)
run_cleanup "1. Cleaning build cache (keeping last ${BUILD_CACHE_RETENTION_HOURS} hours)" \
    "docker builder prune -f --filter \"until=${BUILD_CACHE_RETENTION_HOURS}h\""

# 2. Remove dangling images (untagged images from previous builds)
run_cleanup "2. Removing dangling images" \
    "docker image prune -f"

# Anchor the rollback image before step 3's `image prune -af` can delete it
# (issue #485). Step 2 only touches untagged images, so this belongs here.
protect_rollback_image

# 3. Remove old unused images (keep images from last N hours, keep currently used images)
run_cleanup "3. Removing old unused images (keeping last ${IMAGE_RETENTION_HOURS} hours)" \
    "docker image prune -af --filter \"until=${IMAGE_RETENTION_HOURS}h\""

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
    echo "✓ Cleanup complete"
else
    echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"
    echo "Dry run complete - no changes were made"
    echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"
fi

