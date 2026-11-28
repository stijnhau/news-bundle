<?php

declare(strict_types=1);

namespace Stijnhau\NewsBundle\Service;

use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Stijnhau\ModerationBundle\Model\ModeratableUserInterface;
use Stijnhau\ModerationBundle\Service\AuditLog;
use Stijnhau\NewsBundle\Event\NewsChangedEvent;
use Stijnhau\NewsBundle\Exception\NewsException;
use Stijnhau\NewsBundle\Model\AbstractNewsPost;

/**
 * Writing news - publishing, editing, deleting. Only admins
 * (stijnhau/moderation-bundle's ModeratableUserInterface::isAdmin()) may,
 * and every change goes in the moderation bundle's audit log when one is
 * configured. Refusals are NewsExceptions.
 *
 * Bodies are HTML from an editor (sanitized here) or plain text, per
 * `body_format`. Translations are locale => {title, body}; an empty one is
 * dropped, a half-filled one refused.
 */
final class NewsAdmin
{
    public const string PUBLISHED = 'published';
    public const string UPDATED = 'updated';
    public const string DELETED = 'deleted';

    /**
     * @param class-string<AbstractNewsPost> $postClass
     * @param list<string>                   $locales     the translations a post may have
     * @param array<string, string>          $actionNames NewsAdmin::* => what the audit log calls it
     */
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
        private readonly RichTextSanitizer $sanitizer,
        private readonly ?AuditLog $auditLog,
        private readonly string $postClass,
        private readonly bool $html,
        private readonly int $bodyMaxLength,
        private readonly array $locales,
        private readonly array $actionNames,
        private readonly ?EventDispatcherInterface $eventDispatcher = null,
    ) {
    }

    /**
     * Null $publishAt: now. Null $expiresAt: for good.
     *
     * @param array<string, array{title?: ?string, body?: ?string}> $translations
     *
     * @throws NewsException
     */
    public function publish(ModeratableUserInterface $admin, string $title, string $body, array $translations = [], ?\DateTimeImmutable $publishAt = null, ?\DateTimeImmutable $expiresAt = null): AbstractNewsPost
    {
        $this->assertAdmin($admin);
        $now = $this->clock->now();
        [$title, $body, $translations] = $this->content($title, $body, $translations);
        $publishAt ??= $now;
        $this->assertWindow($publishAt, $expiresAt);

        $post = new ($this->postClass)($title, $body, $admin, $now, $publishAt, $expiresAt);
        $post->setTranslations($translations);
        $this->entityManager->persist($post);
        // First, so the audit log entry can name the post by its id.
        $this->entityManager->flush();
        $this->save(self::PUBLISHED, $post, $admin);

        return $post;
    }

    /**
     * @param array<string, array{title?: ?string, body?: ?string}> $translations
     *
     * @throws NewsException
     */
    public function update(ModeratableUserInterface $admin, AbstractNewsPost $post, string $title, string $body, array $translations = [], ?\DateTimeImmutable $publishAt = null, ?\DateTimeImmutable $expiresAt = null): void
    {
        $this->assertAdmin($admin);
        [$title, $body, $translations] = $this->content($title, $body, $translations);
        $publishAt ??= $post->getPublishedAt();
        $this->assertWindow($publishAt, $expiresAt);

        $post->update($title, $body, $translations, $publishAt, $expiresAt, $this->clock->now());
        $this->save(self::UPDATED, $post, $admin);
    }

    /** @throws NewsException */
    public function delete(ModeratableUserInterface $admin, AbstractNewsPost $post): void
    {
        $this->assertAdmin($admin);
        $this->save(self::DELETED, $post, $admin);
        $this->entityManager->remove($post);
        $this->entityManager->flush();
    }

    /**
     * @return list<string>
     */
    public function getLocales(): array
    {
        return $this->locales;
    }

    private function assertAdmin(ModeratableUserInterface $admin): void
    {
        if (!$admin->isAdmin()) {
            throw new NewsException('error.not_admin');
        }
    }

    /**
     * @param array<string, array{title?: ?string, body?: ?string}> $translations
     *
     * @return array{string, string, array<string, array{title: string, body: string}>}
     */
    private function content(string $title, string $body, array $translations): array
    {
        $title = $this->title($title, true);
        $body = $this->body($body, true);

        $clean = [];
        foreach ($translations as $locale => $translation) {
            if (!\in_array($locale, $this->locales, true)) {
                throw new NewsException('error.unknown_locale', ['%locale%' => (string) $locale]);
            }
            $t = $this->title((string) ($translation['title'] ?? ''), false);
            $b = $this->body((string) ($translation['body'] ?? ''), false);
            if ('' === $t && '' === $b) {
                continue;
            }
            if ('' === $t || '' === $b) {
                throw new NewsException('error.translation_incomplete', ['%locale%' => (string) $locale]);
            }
            $clean[$locale] = ['title' => $t, 'body' => $b];
        }

        return [$title, $body, $clean];
    }

    private function title(string $title, bool $required): string
    {
        $title = trim($title);
        if ($required && '' === $title) {
            throw new NewsException('error.title_required');
        }
        if (mb_strlen($title) > AbstractNewsPost::TITLE_MAX_LENGTH) {
            throw new NewsException('error.title_too_long');
        }

        return $title;
    }

    private function body(string $body, bool $required): string
    {
        $body = trim($body);
        if ($this->html && '' !== $body) {
            $body = $this->sanitizer->sanitize($body);
            if (RichTextSanitizer::isBlank($body)) {
                $body = '';
            }
        }
        if ($required && '' === $body) {
            throw new NewsException('error.body_required');
        }
        if (mb_strlen($body) > $this->bodyMaxLength) {
            throw new NewsException('error.body_too_long');
        }

        return $body;
    }

    private function assertWindow(\DateTimeImmutable $publishAt, ?\DateTimeImmutable $expiresAt): void
    {
        if (null !== $expiresAt && $expiresAt <= $publishAt) {
            throw new NewsException('error.expires_before_publish');
        }
    }

    private function save(string $action, AbstractNewsPost $post, ModeratableUserInterface $admin): void
    {
        $name = $this->actionNames[$action] ?? null;
        if (null !== $this->auditLog && null !== $name) {
            $this->auditLog->record($name, $admin, \sprintf('%s%s', $post->getTitle(), null !== $post->getId() ? ' (#'.$post->getId().')' : ''), array_filter([
                'post' => $post->getId(),
                'publishedAt' => $post->getPublishedAt()->format(\DATE_ATOM),
                'expiresAt' => $post->getExpiresAt()?->format(\DATE_ATOM),
            ], static fn ($v) => null !== $v), flush: false);
        }
        $this->eventDispatcher?->dispatch(new NewsChangedEvent($action, $post, $admin));
        $this->entityManager->flush();
    }
}
