<?php

declare(strict_types=1);

namespace App\Sport;

use App\Entity\Region;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The map of a ticker's towns for the sport section, if one was built for it
 * (config/sport_maps/<region>.json, written by `dalketicker:sport:map`). The
 * shapes lie in the project; nothing is fetched while a page is drawn.
 */
final class SportMap
{
    /** @var array<string, array<string, mixed>|null> */
    private array $loaded = [];

    public function __construct(#[Autowire('%kernel.project_dir%/config/sport_maps')] private readonly string $directory)
    {
    }

    /**
     * @return array{width: int, height: int, source: string, license: string, stand: string, towns: list<array{name: string, path: string, x: float, y: float}>}|null
     */
    public function forRegion(Region $region): ?array
    {
        $key = $region->getKey();
        if (!\array_key_exists($key, $this->loaded)) {
            $file = $this->directory.'/'.$key.'.json';
            $map = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
            $this->loaded[$key] = \is_array($map) && \is_array($map['towns'] ?? null) ? $map : null;
        }

        return $this->loaded[$key];
    }

    public function path(Region $region): string
    {
        return $this->directory.'/'.$region->getKey().'.json';
    }
}
