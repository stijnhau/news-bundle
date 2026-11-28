<?php

declare(strict_types=1);

namespace Stijnhau\NewsBundle\Model;

use Doctrine\ORM\Mapping as ORM;
use Stijnhau\ModerationBundle\Model\ModeratableUserInterface;

/**
 * A news post or announcement. The app maps a concrete subclass (any class
 * and table name, extra columns).
 *
 * It's live from publishedAt (which may be in the future: scheduled) until
 * expiresAt (null: for good) - so the same post works as a news item and as
 * a time-boxed banner. `translations` holds other languages' versions,
 * locale => {title, body}; a missing or empty one falls back to the main text.
 *
 * The author is the moderation bundle's user (stijnhau/moderation-bundle
 * resolves ModeratableUserInterface to the app's user class).
 */
#[ORM\MappedSuperclass]
abstract class AbstractNewsPost
{
    public const int TITLE_MAX_LENGTH = 200;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    protected ?int $id = null;

    #[ORM\Column(length: self::TITLE_MAX_LENGTH)]
    protected string $title;

    #[ORM\Column(type: 'text')]
    protected string $body;

    /** @var array<string, array{title: string, body: string}> */
    #[ORM\Column(type: 'json')]
    protected array $translations = [];

    #[ORM\ManyToOne(targetEntity: ModeratableUserInterface::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    protected ?ModeratableUserInterface $author;

    #[ORM\Column]
    protected \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    protected ?\DateTimeImmutable $updatedAt = null;

    #[ORM\Column]
    protected \DateTimeImmutable $publishedAt;

    #[ORM\Column(nullable: true)]
    protected ?\DateTimeImmutable $expiresAt = null;

    public function __construct(string $title, string $body, ?ModeratableUserInterface $author, \DateTimeImmutable $createdAt, ?\DateTimeImmutable $publishedAt = null, ?\DateTimeImmutable $expiresAt = null)
    {
        $this->title = $title;
        $this->body = $body;
        $this->author = $author;
        $this->createdAt = $createdAt;
        $this->publishedAt = $publishedAt ?? $createdAt;
        $this->expiresAt = $expiresAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getBody(): string
    {
        return $this->body;
    }

    /**
     * @return array<string, array{title: string, body: string}>
     */
    public function getTranslations(): array
    {
        return $this->translations;
    }

    /** The title in $locale, or the main title when there's no translation for it. */
    public function getLocalizedTitle(?string $locale): string
    {
        $title = null !== $locale ? ($this->translations[$locale]['title'] ?? '') : '';

        return '' !== $title ? $title : $this->title;
    }

    public function getLocalizedBody(?string $locale): string
    {
        $body = null !== $locale ? ($this->translations[$locale]['body'] ?? '') : '';

        return '' !== $body ? $body : $this->body;
    }

    public function getAuthor(): ?ModeratableUserInterface
    {
        return $this->author;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): ?\DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function getPublishedAt(): \DateTimeImmutable
    {
        return $this->publishedAt;
    }

    public function getExpiresAt(): ?\DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function isLive(\DateTimeImmutable $now): bool
    {
        return $this->publishedAt <= $now && (null === $this->expiresAt || $this->expiresAt > $now);
    }

    public function isScheduled(\DateTimeImmutable $now): bool
    {
        return $this->publishedAt > $now;
    }

    public function isExpired(\DateTimeImmutable $now): bool
    {
        return null !== $this->expiresAt && $this->expiresAt <= $now;
    }

    /**
     * @param array<string, array{title: string, body: string}> $translations
     */
    public function update(string $title, string $body, array $translations, \DateTimeImmutable $publishedAt, ?\DateTimeImmutable $expiresAt, \DateTimeImmutable $at): void
    {
        $this->title = $title;
        $this->body = $body;
        $this->translations = $translations;
        $this->publishedAt = $publishedAt;
        $this->expiresAt = $expiresAt;
        $this->updatedAt = $at;
    }

    /**
     * @param array<string, array{title: string, body: string}> $translations
     */
    public function setTranslations(array $translations): void
    {
        $this->translations = $translations;
    }
}
