<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\BookingStatus;
use App\Enum\EventStatus;
use App\Repository\EventRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A single normalized event, aggregated from one {@see Source}.
 *
 * Two layers of deduplication:
 *  - within a source: ({@see $source}, {@see $externalId}) is unique, so a
 *    re-import updates the existing row instead of inserting a copy;
 *  - across sources: {@see $dedupKey} (normalized title + day + city) is
 *    indexed; the import pipeline demotes later matches to
 *    {@see EventStatus::Duplicate} and links them via {@see $duplicateOf}.
 */
#[ORM\Entity(repositoryClass: EventRepository::class)]
#[ORM\Table(name: 'event')]
#[ORM\UniqueConstraint(name: 'uniq_event_source_external', columns: ['source_id', 'external_id'])]
#[ORM\Index(name: 'idx_event_region_starts_at', columns: ['region_id', 'starts_at'])]
#[ORM\Index(name: 'idx_event_starts_at', columns: ['starts_at'])]
#[ORM\Index(name: 'idx_event_dedup_key', columns: ['dedup_key'])]
#[ORM\Index(name: 'idx_event_status', columns: ['status'])]
#[ORM\Index(name: 'idx_event_venue_title', columns: ['venue_id', 'title'])]
class Event
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 300)]
    private string $title;

    #[ORM\Column(length: 320)]
    private string $slug;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $description = null;

    /** AI-generated 1–2 sentence teaser derived from the description (list view). */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $summary = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $startsAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $endsAt = null;

    #[ORM\Column]
    private bool $allDay = false;

    #[ORM\ManyToOne(targetEntity: Venue::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Venue $venue = null;

    /** Raw location string when no {@see Venue} could be resolved. */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $locationText = null;

    /**
     * Equal-rank classifications: an event can belong to several (a kids' film
     * is both "Kino" and "Familie"). For colour/dot purposes the first one acts
     * as the primary, exposed via {@see getCategory()}.
     *
     * @var Collection<int, Category>
     */
    #[ORM\ManyToMany(targetEntity: Category::class)]
    #[ORM\JoinTable(name: 'event_category')]
    private Collection $categories;

    #[ORM\ManyToOne(targetEntity: Region::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Region $region;

    #[ORM\ManyToOne(targetEntity: Source::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Source $source;

    #[ORM\Column(length: 1024, nullable: true)]
    private ?string $sourceUrl = null;

    #[ORM\Column(length: 1024, nullable: true)]
    private ?string $imageUrl = null;

    /**
     * Author and licence of the image as the source states them ("© Jane Doe
     * (CC BY 4.0)"). Shown instead of the bare source name; null = credit the
     * source.
     */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $imageCredit = null;

    #[ORM\Column(length: 120, nullable: true)]
    private ?string $price = null;

    #[ORM\Column(length: 200, nullable: true)]
    private ?string $organizer = null;

    /** Identifier within the originating source (UID, permalink, hash). */
    #[ORM\Column(length: 191, nullable: true)]
    private ?string $externalId = null;

    /** Hash of the meaningful fields; lets us skip unchanged re-imports. */
    #[ORM\Column(length: 40)]
    private string $contentHash = '';

    /** Normalized title + day + city, indexed for cross-source dedup. */
    #[ORM\Column(length: 191)]
    private string $dedupKey = '';

    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?self $duplicateOf = null;

    #[ORM\Column(length: 20, enumType: EventStatus::class)]
    private EventStatus $status = EventStatus::Published;

    /**
     * Set when the prune pass ({@see \App\Command\PruneUnseenCommand}) auto-hid
     * this event because its source stopped listing it. The importer republishes
     * and clears it as soon as the source lists the event again — unlike a
     * deliberate admin hide, which has no marker and stays hidden.
     */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $prunedAt = null;

    /** Secondary classification: course-like offering (VHS etc.), orthogonal to category. */
    #[ORM\Column]
    private bool $isCourse = false;

    /** Booking/availability state for courses (null = unknown / not a course). */
    #[ORM\Column(length: 20, nullable: true, enumType: BookingStatus::class)]
    private ?BookingStatus $bookingStatus = null;

    /** Untrusted raw payload from the source, kept for debugging/re-mapping. */
    #[ORM\Column(type: Types::JSON)]
    private array $raw = [];

    /**
     * Admin-pinned fields (e.g. "title", "organizer", "description", "imageUrl")
     * that the importer must NOT overwrite on re-import — used to correct a
     * source's data and have the fix survive future imports.
     *
     * @var list<string>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $lockedFields = [];

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $firstSeenAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $lastSeenAt;

    public function __construct(string $title, \DateTimeImmutable $startsAt, Source $source)
    {
        $this->title = $title;
        $this->startsAt = $startsAt;
        $this->source = $source;
        $this->region = $source->getRegion();
        $this->slug = '';
        $now = $startsAt; // overwritten by lifecycle/import; placeholder for non-managed instances
        $this->firstSeenAt = $now;
        $this->lastSeenAt = $now;
        $this->categories = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function setTitle(string $title): static
    {
        $this->title = $title;

        return $this;
    }

    public function getSlug(): string
    {
        return $this->slug;
    }

    public function setSlug(string $slug): static
    {
        $this->slug = $slug;

        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): static
    {
        $this->description = $description;

        return $this;
    }

    public function getSummary(): ?string
    {
        return $this->summary;
    }

    public function setSummary(?string $summary): static
    {
        $this->summary = $summary;

        return $this;
    }

    public function getStartsAt(): \DateTimeImmutable
    {
        return $this->startsAt;
    }

    public function setStartsAt(\DateTimeImmutable $startsAt): static
    {
        $this->startsAt = $startsAt;

        return $this;
    }

    public function getEndsAt(): ?\DateTimeImmutable
    {
        return $this->endsAt;
    }

    public function setEndsAt(?\DateTimeImmutable $endsAt): static
    {
        $this->endsAt = $endsAt;

        return $this;
    }

    public function isAllDay(): bool
    {
        return $this->allDay;
    }

    public function setAllDay(bool $allDay): static
    {
        $this->allDay = $allDay;

        return $this;
    }

    public function getVenue(): ?Venue
    {
        return $this->venue;
    }

    public function setVenue(?Venue $venue): static
    {
        $this->venue = $venue;

        return $this;
    }

    public function getLocationText(): ?string
    {
        return $this->locationText;
    }

    public function setLocationText(?string $locationText): static
    {
        $this->locationText = $locationText;

        return $this;
    }

    /** Human-readable location, preferring a resolved venue. */
    public function getDisplayLocation(): ?string
    {
        if ($this->venue !== null) {
            $name = $this->venue->getName();
            $city = $this->venue->getCity();

            // A place known only by its town carries the town as its name.
            return $name === $city ? $name : $name.' · '.$city;
        }

        return $this->locationText;
    }

    /** @return Collection<int, Category> */
    public function getCategories(): Collection
    {
        return $this->categories;
    }

    public function addCategory(Category $category): static
    {
        if (!$this->categories->contains($category)) {
            $this->categories->add($category);
        }

        return $this;
    }

    public function removeCategory(Category $category): static
    {
        $this->categories->removeElement($category);

        return $this;
    }

    /**
     * Replace the whole set of categories at once.
     *
     * @param iterable<Category> $categories
     */
    public function setCategories(iterable $categories): static
    {
        $this->categories->clear();
        foreach ($categories as $category) {
            $this->addCategory($category);
        }

        return $this;
    }

    /** Primary category (the first one) — drives the colour/dot in the UI. */
    public function getCategory(): ?Category
    {
        return $this->categories->first() ?: null;
    }

    /** Back-compat single-category setter: resets the set to just this one. */
    public function setCategory(?Category $category): static
    {
        return $this->setCategories($category !== null ? [$category] : []);
    }

    public function getSource(): Source
    {
        return $this->source;
    }

    public function setSource(Source $source): static
    {
        $this->source = $source;
        $this->region = $source->getRegion();

        return $this;
    }

    public function getRegion(): Region
    {
        return $this->region;
    }

    public function setRegion(Region $region): static
    {
        $this->region = $region;

        return $this;
    }

    /**
     * True when only facts may be shown for this event (third-party aggregator
     * source): hide the description text, image and AI summary; keep title,
     * date/time, place, price + the link to the original. {@see Source::isFactsOnly()}
     */
    public function isFactsOnly(): bool
    {
        return $this->source->isFactsOnly();
    }

    /**
     * Whether we may publicly display this event's image: there has to be one,
     * the source must not be facts-only (aggregator), and we need a recorded
     * publishing permission ("Freigabe", {@see Source::isApproved()}). We show a
     * third-party image only where the rights are cleared — re-hosting and
     * displaying it is a Vervielfältigung + öffentliche Zugänglichmachung
     * (§§ 16, 19a UrhG), and even a licensed image needs attribution (§ 13).
     * Admins still preview an unapproved image in the backend (from the raw
     * source URL, not through the proxy) to decide on the Freigabe.
     */
    public function canShowImage(): bool
    {
        return $this->imageUrl !== null && $this->imageUrl !== ''
            && !$this->isFactsOnly()
            && $this->source->isApproved()
            && $this->source->isEnabled();
    }

    public function getSourceUrl(): ?string
    {
        return $this->sourceUrl;
    }

    public function setSourceUrl(?string $sourceUrl): static
    {
        $this->sourceUrl = $sourceUrl;

        return $this;
    }

    public function getImageUrl(): ?string
    {
        return $this->imageUrl;
    }

    public function setImageUrl(?string $imageUrl): static
    {
        $this->imageUrl = $imageUrl;

        return $this;
    }

    public function getImageCredit(): ?string
    {
        return $this->imageCredit;
    }

    public function setImageCredit(?string $imageCredit): static
    {
        $this->imageCredit = $imageCredit;

        return $this;
    }

    /**
     * The credit split at a trailing Creative Commons licence, so the licence
     * can be linked to its deed as the CC licences ask for:
     * "© Jane Doe (CC BY-SA 4.0)" → author "© Jane Doe", licence "CC BY-SA 4.0".
     *
     * @return array{author: string, license: ?string, licenseUrl: ?string}
     */
    public function getImageCreditParts(): array
    {
        $credit = $this->getImageCreditLine();
        if (preg_match('/^(.*?)\s*\((CC (BY(?:-NC)?(?:-ND|-SA)?) (\d\.\d))\)$/u', $credit, $m) !== 1) {
            return ['author' => $credit, 'license' => null, 'licenseUrl' => null];
        }

        return [
            'author' => $m[1],
            'license' => $m[2],
            'licenseUrl' => sprintf('https://creativecommons.org/licenses/%s/%s/deed.de', strtolower($m[3]), $m[4]),
        ];
    }

    /** What to print next to the image: the stated credit, else the source. */
    public function getImageCreditLine(): string
    {
        return $this->imageCredit ?? $this->source->getName();
    }

    public function getPrice(): ?string
    {
        return $this->price;
    }

    public function setPrice(?string $price): static
    {
        $this->price = $price;

        return $this;
    }

    public function getOrganizer(): ?string
    {
        return $this->organizer;
    }

    public function setOrganizer(?string $organizer): static
    {
        $this->organizer = $organizer;

        return $this;
    }

    public function getExternalId(): ?string
    {
        return $this->externalId;
    }

    /**
     * Single source of truth for capping external ids to the column length —
     * upsert lookups must truncate their value identically, otherwise an
     * overlong id never matches its own (truncated) row again and every run
     * inserts a colliding copy.
     */
    public const EXTERNAL_ID_MAX_LENGTH = 191;

    public static function truncateExternalId(?string $externalId): ?string
    {
        return $externalId !== null ? mb_substr($externalId, 0, self::EXTERNAL_ID_MAX_LENGTH) : null;
    }

    public function setExternalId(?string $externalId): static
    {
        $this->externalId = self::truncateExternalId($externalId);

        return $this;
    }

    public function getContentHash(): string
    {
        return $this->contentHash;
    }

    public function setContentHash(string $contentHash): static
    {
        $this->contentHash = $contentHash;

        return $this;
    }

    public function getDedupKey(): string
    {
        return $this->dedupKey;
    }

    public function setDedupKey(string $dedupKey): static
    {
        $this->dedupKey = substr($dedupKey, 0, 191);

        return $this;
    }

    public function getDuplicateOf(): ?self
    {
        return $this->duplicateOf;
    }

    public function setDuplicateOf(?self $duplicateOf): static
    {
        $this->duplicateOf = $duplicateOf;

        return $this;
    }

    public function getStatus(): EventStatus
    {
        return $this->status;
    }

    public function setStatus(EventStatus $status): static
    {
        $this->status = $status;

        return $this;
    }

    public function getPrunedAt(): ?\DateTimeImmutable
    {
        return $this->prunedAt;
    }

    public function setPrunedAt(?\DateTimeImmutable $prunedAt): static
    {
        $this->prunedAt = $prunedAt;

        return $this;
    }

    public function isCourse(): bool
    {
        return $this->isCourse;
    }

    public function setIsCourse(bool $isCourse): static
    {
        $this->isCourse = $isCourse;

        return $this;
    }

    public function getBookingStatus(): ?BookingStatus
    {
        return $this->bookingStatus;
    }

    public function setBookingStatus(?BookingStatus $bookingStatus): static
    {
        $this->bookingStatus = $bookingStatus;

        return $this;
    }

    public function getRaw(): array
    {
        return $this->raw;
    }

    public function setRaw(array $raw): static
    {
        $this->raw = $raw;

        return $this;
    }

    /** @return list<string> */
    public function getLockedFields(): array
    {
        return $this->lockedFields;
    }

    public function isFieldLocked(string $field): bool
    {
        return \in_array($field, $this->lockedFields, true);
    }

    public function setFieldLocked(string $field, bool $locked): static
    {
        $set = array_values(array_filter($this->lockedFields, static fn (string $f) => $f !== $field));
        if ($locked) {
            $set[] = $field;
        }
        $this->lockedFields = $set;

        return $this;
    }

    public function getFirstSeenAt(): \DateTimeImmutable
    {
        return $this->firstSeenAt;
    }

    public function setFirstSeenAt(\DateTimeImmutable $firstSeenAt): static
    {
        $this->firstSeenAt = $firstSeenAt;

        return $this;
    }

    public function getLastSeenAt(): \DateTimeImmutable
    {
        return $this->lastSeenAt;
    }

    public function setLastSeenAt(\DateTimeImmutable $lastSeenAt): static
    {
        $this->lastSeenAt = $lastSeenAt;

        return $this;
    }
}
