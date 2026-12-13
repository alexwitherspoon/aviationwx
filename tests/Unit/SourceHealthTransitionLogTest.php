<?php
/**
 * Unit tests for logSensorHealthTransitions() (issue #455).
 *
 * The weather refresh path logs a source that degrades from healthy to
 * silent, once per transition. First fetches, cleared caches, and
 * consecutive silent refreshes stay quiet so the warning does not repeat
 * or fire on a source that was never observed healthy.
 */

use PHPUnit\Framework\TestCase;

class SourceHealthTransitionLogTest extends TestCase
{
    /**
     * Run the transition check and return the app-log entries appended during
     * the call, filtered to the test airport. aviationwx_log can append
     * unrelated lines around a call (a lazy config load, for example), so the
     * airport context is the discriminator, not the raw append count.
     */
    private function captureLogEntries(callable $transition, string $airportId = 'sensorhealthlog'): array
    {
        $logFile = AVIATIONWX_APP_LOG_FILE;
        clearstatcache(true, $logFile);
        $before = file_exists($logFile) ? (int) filesize($logFile) : 0;
        $transition();
        clearstatcache(true, $logFile);
        $appended = file_exists($logFile)
            ? (string) file_get_contents($logFile, false, null, $before)
            : '';
        $entries = [];
        foreach (preg_split('/\R/', $appended) as $line) {
            if (trim($line) === '') {
                continue;
            }
            $decoded = json_decode($line, true);
            if (is_array($decoded) && ($decoded['context']['airport'] ?? null) === $airportId) {
                $entries[] = $decoded;
            }
        }
        return $entries;
    }

    public function testHealthyToSilent_LogsOneWarning(): void {
        $entries = $this->captureLogEntries(function () {
            logSensorHealthTransitions(
                ['ambient' => ['sensor_alive' => true, 'logger_alive' => true, 'reason' => '']],
                ['ambient' => ['sensor_alive' => false, 'logger_alive' => true, 'reason' => 'sensor_silent']],
                'sensorhealthlog'
            );
        });

        $this->assertCount(1, $entries);
        $this->assertSame('warning', $entries[0]['level']);
        $this->assertSame('weather source sensor half stopped reporting', $entries[0]['message']);
        $this->assertSame('sensorhealthlog', $entries[0]['context']['airport']);
        $this->assertSame('ambient', $entries[0]['context']['source']);
        $this->assertSame('sensor_silent', $entries[0]['context']['reason']);
    }

    public function testConsecutiveSilence_NoRepeatLog(): void {
        $entries = $this->captureLogEntries(function () {
            logSensorHealthTransitions(
                ['ambient' => ['sensor_alive' => false, 'logger_alive' => true, 'reason' => 'sensor_silent']],
                ['ambient' => ['sensor_alive' => false, 'logger_alive' => true, 'reason' => 'sensor_silent']],
                'sensorhealthlog'
            );
        });

        $this->assertCount(0, $entries);
    }

    public function testFirstFetchWithoutPrior_NoLog(): void {
        $entries = $this->captureLogEntries(function () {
            logSensorHealthTransitions(
                [],
                ['ambient' => ['sensor_alive' => false, 'logger_alive' => true, 'reason' => 'sensor_silent']],
                'sensorhealthlog'
            );
        });

        $this->assertCount(0, $entries);
    }

    public function testHealthyAtom_NoLog(): void {
        $entries = $this->captureLogEntries(function () {
            logSensorHealthTransitions(
                ['ambient' => ['sensor_alive' => true, 'logger_alive' => true, 'reason' => '']],
                ['ambient' => ['sensor_alive' => true, 'logger_alive' => true, 'reason' => '']],
                'sensorhealthlog'
            );
        });

        $this->assertCount(0, $entries);
    }

    public function testStationSilent_LogsBothHalvesDown(): void {
        $entries = $this->captureLogEntries(function () {
            logSensorHealthTransitions(
                ['ambient' => ['sensor_alive' => true, 'logger_alive' => true, 'reason' => '']],
                ['ambient' => ['sensor_alive' => false, 'logger_alive' => false, 'reason' => 'station_silent']],
                'sensorhealthlog'
            );
        });

        $this->assertCount(1, $entries);
        $this->assertSame('weather source stopped reporting: no sensor or logger data', $entries[0]['message']);
        $this->assertSame('station_silent', $entries[0]['context']['reason']);
    }

    public function testMultipleSourcesDegrading_EachLogsOnce(): void {
        $entries = $this->captureLogEntries(function () {
            logSensorHealthTransitions(
                [
                    'ambient' => ['sensor_alive' => true, 'logger_alive' => true, 'reason' => ''],
                    'tempest' => ['sensor_alive' => true, 'logger_alive' => true, 'reason' => ''],
                ],
                [
                    'ambient' => ['sensor_alive' => false, 'logger_alive' => true, 'reason' => 'sensor_silent'],
                    'tempest' => ['sensor_alive' => false, 'logger_alive' => true, 'reason' => 'sensor_silent'],
                ],
                'sensorhealthlog'
            );
        });

        $this->assertCount(2, $entries);
        $this->assertSame('ambient', $entries[0]['context']['source']);
        $this->assertSame('tempest', $entries[1]['context']['source']);
    }

    public function testMissingSensorAliveKeys_FailOpenNoLog(): void {
        // A partial atom without sensor_alive defaults to healthy on both
        // sides: fail open rather than warn on incomplete data.
        $entries = $this->captureLogEntries(function () {
            logSensorHealthTransitions(
                ['ambient' => ['logger_alive' => true]],
                ['ambient' => ['logger_alive' => true]],
                'sensorhealthlog'
            );
        });

        $this->assertCount(0, $entries);
    }
}