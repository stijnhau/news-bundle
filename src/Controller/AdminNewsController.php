<?php

declare(strict_types=1);

namespace Stijnhau\NewsBundle\Controller;

use Psr\Clock\ClockInterface;
use Stijnhau\ModerationBundle\Model\ModeratableUserInterface;
use Stijnhau\NewsBundle\Exception\NewsException;
use Stijnhau\NewsBundle\Form\NewsPostType;
use Stijnhau\NewsBundle\Model\AbstractNewsPost;
use Stijnhau\NewsBundle\Query\NewsReader;
use Stijnhau\NewsBundle\Service\NewsAdmin;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The ready-made news admin (stijnhau_news.ui): every post (scheduled and
 * expired too), writing, editing and deleting. Import with
 *
 *     stijnhau_news_admin:
 *         resource: '@StijnhauNewsBundle/config/routes_admin.php'
 *         prefix: /admin/news
 *         trailing_slash_on_root: false
 *
 * Every page requires stijnhau_news.ui.admin_role; NewsAdmin then checks
 * the user is an admin in the moderation bundle's sense too.
 */
final class AdminNewsController extends AbstractController
{
    public function __construct(
        private readonly NewsReader $reader,
        private readonly NewsAdmin $news,
        private readonly TranslatorInterface $translator,
        private readonly ClockInterface $clock,
        private readonly string $adminRole,
    ) {
    }

    #[Route('', name: 'stijnhau_news_admin', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $this->denyAccessUnlessGranted($this->adminRole);

        return $this->render('@StijnhauNews/admin/index.html.twig', [
            'posts' => $this->reader->all($request->query->getInt('page', 1)),
            'now' => $this->clock->now(),
        ]);
    }

    #[Route('/new', name: 'stijnhau_news_admin_new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        $admin = $this->admin();
        $form = $this->createForm(NewsPostType::class, null, ['locales' => $this->news->getLocales()])->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $this->news->publish($admin, ...$this->input($form));
                $this->flash('flash.published');

                return $this->redirectToRoute('stijnhau_news_admin', [], 303);
            } catch (NewsException $e) {
                $form->addError(new FormError($e->trans($this->translator)));
            }
        }

        return $this->render('@StijnhauNews/admin/form.html.twig', ['form' => $form, 'post' => null], new Response(status: $form->isSubmitted() ? 422 : 200));
    }

    #[Route('/{id<\d+>}/edit', name: 'stijnhau_news_admin_edit', methods: ['GET', 'POST'])]
    public function edit(int $id, Request $request): Response
    {
        $admin = $this->admin();
        $post = $this->reader->find($id) ?? throw $this->createNotFoundException();
        $form = $this->createForm(NewsPostType::class, self::data($post), ['locales' => $this->news->getLocales()])->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $this->news->update($admin, $post, ...$this->input($form));
                $this->flash('flash.updated');

                return $this->redirectToRoute('stijnhau_news_admin', [], 303);
            } catch (NewsException $e) {
                $form->addError(new FormError($e->trans($this->translator)));
            }
        }

        return $this->render('@StijnhauNews/admin/form.html.twig', ['form' => $form, 'post' => $post], new Response(status: $form->isSubmitted() ? 422 : 200));
    }

    #[Route('/{id<\d+>}/delete', name: 'stijnhau_news_admin_delete', methods: ['POST'])]
    public function delete(int $id, Request $request): Response
    {
        $admin = $this->admin();
        $post = $this->reader->find($id) ?? throw $this->createNotFoundException();
        if (!$this->isCsrfTokenValid('news-'.$id, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        try {
            $this->news->delete($admin, $post);
            $this->flash('flash.deleted');
        } catch (NewsException $e) {
            $this->addFlash('error', $e->trans($this->translator));
        }

        return $this->redirectToRoute('stijnhau_news_admin', [], 303);
    }

    private function admin(): ModeratableUserInterface
    {
        $this->denyAccessUnlessGranted($this->adminRole);
        $user = $this->getUser();
        if (!$user instanceof ModeratableUserInterface) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }

    /**
     * @return array{string, string, array<string, array{title: ?string, body: ?string}>, ?\DateTimeImmutable, ?\DateTimeImmutable}
     */
    private function input(FormInterface $form): array
    {
        $data = $form->getData();

        return [
            (string) ($data['title'] ?? ''),
            (string) ($data['body'] ?? ''),
            $data['translations'] ?? [],
            $data['publishAt'] ?? null,
            $data['expiresAt'] ?? null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function data(AbstractNewsPost $post): array
    {
        return [
            'title' => $post->getTitle(),
            'body' => $post->getBody(),
            'publishAt' => $post->getPublishedAt(),
            'expiresAt' => $post->getExpiresAt(),
            'translations' => $post->getTranslations(),
        ];
    }

    private function flash(string $key): void
    {
        $this->addFlash('success', $this->translator->trans($key, [], NewsException::DOMAIN));
    }
}
