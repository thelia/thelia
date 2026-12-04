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

namespace Thelia\Tests\Unit\Core\Translation\Layer;

use PHPUnit\Framework\TestCase;
use Thelia\Core\Translation\Layer\CatalogueLayer;
use Thelia\Core\Translation\Layer\TranslationEntry;
use Thelia\Core\Translation\Layer\TranslationSurface;

final class TranslationSurfaceTest extends TestCase
{
    public function testTheSourcesTranslateIntoTheCatalogueDomainByDefault(): void
    {
        $surface = new TranslationSurface('email', ['/templates/email/default'], [new CatalogueLayer('theme', '/templates/email/default/translations')]);

        self::assertSame(['email'], $surface->sourceDomains);
    }

    public function testASurfaceReadsAtLeastOneLayer(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new TranslationSurface('email', [], []);
    }

    public function testTwoLayersCannotShareAName(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new TranslationSurface('messages', [], [new CatalogueLayer('theme', '/a'), new CatalogueLayer('theme', '/b')]);
    }

    public function testNoLayerTakesTheNameOfTheOverlay(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new CatalogueLayer(TranslationEntry::OVERLAY_LAYER, '/a');
    }

    public function testTheShopShowsTheLastLayerThatDefinesTheMessage(): void
    {
        $entry = new TranslationEntry('Search', 'Search', ['package' => 'Rechercher', 'child' => null, 'overlay' => null], true);

        self::assertSame('Rechercher', $entry->message());
        self::assertFalse($entry->isMissing());
        self::assertFalse($entry->isOverridden());
    }
}
