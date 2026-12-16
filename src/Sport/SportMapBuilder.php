<?php

declare(strict_types=1);

namespace App\Sport;

/**
 * Turns municipal boundaries (longitude/latitude rings) into the small SVG
 * map the sport section draws: one path per town on a common canvas, plus a
 * point inside each town to put its label on. North is up, and a degree of
 * longitude is scaled down to what it measures on the ground at this
 * latitude; without that the district comes out stretched sideways.
 */
final class SportMapBuilder
{
    public const WIDTH = 640;
    private const MARGIN = 8;
    /** Bends smaller than this (in map units, well under a pixel on screen) are straightened. */
    private const TOLERANCE = 0.6;

    /**
     * @param array<string, list<list<list<array{0: float, 1: float}>>>> $towns town => polygons => rings => [lon, lat]
     *
     * @return array{width: int, height: int, towns: list<array{name: string, path: string, x: float, y: float}>}
     */
    public static function build(array $towns): array
    {
        $lons = [];
        $lats = [];
        foreach ($towns as $polygons) {
            foreach ($polygons as $rings) {
                foreach ($rings as $ring) {
                    foreach ($ring as [$lon, $lat]) {
                        $lons[] = $lon;
                        $lats[] = $lat;
                    }
                }
            }
        }
        if ($lons === []) {
            throw new \InvalidArgumentException('No boundary points given.');
        }

        $west = min($lons);
        $north = max($lats);
        $shrink = cos(deg2rad((min($lats) + $north) / 2));
        $scale = (self::WIDTH - 2 * self::MARGIN) / ((max($lons) - $west) * $shrink);
        $project = static fn (float $lon, float $lat): array => [
            self::MARGIN + ($lon - $west) * $shrink * $scale,
            self::MARGIN + ($north - $lat) * $scale,
        ];

        $drawn = [];
        foreach ($towns as $name => $polygons) {
            $path = '';
            $largest = [];
            $largestArea = 0.0;
            foreach ($polygons as $rings) {
                foreach ($rings as $index => $ring) {
                    $points = self::simplify(array_map(static fn (array $point): array => $project($point[0], $point[1]), $ring));
                    $path .= self::path($points);
                    // The first ring of a polygon is its outline, the rest are holes.
                    if ($index === 0 && ($area = abs(self::area($points))) > $largestArea) {
                        $largestArea = $area;
                        $largest = $points;
                    }
                }
            }
            [$x, $y] = self::centroid($largest);
            $drawn[] = ['name' => $name, 'path' => $path, 'x' => round($x, 1), 'y' => round($y, 1)];
        }

        return [
            'width' => self::WIDTH,
            'height' => (int) ceil(2 * self::MARGIN + ($north - min($lats)) * $scale),
            'towns' => $drawn,
        ];
    }

    /**
     * Douglas-Peucker on a closed ring: the official outlines carry a few
     * hundred points per town, far more than a map this size can show.
     *
     * @param list<array{0: float, 1: float}> $ring
     *
     * @return list<array{0: float, 1: float}>
     */
    private static function simplify(array $ring): array
    {
        if (\count($ring) > 1 && $ring[0] === $ring[\count($ring) - 1]) {
            array_pop($ring); // GeoJSON repeats the first point at the end
        }
        $count = \count($ring);
        if ($count < 5) {
            return $ring;
        }

        // Cut the ring in two at the point farthest from its start, so both
        // halves have fixed ends.
        $far = 0;
        $farthest = 0.0;
        foreach ($ring as $i => [$x, $y]) {
            $distance = ($x - $ring[0][0]) ** 2 + ($y - $ring[0][1]) ** 2;
            if ($distance > $farthest) {
                $farthest = $distance;
                $far = $i;
            }
        }
        $first = self::simplifyLine(\array_slice($ring, 0, $far + 1));
        $second = self::simplifyLine([...\array_slice($ring, $far), $ring[0]]);

        return [...\array_slice($first, 0, -1), ...\array_slice($second, 0, -1)];
    }

    /**
     * @param list<array{0: float, 1: float}> $line
     *
     * @return list<array{0: float, 1: float}>
     */
    private static function simplifyLine(array $line): array
    {
        $last = \count($line) - 1;
        if ($last < 2) {
            return $line;
        }
        [$ax, $ay] = $line[0];
        [$bx, $by] = $line[$last];
        $length = hypot($bx - $ax, $by - $ay);

        $index = 0;
        $widest = 0.0;
        for ($i = 1; $i < $last; ++$i) {
            [$x, $y] = $line[$i];
            $distance = $length < 1e-9
                ? hypot($x - $ax, $y - $ay)
                : abs(($bx - $ax) * ($ay - $y) - ($ax - $x) * ($by - $ay)) / $length;
            if ($distance > $widest) {
                $widest = $distance;
                $index = $i;
            }
        }
        if ($widest <= self::TOLERANCE) {
            return [$line[0], $line[$last]];
        }

        $head = self::simplifyLine(\array_slice($line, 0, $index + 1));

        return [...\array_slice($head, 0, -1), ...self::simplifyLine(\array_slice($line, $index))];
    }

    /** @param list<array{0: float, 1: float}> $points */
    private static function path(array $points): string
    {
        $path = '';
        $last = null;
        foreach ($points as [$x, $y]) {
            $point = round($x, 1).','.round($y, 1);
            // Rounding makes neighbours coincide; a repeated point adds nothing.
            if ($point !== $last) {
                $path .= ($path === '' ? 'M' : 'L').$point;
                $last = $point;
            }
        }

        return $path === '' ? '' : $path.'Z';
    }

    /** @param list<array{0: float, 1: float}> $points */
    private static function area(array $points): float
    {
        $sum = 0.0;
        $count = \count($points);
        for ($i = 0; $i < $count; ++$i) {
            [$x1, $y1] = $points[$i];
            [$x2, $y2] = $points[($i + 1) % $count];
            $sum += $x1 * $y2 - $x2 * $y1;
        }

        return $sum / 2;
    }

    /**
     * @param list<array{0: float, 1: float}> $points
     *
     * @return array{0: float, 1: float}
     */
    private static function centroid(array $points): array
    {
        $area = self::area($points);
        if ($points === [] || abs($area) < 1e-9) {
            return [0.0, 0.0];
        }
        $cx = 0.0;
        $cy = 0.0;
        $count = \count($points);
        for ($i = 0; $i < $count; ++$i) {
            [$x1, $y1] = $points[$i];
            [$x2, $y2] = $points[($i + 1) % $count];
            $cross = $x1 * $y2 - $x2 * $y1;
            $cx += ($x1 + $x2) * $cross;
            $cy += ($y1 + $y2) * $cross;
        }

        return [$cx / (6 * $area), $cy / (6 * $area)];
    }
}
