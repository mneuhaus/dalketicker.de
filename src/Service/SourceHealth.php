<?php

declare(strict_types=1);

namespace App\Service;

use App\Repository\EventRepository;
use Doctrine\DBAL\Connection;

/**
 * Finds sources that quietly stopped delivering. A run that reads a changed
 * page and finds nothing still ends "OK, 0 gesehen", so nobody noticed when
 * the theatre's importer went blind for three months. The admin list marks
 * such sources, but only for whoever happens to look; this is what the daily
 * `dalketicker:health` check reports.
 */
final class SourceHealth
{
    /** A backlog this size means the nightly AI pass has not run for days. */
    private const AI_BACKLOG_LIMIT = 300;

    public function __construct(
        private readonly Connection $db,
        private readonly EventRepository $events,
    ) {
    }

    /** @return list<string> one line per problem, empty when all is well */
    public function problems(?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable('now');
        $problems = [];
        foreach ($this->rows() as $row) {
            $problem = self::assess($row, $now);
            if ($problem !== null) {
                $problems[] = sprintf('%s (%s): %s', $row['name'], $row['source_key'], $problem);
            }
        }

        foreach ($this->sportRows() as $row) {
            $problem = self::assessSport($row, $now);
            if ($problem !== null) {
                $problems[] = sprintf('Sport: %s (%s): %s', $row['name'], $row['slug'], $problem);
            }
        }

        $backlog = $this->events->countWithoutCategoryDecision();
        if ($backlog > self::AI_BACKLOG_LIMIT) {
            $problems[] = sprintf('KI-Pflege: %d kommende Termine ohne Kategorie-Entscheidung, der nächtliche Lauf fällt vermutlich aus.', $backlog);
        }

        return $problems;
    }

    /**
     * @param array{last_status: ?string, last_message: ?string, last_started_at: ?string, last_ok_at: ?string,
     *              recent_runs: int|string, recent_seen: int|string, last_seen_at: ?string, upcoming: int|string} $row
     */
    public static function assess(array $row, \DateTimeImmutable $now): ?string
    {
        $lastStarted = self::time($row['last_started_at']);
        if ($lastStarted === null) {
            return null; // never ran: a new source, not a broken one
        }
        if ($lastStarted < $now->modify('-1 day')) {
            return sprintf('seit %s nicht mehr gelaufen.', $lastStarted->format('d.m. H:i'));
        }

        $lastOk = self::time($row['last_ok_at']);
        if ($row['last_status'] === 'failed' && ($lastOk === null || $lastOk < $now->modify('-1 day'))) {
            return sprintf(
                'schlägt fehl%s: %s',
                $lastOk !== null ? ' seit '.$lastOk->format('d.m.') : '',
                mb_substr(trim((string) $row['last_message']) ?: 'ohne Meldung', 0, 160),
            );
        }

        // Three days without a single event. Seasonal sources (open-air pool,
        // summer concerts) do that for months, so it only counts while the
        // ticker still expects something: dates the source announced earlier
        // are still upcoming, or it delivered within the last 30 days.
        if ((int) $row['recent_runs'] >= 3 && (int) $row['recent_seen'] === 0) {
            $lastSeen = self::time($row['last_seen_at']);
            $upcoming = (int) $row['upcoming'];
            if ($upcoming > 0 || ($lastSeen !== null && $lastSeen >= $now->modify('-30 days'))) {
                return sprintf(
                    'liefert keine Termine mehr (zuletzt %s, %d kommende stehen noch im Ticker).',
                    $lastSeen !== null ? 'am '.$lastSeen->format('d.m.Y') : 'nie',
                    $upcoming,
                );
            }
        }

        return null;
    }

    /**
     * The sport check runs once a week; a provider nobody looked at for nine
     * days was skipped, and one whose last check failed needs a look.
     *
     * @param array{last_status: ?string, last_message: ?string, last_run_at: ?string} $row
     */
    public static function assessSport(array $row, \DateTimeImmutable $now): ?string
    {
        $lastRun = self::time($row['last_run_at']);
        if ($lastRun === null) {
            return null; // never checked: a new provider, not a broken one
        }
        if ($lastRun < $now->modify('-9 days')) {
            return sprintf('seit %s nicht mehr geprüft.', $lastRun->format('d.m.'));
        }
        if ($row['last_status'] === 'failed') {
            return 'Prüfung schlägt fehl: '.mb_substr(trim((string) $row['last_message']) ?: 'ohne Meldung', 0, 160);
        }

        return null;
    }

    /** @return list<array<string, mixed>> */
    private function sportRows(): array
    {
        return $this->db->fetchAllAssociative('SELECT name, slug, last_status, last_message, last_run_at FROM sport_provider WHERE enabled ORDER BY name');
    }

    /** @return list<array<string, mixed>> */
    private function rows(): array
    {
        return $this->db->fetchAllAssociative(<<<'SQL'
            SELECT s.source_key, s.name,
                   last.status AS last_status, last.message AS last_message, last.started_at AS last_started_at,
                   (SELECT max(r.started_at) FROM import_run r WHERE r.source_id = s.id AND NOT r.dry_run AND r.status IN ('ok', 'partial')) AS last_ok_at,
                   (SELECT count(*) FROM import_run r WHERE r.source_id = s.id AND NOT r.dry_run AND r.status <> 'running' AND r.started_at >= now() - interval '3 days') AS recent_runs,
                   (SELECT coalesce(sum(r.seen), 0) FROM import_run r WHERE r.source_id = s.id AND NOT r.dry_run AND r.status <> 'running' AND r.started_at >= now() - interval '3 days') AS recent_seen,
                   (SELECT max(r.started_at) FROM import_run r WHERE r.source_id = s.id AND NOT r.dry_run AND r.seen > 0) AS last_seen_at,
                   (SELECT count(*) FROM event e WHERE e.source_id = s.id AND e.status = 'published' AND e.starts_at >= now()) AS upcoming
            FROM source s
            LEFT JOIN LATERAL (
                SELECT r.status, r.message, r.started_at FROM import_run r
                WHERE r.source_id = s.id AND NOT r.dry_run AND r.status <> 'running'
                ORDER BY r.started_at DESC LIMIT 1
            ) last ON true
            WHERE s.enabled AND s.importer IS NOT NULL AND s.importer <> 'manual'
            ORDER BY s.name
            SQL);
    }

    private static function time(mixed $value): ?\DateTimeImmutable
    {
        return \is_string($value) && $value !== '' ? new \DateTimeImmutable($value) : null;
    }
}
