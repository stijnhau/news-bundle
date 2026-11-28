<?php

declare(strict_types=1);

namespace Stijnhau\NewsBundle;

use Psr\Container\ContainerInterface as PsrContainerInterface;
use Stijnhau\ModerationBundle\Service\AuditLog;
use Stijnhau\ModerationBundle\StijnhauModerationBundle;
use Stijnhau\NewsBundle\Controller\AdminNewsController;
use Stijnhau\NewsBundle\Controller\NewsController;
use Stijnhau\NewsBundle\Model\AbstractNewsPost;
use Stijnhau\NewsBundle\Query\NewsReader;
use Stijnhau\NewsBundle\Service\NewsAdmin;
use Stijnhau\NewsBundle\Service\RichTextSanitizer;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * Needs stijnhau/moderation-bundle registered and configured: news authors
 * are its users, only its admins may write, and changes go in its audit log.
 *
 * stijnhau_news:
 *     post_class: App\Entity\NewsPost       # extends AbstractNewsPost
 *     per_page: 10
 *     body_format: html                     # html (sanitized) or text
 *     body_max_length: 20000
 *     sanitizer: ~                          # an HtmlSanitizerInterface service id; default: safe elements
 *     locales: [fr, nl]                     # translations a post may have, besides its main text
 *     audit_log: true                       # record changes in the moderation bundle's audit log
 *     actions:                              # what the audit log calls them
 *         published: news.published
 *         updated: news.updated
 *         deleted: news.deleted
 *     ui:
 *         enabled: false                    # the Twig pages
 *         admin_role: ROLE_ADMIN
 */
final class StijnhauNewsBundle extends AbstractBundle
{
    protected string $extensionAlias = 'stijnhau_news';

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->scalarNode('post_class')->isRequired()->cannotBeEmpty()->end()
                ->integerNode('per_page')->defaultValue(10)->min(1)->end()
                ->enumNode('body_format')->values(['html', 'text'])->defaultValue('html')->end()
                ->integerNode('body_max_length')->defaultValue(20000)->min(1)->end()
                ->scalarNode('sanitizer')->defaultNull()->end()
                ->arrayNode('locales')->scalarPrototype()->end()->end()
                ->booleanNode('audit_log')->defaultTrue()->end()
                ->arrayNode('actions')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode(NewsAdmin::PUBLISHED)->defaultValue('news.published')->end()
                        ->scalarNode(NewsAdmin::UPDATED)->defaultValue('news.updated')->end()
                        ->scalarNode(NewsAdmin::DELETED)->defaultValue('news.deleted')->end()
                    ->end()
                ->end()
                ->arrayNode('ui')
                    ->canBeEnabled()
                    ->children()
                        ->scalarNode('admin_role')->defaultValue('ROLE_ADMIN')->end()
                    ->end()
                ->end()
            ->end();
    }

    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $builder->prependExtensionConfig('doctrine', ['orm' => ['mappings' => [
            'StijnhauNewsBundle' => [
                'type' => 'attribute',
                'is_bundle' => false,
                'dir' => __DIR__.'/Model',
                'prefix' => 'Stijnhau\NewsBundle\Model',
            ],
        ]]]);
    }

    /**
     * @param array<string, mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        if (!\in_array(StijnhauModerationBundle::class, $builder->getParameter('kernel.bundles'), true)) {
            throw new \LogicException('StijnhauNewsBundle needs StijnhauModerationBundle (stijnhau/moderation-bundle) registered and configured.');
        }
        if (class_exists($config['post_class']) && !is_subclass_of($config['post_class'], AbstractNewsPost::class)) {
            throw new \InvalidArgumentException(\sprintf('stijnhau_news.post_class (%s) must extend %s.', $config['post_class'], AbstractNewsPost::class));
        }

        $html = 'html' === $config['body_format'];
        $services = $container->services()->defaults()->private();

        $services->set('stijnhau_news.sanitizer', RichTextSanitizer::class)
            ->args([null !== $config['sanitizer'] ? service($config['sanitizer']) : null]);

        $services->set(NewsReader::class)
            ->args([service('doctrine.orm.entity_manager'), service('clock'), $config['post_class'], $config['per_page']]);

        $services->set(NewsAdmin::class)
            ->args([
                service('doctrine.orm.entity_manager'),
                service('clock'),
                service('stijnhau_news.sanitizer'),
                $config['audit_log'] ? service(AuditLog::class)->nullOnInvalid() : null,
                $config['post_class'],
                $html,
                $config['body_max_length'],
                array_values($config['locales']),
                $config['actions'],
                service('event_dispatcher')->nullOnInvalid(),
            ]);

        if ($config['ui']['enabled']) {
            // Not autoconfigured: that would tag them `routing.controller` and put the pages
            // on an app's `routing.controllers` import, unprefixed.
            $services->set(NewsController::class)
                ->args([service(NewsReader::class), $html])
                ->tag('controller.service_arguments')
                ->tag('container.service_subscriber')
                ->call('setContainer', [service(PsrContainerInterface::class)]);
            $services->set(AdminNewsController::class)
                ->args([service(NewsReader::class), service(NewsAdmin::class), service('translator'), service('clock'), $config['ui']['admin_role']])
                ->tag('controller.service_arguments')
                ->tag('container.service_subscriber')
                ->call('setContainer', [service(PsrContainerInterface::class)]);
        }
    }
}
