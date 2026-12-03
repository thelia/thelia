<?php

declare(strict_types=1);

/*
 * This file is part of the Thelia package.
 * http://www.thelia.net
 *
 * (c) OpenStudio <info@thelia.net>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Thelia\Core\DependencyInjection\Compiler;

use Symfony\Component\Config\Resource\FileExistenceResource;
use Symfony\Component\Config\Resource\GlobResource;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Thelia\Core\Translation\Overlay\TranslationOverlayLoader;

/**
 * Gives the shop's own translations, written by the back office to a non-versioned directory
 * under `local/`, the last word over every catalogue of the framework translator: themes,
 * bundles, the email and PDF template packages.
 *
 * The framework loads its configured catalogues first, then the resources added by method
 * call in the order they were added. This pass runs after the others of its type, so the
 * overlay comes last and a key it defines replaces the one read before.
 *
 * It registers the overlay for each locale the translator has a catalogue for, plus the
 * enabled locales and the locales the overlay already has. A locale outside that set is read
 * once the container is rebuilt.
 */
final class RegisterTranslationOverlayPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition('translator.default')) {
            return;
        }

        $translator = $container->getDefinition('translator.default');
        $directory = $container->getParameter('kernel.project_dir').'/'.TranslationOverlayLoader::DIRECTORY;

        $locales = [
            ...$this->catalogueLocales($translator->getArguments()),
            ...$this->parameterLocales($container),
            ...$this->overlayLocales($directory),
        ];
        $locales = array_values(array_unique($locales));
        sort($locales);

        foreach ($locales as $locale) {
            $translator->addMethodCall('addResource', [TranslationOverlayLoader::FORMAT, $directory, $locale, 'messages']);
        }

        // A file for a locale the container does not know yet makes a debug container stale.
        $container->addResource(
            is_dir($directory)
                ? new GlobResource($directory, '/*.yaml', false)
                : new FileExistenceResource($directory),
        );
    }

    /**
     * @param array<int|string, mixed> $arguments
     *
     * @return list<string>
     */
    private function catalogueLocales(array $arguments): array
    {
        $options = $arguments[4] ?? null;

        if (!\is_array($options) || !\is_array($options['resource_files'] ?? null)) {
            return [];
        }

        return array_map(strval(...), array_keys($options['resource_files']));
    }

    /**
     * @return list<string>
     */
    private function parameterLocales(ContainerBuilder $container): array
    {
        $locales = [];

        if ($container->hasParameter('kernel.default_locale')) {
            $locales[] = (string) $container->getParameter('kernel.default_locale');
        }

        if ($container->hasParameter('kernel.enabled_locales')) {
            foreach ((array) $container->getParameter('kernel.enabled_locales') as $locale) {
                $locales[] = (string) $locale;
            }
        }

        return $locales;
    }

    /**
     * @return list<string>
     */
    private function overlayLocales(string $directory): array
    {
        $locales = [];

        foreach (glob($directory.'/*.yaml') ?: [] as $file) {
            // File name is "<domain>.<locale>.yaml": the locale is the last part before the extension.
            $parts = explode('.', basename($file, '.yaml'));

            if (\count($parts) >= 2) {
                $locales[] = array_pop($parts);
            }
        }

        return $locales;
    }
}
