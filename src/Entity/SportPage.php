<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * A page a provider's training times are read from. Only its address and a
 * checksum of what was last read are kept, never the text itself: the page
 * names coaches and their phone numbers, and that stays where it is.
 */
#[ORM\Entity]
#[ORM\Table(name: 'sport_page')]
class SportPage
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: SportProvider::class, inversedBy: 'pages')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private SportProvider $provider;

    #[ORM\Column(length: 500)]
    private string $url;

    /**
     * Regular expression for links on the page that are read as well: a plan
     * whose file name changes with every edition, a list over several pages.
     */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $followPattern = null;

    /** "first": the first match replaces the page; "all": the page plus every match. */
    #[ORM\Column(length: 8, nullable: true)]
    private ?string $followMode = null;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $contentHash = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastCheckedAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastChangedAt = null;

    public function __construct(SportProvider $provider, string $url)
    {
        $this->provider = $provider;
        $this->url = $url;
        $provider->addPage($this);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getProvider(): SportProvider
    {
        return $this->provider;
    }

    public function getUrl(): string
    {
        return $this->url;
    }

    public function getFollowPattern(): ?string
    {
        return $this->followPattern;
    }

    public function getFollowMode(): ?string
    {
        return $this->followMode;
    }

    public function setFollow(?string $pattern, ?string $mode): static
    {
        $this->followPattern = $pattern;
        $this->followMode = $pattern !== null ? $mode : null;

        return $this;
    }

    public function getContentHash(): ?string
    {
        return $this->contentHash;
    }

    public function getLastCheckedAt(): ?\DateTimeImmutable
    {
        return $this->lastCheckedAt;
    }

    public function getLastChangedAt(): ?\DateTimeImmutable
    {
        return $this->lastChangedAt;
    }

    public function markChecked(\DateTimeImmutable $at): static
    {
        $this->lastCheckedAt = $at;

        return $this;
    }

    /** Remember what was read; called only once the new content has been taken in. */
    public function markRead(string $hash, \DateTimeImmutable $at): static
    {
        if ($this->contentHash !== $hash) {
            $this->contentHash = $hash;
            $this->lastChangedAt = $at;
        }
        $this->lastCheckedAt = $at;

        return $this;
    }
}
