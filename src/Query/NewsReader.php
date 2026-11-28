<?php

declare(strict_types=1);

namespace Stijnhau\NewsBundle\Query;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Psr\Clock\ClockInterface;
use Stijnhau\NewsBundle\Model\AbstractNewsPost;

/**
 * The reads: what players see (live posts, newest first - a page at a time,
 * or all of them for a banner), and everything for the admin, scheduled and
 * expired posts included.
 */
final class NewsReader
{
    /**
     * @param class-string<AbstractNewsPost> $postClass
     */
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
        private readonly string $postClass,
        private readonly int $perPage,
    ) {
    }

    /** Live posts (published, not expired), newest first; author eager-loaded. */
    public function liveQuery(?\DateTimeImmutable $now = null): QueryBuilder
    {
        return $this->allQuery()
            ->andWhere('n.publishedAt <= :now')
            ->andWhere('n.expiresAt IS NULL OR n.expiresAt > :now')
            ->setParameter('now', $now ?? $this->clock->now());
    }

    /** Every post, scheduled and expired ones too, newest first. */
    public function allQuery(): QueryBuilder
    {
        return $this->entityManager->createQueryBuilder()
            ->select('n', 'author')
            ->from($this->postClass, 'n')
            ->leftJoin('n.author', 'author')
            ->orderBy('n.publishedAt', 'DESC')
            ->addOrderBy('n.id', 'DESC');
    }

    /**
     * @return Page<AbstractNewsPost>
     */
    public function live(int $page = 1): Page
    {
        return $this->page($this->liveQuery(), $page);
    }

    /**
     * Every live post - for a banner of current announcements.
     *
     * @return list<AbstractNewsPost>
     */
    public function allLive(?\DateTimeImmutable $now = null): array
    {
        return $this->liveQuery($now)->getQuery()->getResult();
    }

    /**
     * @return Page<AbstractNewsPost>
     */
    public function all(int $page = 1): Page
    {
        return $this->page($this->allQuery(), $page);
    }

    /**
     * @return Page<AbstractNewsPost>
     */
    public function page(QueryBuilder $queryBuilder, int $requestedPage, ?int $perPage = null): Page
    {
        $perPage ??= $this->perPage;
        $total = \count(new Paginator(clone $queryBuilder, fetchJoinCollection: false));
        $page = Page::clamp($requestedPage, $total, $perPage);
        $queryBuilder->setFirstResult(($page - 1) * $perPage)->setMaxResults($perPage);

        return new Page(iterator_to_array(new Paginator($queryBuilder, fetchJoinCollection: false), false), $page, Page::lastPage($total, $perPage), $total);
    }

    public function find(int $id): ?AbstractNewsPost
    {
        return $this->entityManager->find($this->postClass, $id);
    }

    /** A post players may read now: null for a scheduled or expired one. */
    public function findLive(int $id): ?AbstractNewsPost
    {
        $post = $this->find($id);

        return null !== $post && $post->isLive($this->clock->now()) ? $post : null;
    }
}
