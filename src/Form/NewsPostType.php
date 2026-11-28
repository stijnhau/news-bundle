<?php

declare(strict_types=1);

namespace Stijnhau\NewsBundle\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\DateTimeType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * A news post: the main title/body, when it goes live and ends, and a
 * title/body per extra locale. The rules are NewsAdmin's, not the form's.
 */
final class NewsPostType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('title', TextType::class, ['label' => 'form.title', 'attr' => ['maxlength' => 200]])
            ->add('body', TextareaType::class, ['label' => 'form.body', 'attr' => ['rows' => 10, 'data-news-editor' => '']])
            ->add('publishAt', DateTimeType::class, ['label' => 'form.publish_at', 'help' => 'form.publish_at_help', 'widget' => 'single_text', 'input' => 'datetime_immutable', 'with_seconds' => false])
            ->add('expiresAt', DateTimeType::class, ['label' => 'form.expires_at', 'help' => 'form.expires_at_help', 'widget' => 'single_text', 'input' => 'datetime_immutable', 'with_seconds' => false]);

        if ([] !== $options['locales']) {
            $translations = $builder->create('translations', FormType::class, ['label' => 'form.translations', 'help' => 'form.translations_help']);
            foreach ($options['locales'] as $locale) {
                $translations->add($locale, FormType::class, ['label' => strtoupper($locale)])
                    ->get($locale)
                    ->add('title', TextType::class, ['label' => 'form.title', 'attr' => ['maxlength' => 200, 'lang' => $locale]])
                    ->add('body', TextareaType::class, ['label' => 'form.body', 'attr' => ['rows' => 6, 'lang' => $locale, 'data-news-editor' => '']]);
            }
            $builder->add($translations);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'locales' => [],
            'translation_domain' => 'stijnhau_news',
            'required' => false,
        ]);
        $resolver->setAllowedTypes('locales', 'array');
    }
}
