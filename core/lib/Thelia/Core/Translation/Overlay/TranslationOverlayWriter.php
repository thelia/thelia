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

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Yaml\Yaml;

/**
 * Writes the shop's own translations to the overlay directory, one YAML file per domain and
 * locale, then drops the compiled catalogues of the framework translator so the next request
 * reads the new wording without a cache clear.
 *
 * Only the messages passed in change: the other entries of the file are kept. A null message
 * removes the override, and the file goes away with its last entry.
 *
 * The compiled catalogues of every locale are dropped, not only those of the written locale:
 * each one embeds its fallback locales, so an override of en_US shows wherever en_US fills in.
 * On several web servers that do not share their cache directory, the other servers keep their
 * catalogues until their cache is cleared.
 */
final readonly class TranslationOverlayWriter
{
    private const string DOMAIN_PATTERN = '/^[A-Za-z0-9_-]+(\.[A-Za-z0-9_-]+)*(\+intl-icu)?$/';

    private const string LOCALE_PATTERN = '/^[a-z]{2,3}(_[A-Z][a-z]{3})?(_[A-Z]{2}|_\d{3})?$/';

    public function __construct(
        #[Autowire('%kernel.project_dir%/'.TranslationOverlayLoader::DIRECTORY)]
        private string $directory,
        #[Autowire('%kernel.cache_dir%/translations')]
        private string $translatorCacheDirectory,
        private Filesystem $filesystem = new Filesystem(),
    ) {
    }

    /**
     * @param array<string, string|null> $messages the overridden wording by message id; null removes the override
     */
    public function write(string $domain, string $locale, array $messages): void
    {
        if (1 !== preg_match(self::DOMAIN_PATTERN, $domain)) {
            throw new \InvalidArgumentException(\sprintf('"%s" is not a translation domain.', $domain));
        }

        if (1 !== preg_match(self::LOCALE_PATTERN, $locale)) {
            throw new \InvalidArgumentException(\sprintf('"%s" is not a locale.', $locale));
        }

        $file = $this->directory.'/'.$domain.'.'.$locale.'.yaml';
        $overrides = is_file($file) ? (new YamlFileLoader())->load($file, $locale, $domain)->all($domain) : [];

        foreach ($messages as $id => $message) {
            if (null === $message) {
                unset($overrides[$id]);

                continue;
            }

            $overrides[(string) $id] = $message;
        }

        if ([] === $overrides) {
            $this->filesystem->remove($file);
        } else {
            $this->filesystem->dumpFile($file, Yaml::dump($overrides));
        }

        $this->filesystem->remove(glob($this->translatorCacheDirectory.'/catalogue.*') ?: []);
    }
}
