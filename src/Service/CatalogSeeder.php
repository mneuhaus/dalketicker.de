<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Category;
use App\Entity\Event;
use App\Entity\Region;
use App\Entity\Source;
use App\Entity\SportPage;
use App\Entity\SportProvider;
use App\Entity\Venue;
use App\Enum\EventStatus;
use App\Enum\SourceType;
use App\Repository\CategoryRepository;
use App\Repository\EventRepository;
use App\Repository\RegionRepository;
use App\Repository\SourceRepository;
use App\Repository\SportProviderRepository;
use App\Sport\ListedProviders;
use App\Sport\SportPageFetcher;
use App\Repository\VenueRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\String\Slugger\SluggerInterface;

/**
 * Seeds the real catalogue (categories + sources) idempotently and, on demand,
 * a batch of demo events. Used both by the data fixtures (dev) and the
 * prod-safe `dalketicker:seed` command.
 */
final class CatalogSeeder
{
    /**
     * Aggregator/competitor feeds that re-bundle other people's events. For
     * these we only show facts (title/date/place/price) + a link, never their
     * description text or images. {@see Source::isFactsOnly()}.
     */
    private const FACTS_ONLY_SOURCES = [
        'radio_gt', 'erfolgskreis_gt', 'marktcom', 'flowl',
        // Pool fed by many independent parishes, not one organizer's own site.
        'ekvw_gt',
        'paderborner_land_events', 'teutoburgerwald_events', 'teutoburgerwald_minden_luebbecke_events', 'westliches_weserbergland_events',
        'owl_live_paderborn', 'nw_kreis_paderborn_events',
        'ewu_bund_reitsport', 'ewu_bund_reitsport_paderborn',
        'ewu_bund_reitsport_minden_luebbecke', 'ewu_bund_reitsport_bielefeld',
    ];

