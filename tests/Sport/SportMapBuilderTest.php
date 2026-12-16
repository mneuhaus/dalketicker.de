<?php

declare(strict_types=1);

namespace App\Tests\Sport;

use App\Sport\SportMapBuilder;
use PHPUnit\Framework\TestCase;

/** Invented squares on the 52nd parallel stand in for towns. */
final class SportMapBuilderTest extends TestCase
{
    public function testNorthIsUpEastIsRightAndTheMapFillsItsWidth(): void
    {
        $map = SportMapBuilder::build([
            'Nordwest' => [[$this->square(8.0, 52.1)]],
            'Südost' => [[$this->square(8.1, 52.0)]],
        ]);
        $town = array_column($map['towns'], null, 'name');

        self::assertLessThan($town['Südost']['y'], $town['Nordwest']['y'], 'the northern town is nearer the top');
        self::assertLessThan($town['Südost']['x'], $town['Nordwest']['x'], 'the western town is nearer the left');
        self::assertSame(SportMapBuilder::WIDTH, $map['width']);
        self::assertStringStartsWith('M8,8L', $town['Nordwest']['path'], 'the north-west corner sits in the top left margin');
    }

    public function testADegreeOfLongitudeIsNarrowerThanADegreeOfLatitude(): void
    {
        // 0.2 degrees wide and 0.2 degrees high: on the ground about 13.7 by 22.2 km.
        $map = SportMapBuilder::build(['Quadrat' => [[$this->square(8.0, 52.0, 0.2)]]]);

        self::assertEqualsWithDelta(SportMapBuilder::WIDTH / cos(deg2rad(52.1)), $map['height'], 28.0);
        self::assertGreaterThan($map['width'] * 1.5, $map['height']);
    }

    public function testPointsOnAStraightEdgeAreDroppedAndCornersKept(): void
    {
        $ring = [[8.0, 52.0], [8.05, 52.0], [8.1, 52.0], [8.1, 52.05], [8.1, 52.1], [8.05, 52.1], [8.0, 52.1], [8.0, 52.05], [8.0, 52.0]];

        $path = SportMapBuilder::build(['Quadrat' => [[$ring]]])['towns'][0]['path'];

        self::assertSame(4, substr_count($path, 'L') + 1, 'four corners remain of eight points');
        self::assertStringEndsWith('Z', $path);
    }

    public function testTheLabelSitsInsideTheLargestPartOfATown(): void
    {
        $map = SportMapBuilder::build(['Stadt' => [
            [$this->square(8.0, 52.0, 0.02)],   // a small exclave
            [$this->square(8.2, 52.0, 0.2)],    // the town proper
        ]]);
        $town = $map['towns'][0];

        self::assertGreaterThan($map['width'] / 2, $town['x'], 'in the big eastern part, not between the two');
        self::assertSame(2, substr_count($town['path'], 'M'), 'both parts are drawn');
    }

    public function testNoPointsIsAnError(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        SportMapBuilder::build(['Leer' => [[[]]]]);
    }

    /** @return list<array{0: float, 1: float}> a closed ring, south-west corner first */
    private function square(float $west, float $south, float $size = 0.1): array
    {
        return [[$west, $south + $size], [$west + $size, $south + $size], [$west + $size, $south], [$west, $south], [$west, $south + $size]];
    }
}
