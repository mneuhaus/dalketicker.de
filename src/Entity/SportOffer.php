<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\SportOfferRepository;
use App\Sport\OfferDraft;
use App\Sport\SportCatalog;
use Doctrine\ORM\Mapping as ORM;

/**
 * A weekly offer: one group of one provider at one time of the week
 * ("Tischtennis Erwachsene, mittwochs 19:30, Turnhalle Marienschule"). Unlike
 * an {@see Event} it has no date. It is read from the provider's page, shown
 * once an admin has accepted it, and carries the day it was last confirmed
 * there; an offer nobody could confirm for a while drops out of the listing.
 */
#[ORM\Entity(repositoryClass: SportOfferRepository::class)]
#[ORM\Table(name: 'sport_offer')]
#[ORM\Index(name: 'idx_sport_offer_listing', columns: ['status', 'weekday', 'start_minute'])]
class SportOffer
{
    /** Read from the page, waiting for an admin's yes. */
    public const STATUS_PENDING = 'pending';
    public const STATUS_PUBLISHED = 'published';
    /** An admin said no; kept so the next check does not bring it up again. */
    public const STATUS_REJECTED = 'rejected';
    /** No longer on the provider's page. */
    public const STATUS_GONE = 'gone';

    public const WEEKDAYS = [1 => 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag', 'Sonntag'];

    /** After this many checks in a row without it, a published offer is taken down. */
    public const MISSING_RUNS_UNTIL_GONE = 2;

    private const FIELD_LABELS = [
        'sport' => 'Sportart', 'sportLabel' => 'Bezeichnung', 'title' => 'Gruppe', 'weekday' => 'Wochentag',
        'start' => 'Beginn', 'end' => 'Ende', 'location' => 'Ort', 'city' => 'Stadt', 'ageMin' => 'Alter von',
        'ageMax' => 'Alter bis', 'audiences' => 'Zielgruppe', 'gender' => 'Geschlecht', 'course' => 'Kurs',
        'note' => 'Hinweis', 'sourceUrl' => 'Quelle',
    ];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: SportProvider::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private SportProvider $provider;

    /** Slug from {@see SportCatalog}. */
    #[ORM\Column(length: 40)]
    private string $sport = SportCatalog::OTHER;

    /** The sport as the page names it; what the listing shows for "sonstiges". */
    #[ORM\Column(length: 120, nullable: true)]
    private ?string $sportLabel = null;

    #[ORM\Column(length: 160)]
    private string $title = '';

    /** 1 (Monday) to 7 (Sunday). */
    #[ORM\Column(type: 'smallint')]
    private int $weekday = 1;

    /** Minute of the day. */
    #[ORM\Column(type: 'smallint')]
    private int $startMinute = 0;

    #[ORM\Column(type: 'smallint', nullable: true)]
    private ?int $endMinute = null;

    /** Hall, pitch or meeting point as the page names it. */
    #[ORM\Column(length: 200, nullable: true)]
    private ?string $location = null;

    /** Municipality, normalized like the event venues' towns. */
    #[ORM\Column(length: 120)]
    private string $city = '';

    #[ORM\Column(type: 'smallint', nullable: true)]
    private ?int $ageMin = null;

    #[ORM\Column(type: 'smallint', nullable: true)]
    private ?int $ageMax = null;

    /** Comma-separated keys of {@see OfferDraft::AUDIENCES}; empty when the page does not say. */
    #[ORM\Column(length: 60)]
    private string $audiences = '';

    /** One of {@see OfferDraft::GENDERS}; null when the page does not say. */
    #[ORM\Column(length: 10, nullable: true)]
    private ?string $gender = null;

    /** A course of limited length rather than open-ended training. */
    #[ORM\Column]
    private bool $course = false;

    #[ORM\Column(length: 160, nullable: true)]
    private ?string $note = null;

    #[ORM\Column(length: 500)]
    private string $sourceUrl = '';

    #[ORM\Column(length: 12)]
    private string $status = self::STATUS_PENDING;

    /**
     * What the last check would change on a published offer, waiting for an
     * admin: {"change": {field values}} or {"remove": true}.
     *
     * @var array<string, mixed>|null
     */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $proposed = null;

    #[ORM\Column(type: 'smallint')]
    private int $missingRuns = 0;

    #[ORM\Column]
    private \DateTimeImmutable $firstSeenAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastConfirmedAt = null;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    /** @param array<string, mixed> $fields see {@see self::fieldsOf} */
    public function __construct(SportProvider $provider, array $fields, \DateTimeImmutable $now)
    {
        $this->provider = $provider;
        $this->firstSeenAt = $now;
        $this->updatedAt = $now;
        $this->apply($fields, $now);
    }

    /**
     * The storable fields of a reading; $city is the offer's municipality,
     * already normalized.
     *
     * @return array<string, mixed>
     */
    public static function fieldsOf(OfferDraft $draft, string $city): array
    {
        return [
            'sport' => $draft->sport,
            'sportLabel' => $draft->sportLabel,
            'title' => $draft->title,
            'weekday' => $draft->weekday,
            'start' => $draft->start,
            'end' => $draft->end,
            'location' => $draft->location,
            'city' => $city,
            'ageMin' => $draft->ageMin,
            'ageMax' => $draft->ageMax,
            'audiences' => $draft->audiences,
            'gender' => $draft->gender,
            'course' => $draft->course,
            'note' => $draft->note,
            'sourceUrl' => $draft->sourceUrl,
        ];
    }

    /** @return array<string, mixed> the same shape as {@see self::fieldsOf} */
    public function fields(): array
    {
        return [
            'sport' => $this->sport,
            'sportLabel' => $this->sportLabel,
            'title' => $this->title,
            'weekday' => $this->weekday,
            'start' => $this->startMinute,
            'end' => $this->endMinute,
            'location' => $this->location,
            'city' => $this->city,
            'ageMin' => $this->ageMin,
            'ageMax' => $this->ageMax,
            'audiences' => $this->getAudiences(),
            'gender' => $this->gender,
            'course' => $this->course,
            'note' => $this->note,
            'sourceUrl' => $this->sourceUrl,
        ];
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @return array<string, array{0: mixed, 1: mixed}> field => [current, new] for every field that differs
     */
    public function differences(array $fields): array
    {
        $changes = [];
        foreach ($this->fields() as $field => $current) {
            if (\array_key_exists($field, $fields) && $fields[$field] !== $current) {
                $changes[$field] = [$current, $fields[$field]];
            }
        }

        return $changes;
    }

    /** @param array<string, mixed> $fields */
    public function apply(array $fields, \DateTimeImmutable $now): static
    {
        $this->sport = SportCatalog::isSport((string) ($fields['sport'] ?? '')) ? (string) $fields['sport'] : SportCatalog::OTHER;
        $this->sportLabel = self::text($fields['sportLabel'] ?? null, 120);
        $this->title = self::text($fields['title'] ?? null, 160) ?? SportCatalog::label($this->sport);
        $this->weekday = max(1, min(7, (int) ($fields['weekday'] ?? 1)));
        $this->startMinute = max(0, min(1439, (int) ($fields['start'] ?? 0)));
        $end = $fields['end'] ?? null;
        $this->endMinute = \is_int($end) && $end > $this->startMinute && $end <= 1439 ? $end : null;
        $this->location = self::text($fields['location'] ?? null, 200);
        $this->city = self::text($fields['city'] ?? null, 120) ?? $this->provider->getCity();
        $this->ageMin = \is_int($fields['ageMin'] ?? null) ? $fields['ageMin'] : null;
        $this->ageMax = \is_int($fields['ageMax'] ?? null) ? $fields['ageMax'] : null;
        $audiences = \is_array($fields['audiences'] ?? null) ? $fields['audiences'] : [];
        $this->audiences = implode(',', array_values(array_intersect(array_keys(OfferDraft::AUDIENCES), $audiences)));
        $this->gender = \in_array($fields['gender'] ?? null, OfferDraft::GENDERS, true) ? $fields['gender'] : null;
        $this->course = ($fields['course'] ?? false) === true;
        $this->note = self::text($fields['note'] ?? null, 160);
        $this->sourceUrl = mb_substr((string) ($fields['sourceUrl'] ?? ''), 0, 500);
        $this->updatedAt = $now;

        return $this;
    }

    public function identity(): string
    {
        return OfferDraft::identityOf($this->title, $this->weekday, $this->startMinute);
    }

    // ---- what a check does -------------------------------------------------

    /** Still on the page, exactly as shown. */
    public function confirm(\DateTimeImmutable $now): static
    {
        $this->lastConfirmedAt = $now;
        $this->missingRuns = 0;
        $this->proposed = null;

        return $this;
    }

    /**
     * Still on the page, but with other details.
     *
     * @param array<string, mixed> $fields
     */
    public function proposeChange(array $fields): static
    {
        $this->proposed = ['change' => $fields];
        $this->missingRuns = 0;

        return $this;
    }

    /** Not found on the page. Returns true once that happened often enough to take the offer down. */
    public function markMissing(\DateTimeImmutable $now): bool
    {
        ++$this->missingRuns;
        if ($this->missingRuns >= self::MISSING_RUNS_UNTIL_GONE) {
            $this->status = self::STATUS_GONE;
            $this->proposed = null;
            $this->updatedAt = $now;

            return true;
        }
        $this->proposed = ['remove' => true];

        return false;
    }

    /**
     * Found again after it was gone: back into the queue for an admin's yes.
     *
     * @param array<string, mixed> $fields
     */
    public function reappear(array $fields, \DateTimeImmutable $now): static
    {
        $this->apply($fields, $now);
        $this->status = self::STATUS_PENDING;
        $this->missingRuns = 0;
        $this->proposed = null;

        return $this;
    }

    // ---- what an admin does ------------------------------------------------

    public function accept(\DateTimeImmutable $now): static
    {
        if ($this->status === self::STATUS_PENDING) {
            $this->status = self::STATUS_PUBLISHED;
            $this->lastConfirmedAt = $now;
        } elseif ($this->isRemovalProposed()) {
            $this->status = self::STATUS_GONE;
        } elseif (($change = $this->getProposedChange()) !== null) {
            $this->apply($change, $now);
            $this->lastConfirmedAt = $now;
            $this->missingRuns = 0;
        }
        $this->proposed = null;
        $this->updatedAt = $now;

        return $this;
    }

    public function reject(\DateTimeImmutable $now): static
    {
        if ($this->status === self::STATUS_PENDING) {
            $this->status = self::STATUS_REJECTED;
        }
        // A rejected removal starts the count again: the next check has to
        // miss the offer twice more before it is taken down.
        $this->missingRuns = 0;
        $this->proposed = null;
        $this->updatedAt = $now;

        return $this;
    }

    // ---- reading -----------------------------------------------------------

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getProvider(): SportProvider
    {
        return $this->provider;
    }

    public function getSport(): string
    {
        return $this->sport;
    }

    public function getGroup(): string
    {
        return SportCatalog::groupOf($this->sport);
    }

    /** The sport's name; for the catch-all the page's own word for it. */
    public function getSportName(): string
    {
        return $this->sport === SportCatalog::OTHER && $this->sportLabel !== null ? $this->sportLabel : SportCatalog::label($this->sport);
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getWeekday(): int
    {
        return $this->weekday;
    }

    public function getWeekdayName(): string
    {
        return self::WEEKDAYS[$this->weekday];
    }

    public function getStartMinute(): int
    {
        return $this->startMinute;
    }

    public function getEndMinute(): ?int
    {
        return $this->endMinute;
    }

    /** "19:30 – 22:00" or "ab 15:00". */
    public function getTimeLabel(): string
    {
        return $this->endMinute !== null
            ? self::clock($this->startMinute).' – '.self::clock($this->endMinute)
            : 'ab '.self::clock($this->startMinute);
    }

    public function getLocation(): ?string
    {
        return $this->location;
    }

    public function getCity(): string
    {
        return $this->city;
    }

    /** "Turnhalle Marienschule · Verl", or just the town. */
    public function getPlaceLabel(): string
    {
        return $this->location !== null && !str_contains(mb_strtolower($this->location), mb_strtolower($this->city))
            ? $this->location.' · '.$this->city
            : ($this->location ?? $this->city);
    }

    /** "6 bis 8 Jahre", "ab 16 Jahren", "bis 10 Jahre", or null when the page names no age. */
    public function getAgeLabel(): ?string
    {
        return match (true) {
            $this->ageMin !== null && $this->ageMax !== null => $this->ageMin === $this->ageMax
                ? $this->ageMin.' Jahre'
                : $this->ageMin.' bis '.$this->ageMax.' Jahre',
            $this->ageMin !== null => 'ab '.$this->ageMin.($this->ageMin === 1 ? ' Jahr' : ' Jahren'),
            $this->ageMax !== null => 'bis '.$this->ageMax.' Jahre',
            default => null,
        };
    }

    /** @return list<string> */
    public function getAudiences(): array
    {
        return $this->audiences === '' ? [] : explode(',', $this->audiences);
    }

    public function getGender(): ?string
    {
        return $this->gender;
    }

    /** "nur Mädchen", "nur Frauen", "nur Jungen", "nur Männer", "gemischt", or null when the page does not say. */
    public function getGenderLabel(): ?string
    {
        if ($this->gender === null) {
            return null;
        }
        if ($this->gender === 'gemischt') {
            return 'gemischt';
        }

        $audiences = $this->getAudiences();
        // Girls up to the teens, women once adults are among them; both words
        // only when children and adults share the group or nothing is known.
        $young = $audiences !== [] && array_diff($audiences, ['kinder', 'jugend']) === [];
        $grown = array_intersect($audiences, ['erwachsene', 'senioren']) !== [] && !\in_array('kinder', $audiences, true);

        return match (true) {
            $this->gender === 'weiblich' && $young => 'nur Mädchen',
            $this->gender === 'weiblich' && $grown => 'nur Frauen',
            $this->gender === 'weiblich' => 'nur Mädchen und Frauen',
            $young => 'nur Jungen',
            $grown => 'nur Männer',
            default => 'nur Jungen und Männer',
        };
    }

    public function isCourse(): bool
    {
        return $this->course;
    }

    public function getNote(): ?string
    {
        return $this->note;
    }

    public function getSourceUrl(): string
    {
        return $this->sourceUrl;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function isPublished(): bool
    {
        return $this->status === self::STATUS_PUBLISHED;
    }

    public function isRemovalProposed(): bool
    {
        return ($this->proposed['remove'] ?? false) === true;
    }

    /** @return array<string, mixed>|null */
    public function getProposedChange(): ?array
    {
        return \is_array($this->proposed['change'] ?? null) ? $this->proposed['change'] : null;
    }

    /** Whether an admin has something to decide here. */
    public function needsReview(): bool
    {
        return $this->status === self::STATUS_PENDING || $this->proposed !== null;
    }

    /**
     * The proposed change in words, for the review list: "Beginn: 18:00 → 18:30".
     *
     * @return list<string>
     */
    public function getProposedChangeLines(): array
    {
        $lines = [];
        foreach ($this->differences($this->getProposedChange() ?? []) as $field => [$from, $to]) {
            if ($field === 'sourceUrl') {
                continue;
            }
            $lines[] = sprintf('%s: %s → %s', self::FIELD_LABELS[$field] ?? $field, self::show($field, $from), self::show($field, $to));
        }

        return $lines;
    }

    public function getMissingRuns(): int
    {
        return $this->missingRuns;
    }

    public function getFirstSeenAt(): \DateTimeImmutable
    {
        return $this->firstSeenAt;
    }

    public function getLastConfirmedAt(): ?\DateTimeImmutable
    {
        return $this->lastConfirmedAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public static function clock(int $minute): string
    {
        return sprintf('%02d:%02d', intdiv($minute, 60), $minute % 60);
    }

    private static function show(string $field, mixed $value): string
    {
        return match (true) {
            $value === null || $value === '' || $value === [] => '–',
            $field === 'weekday' => self::WEEKDAYS[(int) $value] ?? (string) $value,
            ($field === 'start' || $field === 'end') && \is_int($value) => self::clock($value),
            $field === 'sport' => SportCatalog::label((string) $value),
            \is_bool($value) => $value ? 'ja' : 'nein',
            \is_array($value) => implode(', ', $value),
            default => (string) $value,
        };
    }

    private static function text(mixed $value, int $max): ?string
    {
        if (!\is_string($value)) {
            return null;
        }
        $value = trim($value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