    /** @var array<string, Category> */
    private array $categories = [];
    /** @var array<string, Venue> */
    private array $venues = [];
    /** @var array<string, Region> */
    private array $regions = [];
    /** @var array<string, Source> */
    private array $sources = [];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly CategoryRepository $categoryRepo,
        private readonly RegionRepository $regionRepo,
        private readonly SourceRepository $sourceRepo,
        private readonly SportProviderRepository $sportProviderRepo,
        private readonly VenueRepository $venueRepo,
        private readonly EventRepository $eventRepo,
        private readonly SluggerInterface $slugger,
        private readonly ClockInterface $clock,
    ) {
    }

    /** Idempotently create/update categories and sources. Safe to run anytime. */
    public function seedCatalog(): void
    {
        foreach ($this->regionDefs() as $key => $def) {
            $region = $this->regionRepo->findByKey($key) ?? new Region($key, $def['siteName'], $def['areaName'], $def['canonicalHost']);
            $region
                ->setSiteName($def['siteName'])
                ->setAreaName($def['areaName'])
                ->setTagline($def['tagline'])
                ->setCanonicalHost($def['canonicalHost'])
                ->setHostAliases($def['hostAliases'])
                ->setThemeColor($def['themeColor'])
                ->setLogoLetter($def['logoLetter'])
                ->setDefaultCity($def['defaultCity'])
                ->setCities($def['cities'])
                ->setCityAliases($def['cityAliases'])
                ->setEnabled($def['enabled']);
            $this->em->persist($region);
            $this->regions[$key] = $region;
        }

        foreach ($this->categoryDefs() as $slug => [$name, $color, $order]) {
            $category = $this->categoryRepo->findBySlug($slug) ?? new Category($name, $slug);
            $category->setName($name)->setColor($color)->setIcon(null)->setSortOrder($order);
            $this->em->persist($category);
            $this->categories[$slug] = $category;
        }

        foreach ($this->sourceDefs() as $key => $def) {
            [$regionKey, $name, $type, $url, $importer, $city, $enabled] = array_slice($def, 0, 7);
            $sourceConfig = \is_array($def[7] ?? null) ? $def[7] : [];
            $region = $this->regions[$regionKey] ?? $this->regionRepo->findByKey($regionKey);
            if ($region === null) {
                throw new \RuntimeException(sprintf('Region "%s" for source "%s" is not configured.', $regionKey, $key));
            }
            $isNew = false;
            $source = $this->sourceRepo->findByKey($key, $region);
            if ($source === null) {
                $source = new Source($key, $name, $type, $region);
                $isNew = true;
            }
            $source->setRegion($region)->setName($name)->setType($type)->setUrl($url)->setImporter($importer);
            if ($sourceConfig !== []) {
                $source->setConfig(array_merge($source->getConfig(), $sourceConfig));
            }
            if ($city !== null) {
                $config = $source->getConfig();
                $config['city'] = $city;
                $source->setConfig($config);
            }
            // Don't override an operator's choices on re-seed:
            if ($isNew) {
                $source->setEnabled($enabled);
            }
            // Aggregators that bundle third-party events -> facts only (no
            // foreign description text/images), per the legal safeguard.
            if ($isNew || \in_array($key, self::FACTS_ONLY_SOURCES, true)) {
                $source->setFactsOnly(\in_array($key, self::FACTS_ONLY_SOURCES, true));
            }
            $this->em->persist($source);
            $this->sources[$key] = $source;
        }

        $this->seedSportProviders();

        $this->em->flush();
    }

    /**
     * The providers of the sport section and the pages their training times
     * are read from. Like the sources: name, town and pages follow this list
     * on every seed, "enabled" is only set for a new provider.
     */
    private function seedSportProviders(): void
    {
        foreach ($this->sportProviderDefs() as $slug => [$regionKey, $name, $kind, $city, $website, $pages]) {
            $region = $this->regions[$regionKey] ?? $this->regionRepo->findByKey($regionKey);
            if ($region === null) {
                throw new \RuntimeException(sprintf('Region "%s" for sport provider "%s" is not configured.', $regionKey, $slug));
            }
            $provider = $this->sportProviderRepo->findBySlug($slug, $region) ?? new SportProvider($region, $slug, $name, $city);
            $provider->setName($name)->setKind($kind)->setCity($city)->setWebsite($website);
            foreach ($pages as [$url, $followPattern, $followMode]) {
                ($provider->findPage($url) ?? new SportPage($provider, $url))->setFollow($followPattern, $followMode);
            }
            $this->em->persist($provider);
        }

        // Providers that name their sports without times to read: no page,
        // nothing to check. Whether their sports show is the admin's choice
        // and stays as it is.
        $region = $this->regions['guetersloh'] ?? $this->regionRepo->findByKey('guetersloh');
        foreach ($region !== null ? ListedProviders::guetersloh() : [] as $slug => [$name, $kind, $city, $website, $sports]) {
            $provider = $this->sportProviderRepo->findBySlug($slug, $region) ?? new SportProvider($region, $slug, $name, $city);
            $provider->setName($name)->setKind($kind)->setCity($city)->setWebsite($website)->setListedSports($sports);
            $this->em->persist($provider);
        }
    }

    /**
     * The first five are the pilot: clubs in five towns, each publishing its
     * whole programme in another form (cards, a table, running text, a PDF, a
     * club platform). The rest fills the map: every town of the district, and
     * what the pilot hardly had (martial arts, archery and shooting, swimming,
     * rehabilitation sport). A club whose departments keep their times on
     * pages of their own gets one entry per page, so every offer links to the
     * page it stands on.
     *
     * @return array<string, array{0: string, 1: string, 2: string, 3: string, 4: string, 5: list<array{0: string, 1: ?string, 2: ?string}>}>
     *                                                                                                                                  slug => [region, name, kind, town, website, [[page, link rule, link mode]]]
     */
    private function sportProviderDefs(): array
    {
        return [
            'fc-greffen' => ['guetersloh', 'FC Greffen 1946', SportProvider::KIND_CLUB, 'Harsewinkel', 'https://www.fc-greffen.de/', [
                ['https://www.fc-greffen.de/sport/', null, null],
            ]],
            'victoria-clarholz' => ['guetersloh', 'TSV Victoria Clarholz', SportProvider::KIND_CLUB, 'Herzebrock-Clarholz', 'https://victoria-clarholz.de/', [
                ['https://victoria-clarholz.de/index.php?id=663', null, null],
            ]],
            'tv-verl' => ['guetersloh', 'TV Verl von 1912', SportProvider::KIND_CLUB, 'Verl', 'https://tv-verl.de/', [
                ['https://tv-verl.de/sportangebote/', null, null],
                ['https://tv-verl.de/kooperationen/geh-treff-verl/', null, null],
                ['https://www.tri-sport-team.de/home/verein/training/', null, null],
            ]],
            // The plan is a PDF whose file name carries its month.
            'tv-werther' => ['guetersloh', 'TV Werther 04', SportProvider::KIND_CLUB, 'Werther (Westf.)', 'https://www.tv-werther.de/', [
                ['https://www.tv-werther.de/index.php/uebungsplan.html', 'Ue-?plan[^/]*\.pdf', SportPageFetcher::FOLLOW_FIRST],
            ]],
            // The offer search spreads over several pages.
            'sv-spexard' => ['guetersloh', 'SV Spexard 1950', SportProvider::KIND_CLUB, 'Gütersloh', 'https://www.svspexard.de/', [
                ['https://www.svspexard.de/de/sportangebot/deinen-sport-finden/sportsuche/', 'Special_Club_SearchList108_page=\d+', SportPageFetcher::FOLLOW_ALL],
            ]],

            // Gütersloh
            'guetersloher-tv' => ['guetersloh', 'Gütersloher Turnverein von 1879', SportProvider::KIND_CLUB, 'Gütersloh', 'https://gtv1879.de/', [
                ['https://judo.gtv1879.de/2014/09/27/trainingszeiten/', null, null],
                ['https://karate.gtv1879.de/training-zeit-ort/', null, null],
                ['https://fechten.gtv1879.de/trainingszeiten/', null, null],
                ['https://badminton.gtv1879.de/training/', null, null],
                ['https://gtv1879.de/darts/', null, null],
            ]],
            'guetersloher-judo-club' => ['guetersloh', 'Gütersloher Judo Club 1970', SportProvider::KIND_CLUB, 'Gütersloh', 'https://gjc-1970.jimdofree.com/', $this->pages('https://gjc-1970.jimdofree.com/', [''])],
            'grsv-guetersloh' => ['guetersloh', 'Gesundheits- und Rehabilitationssportverein Gütersloh', SportProvider::KIND_CLUB, 'Gütersloh', 'https://www.grsv-gt.de/', $this->pages('https://www.grsv-gt.de/', ['bungsplan'])],
            'guetersloher-sv-1906' => ['guetersloh', 'Gütersloher Schwimmverein von 1906', SportProvider::KIND_CLUB, 'Gütersloh', 'https://www.gsv1906.de/', $this->pages('https://www.gsv1906.de/', ['wir-im-gsv/trainingszeiten/'])],
            'dlrg-guetersloh' => ['guetersloh', 'DLRG Ortsgruppe Gütersloh', SportProvider::KIND_CLUB, 'Gütersloh', 'https://guetersloh.dlrg.de/', $this->pages('https://guetersloh.dlrg.de/', ['training-und-kurse/trainingszeiten/'])],
            'tv-isselhorst' => ['guetersloh', 'Turnverein Isselhorst von 1894', SportProvider::KIND_CLUB, 'Gütersloh', 'https://www.turnverein-isselhorst.de/', $this->pages('https://www.turnverein-isselhorst.de/', [
                'kurse/', 'abteilungen/gehtreff/', 'abteilungen/judo/', 'abteilungen/leichtathletik/', 'abteilungen/tischtennis/',
                'abteilungen/turnen/', 'abteilungen/volleyball/', 'abteilungen/walking/',
            ])],
            'tus-friedrichsdorf' => ['guetersloh', 'TuS Friedrichsdorf 1900', SportProvider::KIND_CLUB, 'Gütersloh', 'https://www.tus-friedrichsdorf.de/', $this->pages('https://www.tus-friedrichsdorf.de/', [
                'breitensport/trainingszeiten-2/', 'badminton/trainingszeiten/', 'fussball-jugend/trainingszeiten-3/', 'fussball-senioren/trainingszeiten-1/',
                'kunstturnen/trainingszeiten-4/', 'rhytm-sportgymnastik/trainingszeiten-6/', 'shaolin-kempo/trainingszeiten-7/',
            ])],
            'tsc-gruen-weiss-casino' => ['guetersloh', 'TSC Grün-Weiß-Casino Gütersloh', SportProvider::KIND_CLUB, 'Gütersloh', 'https://www.gwc-gt.de/', $this->pages('https://www.gwc-gt.de/', ['termine/'])],
            'cvjm-guetersloh' => ['guetersloh', 'CVJM Gütersloh', SportProvider::KIND_CLUB, 'Gütersloh', 'https://cvjm-guetersloh.de/', $this->pages('https://cvjm-guetersloh.de/', ['sport'])],
            'djk-guetersloh' => ['guetersloh', 'DJK Gütersloh 1923', SportProvider::KIND_CLUB, 'Gütersloh', 'https://www.djkguetersloh.de/', $this->pages('https://www.djkguetersloh.de/abteilungen/', [
                'laufsport/', 'kinder-breitensport/', 'tanzsport/', 'karambolage-billard/', 'walking-nordic-walking/', 'gesundheitssport/',
                'tischtennis/', 'volleyball/', 'badminton/', 'fussballtennis/',
            ])],
            'flg-guetersloh' => ['guetersloh', 'FLG Gütersloh (Freizeit-Laufgruppe)', SportProvider::KIND_CLUB, 'Gütersloh', 'https://www.flg-guetersloh.de/', $this->pages('https://www.flg-guetersloh.de/', ['walking-nordic-walking/'])],
            'postsv-guetersloh' => ['guetersloh', 'Postsportverein Gütersloh von 1951', SportProvider::KIND_CLUB, 'Gütersloh', 'https://postsportverein-guetersloh.de/', $this->pages('https://postsportverein-guetersloh.de/', ['lauftreffs/'])],
            'sv-pavenstaedt' => ['guetersloh', 'Schützenverein Pavenstädt', SportProvider::KIND_CLUB, 'Gütersloh', 'https://svpavenstaedt.de/', $this->pages('https://svpavenstaedt.de/sport/', [
                '3d-feldbogen/', 'world-archery/', 'luftgewehr-luftpistole/',
            ])],
            'gehtreffs-guetersloh' => ['guetersloh', 'Gütersloher Gehtreffs (Stadt Gütersloh)', SportProvider::KIND_MUNICIPALITY, 'Gütersloh', 'https://www.guetersloh.de/', $this->pages('https://www.guetersloh.de/', ['de/leben-in-guetersloh/sport/bewegungsangebote.php'])],

            // Rheda-Wiedenbrück
            'karate-asahi' => ['guetersloh', 'Karateverein Asahi', SportProvider::KIND_CLUB, 'Rheda-Wiedenbrück', 'https://www.asahi-karate.net/', $this->pages('https://www.asahi-karate.net/', ['trainingszeiten'])],
            'wiedenbruecker-tv' => ['guetersloh', 'Wiedenbrücker TV 1887', SportProvider::KIND_CLUB, 'Rheda-Wiedenbrück', 'https://xn--wiedenbrckertv-nsb.de/', $this->pages('https://xn--wiedenbrckertv-nsb.de/Abteilungen/', [
                'Aikido/', 'Badminton/', 'Frauengymnastik/', 'Geraeteturnen/', 'Handball/', 'Judo/', 'Kinderturnen/', 'Kraftraum/', 'Leichtathletik/',
                'Reha-Sport/1/', 'Rugby/', 'Schwimmen/', 'Seniorengymnastik/', 'Shaolin-Kempo/', 'Spiel-und-Sport/', 'Trampolin/', 'Volleyball/',
                'Walking-Nordic-Walking/',
            ])],
            'tsg-rheda' => ['guetersloh', 'TSG Rheda', SportProvider::KIND_CLUB, 'Rheda-Wiedenbrück', 'https://tsg-rheda.de/', $this->pages('https://tsg-rheda.de/sportangebot/', [
                'handball/trainingszeiten-handball/', 'badminton/trainingszeiten-badminton/', 'judo/training/',
            ])],
            'dlrg-rheda-wiedenbrueck' => ['guetersloh', 'DLRG Ortsgruppe Rheda-Wiedenbrück', SportProvider::KIND_CLUB, 'Rheda-Wiedenbrück', 'https://rheda-wiedenbrueck.dlrg.de/', $this->pages('https://rheda-wiedenbrueck.dlrg.de/', ['kurse-und-sicherheit/trainingszeiten/'])],

            // Halle (Westf.)
            'karate-dojo-halle' => ['guetersloh', 'Karate Dojo Halle', SportProvider::KIND_CLUB, 'Halle (Westf.)', 'https://www.karate-dojo-halle.de/', $this->pages('https://www.karate-dojo-halle.de/', ['?page=trainingszeiten'])],
            'sc-halle' => ['guetersloh', 'SC Halle 1919', SportProvider::KIND_CLUB, 'Halle (Westf.)', 'https://www.sc-halle.de/', $this->pages('https://www.sc-halle.de/', ['gymnastik'])],
            // The handball department's own site (rothosen.de) still shows the plan of spring 2026: not read.
            'tg-hoerste' => ['guetersloh', 'TG Hörste', SportProvider::KIND_CLUB, 'Halle (Westf.)', 'https://xn--tghrste-c1a.de/', $this->pages('https://xn--tghrste-c1a.de/', ['verein/trainingszeiten/'])],
            'dlrg-halle' => ['guetersloh', 'DLRG Ortsgruppe Halle', SportProvider::KIND_CLUB, 'Halle (Westf.)', 'https://halle-we.dlrg.de/', $this->pages('https://halle-we.dlrg.de/', ['kurse-und-seminare/trainingszeiten/'])],

            // Borgholzhausen
            'rsv-borgholzhausen' => ['guetersloh', 'RSV Borgholzhausen', SportProvider::KIND_CLUB, 'Borgholzhausen', 'https://rsv-borgholzhausen.de/', $this->pages('https://rsv-borgholzhausen.de/', ['sportangebot'])],
            'boxsportverein-borgholzhausen' => ['guetersloh', 'Boxsportverein Borgholzhausen', SportProvider::KIND_CLUB, 'Borgholzhausen', 'http://www.boxsportverein-borgholzhausen.de/', $this->pages('http://www.boxsportverein-borgholzhausen.de/', ['Training'])],
            'lc-solbad-ravensberg' => ['guetersloh', 'LC Solbad Ravensberg', SportProvider::KIND_CLUB, 'Borgholzhausen', 'https://www.lcsolbad.de/', $this->pages('https://www.lcsolbad.de/', ['abteilungen/walking/walking-training/'])],

            // Versmold
            'sv-knetterhausen' => ['guetersloh', 'Schießverein Knetterhausen', SportProvider::KIND_CLUB, 'Versmold', 'https://svknetterhausen.com/', $this->pages('https://svknetterhausen.com/', ['trainingszeiten/'])],
            'spvg-versmold' => ['guetersloh', 'Spvg Versmold', SportProvider::KIND_CLUB, 'Versmold', 'https://www.spvg-versmold.de/', [
                ['https://www.spvg-versmold.de/breitensport.html', null, null],
                ['https://www.schwimmen-versmold.de/', null, null],
            ]],
            'sc-peckeloh' => ['guetersloh', 'SC Peckeloh 1960', SportProvider::KIND_CLUB, 'Versmold', 'https://www.sc-peckeloh.de/', [
                ['https://www.sc-peckeloh.de/badminton/', null, null],
                ['https://www.sc-peckeloh.de/breitensport/erwachsene/aks-karate/', null, null],
                ['https://www.sc-peckeloh.de/breitensport/kinder/aks-karate/', null, null],
                // The courses change with every season, so their pages are found by a rule.
                ['https://www.sc-peckeloh.de/breitensport/kurse/', '/breitensport/kurse/[^/]+/$', SportPageFetcher::FOLLOW_ALL],
            ]],

            // Steinhagen
            'tsv-amshausen' => ['guetersloh', 'TSV Amshausen 1924', SportProvider::KIND_CLUB, 'Steinhagen', 'https://tsv-amshausen.de/', $this->pages('https://tsv-amshausen.de/', [''])],
            'sc-steinhagen-amshausen' => ['guetersloh', 'Schwimmclub Steinhagen-Amshausen', SportProvider::KIND_CLUB, 'Steinhagen', 'https://scsa.de/', $this->pages('https://scsa.de/', ['trainingszeiten-schwimmen/'])],

            // Schloß Holte-Stukenbrock
            'tg-sende' => ['guetersloh', 'TG Sende 1919', SportProvider::KIND_CLUB, 'Schloß Holte-Stukenbrock', 'https://www.tg-sende.de/', $this->pages('https://www.tg-sende.de/', ['uebungszeiten/'])],
            'fc-stukenbrock' => ['guetersloh', 'FC Stukenbrock', SportProvider::KIND_CLUB, 'Schloß Holte-Stukenbrock', 'https://fc-stukenbrock.de/', $this->pages('https://fc-stukenbrock.de/', ['breitensport_jugend/', 'breitensport_erwachsene/'])],
            'vfb-schloss-holte' => ['guetersloh', 'VfB Schloß Holte 1919', SportProvider::KIND_CLUB, 'Schloß Holte-Stukenbrock', 'https://www.vfbschlossholte.de/', $this->pages('https://www.vfbschlossholte.de/', ['taekwondo/'])],
            'psv-stukenbrock-senne' => ['guetersloh', 'PSV Stukenbrock-Senne', SportProvider::KIND_CLUB, 'Schloß Holte-Stukenbrock', 'https://psv-stukenbrock-senne.de/', $this->pages('https://psv-stukenbrock-senne.de/', [
                'budo/judo/', 'budo/karate/', 'breitensport/kurse/',
            ])],
            'dlrg-schloss-holte-stukenbrock' => ['guetersloh', 'DLRG Ortsgruppe Schloß Holte-Stukenbrock', SportProvider::KIND_CLUB, 'Schloß Holte-Stukenbrock', 'https://schloss-holte-stukenbrock.dlrg.de/', $this->pages('https://schloss-holte-stukenbrock.dlrg.de/', ['training-ausbildung/trainingszeiten/'])],
            'laufspass-sende' => ['guetersloh', 'Laufspass SW Sende', SportProvider::KIND_CLUB, 'Schloß Holte-Stukenbrock', 'https://laufspass.swsende.de/', $this->pages('https://laufspass.swsende.de/', ['treff/treffpunkte/'])],

            // Rietberg
            'dlrg-rietberg' => ['guetersloh', 'DLRG Ortsgruppe Rietberg', SportProvider::KIND_CLUB, 'Rietberg', 'https://rietberg.dlrg.de/', $this->pages('https://rietberg.dlrg.de/', ['kurse-und-sicherheit/trainingszeiten/'])],
            'westfalia-neuenkirchen' => ['guetersloh', 'TuS Westfalia Neuenkirchen', SportProvider::KIND_CLUB, 'Rietberg', 'https://tus-westfalia-neuenkirchen.de/', $this->pages('https://tus-westfalia-neuenkirchen.de/', [
                'lauftreff', 'sportgruppen', 'tanzgruppen', 'breitensportdamen', 'herren-breitensport', 'seniorensport', 'boule',
            ])],

            // Langenberg
            'sv-benteler' => ['guetersloh', 'SV 56 Benteler', SportProvider::KIND_CLUB, 'Langenberg', 'https://sv-benteler.de/', $this->pages('https://sv-benteler.de/', ['trainingszeiten'])],
            'tve-langenberg' => ['guetersloh', 'TV Einigkeit Langenberg', SportProvider::KIND_CLUB, 'Langenberg', 'https://www.tve-langenberg.de/', $this->pages('https://www.tve-langenberg.de/', [
                'bodyforming', 'eltern-kind-turnen', 'fitness-fuer-sie', 'fitnessgymnastik', 'flotte-truppe', 'kampfsportfitness',
                'kinderturnen', 'leichtathletik-fuer-kinder', 'laufen', 'leistungsturnen', 'maedchenturnen', 'jungenturnen', 'radwandern', 'schwimmen',
                'selbstverteidigung-fuer-frauen-maedchen', 'seniorenturnen', 'tischtennis', 'triathlon', 'ving-tsun', 'walking',
            ])],
            'gruen-weiss-langenberg' => ['guetersloh', 'SV Grün-Weiß Langenberg-Benteler 1928', SportProvider::KIND_CLUB, 'Langenberg', 'https://www.gruen-weiss-langenberg.de/', $this->pages('https://www.gruen-weiss-langenberg.de/', ['trainingszeiten'])],

            // Harsewinkel
            'sw-marienfeld' => ['guetersloh', 'SW Marienfeld 1930', SportProvider::KIND_CLUB, 'Harsewinkel', 'https://sw-marienfeld.de/', $this->pages('https://sw-marienfeld.de/', [
                'hallensport/gymnastik-fitness/trainingszeiten/', 'hallensport/tischtennis/trainingszeiten/', 'hallensport/badminton/gruppen-_-trainingszeiten/',
                'hallensport/basketball/trainingszeiten/', 'hallensport/volleyball/trainingszeiten/', 'darts-_-skat/darts/trainingszeiten-_-adresse/',
                'freiluftsport/lauftreff/', 'freiluftsport/lg-marienfeld/lauftreff/',
            ])],
            'tsg-harsewinkel' => ['guetersloh', 'TSG Harsewinkel von 1925', SportProvider::KIND_CLUB, 'Harsewinkel', 'https://www.tsg-harsewinkel.de/', $this->pages('https://www.tsg-harsewinkel.de/', ['turnen'])],

            // Herzebrock-Clarholz
            'herzebrocker-sv' => ['guetersloh', 'Herzebrocker SV', SportProvider::KIND_CLUB, 'Herzebrock-Clarholz', 'https://sport.herzebrockersv.de/', $this->pages('https://sport.herzebrockersv.de/', [
                'abteilungen/gymnastik-fitness-gesundheit', 'abteilungen/kinderturnen', 'abteilungen/handball/trainingszeiten',
                'abteilungen/tischtennis/trainingszeiten', 'hapkido-2',
            ])],
            'dlrg-herzebrock-clarholz' => ['guetersloh', 'DLRG Ortsgruppe Herzebrock-Clarholz', SportProvider::KIND_CLUB, 'Herzebrock-Clarholz', 'https://herzebrock-clarholz.dlrg.de/', $this->pages('https://herzebrock-clarholz.dlrg.de/', ['ausbildung/schwimmtraining/'])],

            // Second round: the rest of the research list that keeps weekly
            // times on a page anyone can read, the public baths among them.
            'sv-avenwedde' => ['guetersloh', 'SV Avenwedde 1925', SportProvider::KIND_CLUB, 'Gütersloh', 'https://sv-avenwedde.de/', $this->pages('https://sv-avenwedde.de/hallensport/', [
                'kinderturnen/', 'damenturnen/', 'herren-freizeitsport/',
            ])],
            'sva-guetersloh' => ['guetersloh', 'SVA Gütersloh', SportProvider::KIND_CLUB, 'Gütersloh', 'https://sva-guetersloh.de/', [
                ['https://sva-guetersloh.de/badminton/', null, null],
                ['https://sva-guetersloh.de/eltern-kind-turnen/', null, null],
                ['https://sva-guetersloh.de/damengymnastik/', null, null],
                ['https://sva-guetersloh.de/herrengymnastik/', null, null],
                ['https://sva-guetersloh.de/walking/', null, null],
                ['https://sva-reha-sport.de/reha-angebote/', null, null],
                ['https://hapkido-gt.de/?page_id=17', null, null],
            ]],
            // The city's list of sport open to people with a disability, most of it at clubs in the neighbouring towns.
            'inklusion-guetersloh' => ['guetersloh', 'Stadt Gütersloh: Inklusive Sportlandschaft', SportProvider::KIND_MUNICIPALITY, 'Gütersloh', 'https://www.guetersloh.de/', $this->pages('https://www.guetersloh.de/', ['de/leben-in-guetersloh/sport/sport-und-inklusion.php'])],
            'baeder-guetersloh' => ['guetersloh', 'Stadtwerke Gütersloh Bäder (Welle, Nordbad)', SportProvider::KIND_MUNICIPALITY, 'Gütersloh', 'https://www.welle-guetersloh.de/', $this->pages('https://shop.welle-guetersloh.de/', ['de/lesson_plans/list/'])],
            'tanzsport-teuto' => ['guetersloh', 'Tanz-Sport Teuto', SportProvider::KIND_CLUB, 'Borgholzhausen', 'http://www.tanzsportteuto.de/', $this->pages('http://www.tanzsportteuto.de/', [''])],
            'lindenbad-halle' => ['guetersloh', 'Lindenbad Halle', SportProvider::KIND_MUNICIPALITY, 'Halle (Westf.)', 'https://lindenbad.de/', $this->pages('https://lindenbad.de/', ['kursangebote/'])],
            'rsg-harsewinkel' => ['guetersloh', 'RSG Harsewinkel 1992', SportProvider::KIND_CLUB, 'Harsewinkel', 'https://www.rsg-harsewinkel.de/', $this->pages('https://www.rsg-harsewinkel.de/', ['abteilungen/'])],
            'rfv-harsewinkel' => ['guetersloh', 'Reit- und Fahrverein Harsewinkel', SportProvider::KIND_CLUB, 'Harsewinkel', 'https://www.rfv-harsewinkel.de/', [
                ['https://www.rfv-harsewinkel.de/', 'Belegungsplan[^/]*\.pdf', SportPageFetcher::FOLLOW_FIRST],
            ]],
            'hallenbad-harsewinkel' => ['guetersloh', 'Frei- und Hallenbad Harsewinkel', SportProvider::KIND_MUNICIPALITY, 'Harsewinkel', 'https://www.harsewinkel.de/', $this->pages('https://www.harsewinkel.de/', ['portal/seiten/frei-und-hallenbad-900000082-34050.html'])],
            'dlrg-langenberg' => ['guetersloh', 'DLRG Ortsgruppe Langenberg', SportProvider::KIND_CLUB, 'Langenberg', 'https://langenberg.dlrg.de/', [
                ['https://langenberg.dlrg.de/kurse-und-training/trainingszeiten/', 'UEbungsplan[^/]*\.pdf', SportPageFetcher::FOLLOW_FIRST],
            ]],
            'djk-rheda' => ['guetersloh', 'DJK Grün-Weiß Rheda', SportProvider::KIND_CLUB, 'Rheda-Wiedenbrück', 'https://www.djkrheda.de/', $this->pages('https://www.djkrheda.de/sport/', [
                'basketball/herren-i', 'basketball/herren-ii', 'basketball/herren-hobby', 'basketball/u16', 'basketball/u14', 'basketball/u12',
                'rollstuhlbasketball', 'volleyball/hobbytruppe-m%C3%A4nner', 'volleyball/hobbytruppe-erwachsene', 'volleyball/volleyball-jugend',
                'gymnastik/gymnastik-f%C3%BCr-frauen-ab-40', 'gymnastik/fitness-f%C3%BCr-herren-ab-40',
                'gymnastik/gymnastik-und-fitness-mit-musik-f%C3%BCr-damen-ab-35', 'eltern-kind-turnen', 'after-work-fitness-f%C3%BCr-m%C3%A4nner',
                'lady-fit', 'kids-in-bewegung',
            ])],
            'freibadverein-wiedenbrueck' => ['guetersloh', 'Förderverein Freibad Wiedenbrück', SportProvider::KIND_CLUB, 'Rheda-Wiedenbrück', 'https://www.freibadverein-wiedenbrueck.de/', $this->pages('https://www.freibadverein-wiedenbrueck.de/', ['kurse/'])],
            'baeder-rheda-wiedenbrueck' => ['guetersloh', 'Bäder der Stadt Rheda-Wiedenbrück', SportProvider::KIND_MUNICIPALITY, 'Rheda-Wiedenbrück', 'https://www.rheda-wiedenbrueck.de/', $this->pages('https://www.rheda-wiedenbrueck.de/', ['freizeit-tourismus/aktiv-in-rhwd/baeder/'])],
            'zrfv-rietberg-druffel' => ['guetersloh', 'ZRFV Rietberg-Druffel', SportProvider::KIND_CLUB, 'Rietberg', 'https://www.reitverein-rietberg.de/', $this->pages('https://www.reitverein-rietberg.de/', ['der-verein/reitunterricht/'])],
            'gartenschaupark-rietberg' => ['guetersloh', 'Gartenschaupark Rietberg: Sport im Park', SportProvider::KIND_MUNICIPALITY, 'Rietberg', 'https://www.gartenschaupark-rietberg.de/', $this->pages('https://www.gartenschaupark-rietberg.de/', ['unser-park/sport-im-park.html'])],
            'asg-teutoburger-wald' => ['guetersloh', 'ASG Teutoburger Wald', SportProvider::KIND_CLUB, 'Schloß Holte-Stukenbrock', 'https://www.asgtw.de/', $this->pages('https://www.asgtw.de/', [''])],
            'ttsv-schloss-holte-sende' => ['guetersloh', 'TTSV Schloß Holte-Sende', SportProvider::KIND_CLUB, 'Schloß Holte-Stukenbrock', 'https://www.ttsv-schlossholte-sende.de/', $this->pages('https://www.ttsv-schlossholte-sende.de/', [''])],
            'gartenhallenbad-shs' => ['guetersloh', 'Gartenhallenbad Schloß Holte-Stukenbrock', SportProvider::KIND_MUNICIPALITY, 'Schloß Holte-Stukenbrock', 'https://www.stadtwerke-shs.de/', $this->pages('https://www.stadtwerke-shs.de/', ['gartenhallenbad/oeffnungszeiten.html'])],
            'awo-steinhagen' => ['guetersloh', 'AWO Ortsverein Steinhagen', SportProvider::KIND_OTHER, 'Steinhagen', 'https://www.awo-ortsverein-steinhagen.de/', $this->pages('https://www.awo-ortsverein-steinhagen.de/', ['was-wann-wo/'])],
            'dlrg-verl' => ['guetersloh', 'DLRG Ortsgruppe Verl', SportProvider::KIND_CLUB, 'Verl', 'https://verl.dlrg.de/', [
                ['https://verl.dlrg.de/informieren/trainingszeiten/', 'Hallenplan[^/]*\.pdf', SportPageFetcher::FOLLOW_FIRST],
            ]],
            'ttc-verl' => ['guetersloh', 'TTC 1972 Verl', SportProvider::KIND_CLUB, 'Verl', 'http://www.ttcverl.de/', $this->pages('http://www.ttcverl.de/', ['training.php'])],
            'sportfreunde-loxten' => ['guetersloh', 'Sportfreunde Loxten', SportProvider::KIND_CLUB, 'Versmold', 'https://www.sportfreunde-loxten.de/', $this->pages('https://www.sportfreunde-loxten.de/', [
                'aerobic-gruppe', 'bauch-beine-po-ruecken-gymnastik', 'mittwochsmanner', 'freitagsmanner', 'purzelturnen', 'seniorensport',
            ])],
            'spvg-hesselteich' => ['guetersloh', 'Spvg Hesselteich-Siedinghausen', SportProvider::KIND_CLUB, 'Versmold', 'https://www.spvg-hesselteich.de/', $this->pages('https://www.spvg-hesselteich.de/', [''])],
            // Third round: clubs the first research had missed, found by going
            // through the towns' club registers.
            'box-club-guetersloh' => ['guetersloh', 'Box-Club Gütersloh', SportProvider::KIND_CLUB, 'Gütersloh', 'https://www.boxclubguetersloh.de/', $this->pages('https://www.boxclubguetersloh.de/', ['trainingsplan/'])],
            'cfb-guetersloh' => ['guetersloh', 'CfB Gütersloh (Club für Badminton)', SportProvider::KIND_CLUB, 'Gütersloh', 'https://www.guetersloh.de/de/vereinsverzeichnis/vereine/3303851362.php', $this->pages('https://www.guetersloh.de/', ['de/vereinsverzeichnis/vereine/3303851362.php'])],
            'guetersloher-schachverein' => ['guetersloh', 'Gütersloher Schachverein von 1923', SportProvider::KIND_CLUB, 'Gütersloh', 'https://gtsv23.de/', $this->pages('https://gtsv23.de/', ['wir-uber-uns/spielbetrieb/spielabend-ort/'])],
            'blau-gelb-guetersloh' => ['guetersloh', 'Sportvereinigung Blau-Gelb Gütersloh', SportProvider::KIND_CLUB, 'Gütersloh', 'https://blau-gelb-guetersloh.jimdofree.com/', $this->pages('https://blau-gelb-guetersloh.jimdofree.com/', [''])],
            'ravensberger-squash-club' => ['guetersloh', '1. Ravensberger Squash Club', SportProvider::KIND_CLUB, 'Halle (Westf.)', 'https://ravensberger-squash-club.de/', $this->pages('https://ravensberger-squash-club.de/', ['?page_id=105'])],
            'drk-halle' => ['guetersloh', 'DRK-Begegnungsstätte Halle', SportProvider::KIND_OTHER, 'Halle (Westf.)', 'https://www.drk-guetersloh.de/', $this->pages('https://www.drk-guetersloh.de/', ['begegnungsstaette-halle'])],
            'karate-mushin-halle' => ['guetersloh', 'Karate Dojo Mushin Halle', SportProvider::KIND_CLUB, 'Halle (Westf.)', 'https://www.karate-mushin.de/', $this->pages('https://www.karate-mushin.de/', ['trainingszeiten/'])],
            'schachklub-halle' => ['guetersloh', 'Schachklub Halle 1946', SportProvider::KIND_CLUB, 'Halle (Westf.)', 'https://www.sk-halle.de/', $this->pages('https://www.sk-halle.de/', [''])],
            'schuetzengesellschaft-halle' => ['guetersloh', 'Schützengesellschaft Halle', SportProvider::KIND_CLUB, 'Halle (Westf.)', 'https://www.schuetzengesellschaft-halle.de/', $this->pages('https://www.schuetzengesellschaft-halle.de/', ['trainingszeiten'])],
            'union-92-halle' => ['guetersloh', 'Union 92 Halle', SportProvider::KIND_CLUB, 'Halle (Westf.)', 'https://lindenstaedter.de/', $this->pages('https://lindenstaedter.de/', ['service/trainingszeiten/'])],
            'schuetzenverein-borgholzhausen' => ['guetersloh', 'Schützenverein Borgholzhausen von 1837', SportProvider::KIND_CLUB, 'Borgholzhausen', 'https://sv-borgholzhausen.de/', $this->pages('https://sv-borgholzhausen.de/', ['bogensport/'])],
            'dlrg-harsewinkel' => ['guetersloh', 'DLRG Ortsgruppe Harsewinkel', SportProvider::KIND_CLUB, 'Harsewinkel', 'https://harsewinkel.dlrg.de/', $this->pages('https://harsewinkel.dlrg.de/', ['sport/trainingszeiten/'])],
            'gruen-weiss-harsewinkel' => ['guetersloh', 'Grün-Weiß Harsewinkel 1978', SportProvider::KIND_CLUB, 'Harsewinkel', 'https://www.gruen-weiss-harsewinkel-1978-e-v.de/', $this->pages('https://www.gruen-weiss-harsewinkel-1978-e-v.de/', [''])],
            'ski-club-harsewinkel' => ['guetersloh', 'Ski-Club Harsewinkel', SportProvider::KIND_CLUB, 'Harsewinkel', 'https://www.skiclub-harsewinkel.de/', $this->pages('https://www.skiclub-harsewinkel.de/', ['termine/fitness-training-f%C3%BCr-erwachsene/'])],
            'tri-speed-marienfeld' => ['guetersloh', 'Tri-Speed Marienfeld', SportProvider::KIND_CLUB, 'Harsewinkel', 'https://trispeed.de/', $this->pages('https://trispeed.de/', ['training/'])],
            'schuetzengilde-herzebrock' => ['guetersloh', 'Schützengilde Herzebrock', SportProvider::KIND_CLUB, 'Herzebrock-Clarholz', 'https://schuetzengilde-herzebrock.de/', $this->pages('https://schuetzengilde-herzebrock.de/', ['schiesssport/'])],
            'sportschuetzen-clarholz-heerde' => ['guetersloh', 'Sportschützen Hubertus Clarholz-Heerde', SportProvider::KIND_CLUB, 'Herzebrock-Clarholz', 'https://www.clarholz-heerde.de/', $this->pages('https://www.clarholz-heerde.de/', ['sportschuetzen/'])],
            'kanu-club-wiedenbrueck-rheda' => ['guetersloh', 'Kanu-Club Wiedenbrück-Rheda', SportProvider::KIND_CLUB, 'Rheda-Wiedenbrück', 'https://kcwd.de/', $this->pages('https://kcwd.de/', ['blog/verein/training/'])],
            'rhedaer-schachverein' => ['guetersloh', 'Rhedaer Schachverein von 1931', SportProvider::KIND_CLUB, 'Rheda-Wiedenbrück', 'https://www.rhedaer-schachverein-von-1931.de/', $this->pages('https://www.rhedaer-schachverein-von-1931.de/', [''])],
            'schuetzen-batenhorst' => ['guetersloh', 'St.-Hubertus-Schützenbruderschaft Batenhorst', SportProvider::KIND_CLUB, 'Rheda-Wiedenbrück', 'https://schuetzenverein-batenhorst.org/', $this->pages('https://schuetzenverein-batenhorst.org/', ['schiessport/ubungstermine/'])],
            'drk-rietberg' => ['guetersloh', 'DRK Ortsverein Rietberg', SportProvider::KIND_OTHER, 'Rietberg', 'https://www.drk-guetersloh.de/', $this->pages('https://www.drk-guetersloh.de/', ['senioren-rietberg'])],
            'gruen-weiss-varensell' => ['guetersloh', 'SC Grün-Weiß Varensell', SportProvider::KIND_CLUB, 'Rietberg', 'https://gw-varensell.info/', $this->pages('https://gw-varensell.info/', ['breitensport/', 'rehasport/'])],
            'germania-westerwiehe' => ['guetersloh', 'SV Germania Westerwiehe', SportProvider::KIND_CLUB, 'Rietberg', 'https://www.germania-westerwiehe.de/', $this->pages('https://www.germania-westerwiehe.de/breitensport/', [
                'boccia/', 'gymnastik/', 'kindertanzen/', 'kinderturnen/', 'lauftreff/', 'nordic-walking/', 'outdoor-fitness/', 'rennrad/', 'rueckenfit/',
                'stuhlgymnastik/', 'volleyball/', 'walking-treff/', 'yoga/',
            ])],
            'schachgemeinschaft-turm-rietberg' => ['guetersloh', 'Schachgemeinschaft Turm Rietberg', SportProvider::KIND_CLUB, 'Rietberg', 'http://www.turm-rietberg.de/', $this->pages('http://www.turm-rietberg.de/', [''])],
            'sportschuetzen-druffel' => ['guetersloh', 'Sportschützen Druffel', SportProvider::KIND_CLUB, 'Rietberg', 'https://schuetzen-druffel.de/', $this->pages('https://schuetzen-druffel.de/', ['sportschuetzen/'])],
            'sportschuetzen-neuenkirchen' => ['guetersloh', 'Sportschützen Neuenkirchen (St. Hubertus)', SportProvider::KIND_CLUB, 'Rietberg', 'https://www.hubertusschuetzen.com/', $this->pages('https://www.hubertusschuetzen.com/', ['schiessabteilung/'])],
            'sportschuetzen-westerwiehe' => ['guetersloh', 'Sportschützen St. Laurentius Westerwiehe', SportProvider::KIND_CLUB, 'Rietberg', 'https://www.schuetzen-westerwiehe.de/', $this->pages('https://www.schuetzen-westerwiehe.de/', ['sportschuetzen/'])],
            'taekwondo-mastholte' => ['guetersloh', 'Taekwondo-Verein Mastholte', SportProvider::KIND_CLUB, 'Rietberg', 'https://www.taekwondo-mastholte.de/', $this->pages('https://www.taekwondo-mastholte.de/', ['Trainingsplan/'])],
            // The club's offer search needs a script; of its department pages only dancing names its times.
            'viktoria-rietberg' => ['guetersloh', 'TuS Viktoria Rietberg', SportProvider::KIND_CLUB, 'Rietberg', 'https://www.viktoria-rietberg.de/', $this->pages('https://www.viktoria-rietberg.de/', ['vereinssport/tanzen/trainingszeiten/'])],
            'sw-sende' => ['guetersloh', 'SW Sende', SportProvider::KIND_CLUB, 'Schloß Holte-Stukenbrock', 'https://www.swsende.de/', $this->pages('https://www.swsende.de/', ['breitensport/', 'ringen/'])],
            'st-achatius-stukenbrock-senne' => ['guetersloh', 'St. Achatius Schützenbruderschaft Stukenbrock-Senne', SportProvider::KIND_CLUB, 'Schloß Holte-Stukenbrock', 'https://www.stukenbrock-senne.de/achatius/', $this->pages('https://www.stukenbrock-senne.de/achatius/', ['?page_id=22'])],
            'st-michael-liemke' => ['guetersloh', 'St. Michael Schützenbruderschaft Liemke', SportProvider::KIND_CLUB, 'Schloß Holte-Stukenbrock', 'https://st-michael-schuetzen.de/', $this->pages('https://st-michael-schuetzen.de/', ['index.php/schiessabteilung'])],
            'schachklub-steinhagen' => ['guetersloh', 'Schachklub Steinhagen', SportProvider::KIND_CLUB, 'Steinhagen', 'http://www.schachklub-steinhagen.de/', $this->pages('http://www.schachklub-steinhagen.de/', ['Home/'])],
            'bsv-verl' => ['guetersloh', 'Bürgerschützenverein Verl-Bornholte-Sende', SportProvider::KIND_CLUB, 'Verl', 'https://bsv-verl.de/', $this->pages('https://bsv-verl.de/', ['', 'bogensport'])],
            'st-georg-suerenheide' => ['guetersloh', 'Schützenbruderschaft St. Georg-Dreiländereck', SportProvider::KIND_CLUB, 'Verl', 'https://st-georg-schuetzen.de/', $this->pages('https://st-georg-schuetzen.de/', ['ansprechpartner-schiessen'])],
            'st-hubertus-kaunitz' => ['guetersloh', 'St. Hubertus Schützenbruderschaft Kaunitz', SportProvider::KIND_CLUB, 'Verl', 'https://schuetzen-kaunitz.de/', $this->pages('https://schuetzen-kaunitz.de/', ['schiessabteilung/'])],
            'schuetzengilde-verl' => ['guetersloh', 'St. Hubertus-Schützengilde Verl 1833', SportProvider::KIND_CLUB, 'Verl', 'https://schuetzengildeverl.de/', $this->pages('https://schuetzengildeverl.de/', ['sportschuetzen/trainingszeiten/'])],
            'yaks-verl' => ['guetersloh', 'Verl/Gütersloh Yaks', SportProvider::KIND_CLUB, 'Verl', 'https://www.yaks.de/', $this->pages('https://www.yaks.de/', ['club/probetraining/'])],
            'drk-versmold' => ['guetersloh', 'DRK-Seniorentagesstätte Versmold', SportProvider::KIND_OTHER, 'Versmold', 'https://www.drk-guetersloh.de/', $this->pages('https://www.drk-guetersloh.de/', ['seniorentagesstaette-versmold'])],
            'sg-oesterweg' => ['guetersloh', 'SG Oesterweg 1970', SportProvider::KIND_CLUB, 'Versmold', 'https://sg-oesterweg.de/', $this->pages('https://sg-oesterweg.de/', [
                'fitness/', 'karate-kickboxen/', 'tanzen/', 'turnen/', 'basketball/', 'volleyball/', 'fussball/jugend/',
            ])],
            'vsg-versmold' => ['guetersloh', 'VSG Versmold', SportProvider::KIND_CLUB, 'Versmold', 'http://www.vsg-versmold.de/', $this->pages('http://www.vsg-versmold.de/seite/', [
                '776622/sh%C3%B4t%C3%B4kan-karate.html', '776619/bogensport.html', '776623/wassergymnastik-aquafit.html', '859783/hula-hoop.html', '776625/gymnastik.html',
            ])],
            'tus-langenheide' => ['guetersloh', 'TuS Langenheide', SportProvider::KIND_CLUB, 'Werther (Westf.)', 'https://tus-langenheide.com/', $this->pages('https://tus-langenheide.com/', ['gymnastik-und-turnen/', 'tischtennis/', 'darts/'])],
            // Commercial providers, marked as "Studio" on the page.
            'asia-sport-akademie-guetersloh' => ['guetersloh', 'Asia Sport Akademie Gütersloh', SportProvider::KIND_STUDIO, 'Gütersloh', 'https://www.asa-gt.de/', $this->pages('https://www.asa-gt.de/', ['kursplan.html'])],
            'kampfsportcenter-guetersloh' => ['guetersloh', 'KCGT Kampfsportcenter Gütersloh', SportProvider::KIND_STUDIO, 'Gütersloh', 'https://www.kc-gt.de/', $this->pages('https://www.kc-gt.de/', ['kursplan'])],
            'kampfsportzentrum-oezdemir' => ['guetersloh', 'Kampfsportzentrum Özdemir', SportProvider::KIND_STUDIO, 'Gütersloh', 'https://www.kampfsportzentrum-oezdemir.de/', $this->pages('https://www.kampfsportzentrum-oezdemir.de/standorte/', ['guetersloh', 'rietberg', 'verl'])],
            'mg-motionarts' => ['guetersloh', 'MG.MotionArts', SportProvider::KIND_STUDIO, 'Gütersloh', 'https://mgmotionarts.de/', $this->pages('https://mgmotionarts.de/', [''])],
            'sport-ballett-neumann' => ['guetersloh', 'Sport & Ballett Neumann', SportProvider::KIND_STUDIO, 'Gütersloh', 'https://sbn-gt.de/', $this->pages('https://sbn-gt.de/', ['project/ballet/'])],
            'sporttempel-guetersloh' => ['guetersloh', 'Sporttempel Gütersloh', SportProvider::KIND_STUDIO, 'Gütersloh', 'https://www.sporttempel-gt.de/', $this->pages('https://www.sporttempel-gt.de/', ['trainingsplan/'])],
            'tanzschule-koelsch' => ['guetersloh', 'Tanzschule Kölsch', SportProvider::KIND_STUDIO, 'Gütersloh', 'https://www.tanzschule-koelsch.de/', $this->pages('https://www.tanzschule-koelsch.de/', ['de/dance.html'])],
            'ving-tsun-guetersloh' => ['guetersloh', 'Ving Tsun Kung Fu Schule Gütersloh', SportProvider::KIND_STUDIO, 'Gütersloh', 'https://vingtsun-guetersloh.de/', $this->pages('https://vingtsun-guetersloh.de/', ['training/'])],
            'ampano-guetersloh' => ['guetersloh', 'ampano Gütersloh', SportProvider::KIND_STUDIO, 'Gütersloh', 'https://www.ampano.de/', $this->pages('https://www.ampano.de/', ['kursplan'])],
            'xtrasport-guetersloh' => ['guetersloh', 'XTRASPORT Gütersloh', SportProvider::KIND_STUDIO, 'Gütersloh', 'https://www.xtrasport.de/', $this->pages('https://www.xtrasport.de/', ['studio/guetersloh/'])],
            'asia-sport-akademie-halle' => ['guetersloh', 'ASIA Sport Akademie Halle', SportProvider::KIND_STUDIO, 'Halle (Westf.)', 'https://www.asia-halle.de/', $this->pages('https://www.asia-halle.de/', ['termine/'])],
            'jm-dancemoves' => ['guetersloh', 'JM Dancemoves', SportProvider::KIND_STUDIO, 'Rheda-Wiedenbrück', 'https://www.jm-dancemoves.de/', $this->pages('https://www.jm-dancemoves.de/', [''])],
            'genesis-rietberg' => ['guetersloh', 'Genesis Vital & Gesundheitsclub Rietberg', SportProvider::KIND_STUDIO, 'Rietberg', 'https://genesis-fitness.de/', $this->pages('https://genesis-fitness.de/', ['rietberg/'])],
            'genesis-verl' => ['guetersloh', 'Genesis Fitness Verl', SportProvider::KIND_STUDIO, 'Verl', 'https://genesis-fitness.de/', $this->pages('https://genesis-fitness.de/', ['genesis-verl/'])],
            'hundertzwei-rietberg' => ['guetersloh', 'HUNDERTZWEI Rietberg', SportProvider::KIND_STUDIO, 'Rietberg', 'https://102rietberg.de/', $this->pages('https://102rietberg.de/', ['collections/bewegung-tanz'])],
            'asia-sport-akademie-shs' => ['guetersloh', 'Asia-Sport-Akademie Schloß Holte-Stukenbrock', SportProvider::KIND_STUDIO, 'Schloß Holte-Stukenbrock', 'https://asia-sportakademie-shs.de/', $this->pages('https://asia-sportakademie-shs.de/', ['kursplan'])],
            'physio-kordbarlag' => ['guetersloh', 'Physio Kordbarlag (Rehasport)', SportProvider::KIND_STUDIO, 'Schloß Holte-Stukenbrock', 'http://physiokordbarlag.de/', $this->pages('http://physiokordbarlag.de/', [''])],
            'noya-yoga-steinhagen' => ['guetersloh', 'Noya-Yoga', SportProvider::KIND_STUDIO, 'Steinhagen', 'https://www.noya-yoga.de/', $this->pages('https://www.noya-yoga.de/', ['kurse-preise'])],
            'power-gym-steinhagen' => ['guetersloh', 'Power Gym Steinhagen', SportProvider::KIND_STUDIO, 'Steinhagen', 'https://www.powergym-st.de/', $this->pages('https://www.powergym-st.de/', [''])],
            'yoga-premala-steinhagen' => ['guetersloh', 'Yoga Premala', SportProvider::KIND_STUDIO, 'Steinhagen', 'https://www.yogapremala.com/', $this->pages('https://www.yogapremala.com/', ['kurse'])],
            'tanzschule-tina-droege' => ['guetersloh', 'Tanzschule Tina Dröge', SportProvider::KIND_STUDIO, 'Steinhagen', 'http://tanzschule-tina-droege.de/', $this->pages('http://tanzschule-tina-droege.de/', [''])],
            'neumann-physio-steinhagen' => ['guetersloh', 'Neumann Physio (Rehasport)', SportProvider::KIND_STUDIO, 'Steinhagen', 'https://www.neumann-physio.de/', $this->pages('https://www.neumann-physio.de/', ['rehasport-steinhagen/'])],
            'wingtsun-akademie-verl' => ['guetersloh', 'WingTsun Akademie Verl', SportProvider::KIND_STUDIO, 'Verl', 'https://www.wingtsun-selbstverteidigung.de/', $this->pages('https://www.wingtsun-selbstverteidigung.de/', ['standorte/verl/'])],
            'fitness-factory-werther' => ['guetersloh', 'Fitness Factory Werther', SportProvider::KIND_STUDIO, 'Werther (Westf.)', 'https://werther.fitness-factories.de/', $this->pages('https://werther.fitness-factories.de/', ['kurse'])],
            'physiowelt-borgholzhausen' => ['guetersloh', 'Physiowelt Borgholzhausen', SportProvider::KIND_STUDIO, 'Borgholzhausen', 'https://physiowelt-borgholzhausen.de/', $this->pages('https://physiowelt-borgholzhausen.de/', ['kurse/'])],
            // The town's hall plans: tables printed to PDF, read from their ruling (RuledTable).
            'stadt-rietberg-hallen' => ['guetersloh', 'Stadt Rietberg: Sporthallen', SportProvider::KIND_MUNICIPALITY, 'Rietberg', 'https://www.rietberg.de/', [
                ['https://www.rietberg.de/leben-in-rietberg/sporthallen-belegungsplaene.html', 'Sport_Freizeit/[^/]+\.pdf', SportPageFetcher::FOLLOW_ALL],
            ]],
            // Lists of time slots, one PDF per hall (SlotList).
            'stadt-shs-hallen' => ['guetersloh', 'Stadt Schloß Holte-Stukenbrock: Sporthallen', SportProvider::KIND_MUNICIPALITY, 'Schloß Holte-Stukenbrock', 'https://www.schlossholtestukenbrock.de/', [
                ['https://www.schlossholtestukenbrock.de/freizeit-tourismus/sport-spiel/sportanlagen', 'Sport_und_Spiel/[^/]+\.pdf', SportPageFetcher::FOLLOW_ALL],
            ]],
            'parkbad-versmold' => ['guetersloh', 'Parkbad Versmold', SportProvider::KIND_MUNICIPALITY, 'Versmold', 'https://www.versmold.de/', $this->pages('https://www.versmold.de/', ['de/freizeit-und-tourismus/parkbad/Kurse.php'])],
        ];
    }

    /**
     * Plain pages below one address, none of them with a link rule.
     *
     * @param list<string> $paths
     *
     * @return list<array{0: string, 1: null, 2: null}>
     */
    private function pages(string $base, array $paths): array
    {
        return array_map(static fn (string $path): array => [$base.$path, null, null], $paths);
    }

    /** Create demo venues + events (throwaway content for the test run). Idempotent. */
    public function seedDemoEvents(): void
    {
        if (!$this->categories) {
            $this->seedCatalog();
        }
        $this->loadVenues();

        $now = $this->clock->now()->setTimezone(new \DateTimeZone('Europe/Berlin'));
        foreach ($this->demoEventDefs() as $i => [$title, $offset, $time, $durationDays, $catSlug, $venueName, $sourceKey, $price, $desc]) {
            // Re-runs must not violate uniq_event_source_external — keep the
            // previously seeded demo event untouched.
            if ($this->eventRepo->findOneBy(['source' => $this->sources[$sourceKey], 'externalId' => 'demo-'.$i]) !== null) {
                continue;
            }
            $day = $now->modify('+'.$offset.' days');
            if ($time !== null) {
                [$h, $m] = array_map('intval', explode(':', $time));
                $start = $day->setTime($h, $m);
                $end = $start->modify('+2 hours');
                $allDay = false;
            } else {
                $start = $day->setTime(0, 0);
                $end = $durationDays > 1 ? $start->modify('+'.($durationDays - 1).' days')->setTime(23, 59) : null;
                $allDay = true;
            }

            $event = new Event($title, $start, $this->sources[$sourceKey]);
            $event->setEndsAt($end)
                ->setAllDay($allDay)
                ->setDescription($desc)
                ->setCategory($this->categories[$catSlug])
                ->setVenue($venueName !== null ? $this->venues[$venueName] : null)
                ->setLocationText($venueName === null ? 'Innenstadt Gütersloh' : null)
                ->setPrice($price)
                ->setStatus(EventStatus::Published)
                ->setExternalId('demo-'.$i)
                ->setContentHash(sha1($title.$start->format('c')))
                ->setDedupKey(substr(mb_strtolower((string) preg_replace('/[^a-z0-9]+/i', '', $title)).'|'.$start->format('Y-m-d'), 0, 191))
                ->setSlug($start->format('Y-m-d').'-'.$this->slugger->slug(mb_substr($title, 0, 60))->lower())
                ->setFirstSeenAt($now)
                ->setLastSeenAt($now);
            $this->em->persist($event);
        }

        $this->em->flush();
    }

    private function loadVenues(): void
    {
        $region = $this->regions['guetersloh'] ?? $this->regionRepo->findByKey('guetersloh');
        if ($region === null) {
            throw new \RuntimeException('Region "guetersloh" is not configured.');
        }
        foreach ($this->venueDefs() as $name => [$street, $plz, $city]) {
            // Real imports (or an earlier --demo run) may already have created
            // the venue — re-persisting would violate uniq_venue_region_dedup.
            $venue = $this->venueRepo->findByDedupKey(Venue::buildDedupKey($name, $city), $region)
                ?? new Venue($name, $city, $region);
            $venue->setStreet($street)->setPostalCode($plz);
            $this->em->persist($venue);
            $this->venues[$name] = $venue;
        }
    }

    /**
     * @return array<string, array{
     *     siteName:string,
     *     areaName:string,
     *     tagline:string,
     *     canonicalHost:string,
     *     hostAliases:list<string>,
     *     themeColor:string,
     *     logoLetter:string,
     *     defaultCity:string,
     *     cities:list<string>,
     *     cityAliases:array<string,string>,
     *     enabled:bool
     * }>
     */
    private function regionDefs(): array
    {
        return [
            'guetersloh' => [
                'siteName' => 'dalketicker',
                'areaName' => 'Kreis Gütersloh',
                'tagline' => 'Was läuft im Kreis Gütersloh',
                'canonicalHost' => 'dalketicker.de',
                'hostAliases' => ['www.dalketicker.de', 'dalketicker.neuhaus.nrw', 'dalketicker.traefik.me'],
                'themeColor' => '#0a8da3',
                'logoLetter' => 'd',
                'defaultCity' => 'Kreis Gütersloh',
                'cities' => [
                    'Gütersloh', 'Rheda-Wiedenbrück', 'Rietberg', 'Harsewinkel', 'Schloß Holte-Stukenbrock',
                    'Verl', 'Halle (Westf.)', 'Steinhagen', 'Borgholzhausen', 'Werther (Westf.)',
                    'Langenberg', 'Versmold', 'Herzebrock-Clarholz', 'Kreis Gütersloh',
                ],
                'cityAliases' => [
                    'guetersloh' => 'Gütersloh', 'gutersloh' => 'Gütersloh',
                    'isselhorst' => 'Gütersloh', 'avenwedde' => 'Gütersloh', 'spexard' => 'Gütersloh',
                    'friedrichsdorf' => 'Gütersloh', 'blankenhagen' => 'Gütersloh', 'niehorst' => 'Gütersloh',
                    'hollen' => 'Gütersloh', 'ebbesloh' => 'Gütersloh', 'kattenstroth' => 'Gütersloh', 'pavenstaedt' => 'Gütersloh',
                    'rhedawiedenbrueck' => 'Rheda-Wiedenbrück', 'rhedawiedenbruck' => 'Rheda-Wiedenbrück',
                    'batenhorst' => 'Rheda-Wiedenbrück', 'lintel' => 'Rheda-Wiedenbrück',
                    'stvit' => 'Rheda-Wiedenbrück', 'sanktvit' => 'Rheda-Wiedenbrück', 'nordrheda' => 'Rheda-Wiedenbrück',
                    'rietberg' => 'Rietberg', 'druffel' => 'Rietberg', 'varensell' => 'Rietberg', 'mastholte' => 'Rietberg',
                    'neuenkirchen' => 'Rietberg', 'westerwiehe' => 'Rietberg',
                    'verl' => 'Verl', 'suerenheide' => 'Verl', 'kaunitz' => 'Verl',
                    'harsewinkel' => 'Harsewinkel', 'marienfeld' => 'Harsewinkel', 'greffen' => 'Harsewinkel',
                    'hallewestf' => 'Halle (Westf.)', 'hallewestfalen' => 'Halle (Westf.)',
                    'hoerste' => 'Halle (Westf.)', 'kuensebeck' => 'Halle (Westf.)', 'koelkebeck' => 'Halle (Westf.)',
                    'steinhagen' => 'Steinhagen', 'brockhagen' => 'Steinhagen', 'amshausen' => 'Steinhagen',
                    'borgholzhausen' => 'Borgholzhausen', 'westbarthausen' => 'Borgholzhausen', 'cleve' => 'Borgholzhausen',
                    'schlossholtestukenbrock' => 'Schloß Holte-Stukenbrock', 'schlossholte' => 'Schloß Holte-Stukenbrock',
                    'stukenbrock' => 'Schloß Holte-Stukenbrock', 'sende' => 'Schloß Holte-Stukenbrock', 'liemke' => 'Schloß Holte-Stukenbrock',
                    'langenberg' => 'Langenberg', 'benteler' => 'Langenberg',
                    'versmold' => 'Versmold', 'bockhorst' => 'Versmold', 'peckeloh' => 'Versmold', 'oesterweg' => 'Versmold',
                    'hesselteich' => 'Versmold', 'loxten' => 'Versmold',
                    'herzebrockclarholz' => 'Herzebrock-Clarholz', 'clarholz' => 'Herzebrock-Clarholz',
                    'kreisguetersloh' => 'Kreis Gütersloh', 'kreisgutersloh' => 'Kreis Gütersloh',
                ],
                'enabled' => true,
            ],
            'paderborn' => [
                'siteName' => 'paderticker',
                'areaName' => 'Kreis Paderborn',
                'tagline' => 'Was läuft im Kreis Paderborn',
                'canonicalHost' => 'paderticker.neuhaus.nrw',
                'hostAliases' => ['paderticker.de', 'www.paderticker.de', 'paderticker.traefik.me'],
                'themeColor' => '#1d7f64',
                'logoLetter' => 'p',
                'defaultCity' => 'Kreis Paderborn',
                'cities' => ['Paderborn', 'Altenbeken', 'Bad Lippspringe', 'Bad Wünnenberg', 'Borchen', 'Büren', 'Delbrück', 'Hövelhof', 'Lichtenau', 'Salzkotten', 'Kreis Paderborn'],
                'cityAliases' => [
                    'paderborn' => 'Paderborn', 'altenbeken' => 'Altenbeken', 'badlippspringe' => 'Bad Lippspringe',
                    'badwuennenberg' => 'Bad Wünnenberg', 'badwunnenberg' => 'Bad Wünnenberg',
                    'borchen' => 'Borchen', 'bueren' => 'Büren', 'buren' => 'Büren', 'delbrueck' => 'Delbrück',
                    'delbruck' => 'Delbrück', 'hoevelhof' => 'Hövelhof', 'hovelhof' => 'Hövelhof',
                    'lichtenau' => 'Lichtenau', 'salzkotten' => 'Salzkotten', 'kreispaderborn' => 'Kreis Paderborn',
                ],
                'enabled' => true,
            ],
            'minden-luebbecke' => [
                'siteName' => 'weserticker',
                'areaName' => 'Kreis Minden-Lübbecke',
                'tagline' => 'Was läuft im Kreis Minden-Lübbecke',
                'canonicalHost' => 'weserticker.neuhaus.nrw',
                'hostAliases' => ['weserticker.de', 'www.weserticker.de', 'weserticker.traefik.me'],
                'themeColor' => '#527d08',
                'logoLetter' => 'w',
                'defaultCity' => 'Kreis Minden-Lübbecke',
                'cities' => ['Minden', 'Bad Oeynhausen', 'Espelkamp', 'Hille', 'Hüllhorst', 'Lübbecke', 'Petershagen', 'Porta Westfalica', 'Preußisch Oldendorf', 'Rahden', 'Stemwede', 'Kreis Minden-Lübbecke'],
                'cityAliases' => [
                    'minden' => 'Minden', 'badoeynhausen' => 'Bad Oeynhausen', 'espelkamp' => 'Espelkamp',
                    'hille' => 'Hille', 'huellhorst' => 'Hüllhorst', 'hullhorst' => 'Hüllhorst',
                    'luebbecke' => 'Lübbecke', 'lubbecke' => 'Lübbecke', 'petershagen' => 'Petershagen',
                    'portawestfalica' => 'Porta Westfalica', 'preussischoldendorf' => 'Preußisch Oldendorf',
                    'preusischoldendorf' => 'Preußisch Oldendorf', 'rahden' => 'Rahden', 'stemwede' => 'Stemwede',
                    'kreismindenluebbecke' => 'Kreis Minden-Lübbecke', 'kreismindenlubbecke' => 'Kreis Minden-Lübbecke',
                ],
                'enabled' => true,
            ],
            'bielefeld' => [
                'siteName' => 'sparrenticker',
                'areaName' => 'Bielefeld',
                'tagline' => 'Was läuft in Bielefeld',
                'canonicalHost' => 'sparrenticker.de',
                'hostAliases' => ['www.sparrenticker.de', 'sparrenticker.neuhaus.nrw', 'sparrenticker.traefik.me'],
                'themeColor' => '#e30014',
                'logoLetter' => 's',
                'defaultCity' => 'Bielefeld',
                'cities' => ['Bielefeld'],
                'cityAliases' => [
                    'bielefeld' => 'Bielefeld', 'brackwede' => 'Bielefeld', 'senne' => 'Bielefeld',
                    'sennestadt' => 'Bielefeld', 'dornberg' => 'Bielefeld', 'heepen' => 'Bielefeld',
                    'joellenbeck' => 'Bielefeld', 'jollenbeck' => 'Bielefeld', 'schildesche' => 'Bielefeld',
                    'stieghorst' => 'Bielefeld', 'gadderbaum' => 'Bielefeld',
                ],
                'enabled' => true,
            ],
        ];
    }

    /** @return array<string, array{0:string,1:string,2:int}> */
    private function categoryDefs(): array
    {
        $defs = [
            'musik' => ['Konzert & Musik', '#e11d48'],
            'party' => ['Party & Nightlife', '#7c3aed'],
            'buehne' => ['Bühne & Theater', '#d97706'],
            'kino' => ['Kino', '#9f1239'],
            'kunst' => ['Kunst & Ausstellung', '#0891b2'],
            'familie' => ['Familie & Kinder', '#16a34a'],
            'sport' => ['Sport', '#2563eb'],
            'markt' => ['Markt & Fest', '#db2777'],
            'genuss' => ['Essen & Genuss', '#ca8a04'],
            'bildung' => ['Bildung & Vortrag', '#475569'],
            'sonstiges' => ['Sonstiges', '#0a8da3'],
        ];
        $order = 0;
        $out = [];
        foreach ($defs as $slug => [$name, $color]) {
            $out[$slug] = [$name, $color, $order++];
        }

        return $out;
    }

    /**
     * Full source catalogue. enabled is the *initial* state used only when a
     * source is first created; operators may flip it later and re-seeds keep
     * their choice. We enable a source out of the box only when a working
     * importer exists for it (one of the built keys plus the generic "ics").
     *
     * @return array<string, array{0:string,1:string,2:SourceType,3:?string,4:?string,5:?string,6:bool,7?:array<string,mixed>}>
     */
    private function sourceDefs(): array
    {
        // Importer keys with a verified working implementation (+ generic ics).
        $ready = [
            'jsonld', 'rss', 'stadt_gt', 'auf_schluer', 'theater_gt', 'stadthalle_gt',
            'weberei', 'bambi_kino', 'wapelbad', 'erfolgskreis_gt', 'radio_gt', 'wilhalm',
            'kgb_langenberg', 'stadtbib_gt', 'vhs_gt', 'vhs_re', 'sbw_nrw', 'ics', 'anno_events',
            'dreiecksplatz', 'wolpertinger', 'flowl', 'marktcom', 'gtv1879', 'json',
            // Built in the 2026-05-31 importer-backlog batch:
            'stadt_rietberg', 'stadt_shs', 'stadt_verl', 'stadt_versmold', 'gem_steinhagen',
            'gem_langenberg', 'burg_ravensberg', 'owl_arena', 'glanzlichter', 'musikschule_gt',
            'bib_verl', 'bib_borgholzhausen', 'gartenschaupark', 'weberei_fv',
            'club_hangover', 'kulturig', 'tribe_events', 'gt_isselhorst', 'sv_pavenstaedt',
            'kommunal_events', 'hnf', 'ewu_bund', 'paderhalle', 'kloster_dalheim',
            'bielefeld_jetzt', 'ikiss_modid11', 'museum_pab', 'sitepark_teasers',
            'stadtbib_rietberg',
            // Added 2026-12-08:
            'wp_event_manager', 'ekvw', 'stadt_rheda_wiedenbrueck',
        ];
        $disabledInitially = [
            // Site currently returns 403 to the importer user agent; keep the
            // source visible in the catalogue, but don't run it automatically.
            'bad_wuennenberg_veranstaltungen',
            // The research signature looked like The Events Calendar, but the
            // public Tribe REST route currently returns 404.
            'bad_holzhausen_tribe',
        ];

        // [key => [name, type, url, importer, city]]
        $catalog = [
            ['stadt_gt', 'Stadt Gütersloh Veranstaltungskalender', SourceType::Html, 'https://www.guetersloh.de/de/veranstaltungen/?from=2026-05-29%2000:00:00&to=2026-06-30%2023:59:59', 'stadt_gt', 'Gütersloh'],
            ['auf_schluer', 'Auf Schlür / veranstaltungen-gt.de (GTM)', SourceType::Html, 'https://veranstaltungen-gt.de/times?type=what', 'auf_schluer', 'Gütersloh'],
            ['theater_gt', 'Theater Gütersloh', SourceType::Html, 'https://www.theater-gt.de/spielplan', 'theater_gt', 'Gütersloh'],
            ['stadthalle_gt', 'Stadthalle Gütersloh', SourceType::Html, 'https://www.stadthalle-gt.de/erleben/programm/', 'stadthalle_gt', 'Gütersloh'],
            ['weberei', 'Die Weberei', SourceType::Html, 'https://www.die-weberei.de/', 'weberei', 'Gütersloh'],
            ['weberei_fv', 'Förderverein Die Weberei', SourceType::Html, 'https://weberei-foerderverein.de/termine/', 'weberei_fv', 'Gütersloh'],
            ['bambi_kino', 'Bambi & Löwenherz Kino', SourceType::Html, 'https://www.bambikino.de/programm/', 'bambi_kino', 'Gütersloh'],
            ['club_hangover', 'Club Hangover', SourceType::Html, 'https://www.clubhangover.de/events/', 'club_hangover', 'Gütersloh'],
            ['crossnight', 'Crossnight Gütersloh e.V.', SourceType::Html, 'https://crossnight.de/events/', 'tribe_events', 'Gütersloh'],
            ['stadtschuetzen', 'Gütersloher Schützengesellschaft von 1832', SourceType::Html, 'https://www.stadtschuetzen.de/events/', 'tribe_events', 'Gütersloh'],
            ['filmwerk_gt', 'Filmwerk Gütersloh', SourceType::Html, 'https://web.filmwerk-gt.de/', 'manual', 'Gütersloh'],
            ['stadtbib_gt', 'Stadtbibliothek Gütersloh', SourceType::Html, 'https://stadtbibliothek-guetersloh.easy2book.de/veranstaltungen/', 'stadtbib_gt', 'Gütersloh'],
            ['vhs_gt', 'VHS Gütersloh', SourceType::Html, 'https://www.vhs-gt.de/kurssuche/liste', 'vhs_gt', 'Gütersloh'],
            ['sbw_guetersloh', 'SportBildungswerk Gütersloh', SourceType::Html, 'https://sbw-nrw.de/guetersloh/sportkurse', 'sbw_nrw', null],
            ['musikschule_gt', 'Musikschule für den Kreis Gütersloh', SourceType::Html, 'https://www.musikschule-guetersloh.de/veranstaltungen', 'musikschule_gt', 'Gütersloh'],
            ['wapelbad', 'Wapelbad', SourceType::Html, 'https://www.wapelbad.de/about-1', 'wapelbad', 'Gütersloh'],
            ['stadtmuseum_gt', 'Stadtmuseum Gütersloh', SourceType::Html, 'https://www.stadtmuseum-guetersloh.de/termine', 'manual', 'Gütersloh'],
            // Switched off in prod since 2026-12-09: the operator (pro Wirtschaft
            // GT) asked by mail to stop the retrieval. Do not re-enable.
            ['erfolgskreis_gt', 'Erfolgskreis GT (kreisweit/Tourismus)', SourceType::Html, 'https://www.erfolgskreis-gt.de/veranstaltungen/', 'erfolgskreis_gt', 'Kreis Gütersloh'],
            ['radio_gt', 'Radio Gütersloh Veranstaltungstipps', SourceType::Html, 'https://www.radioguetersloh.de/service/veranstaltungstipps/126484', 'radio_gt', 'Kreis Gütersloh'],
            ['anno_events', 'ANNO-EVENTS', SourceType::Html, 'https://anno-events.de/', 'anno_events', 'Gütersloh'],
            // The town's calendar export; it carries the full Flora Westfalica /
            // Stadthalle programme, which the old RSS feed only showed in part.
            ['flora_westfalica', 'Stadt Rheda-Wiedenbrück / Flora Westfalica', SourceType::Ics, 'https://www.rheda-wiedenbrueck.de/kalender/event.ics?weekends=false&tagMode=ALL', 'stadt_rheda_wiedenbrueck', 'Rheda-Wiedenbrück'],
            ['a2_forum', 'A2 Forum', SourceType::Html, 'https://a2-forum.de/?ical_download=902', 'ics', 'Rheda-Wiedenbrück'],
            ['kloster_wiedenbrueck', 'Kloster Wiedenbrück', SourceType::Html, 'https://kloster-wiedenbrueck.de/programm/', 'jsonld', 'Rheda-Wiedenbrück'],
            ['vhs_re', 'VHS Reckenberg-Ems', SourceType::Html, 'https://www.vhs-re.de/programm', 'vhs_re', 'Rheda-Wiedenbrück'],
            ['stadt_rietberg', 'Stadt Rietberg Veranstaltungskalender', SourceType::Html, 'https://www.rietberg.de/tourismus/freizeitangebote/veranstaltungen/uebersicht.html', 'stadt_rietberg', 'Rietberg'],
            ['gartenschaupark', 'Gartenschaupark Rietberg', SourceType::Html, 'https://www.gartenschaupark-rietberg.de/veranstaltungen/veranstaltungen-konzerte-feste-etc.html', 'gartenschaupark', 'Rietberg'],
            ['kulturig', 'kulturig e.V.', SourceType::Html, 'https://www.kulturig.de/events-tickets/eventkalender.html', 'kulturig', 'Rietberg'],
            ['stadtbib_rietberg', 'Stadtbibliothek Rietberg', SourceType::Html, 'https://beteiligung.nrw.de/portal/rietberg/beteiligung/themen?thema=7&format=Veranstaltung&sortierung=KALENDARISCH', 'stadtbib_rietberg', 'Rietberg'],
            ['stadt_harsewinkel', 'Stadt Harsewinkel Veranstaltungskalender', SourceType::Ics, 'https://www.harsewinkel.de/veranstaltungen/veranstaltungen.ical?zeitauswahl=1&auswahl_woche_tage=730&onlyMonat_select=0&selected_kommune=34050', 'ics', 'Harsewinkel'],
            ['wilhalm', 'Kulturort Wilhalm', SourceType::Html, 'https://www.wilhalm.de/api/events.php', 'wilhalm', 'Harsewinkel'],
            ['stadt_shs', 'Stadt Schloß Holte-Stukenbrock Veranstaltungskalender', SourceType::Html, 'https://www.teutonavigator.de/de/schlossholtestukenbrock/wlan/portal', 'stadt_shs', 'Schloß Holte-Stukenbrock'],
            ['glanzlichter', 'GLANZLICHTER', SourceType::Html, 'https://glanzlichter-openair.de/', 'glanzlichter', 'Schloß Holte-Stukenbrock'],
            ['heimatverein_shs', 'Heimatverein SHS', SourceType::Rss, 'https://www.heimatverein-shs.de/feed/', 'rss', 'Schloß Holte-Stukenbrock'],
            ['stadt_verl', 'Stadt Verl', SourceType::Html, 'https://www.verl.de/freizeit-kultur/veranstaltungskalender.html', 'stadt_verl', 'Verl'],
            ['bib_verl', 'Bibliothek Verl', SourceType::Html, 'https://bibliothek.verl.de/de/aktuelles/index-vorlesetermine.php', 'bib_verl', 'Verl'],
            ['owl_arena', 'OWL ARENA', SourceType::Html, 'https://www.heristo-arena.nrw/tickets-events/', 'owl_arena', 'Halle (Westf.)'],
            ['stadtbuecherei_halle', 'Stadtbücherei Halle (Westf.)', SourceType::Html, 'https://open.stadtbuecherei-halle.de/Veranstaltungen', 'manual', 'Halle (Westf.)'],
            ['vhs_ravensberg', 'VHS Ravensberg', SourceType::Ics, 'https://www.vhs-ravensberg.de/kurs?tx_itemkgconnect_coursedetails%5Baction%5D=iCal&tx_itemkgconnect_coursedetails%5Bcontroller%5D=Course&tx_itemkgconnect_coursedetails%5Bcourse%5D=786-C-261-31045&cHash=17bb7e7b6f426e5949dae4732c586643', 'ics', 'Halle (Westf.)'],
            ['stadt_werther', 'Stadt Werther Veranstaltungen', SourceType::Html, 'https://www.stadt-werther.de/entdecken/veranstaltungskalender', 'manual', 'Werther (Westf.)'],
            ['stadtbib_werther', 'Stadtbibliothek Werther', SourceType::Html, 'https://werther.bibliotheca-open.de/', 'manual', 'Werther (Westf.)'],
            ['museum_pab', 'Museum Peter August Böckstiegel', SourceType::Html, 'https://www.museumpab.de/kunstvermittlung/kalender/', 'museum_pab', 'Werther (Westf.)'],
            ['gem_steinhagen', 'Gemeinde Steinhagen', SourceType::Html, 'https://www.steinhagen-app.de/veranstaltungen', 'gem_steinhagen', 'Steinhagen'],
            ['bib_steinhagen', 'Gemeindebibliothek Steinhagen', SourceType::Html, 'https://steinhagen.bibliotheca-open.de/Veranstaltungen/Mach-mit', 'manual', 'Steinhagen'],
            ['burg_ravensberg', 'Burg Ravensberg', SourceType::Html, 'https://burg-ravensberg.de/veranstaltungskalender/', 'burg_ravensberg', 'Borgholzhausen'],
            ['bib_borgholzhausen', 'Bibliothek Borgholzhausen', SourceType::Html, 'https://meta.et4.de/rest.ashx/search/?experience=borgholzhausen&type=Event&template=ET2014A.json&q=city%3A%22borgholzhausen%22', 'bib_borgholzhausen', 'Borgholzhausen'],
            ['stadt_versmold', 'Stadt Versmold Veranstaltungskalender', SourceType::Html, 'https://www.versmold.de/de/veranstaltungen/', 'stadt_versmold', 'Versmold'],
            ['gem_herzebrock', 'Gemeinde Herzebrock-Clarholz Veranstaltungskalender', SourceType::Html, 'https://www.herzebrock-clarholz.de/veranstaltungskalender/', 'manual', 'Herzebrock-Clarholz'],
            ['gem_langenberg', 'Gemeinde Langenberg Veranstaltungskalender', SourceType::Ics, 'https://www.langenberg.de/startseite/kalender/event.ics?weekends=false&tagMode=ALL', 'gem_langenberg', 'Langenberg'],
            ['langenberg_app', 'Langenberg App', SourceType::Ics, 'https://www.langenberg-app.de/frontend-event/exporticalendar/{eventId}/{timestamp}', 'ics', 'Langenberg'],
            ['kgb_langenberg', 'KGB Langenberg', SourceType::Rss, 'https://kgb-langenberg.de/feed/', 'kgb_langenberg', 'Langenberg'],
            ['dreiecksplatz', 'Dreiecksplatz Gütersloh – Freitag 18', SourceType::Html, 'https://www.dreiecksplatz-gt.de/events/freitag-18/2026/', 'dreiecksplatz', 'Gütersloh'],
            ['wolpertinger', 'Wolpertinger – Der Spieleladen', SourceType::Html, 'https://wolpertinger-der-spieleladen.de/', 'wolpertinger', 'Gütersloh'],
            ['flowl', 'flowl Flohmarktkalender (Kreis GT)', SourceType::Json, 'https://flowl.de/wp-json/tribe/events/v1/events?per_page=50&page=1&search=Gütersloh', 'flowl', 'Kreis Gütersloh'],
            ['marktcom', 'marktcom Marktverzeichnis (Kreis GT)', SourceType::Html, 'https://www.marktcom.de/termine/verzeichnis?q[event_bundesland_matches]=Nordrhein-Westfalen&q[event_landkreis_matches]=Gütersloh', 'marktcom', 'Kreis Gütersloh'],
            ['gtv1879', 'GTV 1879 – Termine', SourceType::Html, 'https://gtv1879.de/termine/', 'gtv1879', 'Gütersloh'],
            ['gt_isselhorst', 'Isselhorster Werbegemeinschaft', SourceType::Html, 'http://www.gt-isselhorst.de/veranstaltungen/', 'gt_isselhorst', 'Gütersloh'],
            ['sv_pavenstaedt', 'SV Pavenstädt – Termine', SourceType::Html, 'https://www.xn--sv-pavenstdt-pcb.de/index.php?option=com_content&view=article&id=147&Itemid=118', 'sv_pavenstaedt', 'Gütersloh'],
            ['stadt_halle', 'Stadt Halle (Westf.) Veranstaltungskalender', SourceType::Ics, 'https://www.hallewestfalen.de/veranstaltungen/veranstaltungen.ical?zeitauswahl=1&auswahl_woche_tage=730&onlyMonat_select=0&selected_kommune=22700', 'ics', 'Halle (Westf.)'],
            ['farmhouse_jazzclub', 'Farmhouse Jazzclub', SourceType::Rss, 'https://farmhouse-jazzclub.de/?feed=event_feed', 'wp_event_manager', 'Harsewinkel'],
            ['ekvw_gt', 'Ev. Kirchenkreis Gütersloh – Konzerte', SourceType::Html, 'https://veranstaltungen-ekvw.de/kalender', 'ekvw', 'Gütersloh'],
        ];

        $out = [];
        foreach ($catalog as [$key, $name, $type, $url, $importer, $city]) {
            $out[$key] = ['guetersloh', $name, $type, $url, $importer, $city, \in_array($importer, $ready, true)];
        }
        // The municipal calendar also carries council and committee meetings.
        $out['stadt_halle'][7] = ['excludeCategories' => ['Politische Sitzungen', 'Politik / Kommunalpolitik']];
        $out['farmhouse_jazzclub'][7] = ['venue' => 'Farmhouse Jazzclub', 'category' => 'musik'];
        // 19032 = Kirchenkreis Gütersloh; 4 = "Konzerte / Theater / Musik".
        $out['ekvw_gt'][7] = ['region' => 19032, 'eventTypes' => [4]];
        // Gütersloh Marketing allowed texts and images (mail of 2026-12-09), so
        // this is no facts-only source. It still re-lists theatre, library and
        // VHS dates, whose own feeds stay the canonical entry.
        $out['auf_schluer'][7] = ['aggregator' => true];
        // The town calendar re-lists kulturig, Gartenschaupark and library
        // dates; their own feeds stay canonical (kulturig may show images, the
        // town calendar may not).
        $out['stadt_rietberg'][7] = ['aggregator' => true];
        // Also lists Kloster Wiedenbrück, VHS and A2 Forum dates.
        $out['flora_westfalica'][7] = ['aggregator' => true];
        // Reading these programmes takes 46, 18 and 11 requests per run, and
        // they change a few times a week: once a day is enough. 20 rather
        // than 24 hours, so the 3-hourly scheduler still reaches them daily
        // and the health check never sees a source "not run for a day".
        foreach (['stadthalle_gt', 'gartenschaupark', 'stadtbib_rietberg'] as $key) {
            $out[$key][7] = ['minHoursBetweenRuns' => 20];
        }
        // Sport courses of the district sport federation's education arm, in
        // several towns (no default town). About 160 slow requests per run.
        $out['sbw_guetersloh'][7] = ['sitemap' => 'https://sbw-nrw.de/__sitemap__/guetersloh.xml', 'minHoursBetweenRuns' => 20];

        // [key => [name, type, url, importer, city, optional config]]
        $paderbornCatalog = [
            ['paderborner_land_events', 'Paderborner Land Veranstaltungskalender', SourceType::Html, 'https://www.paderborner-land.de/deu/veranstaltungen/', 'erfolgskreis_gt', 'Kreis Paderborn', [
                'experience' => 'paderborner-land',
                'bootstrapUrl' => 'https://pages.destination.one/de/paderborner-land/default/search/Event/mode:next_months,12/sort:chronological',
                'maxItems' => 1200,
            ]],
            ['teutoburgerwald_events', 'Teutoburger Wald Veranstaltungskalender OWL', SourceType::Html, 'https://www.teutoburgerwald.de/region/gastro-event/veranstaltungskalender', 'erfolgskreis_gt', 'Kreis Paderborn', [
                'experience' => 'teutoburgerwald',
                'bootstrapUrl' => 'https://pages.destination.one/de/teutoburgerwald/default/search/Event/mode:next_months,12/sort:chronological',
                'allowedCities' => ['Paderborn', 'Altenbeken', 'Bad Lippspringe', 'Bad Wünnenberg', 'Borchen', 'Büren', 'Delbrück', 'Hövelhof', 'Lichtenau', 'Salzkotten'],
                'postalPrefixes' => ['3309', '3310', '3312', '3314', '3315', '3316', '3317', '3318'],
                'maxItems' => 1200,
            ]],
            ['vhs_vor_ort', 'VHS vor Ort', SourceType::Html, 'https://www.vhs-vor-ort.de/kurssuche/liste', 'vhs_re', 'Kreis Paderborn'],
            ['vhs_paderborn_webbasys', 'VHS Paderborn Kurssystem', SourceType::Html, 'https://vhskurse.paderborn.de/webbasys/index.php', 'vhs_re', 'Kreis Paderborn', [
                'category' => 'bildung',
                'maxPages' => 6,
            ]],
            ['kulturtipp_spl', 'KulturTipp Südliches Paderborner Land', SourceType::Pdf, 'https://www.leader-spl.eu/images/KulturTipp%20FS_25_26_03.pdf', 'manual', 'Kreis Paderborn'],
            ['altenbeken_veranstaltungen', 'Gemeinde Altenbeken Veranstaltungskalender', SourceType::Html, 'https://www.altenbeken.de/de/veranstaltungen/', 'kommunal_events', 'Altenbeken'],
            ['bad_lippspringe_veranstaltungen', 'Stadt Bad Lippspringe Veranstaltungen', SourceType::Html, 'https://www.bad-lippspringe.de/bali/veranstaltungen/', 'kommunal_events', 'Bad Lippspringe'],
            ['bad_wuennenberg_veranstaltungen', 'Stadt Bad Wünnenberg Veranstaltungen', SourceType::Html, 'https://www.bad-wuennenberg.de/de/veranstaltungen/', 'kommunal_events', 'Bad Wünnenberg'],
            ['borchen_veranstaltungen', 'Gemeinde Borchen Veranstaltungen', SourceType::Html, 'https://www.borchen.de/de/veranstaltungen/', 'kommunal_events', 'Borchen'],
            ['bueren_veranstaltungen', 'Stadt Büren Veranstaltungen', SourceType::Html, 'https://www.bueren.de/de/veranstaltungen/', 'kommunal_events', 'Büren'],
            ['delbrueck_veranstaltungen', 'Stadt Delbrück Veranstaltungskalender', SourceType::Html, 'https://www.stadt-delbrueck.de/de/aktuelles/veranstaltungen.php?navid=641030641030', 'kommunal_events', 'Delbrück'],
            ['hoevelhof_veranstaltungen', 'Sennegemeinde Hövelhof Veranstaltungskalender', SourceType::Html, 'https://www.hoevelhof.de/de/veranstaltungen/', 'kommunal_events', 'Hövelhof'],
            ['lichtenau_veranstaltungen', 'Stadt Lichtenau Veranstaltungen', SourceType::Html, 'https://www.lichtenau.de/de/veranstaltungen/', 'kommunal_events', 'Lichtenau'],
            ['paderborn_veranstaltungskalender', 'Stadt Paderborn Veranstaltungskalender', SourceType::Html, 'https://www.paderborn.de/tourismus-kultur/veranstaltungen/veranstaltungskalender.php', 'sitepark_teasers', 'Paderborn', [
                'maxPages' => 40,
                'maxEvents' => 500,
            ]],
            ['salzkotten_veranstaltungen', 'Stadt Salzkotten Veranstaltungen', SourceType::Html, 'https://www.salzkotten.de/de/veranstaltungen/', 'kommunal_events', 'Salzkotten'],
            ['stadtbibliothek_paderborn_events', 'Stadtbibliothek Paderborn', SourceType::Html, 'https://www.paderborn.de/veranstaltungsorte/109010100000089642.php', 'sitepark_teasers', 'Paderborn', [
                'venue' => 'Stadtbibliothek Paderborn',
                'maxPages' => 10,
                'maxEvents' => 120,
            ]],
            ['musikschule_paderborn_events', 'Städtische Musikschule Paderborn', SourceType::Html, 'https://www.paderborn.de/microsite/musikschule/unterricht/Veranstaltungen.php', 'manual', 'Paderborn'],
            ['stadthalle_delbrueck', 'Stadthalle Delbrück', SourceType::Html, 'https://www.stadthalle-delbrueck.de/de/events-erleben/programm/veranstaltungen.php', 'kommunal_events', 'Delbrück'],
            ['delbrueck_kauft_lokal', 'Delbrücker Marketinggemeinschaft', SourceType::Html, 'https://www.delbrueckkauftlokal.de/', 'manual', 'Delbrück'],
            ['verkehrsverein_hoevelhof', 'Verkehrsverein Hövelhof', SourceType::Html, 'https://www.hoevelhof.de/de/tourismus/hoevelhof-feiert.php', 'manual', 'Hövelhof'],
            ['salzkotten_marketing', 'Salzkotten Marketing e.V.', SourceType::Html, 'https://www.salzkotten-marketing.de/', 'manual', 'Salzkotten'],
            ['wewelsburg_veranstaltungen', 'Kreismuseum Wewelsburg', SourceType::Html, 'https://www.wewelsburg.de/de/aktuelles/veranstaltungen.php', 'kommunal_events', 'Büren'],
            ['kloster_dalheim_veranstaltungen', 'Stiftung Kloster Dalheim', SourceType::Html, 'https://www.stiftung-kloster-dalheim.lwl.org/de/veranstaltungen/veranstaltungskalender/', 'kloster_dalheim', 'Lichtenau', [
                'fetchDetails' => true,
            ]],
            ['paderhalle_events', 'PaderHalle', SourceType::Html, 'https://www.paderhalle.de/veranstaltungen/', 'paderhalle', 'Paderborn', [
                'dataUrl' => 'https://www.paderhalle.de/data/events.json',
            ]],
            ['theater_paderborn_kalender', 'Theater Paderborn', SourceType::Html, 'https://www.theater-paderborn.de/kalender-und-karten', 'manual', 'Paderborn'],
            ['hnf_veranstaltungen', 'Heinz Nixdorf MuseumsForum', SourceType::Html, 'https://www.hnf.de/veranstaltungen.html', 'hnf', 'Paderborn'],
            ['schuetzenhof_paderborn_programm', 'Schützenhof Paderborn', SourceType::Html, 'https://www.schuetzenhof.de/programm/', 'manual', 'Paderborn'],
            ['owl_live_paderborn', 'OWL live – Kreis Paderborn', SourceType::Html, 'https://www.owl-live.de/paderborn', 'manual', 'Kreis Paderborn'],
            ['nw_kreis_paderborn_events', 'Neue Westfälische – Veranstaltungen im Kreis Paderborn', SourceType::Html, 'https://www.nw.de/themen/lokal/kreis_paderborn/veranstaltungen-im-kreis-paderborn', 'manual', 'Kreis Paderborn'],
        ];
        foreach ($paderbornCatalog as $entry) {
            [$key, $name, $type, $url, $importer, $city] = array_slice($entry, 0, 6);
            $config = \is_array($entry[6] ?? null) ? $entry[6] : [];
            $out[$key] = [
                'paderborn',
                $name,
                $type,
                $url,
                $importer,
                $city,
                \in_array($importer, $ready, true) && !\in_array($key, $disabledInitially, true),
                $config,
            ];
        }

        $mindenLuebbeckePostalPrefixes = ['32312', '32339', '32351', '32361', '32369', '32423', '32425', '32427', '32429', '32457', '32469', '32479', '32545', '32547', '32549', '32609'];
        $mindenLuebbeckeCities = ['Minden', 'Bad Oeynhausen', 'Espelkamp', 'Hille', 'Hüllhorst', 'Lübbecke', 'Petershagen', 'Porta Westfalica', 'Preußisch Oldendorf', 'Rahden', 'Stemwede'];
        $mindenLuebbeckeCatalog = [
            ['muehlenkreis_events', 'Portal Minden-Lübbecke / Mühlenkreis Veranstaltungen', SourceType::Html, 'https://www.muehlenkreis.de/Erleben-Entdecken/Erkunden/Veranstaltungen/index.php?La=1&ModID=11&NavID=3147.45&catsum=1&k_sub=1&kat=2832.78.1&object=tx%2C1891.869.1', 'ikiss_modid11', 'Kreis Minden-Lübbecke', [
                'maxEvents' => 180,
            ]],
            ['teutoburgerwald_minden_luebbecke_events', 'Teutoburger Wald Veranstaltungskalender – Kreis Minden-Lübbecke', SourceType::Html, 'https://www.teutoburgerwald.de/region/gastro-event/veranstaltungskalender', 'erfolgskreis_gt', 'Kreis Minden-Lübbecke', [
                'experience' => 'teutoburgerwald',
                'bootstrapUrl' => 'https://pages.destination.one/de/teutoburgerwald/default/search/Event/mode:next_months,12/sort:chronological',
                'allowedCities' => $mindenLuebbeckeCities,
                'postalPrefixes' => $mindenLuebbeckePostalPrefixes,
                'maxItems' => 1200,
            ]],
            ['westliches_weserbergland_events', 'Westliches Weserbergland Veranstaltungskalender', SourceType::Html, 'https://www.westliches-weserbergland.de/', 'erfolgskreis_gt', 'Kreis Minden-Lübbecke', [
                'experience' => 'westliches-weserbergland',
                'bootstrapUrl' => 'https://pages.destination.one/de/westliches-weserbergland/default/search/Event/mode:next_months,12/sort:chronological',
                'allowedCities' => ['Porta Westfalica', 'Petershagen'],
                'postalPrefixes' => ['32457', '32469'],
                'maxItems' => 500,
            ]],
            ['vhs_minden_bad_oeynhausen', 'VHS Minden / Bad Oeynhausen', SourceType::Html, 'https://www.vhs-minden.de/kurssuche/liste', 'vhs_re', 'Kreis Minden-Lübbecke', [
                'category' => 'bildung',
                'maxPages' => 12,
            ]],
            ['bad_holzhausen_tribe', 'Bad Holzhausen Veranstaltungen', SourceType::Json, 'https://www.bad-holzhausen.de/wp-json/tribe/events/v1/events', 'tribe_events', 'Preußisch Oldendorf'],
        ];
        foreach ($mindenLuebbeckeCatalog as $entry) {
            [$key, $name, $type, $url, $importer, $city] = array_slice($entry, 0, 6);
            $config = \is_array($entry[6] ?? null) ? $entry[6] : [];
            $out[$key] = [
                'minden-luebbecke',
                $name,
                $type,
                $url,
                $importer,
                $city,
                \in_array($importer, $ready, true) && !\in_array($key, $disabledInitially, true),
                $config,
            ];
        }

        // [key => [name, type, url, importer, city, optional config]]
        $bielefeldCatalog = [
            ['bielefeld_jetzt_cityteam_events', 'Bielefeld.JETZT / City.Team Veranstaltungskalender', SourceType::Html, 'https://www.citybielefeld.de/termine/monat', 'bielefeld_jetzt', 'Bielefeld'],
            ['uni_bielefeld_veranstaltungen', 'Universität Bielefeld – Veranstaltungskalender', SourceType::Html, 'https://aktuell.uni-bielefeld.de/alle-events/', 'tribe_events', 'Bielefeld'],
            ['stadtbibliothek_bielefeld_events', 'Stadtbibliothek Bielefeld', SourceType::Ics, 'https://events.stadtbibliothek-bielefeld.de/events/ical/?locale=de', 'ics', 'Bielefeld', [
                'venue' => 'Stadtbibliothek Bielefeld',
                'category' => 'bildung',
            ]],
            ['historisches_museum_bielefeld', 'Historisches Museum Bielefeld', SourceType::Html, 'https://www.historisches-museum-bielefeld.de/events/', 'tribe_events', 'Bielefeld'],
            ['vhs_bielefeld', 'Volkshochschule Bielefeld', SourceType::Html, 'https://www.vhs-bielefeld.de/kurssuche/liste', 'vhs_re', 'Bielefeld', [
                'category' => 'bildung',
                'maxPages' => 12,
            ]],
            ['stereo_bielefeld', 'Stereo Bielefeld', SourceType::Html, 'https://stereo-bielefeld.de/programm/', 'jsonld', 'Bielefeld', [
                'venue' => 'Stereo Bielefeld',
                'category' => 'party',
            ]],
        ];
        foreach ($bielefeldCatalog as $entry) {
            [$key, $name, $type, $url, $importer, $city] = array_slice($entry, 0, 6);
            $config = \is_array($entry[6] ?? null) ? $entry[6] : [];
            $out[$key] = [
                'bielefeld',
                $name,
                $type,
                $url,
                $importer,
                $city,
                \in_array($importer, $ready, true),
                $config,
            ];
        }

        foreach ($this->ewuBundSourceDefs() as [$regionKey, $key, $name, $city, $postalPrefixes]) {
            $out[$key] = [
                $regionKey,
                $name,
                SourceType::Json,
                'https://ewu-bund.com/wp-json/tribe/events/v1/events',
                'ewu_bund',
                $city,
                true,
                ['postalPrefixes' => $postalPrefixes],
            ];
        }

        // Throwaway demo source for the optional demo-event batch. Disabled: a
        // manual source has no importer, and an enabled one only produces a
        // "kein Importer" warning on every scheduled --all-regions run.
        $out['demo'] = ['guetersloh', 'Dalketicker (Demo-Daten)', SourceType::Manual, null, null, null, false];

        // Legacy demo-event sources kept (disabled) so seedDemoEvents() still works.
        $demoSources = [
            'veranstaltungen_gt' => ['veranstaltungen-gt.de (Demo)', SourceType::Html, 'https://veranstaltungen-gt.de/'],
            'gtv1879' => ['GTV 1879 – Termine (Demo)', SourceType::Html, 'https://gtv1879.de/termine/'],
            'spexard' => ['Spexard – Termine (Demo)', SourceType::Pdf, 'https://www.spexard.de/termine'],
            'wolpertinger' => ['Wolpertinger – Der Spieleladen (Demo)', SourceType::Html, 'https://wolpertinger-der-spieleladen.de/'],
            'stadtbibliothek' => ['Stadtbibliothek Gütersloh (Demo)', SourceType::Html, null],
        ];
        foreach ($demoSources as $key => [$name, $type, $url]) {
            if (!isset($out[$key])) {
                $out[$key] = ['guetersloh', $name, $type, $url, 'manual', 'Gütersloh', false];
            }
        }

        return $out;
    }

    /**
     * @return list<array{0:string,1:string,2:string,3:string,4:list<string>}>
     */
    private function ewuBundSourceDefs(): array
    {
        return [
            ['guetersloh', 'ewu_bund_reitsport', 'EWU Bund – Reitsporttermine im Kreis Gütersloh', 'Kreis Gütersloh', ['3333', '3337', '3339', '3341', '3342', '3344', '3375', '3377', '3380', '3382']],
            ['paderborn', 'ewu_bund_reitsport_paderborn', 'EWU Bund – Reitsporttermine im Kreis Paderborn', 'Kreis Paderborn', ['3309', '3310', '3312', '3314', '3315', '3316', '3317', '3318']],
            ['minden-luebbecke', 'ewu_bund_reitsport_minden_luebbecke', 'EWU Bund – Reitsporttermine im Kreis Minden-Lübbecke', 'Kreis Minden-Lübbecke', ['3231', '3233', '3235', '3236', '3237', '3242', '3245', '3254', '3258', '3260', '3262']],
            ['bielefeld', 'ewu_bund_reitsport_bielefeld', 'EWU Bund – Reitsporttermine in Bielefeld', 'Bielefeld', ['336', '3371', '3372', '3373']],
        ];
    }

    /** @return array<string, array{0:string,1:string,2:string}> */
    private function venueDefs(): array
    {
        return [
            'Stadthalle Gütersloh' => ['Friedrichstr. 10', '33330', 'Gütersloh'],
            'Wapelbad' => ['Verler Str. 215', '33334', 'Gütersloh'],
            'Die Weberei' => ['Bogenstr. 1-8', '33330', 'Gütersloh'],
            'Theater Gütersloh' => ['Barkeystr. 17', '33330', 'Gütersloh'],
            'Bauernhaus Spexard' => ['Lukasstr. 1', '33334', 'Gütersloh'],
            'GTV 1879 – Sportpark' => ['Wiesenstr. 21', '33330', 'Gütersloh'],
            'Stadtbibliothek Gütersloh' => ['Blessenstätte 1', '33330', 'Gütersloh'],
            'Reethus Rietberg' => ['Rathausstr. 32', '33397', 'Rietberg'],
            'Stadthalle Rheda-Wiedenbrück' => ['Doktorplatz 1', '33378', 'Rheda-Wiedenbrück'],
            'Wolpertinger – Der Spieleladen' => ['Berliner Str. 25', '33330', 'Gütersloh'],
        ];
    }

    /** @return list<array{0:string,1:int,2:?string,3:int,4:string,5:?string,6:string,7:?string,8:string}> */
    private function demoEventDefs(): array
    {
        return [
            ['Dalkemann – GTV Triathlon', 2, '09:00', 1, 'sport', 'GTV 1879 – Sportpark', 'gtv1879', 'kostenlos für Zuschauer', 'Der traditionelle Dalkemann-Triathlon des GTV 1879. Schwimmen, Radfahren, Laufen rund um den Sportpark.'],
            ['Kinderdisko', 1, '15:00', 1, 'familie', 'Wapelbad', 'wapelbad', 'Eintritt frei', 'Kinderdisko am Wapelbad – Musik, Tanz und gute Laune für die Kleinen.'],
            ['101 Jahre Wapelbad – Frühstück Open Air', 2, null, 1, 'markt', 'Wapelbad', 'wapelbad', 'Anmeldung erforderlich', 'Open-Air-Frühstück zum 101-jährigen Jubiläum des Wapelbads.'],
            ['Rittermarkt Kruse', 9, null, 2, 'markt', null, 'anno_events', 'Tageskasse', 'Mittelalterlicher Rittermarkt mit Handwerk, Musik und Lagerleben.'],
            ['200 Jahre Stadthalle – Festabend', 5, '19:30', 1, 'buehne', 'Stadthalle Gütersloh', 'stadt_gt', 'ab 24 €', 'Großer Festabend zum 200-jährigen Jubiläum der Stadthalle.'],
            ['Jazz im Hof', 4, '20:00', 1, 'musik', 'Die Weberei', 'veranstaltungen_gt', '12 €', 'Lauer Sommerabend mit Live-Jazz im Hof der Weberei.'],
            ['Spieleabend für alle', 3, '18:00', 1, 'familie', 'Wolpertinger – Der Spieleladen', 'wolpertinger', 'Eintritt frei', 'Offener Brettspielabend im Wolpertinger – Spiele werden gestellt.'],
            ['Bilderbuchkino für Kita-Kinder', 6, '10:00', 1, 'familie', 'Stadtbibliothek Gütersloh', 'stadtbibliothek', 'kostenlos', 'Vorlesen und gemeinsames Entdecken in der Stadtbibliothek.'],
            ['Sommerkonzert Blasorchester', 7, '17:00', 1, 'musik', 'Bauernhaus Spexard', 'spexard', 'Spende erbeten', 'Das Blasorchester Spexard lädt zum Sommerkonzert am Bauernhaus.'],
            ['Premiere: Sommernachtstraum', 8, '19:30', 1, 'buehne', 'Theater Gütersloh', 'stadt_gt', 'ab 18 €', 'Shakespeare-Klassiker in einer neuen Inszenierung.'],
            ['Feierabendmarkt', 5, '16:00', 1, 'genuss', 'Die Weberei', 'veranstaltungen_gt', 'Eintritt frei', 'Regionale Stände, Streetfood und Getränke zum Wochenausklang.'],
            ['Vortrag: KI im Alltag', 10, '19:00', 1, 'bildung', 'Stadtbibliothek Gütersloh', 'stadtbibliothek', 'kostenlos', 'Was künstliche Intelligenz heute schon kann – verständlich erklärt.'],
            ['Flohmarkt Rietberg', 12, null, 1, 'markt', 'Reethus Rietberg', 'anno_events', null, 'Großer Trödel- und Flohmarkt in der Innenstadt.'],
            ['Tanz in den Abend', 11, '20:30', 1, 'party', 'Stadthalle Rheda-Wiedenbrück', 'veranstaltungen_gt', '8 €', 'Tanzabend mit Live-Band für jede Generation.'],
            ['Ausstellungseröffnung: Lichträume', 6, '18:30', 1, 'kunst', 'Theater Gütersloh', 'stadt_gt', 'Eintritt frei', 'Vernissage einer Lichtinstallation lokaler Künstler:innen.'],
            ['Familiensonntag im Wapelbad', 16, null, 1, 'familie', 'Wapelbad', 'wapelbad', 'Badeintritt', 'Spiel, Spaß und Aktionen für die ganze Familie.'],
            ['Heimspiel GTV 1879', 14, '15:00', 1, 'sport', 'GTV 1879 – Sportpark', 'gtv1879', 'Tageskasse', 'Punktspiel der ersten Mannschaft im heimischen Sportpark.'],
            ['Late Night Brettspiele', 17, '20:00', 1, 'familie', 'Wolpertinger – Der Spieleladen', 'wolpertinger', '3 €', 'Bis spät in die Nacht zocken – Neuheiten zum Antesten.'],
            ['Open-Air-Kino', 20, '21:30', 1, 'buehne', 'Die Weberei', 'veranstaltungen_gt', '9 €', 'Sommerkino unter freiem Himmel.'],
            ['Stadtführung: Geheimnisse der Dalke', 13, '14:00', 1, 'bildung', null, 'stadt_gt', '6 €', 'Geführter Spaziergang entlang der Dalke mit Geschichten und Anekdoten.'],
        ];
    }
}
