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

namespace Thelia\Tests\Integration\Api;

use Thelia\Api\Service\DataAccess\DataAccessService;
use Thelia\Test\IntegrationTestCase;

/**
 * The rule of the public API stops at the public API: a template that reads an image in-process,
 * for the line of an order or of a cart, gets it whatever its visibility.
 */
final class HiddenFileInProcessReadTest extends IntegrationTestCase
{
    public function testATemplateStillReadsAHiddenImage(): void
    {
        $factory = $this->createFixtureFactory();
        $product = $factory->product($factory->category(), $factory->taxRule(), $factory->currency());
        $imageId = (int) $factory->productImage($product, ['visible' => 0])->getId();
        $dataAccess = $this->getService(DataAccessService::class);

        self::assertSame($imageId, ((array) $dataAccess->resources('/api/front/product_images/'.$imageId))['id']);
        self::assertSame([$imageId], array_column((array) $dataAccess->resources('/api/front/product_images', ['product.id' => (int) $product->getId()]), 'id'));
        self::assertSame([], $dataAccess->resources('/api/front/product_images', ['product.id' => (int) $product->getId(), 'visible' => true]));
    }
}
