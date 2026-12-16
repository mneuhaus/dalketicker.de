<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\Region;
use App\Entity\Source;
use App\Enum\SourceType;
use PHPUnit\Framework\TestCase;

final class SourceTest extends TestCase
{
    public function testASourceWithoutAnIntervalIsDueOnEveryScheduledRun(): void
    {
        self::assertTrue($this->source([])->isDueForScheduledRun($this->at('11:59'), $this->at('12:00')));
    }

    public function testASourceWaitsOutItsIntervalAfterASuccessfulRun(): void
    {
        $source = $this->source(['minHoursBetweenRuns' => 20]);

        self::assertFalse($source->isDueForScheduledRun($this->at('12:00'), $this->at('15:00')));
        self::assertFalse($source->isDueForScheduledRun($this->at('12:00'), $this->at('07:59', day: 15)));
        self::assertTrue($source->isDueForScheduledRun($this->at('12:00'), $this->at('08:00', day: 15)));
    }

    public function testASourceThatNeverSucceededIsDue(): void
    {
        self::assertTrue($this->source(['minHoursBetweenRuns' => 20])->isDueForScheduledRun(null, $this->at('12:00')));
    }

    public function testAnIntervalThatIsNoPositiveNumberOfHoursCountsAsNone(): void
    {
        foreach ([0, -3, '20', null] as $junk) {
            self::assertNull($this->source(['minHoursBetweenRuns' => $junk])->getMinHoursBetweenRuns());
        }
    }

    /** @param array<string, mixed> $config */
    private function source(array $config): Source
    {
        $region = new Region('guetersloh', 'Dalketicker', 'Kreis Gütersloh', 'dalketicker.de');

        return (new Source('test', 'Test', SourceType::Manual, $region))->setConfig($config);
    }

    private function at(string $time, int $day = 14): \DateTimeImmutable
    {
        return new \DateTimeImmutable(sprintf('2031-06-%02d %s', $day, $time));
    }
}
