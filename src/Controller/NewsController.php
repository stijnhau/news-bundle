<?php

declare(strict_types=1);

namespace Stijnhau\NewsBundle\Controller;

use Stijnhau\NewsBundle\Query\NewsReader;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The ready-made news pages (stijnhau_news.ui): live posts, newest first,
 * and one post. Import with
 *
 *     stijnhau_news:
 *         resource: '@StijnhauNewsBundle/config/routes.php'
 *         prefix: /news
 *         trailing_slash_on_root: false
 *
 * Open to everyone; restrict the path in security.yaml if needed. Override
 * any template under templates/bundles/StijnhauNewsBundle/.
 */
final class NewsController extends AbstractController
{
    public function __construct(
        private readonly NewsReader $reader,
        private readonly bool $html,
    ) {
    }

    #[Route('', name: 'stijnhau_news_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        return $this->render('@StijnhauNews/news/index.html.twig', [
            'posts' => $this->reader->live($request->query->getInt('page', 1)),
            'html' => $this->html,
        ]);
    }

    #[Route('/{id<\d+>}', name: 'stijnhau_news_show', methods: ['GET'])]
    public function show(int $id): Response
    {
        return $this->render('@StijnhauNews/news/show.html.twig', [
            'post' => $this->reader->findLive($id) ?? throw $this->createNotFoundException(),
            'html' => $this->html,
        ]);
    }
}
