<?php

declare(strict_types=1);

namespace App\Command;

use App\Ai\AiDeclinedException;
use App\Ai\AiUnavailableException;
use App\Sport\OfferDraft;
use App\Sport\PageText;
use App\Sport\SportCatalog;
use App\Sport\SportExtractor;
use App\Sport\SportPageFetcher;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Reads one page the way the sport check would and shows what it finds,
 * without touching the database: the way to try a new provider, a link rule
 * or a change to the extraction.
 *
 *   bin/console dalketicker:sport:probe https://verein.example/training --name="TV Beispiel" --city=Verl
 *   bin/console dalketicker:sport:probe https://verein.example/plan --follow='plan-\d+\.pdf' --follow-mode=first
 */
#[AsCommand(
    name: 'dalketicker:sport:probe',
    description: 'Liest eine Anbieterseite probeweise aus (schreibt nichts)',
)]
final class SportProbeCommand extends Command
{
    private const DAYS = [1 => 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'];

    public function __construct(
        private readonly SportPageFetcher $fetcher,
        private readonly SportExtractor $extractor,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('url', InputArgument::REQUIRED, 'Seite mit den Trainingszeiten')
            ->addOption('follow', null, InputOption::VALUE_REQUIRED, 'Regulärer Ausdruck für Links, die mitgelesen werden')
            ->addOption('follow-mode', null, InputOption::VALUE_REQUIRED, 'first = nur der erste Treffer statt der Seite, all = Seite plus alle Treffer', SportPageFetcher::FOLLOW_ALL)
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'Name des Anbieters', 'Anbieter')
            ->addOption('city', null, InputOption::VALUE_REQUIRED, 'Ort des Anbieters', 'Kreis Gütersloh')
            ->addOption('effort', null, InputOption::VALUE_REQUIRED, 'Denkaufwand der KI (low, medium, high)', 'low')
            ->addOption('no-ai', null, InputOption::VALUE_NONE, 'Nur abrufen und zählen, keine KI-Auslese')
            ->addOption('json', null, InputOption::VALUE_REQUIRED, 'Gefundene Zeiten zusätzlich als JSON in diese Datei schreiben');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $documents = $this->fetcher->read((string) $input->getArgument('url'), $input->getOption('follow'), (string) $input->getOption('follow-mode'));
        } catch (\RuntimeException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $rows = [];
        foreach ($documents as $document) {
            $rows[] = [$document['url'], mb_strlen($document['text']), PageText::timeRangeCount($document['text']), $document['rawTimeRanges']];
        }
        $io->table(['Dokument', 'Zeichen', 'Zeitspannen', 'davon im Rohtext'], $rows);
        $io->writeln('Prüfsumme: '.SportPageFetcher::checksum($documents));

        if ($input->getOption('no-ai')) {
            return Command::SUCCESS;
        }
        if (!$this->extractor->isConfigured()) {
            $io->warning('Kein ANTHROPIC_API_KEY gesetzt – keine Auslese.');

            return Command::SUCCESS;
        }

        $drafts = [];
        $dropped = 0;
        $started = microtime(true);
        try {
            foreach ($documents as $document) {
                $found = $this->extractor->extract((string) $input->getOption('name'), (string) $input->getOption('city'), $document['text'], (string) $input->getOption('effort'), pageUrl: $document['url']);
                $dropped += $found['dropped'];
                foreach ($found['drafts'] as $draft) {
                    $drafts[$draft->identity()] ??= $draft->withSourceUrl($document['url']);
                }
            }
        } catch (AiUnavailableException|AiDeclinedException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
        $drafts = array_values($drafts);

        $io->table(
            ['Sportart', 'Gruppe', 'Tag', 'Zeit', 'Ort', 'Alter', 'Zielgruppe', 'Geschl.', 'Kurs', 'Hinweis'],
            array_map(fn (OfferDraft $d): array => [
                SportCatalog::label($d->sport).($d->sport === SportCatalog::OTHER && $d->sportLabel !== null ? ' ('.$d->sportLabel.')' : ''),
                mb_strimwidth($d->title, 0, 38, '…'),
                self::DAYS[$d->weekday],
                self::clock($d->start).($d->end !== null ? '–'.self::clock($d->end) : ''),
                mb_strimwidth(trim(($d->location ?? '').($d->city !== null ? ' ('.$d->city.')' : '')), 0, 34, '…'),
                $d->ageMin !== null || $d->ageMax !== null ? ($d->ageMin ?? '').'–'.($d->ageMax ?? '') : '',
                implode(',', array_map(static fn (string $a): string => mb_substr($a, 0, 3), $d->audiences)),
                $d->gender ?? '',
                $d->course ? 'ja' : '',
                mb_strimwidth($d->note ?? '', 0, 30, '…'),
            ], $drafts),
        );
        $io->success(sprintf('%d Zeiten gefunden, %d verworfen, %.0f Sekunden.', \count($drafts), $dropped, microtime(true) - $started));

        $file = $input->getOption('json');
        if (\is_string($file) && $file !== '') {
            file_put_contents($file, json_encode(array_map(static fn (OfferDraft $d): array => get_object_vars($d), $drafts), \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE));
        }

        return Command::SUCCESS;
    }

    private static function clock(int $minute): string
    {
        return sprintf('%02d:%02d', intdiv($minute, 60), $minute % 60);
    }
}
