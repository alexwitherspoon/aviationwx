<?php

declare(strict_types=1);

namespace AviationWx\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Scheduler/CD wiring contracts for drain correctness (source-level TDD guards).
 */
final class SchedulerDrainWiringContractTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
    }

    public function testScheduler_PreservesLastConfigShaWhenCurrentShaUnknown(): void
    {
        $scheduler = (string) file_get_contents($this->root . '/scripts/scheduler.php');
        $this->assertMatchesRegularExpression(
            '/if\s*\(\s*\$currentSha\s*!==\s*null\s*\)\s*\{\s*\$lastConfigSha\s*=\s*\$currentSha;/s',
            $scheduler
        );
        $this->assertDoesNotMatchRegularExpression(
            '/\$lastConfigMtime\s*=\s*\$currentMtime;[^\n]*\n\s*\$lastConfigSha\s*=\s*\$currentSha;/s',
            $scheduler
        );
    }

    public function testScheduler_LogsWhenDeployDrainMarkerUpdateFails(): void
    {
        $scheduler = (string) file_get_contents($this->root . '/scripts/scheduler.php');
        $this->assertStringContainsString('$drainApplied = deploy_drain_apply_scheduler_action(', $scheduler);
        $this->assertStringContainsString('deploy drain marker update failed', $scheduler);
    }

    public function testScheduler_RecreatesPoolsOnlyWhenConfigChangedOrFirstInit(): void
    {
        $scheduler = (string) file_get_contents($this->root . '/scripts/scheduler.php');

        // Reload path must not rebuild pools on every successful loadConfig tick.
        $this->assertMatchesRegularExpression(
            '/if\s*\(\s*\$configChanged\s*\|\|\s*\$weatherPool\s*===\s*null\s*\)/',
            $scheduler,
            'ProcessPools must recreate only on config change or first init'
        );
        $this->assertDoesNotMatchRegularExpression(
            '/\$lastConfigSha\s*=\s*\$currentSha;\s*\/\/ Reinitialize ProcessPools/s',
            $scheduler
        );
    }

    public function testScheduler_DailyWeeklyPassTargetIdAndRetryUntilArtifactExists(): void
    {
        $scheduler = (string) file_get_contents($this->root . '/scripts/scheduler.php');
        $this->assertStringContainsString('--date=', $scheduler);
        $this->assertStringContainsString('--week=', $scheduler);
        $this->assertStringContainsString('getMetricsDailyPath', $scheduler);
        $this->assertStringContainsString('getMetricsWeeklyPath', $scheduler);
        $this->assertStringContainsString('lastDailySpawnAttempt', $scheduler);
        $this->assertStringNotContainsString('$lastDailyAggregation = $yesterdayId', $scheduler);
    }

    public function testDailyWeeklyWorkers_AcceptExplicitTargetArgs(): void
    {
        $daily = (string) file_get_contents($this->root . '/scripts/aggregate-metrics-daily.php');
        $weekly = (string) file_get_contents($this->root . '/scripts/aggregate-metrics-weekly.php');
        $this->assertStringContainsString('--date=', $daily);
        $this->assertStringContainsString('--week=', $weekly);
    }

    public function testHealthCheck_LogsDuplicateDaemonsBeforeDrainSuppressExit(): void
    {
        $health = (string) file_get_contents($this->root . '/scripts/scheduler-health-check.php');
        $dupPos = strpos($health, 'multiple scheduler daemons detected');
        $suppressPos = strpos($health, 'deploy_drain_should_suppress_scheduler_restart');
        $this->assertNotFalse($dupPos);
        $this->assertNotFalse($suppressPos);
        $this->assertLessThan($suppressPos, $dupPos, 'Duplicate daemon log must run before drain suppress exit');
    }

    public function testArchitecture_DocumentsForceTerminateUsesSigkillFallback(): void
    {
        $arch = (string) file_get_contents($this->root . '/docs/ARCHITECTURE.md');
        $this->assertMatchesRegularExpression('/SIGTERM.*SIGKILL|SIGKILL.*SIGTERM/i', $arch);
    }

    public function testScheduler_CountryResolutionUsesReferenceProcessPool(): void
    {
        $scheduler = (string) file_get_contents($this->root . '/scripts/scheduler.php');
        $jobs = (string) file_get_contents($this->root . '/lib/reference-data/jobs.php');
        $this->assertStringContainsString('refresh-airport-country-resolution.php', $jobs);
        $this->assertStringContainsString('country_resolution', $jobs);
        $this->assertStringContainsString('referenceDataEnqueueDueJobs', $scheduler);
        $this->assertStringContainsString('SCHEDULER_POOL_CLASS_REFERENCE', $scheduler);
        $this->assertStringNotContainsString(
            'escapeshellarg($countryResolutionScript)',
            $scheduler,
            'Country resolution must use ProcessPool enqueue, not fire-and-forget exec'
        );
        $this->assertStringNotContainsString(
            ", \$output, \$exitCode)",
            $scheduler
        );
    }

    public function testScheduler_MetricsMissingScriptsLogWarning(): void
    {
        $scheduler = (string) file_get_contents($this->root . '/scripts/scheduler.php');
        foreach ([
            'aggregate-metrics-spills.php missing',
            'cleanup-metrics.php missing',
            'check-metrics-health.php missing',
        ] as $needle) {
            $this->assertStringContainsString($needle, $scheduler);
        }
    }
}
