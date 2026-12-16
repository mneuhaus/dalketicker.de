<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\SourceHealth;
use PHPUnit\Framework\TestCase;

final class SourceHealthTest extends TestCase
{
    private const NOW = '2026-12-09 08:00:00';

    public function testAHealthySourceRaisesNothing(): void
    {
        self::assertNull($this->assess());
    }

    public function testASourceThatSuddenlyDeliversNothingIsReported(): void
    {
        $problem = $this->assess(['recent_seen' => 0, 'last_seen_at' => '2026-12-01 06:00:00', 'upcoming' => 0]);

        self::assertStringContainsString('liefert keine Termine mehr', (string) $problem);
    }

    public function testALongBlindSourceIsStillReportedWhileItsOldDatesAreUpcoming(): void
    {
        // The theatre case: nothing seen since September, 89 dates still shown.
        $problem = $this->assess(['recent_seen' => 0, 'last_seen_at' => '2026-09-08 08:03:00', 'upcoming' => 89]);

        self::assertStringContainsString('89 kommende', (string) $problem);
    }

    public function testASeasonalSourceWithoutAnythingPendingStaysQuiet(): void
    {
        self::assertNull($this->assess(['recent_seen' => 0, 'last_seen_at' => '2026-08-30 06:00:00', 'upcoming' => 0]));
    }

    public function testAFailingSourceIsReportedOnlyAfterADayWithoutSuccess(): void
    {
        $failed = ['last_status' => 'failed', 'last_message' => 'HTTP 404'];

        self::assertNull($this->assess($failed + ['last_ok_at' => '2026-12-09 02:00:00']));
        self::assertStringContainsString('HTTP 404', (string) $this->assess($failed + ['last_ok_at' => '2026-12-05 02:00:00']));
    }

    public function testASourceThatNoLongerRunsIsReported(): void
    {
        self::assertStringContainsString('nicht mehr gelaufen', (string) $this->assess(['last_started_at' => '2026-12-06 05:00:00']));
    }

    public function testANewSourceWithoutRunsIsNotAProblem(): void
    {
        self::assertNull($this->assess(['last_started_at' => null, 'last_status' => null, 'recent_runs' => 0, 'recent_seen' => 0]));
    }

    public function testASportProviderIsReportedWhenItsCheckFailsOrStopsRunning(): void
    {
        $now = new \DateTimeImmutable('2031-03-10 07:30');
        $row = static fn (?string $status, ?string $at, ?string $message = null): array => ['last_status' => $status, 'last_message' => $message, 'last_run_at' => $at];

        self::assertNull(SourceHealth::assessSport($row(null, null), $now), 'never checked is new, not broken');
        self::assertNull(SourceHealth::assessSport($row('unchanged', '2031-03-03 05:31:00'), $now), 'a week between checks is the schedule');
        self::assertSame('seit 27.02. nicht mehr geprüft.', SourceHealth::assessSport($row('ok', '2031-02-27 05:31:00'), $now));
        self::assertSame('Prüfung schlägt fehl: Die Link-Regel findet nichts mehr.', SourceHealth::assessSport($row('failed', '2031-03-10 05:31:00', 'Die Link-Regel findet nichts mehr.'), $now));
    }

    /** @param array<string, mixed> $row */
    private function assess(array $row = []): ?string
    {
        /** @var array{last_status: ?string, last_message: ?string, last_started_at: ?string, last_ok_at: ?string, recent_runs: int, recent_seen: int, last_seen_at: ?string, upcoming: int} $full */
        $full = $row + [
            'last_status' => 'ok', 'last_message' => null, 'last_started_at' => '2026-12-09 06:00:00', 'last_ok_at' => '2026-12-09 06:00:00',
            'recent_runs' => 24, 'recent_seen' => 480, 'last_seen_at' => '2026-12-09 06:00:00', 'upcoming' => 20,
        ];

        return SourceHealth::assess($full, new \DateTimeImmutable(self::NOW));
    }
}
