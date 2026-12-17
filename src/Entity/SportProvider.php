<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\SportProviderRepository;
use App\Sport\SportCatalog;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Who offers sport: a club, a municipality, an adult education centre. The
 * provider is the public face of an offer ("TV Verl"); the pages its training
 * times are read from hang below it as {@see SportPage}s.
 */
#[ORM\Entity(repositoryClass: SportProviderRepository::class)]
#[ORM\Table(name: 'sport_provider')]
#[ORM\UniqueConstraint(name: 'uniq_sport_provider_region_slug', columns: ['region_id', 'slug'])]
class SportProvider
{
    public const KIND_CLUB = 'verein';
    public const KIND_MUNICIPALITY = 'kommune';
    public const KIND_EDUCATION = 'bildung';
    /** A commercial provider: a gym, a dance school, a martial arts school, a physiotherapy practice. */
    public const KIND_STUDIO = 'studio';
    public const KIND_OTHER = 'sonstige';

    public const KINDS = [
        self::KIND_CLUB => 'Verein',
        self::KIND_MUNICIPALITY => 'Kommune',
        self::KIND_EDUCATION => 'Bildungsträger',
        self::KIND_STUDIO => 'Studio',
        self::KIND_OTHER => 'Anbieter',
    ];

    public const STATUS_OK = 'ok';
    public const STATUS_UNCHANGED = 'unchanged';
    public const STATUS_FAILED = 'failed';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Region::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Region $region;

    #[ORM\Column(length: 80)]
    private string $slug;

    #[ORM\Column(length: 160)]
    private string $name;

    #[ORM\Column(length: 20)]
    private string $kind = self::KIND_CLUB;

    /** The provider's home town; an offer without a place of its own is filed there. */
    #[ORM\Column(length: 120)]
    private string $city;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $website = null;

    #[ORM\Column]
    private bool $enabled = true;

    /** @var Collection<int, SportPage> */
    #[ORM\OneToMany(targetEntity: SportPage::class, mappedBy: 'provider', cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['id' => 'ASC'])]
    private Collection $pages;

    /**
     * The sports the provider offers according to its own site or the town's
     * register, whether or not it publishes times for them. Follows the
     * catalogue on every seed.
     *
     * @var list<string>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $listedSports = null;

    /** Whether an admin has let those sports show ("Zeiten auf Anfrage"). */
    #[ORM\Column(options: ['default' => false])]
    private bool $listedSportsShown = false;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastRunAt = null;

    #[ORM\Column(length: 12, nullable: true)]
    private ?string $lastStatus = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $lastMessage = null;

    public function __construct(Region $region, string $slug, string $name, string $city)
    {
        $this->region = $region;
        $this->slug = $slug;
        $this->name = $name;
        $this->city = $city;
        $this->pages = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getRegion(): Region
    {
        return $this->region;
    }

    public function getSlug(): string
    {
        return $this->slug;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function getKind(): string
    {
        return $this->kind;
    }

    public function setKind(string $kind): static
    {
        $this->kind = isset(self::KINDS[$kind]) ? $kind : self::KIND_OTHER;

        return $this;
    }

    public function getKindLabel(): string
    {
        return self::KINDS[$this->kind] ?? self::KINDS[self::KIND_OTHER];
    }

    public function getCity(): string
    {
        return $this->city;
    }

    public function setCity(string $city): static
    {
        $this->city = $city;

        return $this;
    }

    public function getWebsite(): ?string
    {
        return $this->website;
    }

    public function setWebsite(?string $website): static
    {
        $this->website = $website;

        return $this;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function setEnabled(bool $enabled): static
    {
        $this->enabled = $enabled;

        return $this;
    }

    /** @return Collection<int, SportPage> */
    public function getPages(): Collection
    {
        return $this->pages;
    }

    public function findPage(string $url): ?SportPage
    {
        foreach ($this->pages as $page) {
            if ($page->getUrl() === $url) {
                return $page;
            }
        }

        return null;
    }

    public function addPage(SportPage $page): static
    {
        if (!$this->pages->contains($page)) {
            $this->pages->add($page);
        }

        return $this;
    }

    /** @return list<string> sport slugs, in the catalogue's spelling */
    public function getListedSports(): array
    {
        return array_values(array_filter($this->listedSports ?? [], static fn (string $sport): bool => SportCatalog::isSport($sport)));
    }

    /** @param list<string> $sports */
    public function setListedSports(array $sports): static
    {
        $sports = array_values(array_unique($sports));
        $this->listedSports = $sports !== [] ? $sports : null;

        return $this;
    }

    public function isListedSportsShown(): bool
    {
        return $this->listedSportsShown;
    }

    public function setListedSportsShown(bool $shown): static
    {
        $this->listedSportsShown = $shown;

        return $this;
    }

    public function getLastRunAt(): ?\DateTimeImmutable
    {
        return $this->lastRunAt;
    }

    public function getLastStatus(): ?string
    {
        return $this->lastStatus;
    }

    public function getLastMessage(): ?string
    {
        return $this->lastMessage;
    }

    public function recordRun(\DateTimeImmutable $at, string $status, string $message): static
    {
        $this->lastRunAt = $at;
        $this->lastStatus = $status;
        $this->lastMessage = mb_substr($message, 0, 2000);

        return $this;
    }
}
