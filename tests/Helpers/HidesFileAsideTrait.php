<?php

/**
 * Move a file aside for the duration of a test and restore it afterwards.
 *
 * The hidden copy is <path>.hidden.<pid>. A leftover hidden file means an
 * earlier run was interrupted between the hide and the restore. Renaming
 * over it would destroy that file silently, so hideFileIfPresent fails
 * loudly instead (#534).
 */
trait HidesFileAsideTrait
{
    /**
     * Move a file aside so a test can pin "input absent" semantics.
     * Returns the path to restore, or null when nothing was present.
     */
    protected function hideFileIfPresent(string $path): ?string
    {
        if (!is_file($path)) {
            return null;
        }
        $hidden = $path . '.hidden.' . getmypid();
        if (file_exists($hidden)) {
            // A leftover hidden file means an earlier run was interrupted
            // between the hide and the restore. Renaming over it would
            // destroy that file silently, so fail loudly instead.
            $this->fail(
                'leftover hidden file from an interrupted run: ' . $hidden
                . '. Restore it first (mv ' . $hidden . ' ' . $path . '), then re-run.'
            );
        }
        if (!@rename($path, $hidden)) {
            $this->fail('could not move ' . $path . ' aside');
        }

        return $hidden;
    }

    protected function restoreHiddenFile(?string $hiddenPath): void
    {
        if ($hiddenPath === null || !is_file($hiddenPath)) {
            return;
        }
        if (!@rename($hiddenPath, substr($hiddenPath, 0, -strlen('.hidden.' . getmypid())))) {
            $this->fail('could not restore ' . $hiddenPath);
        }
    }
}
