<?php

declare(strict_types=1);

namespace Stijnhau\NewsBundle\Tests;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Stijnhau\NewsBundle\Exception\NewsException;
use Stijnhau\NewsBundle\Model\AbstractNewsPost;
use Stijnhau\NewsBundle\Query\NewsReader;
use Stijnhau\NewsBundle\Service\NewsAdmin;
use Stijnhau\NewsBundle\Tests\App\Entity\AuditLogEntry;
use Stijnhau\NewsBundle\Tests\App\Entity\User;
use Stijnhau\NewsBundle\Tests\App\TestKernel;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;

final class NewsTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected static function getKernelClass(): string
    {
        return TestKernel::class;
    }

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = self::getContainer()->get('doctrine.orm.entity_manager');
        (new SchemaTool($this->em))->createSchema($this->em->getMetadataFactory()->getAllMetadata());
    }

    public function testOnlyAdminsPublishAndEveryChangeIsAudited(): void
    {
        [$admin, $player] = $this->users();

        try {
            $this->news()->publish($player, 'Hi', 'Body');
            self::fail('Players may not write news.');
        } catch (NewsException $e) {
            self::assertSame('error.not_admin', $e->getKey());
        }

        $post = $this->news()->publish($admin, '  Season 2  ', '<p>Starts <b>now</b><script>x()</script></p>', ['nl' => ['title' => 'Seizoen 2', 'body' => '<p>Begint nu</p>']]);
        self::assertSame('Season 2', $post->getTitle());
        self::assertSame('<p>Starts <b>now</b></p>', $post->getBody());
        self::assertSame('Seizoen 2', $post->getLocalizedTitle('nl'));
        self::assertSame('Season 2', $post->getLocalizedTitle('fr'), 'No translation: the main text.');

        $this->news()->update($admin, $post, 'Season 2!', '<p>Started</p>');
        $this->news()->delete($admin, $post);

        $log = $this->em->getRepository(AuditLogEntry::class)->findBy([], ['id' => 'ASC']);
        self::assertSame(['news.published', 'news.updated', 'news.deleted'], array_map(static fn (AuditLogEntry $e) => $e->getAction(), $log));
        self::assertSame('Season 2 (#1)', $log[0]->getSubject());
        self::assertSame($admin, $log[0]->getActor());
    }

    public function testTheRulesRefuseBadPosts(): void
    {
        [$admin] = $this->users();
        foreach ([
            'error.title_required' => fn () => $this->news()->publish($admin, ' ', 'Body'),
            'error.body_required' => fn () => $this->news()->publish($admin, 'T', '<p> </p>'),
            'error.expires_before_publish' => fn () => $this->news()->publish($admin, 'T', 'B', [], new \DateTimeImmutable('2026-01-02'), new \DateTimeImmutable('2026-01-01')),
            'error.translation_incomplete' => fn () => $this->news()->publish($admin, 'T', 'B', ['nl' => ['title' => 'Alleen titel']]),
            'error.unknown_locale' => fn () => $this->news()->publish($admin, 'T', 'B', ['de' => ['title' => 'T', 'body' => 'B']]),
        ] as $key => $attempt) {
            try {
                $attempt();
                self::fail('Expected '.$key);
            } catch (NewsException $e) {
                self::assertSame($key, $e->getKey());
            }
        }
    }

    public function testOnlyLivePostsAreShownNewestFirst(): void
    {
        [$admin] = $this->users();
        $this->news()->publish($admin, 'Old', 'b', [], new \DateTimeImmutable('2025-12-01'));
        $this->news()->publish($admin, 'Banner', 'b', [], new \DateTimeImmutable('2025-12-31'), new \DateTimeImmutable('2026-01-02'));
        $this->news()->publish($admin, 'Expired', 'b', [], new \DateTimeImmutable('2025-11-01'), new \DateTimeImmutable('2025-11-02'));
        $this->news()->publish($admin, 'Scheduled', 'b', [], new \DateTimeImmutable('2026-02-01'));

        $titles = static fn (array $posts) => array_map(static fn (AbstractNewsPost $p) => $p->getTitle(), $posts);
        self::assertSame(['Banner', 'Old'], $titles($this->reader()->allLive()));
        self::assertSame(4, $this->reader()->all()->totalItems);

        $clock = self::getContainer()->get('clock');
        \assert($clock instanceof MockClock);
        $clock->modify('2026-02-02');
        self::assertSame(['Scheduled', 'Old'], $titles($this->reader()->allLive()));
    }

    public function testThePagesPublishAndShowNews(): void
    {
        [$admin, $player] = $this->users();

        $this->client->loginUser($player);
        $this->client->request('GET', '/admin/news');
        self::assertResponseStatusCodeSame(403);

        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/admin/news/new');
        $this->client->submit($crawler->selectButton('Publish')->form([
            'news_post[title]' => 'Welcome',
            'news_post[body]' => '<p>Hello <em>everyone</em></p>',
            'news_post[translations][nl][title]' => 'Welkom',
            'news_post[translations][nl][body]' => '<p>Hallo allemaal</p>',
        ]));
        self::assertResponseRedirects('/admin/news', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-success', 'Post published.');
        self::assertSelectorTextContains('.news-admin-posts', 'Welcome');

        $this->client->request('GET', '/news');
        self::assertSelectorTextContains('.news-post h2', 'Welcome');
        self::assertStringContainsString('<em>everyone</em>', $this->client->getResponse()->getContent());

        $paths = array_map(static fn ($r) => $r->getPath(), iterator_to_array(self::getContainer()->get('router')->getRouteCollection()));
        self::assertNotContains('/{id}', $paths, 'Only routed where the app imports them.');
    }

    /**
     * @return list<User>
     */
    private function users(): array
    {
        $users = [new User('admin', true), new User('player')];
        array_walk($users, $this->em->persist(...));
        $this->em->flush();

        return $users;
    }

    private function news(): NewsAdmin
    {
        return self::getContainer()->get('test.'.NewsAdmin::class);
    }

    private function reader(): NewsReader
    {
        return self::getContainer()->get('test.'.NewsReader::class);
    }
}
