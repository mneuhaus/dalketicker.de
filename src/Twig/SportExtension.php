<?php

declare(strict_types=1);

namespace App\Twig;

use App\Repository\SportOfferRepository;
use App\Service\RegionContext;
use App\Sport\SportCatalog;
use Psr\Clock\ClockInterface;
use App\Entity\SportOffer;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

final class SportExtension extends AbstractExtension
{
    private ?bool $available = null;

    public function __construct(
        private readonly SportOfferRepository $offers,
        private readonly RegionContext $regions,
        private readonly ClockInterface $clock,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            // Whether this ticker has a sport section to link to: it shows up
            // in the navigation with its first published offer.
            new TwigFunction('sport_available', $this->isAvailable(...)),
            new TwigFunction('sport_review_count', $this->offers->countNeedingReview(...)),
            // File names (without .svg) in assets/sport-icons.
            new TwigFunction('sport_icon', SportCatalog::icon(...)),
            new TwigFunction('sport_label', SportCatalog::label(...)),
            new TwigFunction('sport_group_icon', SportCatalog::groupIcon(...)),
        ];
    }

    public function getFilters(): array
    {
        return [
            // Minute of the day as "19:30".
            new TwigFilter('sport_clock', SportOffer::clock(...)),
        ];
    }

    private function isAvailable(): bool
    {
        return $this->available ??= $this->offers->countListed($this->regions->current(), $this->clock->now()) > 0;
    }
}
