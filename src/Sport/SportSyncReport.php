<?php

declare(strict_types=1);

namespace App\Sport;

/** What one comparison of a provider's pages with the offers on file came to. */
final class SportSyncReport
{
    public int $created = 0;
    public int $changed = 0;
    public int $confirmed = 0;
    /** Published offers the pages no longer show, for the first time. */
    public int $missing = 0;
    /** Published offers missed twice in a row and taken down. */
    public int $takenDown = 0;

    public function __construct(public readonly int $read)
    {
    }

    public function needsReview(): bool
    {
        return $this->created + $this->changed + $this->missing > 0;
    }

    public function summary(): string
    {
        $parts = [sprintf('%d Zeiten gelesen', $this->read)];
        foreach ([
            [$this->confirmed, 'bestätigt'],
            [$this->created, 'neu'],
            [$this->changed, 'geändert'],
            [$this->missing, 'nicht mehr gefunden'],
            [$this->takenDown, 'abgeschaltet'],
        ] as [$count, $label]) {
            if ($count > 0) {
                $parts[] = $count.' '.$label;
            }
        }

        return implode(', ', $parts).'.';
    }
}
