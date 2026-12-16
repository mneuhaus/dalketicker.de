<?php

declare(strict_types=1);

namespace App\Command;

use App\Repository\RegionRepository;
use App\Service\CityNormalizer;
use App\Sport\SportMap;
use App\Sport\SportMapBuilder;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Builds the town map of a ticker for the sport section, once, from the
 * official municipal boundaries of North Rhine-Westphalia (Geobasis NRW,
 * "Digitale Verwaltungsgrenzen", generalized edition DVG2; Datenlizenz
 * Deutschland Zero 2.0, any use allowed without conditions).
 *
 *   bin/console dalketicker:sport:map guetersloh
 *
 * The result is committed (config/sport_maps/<region>.json); the site itself
 * never asks the boundary service for anything.
 */
#[AsCommand(
    name: 'dalketicker:sport:map',
    description: 'Erzeugt die Ortskarte einer Region für die Sport-Rubrik (einmalig, Ergebnis wird eingecheckt)',
)]
final class SportMapCommand extends Command
{
    private const SERVICE = 'https://www.wfs.nrw.de/geobasis/wfs_nw_dvg?SERVICE=WFS&VERSION=2.0.0&REQUEST=GetFeature&TYPENAMES=dvg:nw_dvg2_gem&SRSNAME=EPSG:4326&OUTPUTFORMAT=application/json;%20subtype=geojson';

    /** Region key => the district's official key; its municipalities' keys start with it. */
    private const DISTRICTS = ['guetersloh' => '05754', 'paderborn' => '05774', 'minden-luebbecke' => '05770'];

    public function __construct(
        private readonly RegionRepository $regions,
        private readonly CityNormalizer $cities,
        private readonly SportMap $maps,
        private readonly HttpClientInterface $http,
        private readonly ClockInterface $clock,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('region', InputArgument::REQUIRED, 'Region-Key (z. B. guetersloh)')
            ->addOption('district', null, InputOption::VALUE_REQUIRED, 'Amtlicher Kreisschlüssel, falls die Region keinen hinterlegt hat (z. B. 05754)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $region = $this->regions->findByKey((string) $input->getArgument('region'));
        $district = (string) ($input->getOption('district') ?? self::DISTRICTS[$region?->getKey() ?? ''] ?? '');
        if ($region === null || preg_match('/^\d{5}$/', $district) !== 1) {
            $io->error('Unbekannte Region oder kein fünfstelliger Kreisschlüssel.');

            return Command::INVALID;
        }

        $data = json_decode($this->http->request('GET', self::SERVICE, ['timeout' => 120, 'headers' => ['User-Agent' => 'map-builder/1.0']])->getContent(), true);
        $towns = [];
        $stand = '';
        foreach (\is_array($data['features'] ?? null) ? $data['features'] : [] as $feature) {
            $properties = $feature['properties'] ?? [];
            if (!str_starts_with((string) ($properties['KN'] ?? ''), $district)) {
                continue;
            }
            // The shapes are only useful under the names the listing files its offers under.
            $name = (string) $this->cities->normalize((string) ($properties['GN'] ?? ''), $region);
            if (!$this->cities->isMunicipality($name, $region)) {
                $io->error(sprintf('"%s" ist keine Kommune, die der Ticker kennt.', (string) ($properties['GN'] ?? '')));

                return Command::FAILURE;
            }
            $geometry = $feature['geometry'] ?? [];
            $towns[$name] = ($geometry['type'] ?? '') === 'MultiPolygon' ? $geometry['coordinates'] : [$geometry['coordinates'] ?? []];
            $stand = max($stand, (string) ($properties['STAND'] ?? ''));
        }
        if ($towns === []) {
            $io->error(sprintf('Der Dienst nennt keine Kommune mit dem Kreisschlüssel %s.', $district));

            return Command::FAILURE;
        }
        ksort($towns);

        $map = [
            'source' => 'Geobasis NRW, Digitale Verwaltungsgrenzen (DVG2)',
            'license' => 'Datenlizenz Deutschland – Zero – Version 2.0',
            'stand' => $stand,
            'fetched' => $this->clock->now()->format('Y-m-d'),
        ] + SportMapBuilder::build($towns);
        file_put_contents($this->maps->path($region), json_encode($map, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR)."\n");

        $io->success(sprintf('%d Kommunen, Stand %s: %s', \count($towns), $stand, $this->maps->path($region)));

        return Command::SUCCESS;
    }
}
