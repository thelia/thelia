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

namespace Thelia\Core\Translation\Overlay;

use Symfony\Component\Config\Resource\DirectoryResource;
use Symfony\Component\Config\Resource\FileExistenceResource;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\Translation\Loader\LoaderInterface;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\MessageCatalogue;

/**
 * Loads the shop's own translations: every `<domain>.<locale>.yaml` file of the overlay
 * directory, a non-versioned directory under `local/` that the back office writes to.
 *
 * The overlay is registered once per locale, with the directory as resource, and the catalogue
 * it returns holds every domain the directory has for that locale. A domain file written later
 * is therefore read without rebuilding the container. The directory is tracked as a resource of
 * the catalogue, so a debug kernel reloads the catalogue when a file of that locale changes.
 */
#[AutoconfigureTag('translation.loader', ['alias' => self::FORMAT])]
final readonly class TranslationOverlayLoader implements LoaderInterface
{
    public const string FORMAT = 'thelia_overlay';

    /** The overlay directory, relative to the project directory. */
    public const string DIRECTORY = 'local/I18n/symfony';

    public function load(mixed $resource, string $locale, string $domain = 'messages'): MessageCatalogue
    {
        $catalogue = new MessageCatalogue($locale);

        if (!\is_string($resource) || !is_dir($resource)) {
            $catalogue->addResource(new FileExistenceResource((string) $resource));

            return $catalogue;
        }

        $suffix = '.'.$locale.'.yaml';
        $catalogue->addResource(new DirectoryResource($resource, '/'.preg_quote($suffix, '/').'$/'));
        $yamlLoader = new YamlFileLoader();

        foreach (glob($resource.'/*'.$suffix) ?: [] as $file) {
            $fileDomain = substr(basename($file), 0, -\strlen($suffix));

            if ('' === $fileDomain) {
                continue;
            }

            $catalogue->addCatalogue($yamlLoader->load($file, $locale, $fileDomain));
        }

        return $catalogue;
    }
}
