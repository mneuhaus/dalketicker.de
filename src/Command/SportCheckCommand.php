<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\SportProvider;
use App\Repository\RegionRepository;
use App\Repository\SportProviderRepository;
use App\Service\RunLock;
use App\Sport\SportChecker;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Checks sport providers' pages for changed training times.
 *
 *   bin/console dalketicker:sport:check --all
 *   bin/console dalketicker:sport:check tv-verl fc-greffen
 *   bin/console dalketicker:sport:check tv-verl --force
 *
 * New offers, changes and removals land in the admin's review list; nothing a
 * visitor sees changes here, except that an offer missed twice in a row is
 * taken down.
 */
#[AsCommand(
    name: 'dalketicker:sport:check',
    description: 'Prüft die Seiten der Sportanbieter auf geänderte Trainingszeiten',
)]
final class SportCheckCommand extends Command
{
    public function __construct(
        private readonly SportProviderRepository $providers,
        private readonly RegionRepository $regions,
        private readonly SportChecker $checker,
        private readonly RunLock $locks,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('providers', InputArgument::IS_ARRAY, 'Kürzel der Anbieter (leer = alle aktiven mit --all)')
            ->addOption('all', null, InputOption::VALUE_NONE, 'Alle aktiven Anbieter prüfen')
            ->addOption('region', null, InputOption::VALUE_REQUIRED, 'Region-Key (z. B. guetersloh)')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Auch unveränderte Seiten neu auslesen')
            ->addOption('trust', null, InputOption::VALUE_NONE, 'Eine Auslese übernehmen, die viel weniger findet als gezeigt wird');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $region = null;
        $regionKey = $input->getOption('region');
        if (\is_string($regionKey) && $regionKey !== '') {
            $region = $this->regions->findByKey($regionKey);
            if ($region === null) {
                $io->error(sprintf('Unbekannte Region "%s".', $regionKey));

                return Command::INVALID;
            }
        }

        $slugs = array_map('strval', (array) $input->getArgument('providers'));
        if ($input->getOption('all')) {
            // A provider without a page has nothing to check: it only names its sports.
            $providers = array_values(array_filter($this->providers->findEnabled($region), static fn (SportProvider $p): bool => !$p->getPages()->isEmpty()));
        } elseif ($slugs !== []) {
            $providers = [];
            foreach ($slugs as $slug) {
                $provider = $this->providers->findBySlug($slug, $region);
                if ($provider === null) {
                    $io->warning(sprintf('Kein Anbieter "%s".', $slug));
                    continue;
                }
                $providers[] = $provider;
            }
        } else {
            $io->error('Gib Anbieter-Kürzel an oder nutze --all.');

            return Command::INVALID;
        }
        if ($providers === []) {
            $io->warning('Keine Anbieter zu prüfen.');

            return Command::SUCCESS;
        }

        $failed = 0;
        foreach ($providers as $provider) {
            $failed += $this->checkOne($provider, (bool) $input->getOption('force'), (bool) $input->getOption('trust'), $io) ? 0 : 1;
        }

        return $failed === 0 ? Command::SUCCESS : Command::FAILURE;
    }

    private function checkOne(SportProvider $provider, bool $force, bool $trust, SymfonyStyle $io): bool
    {
        $lock = 'sport-check-'.$provider->getId();
        if (!$this->locks->acquire($lock)) {
            $io->warning(sprintf('%s wird gerade geprüft – übersprungen.', $provider->getSlug()));

            return true;
        }

        try {
            $ok = $this->checker->check($provider, $force, $trust);
            $line = sprintf('%s: %s', $provider->getName(), (string) $provider->getLastMessage());
            $ok ? $io->success($line) : $io->error($line);

            return $ok;
        } finally {
            $this->locks->release($lock);
        }
    }
}
