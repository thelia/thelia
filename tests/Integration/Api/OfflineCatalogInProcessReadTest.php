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

use Thelia\Api\Service\API\ResourceCache;
use Thelia\Api\Service\DataAccess\DataAccessService;
use Thelia\Model\Product;
use Thelia\Model\ProductImage;
use Thelia\Test\IntegrationTestCase;

/**
 * The pages of a customer (order history, cart, returns, subscriptions) find the product, the
 * sale element and the image of a line through resources(), offline since or not: the rule of
 * the public API (OfflineCatalogApiTest) does not reach the reads a template makes.
 */
final class OfflineCatalogInProcessReadTest extends IntegrationTestCase
{
    private Product $product;

    private ProductImage $image;

    protected function setUp(): void
    {
        // Read when the cache service is built, which is after the kernel booted.
        putenv('THELIA_DATA_ACCESS_CACHE=1');
        $_ENV['THELIA_DATA_ACCESS_CACHE'] = $_SERVER['THELIA_DATA_ACCESS_CACHE'] = '1';

        parent::setUp();

        $factory = $this->createFixtureFactory();
        $this->product = $factory->product($factory->category(), $factory->taxRule(), $factory->currency(), ['visible' => 0]);
        $this->image = $factory->productImage($this->product);
        $this->getService(ResourceCache::class)->clear();
    }

    protected function tearDown(): void
    {
        $this->getService(ResourceCache::class)->clear();
        putenv('THELIA_DATA_ACCESS_CACHE');
        unset($_ENV['THELIA_DATA_ACCESS_CACHE'], $_SERVER['THELIA_DATA_ACCESS_CACHE']);

        parent::tearDown();
    }

    public function testThePageOfACustomerStillFindsWhatTheyBought(): void
    {
        $saleElementsId = $this->product->getDefaultSaleElements()->getId();
        $id = (int) $this->product->getId();

        self::assertSame($id, $this->read('/api/front/products/'.$id)['id']);
        self::assertSame([$id], array_column($this->read('/api/front/products', ['ref' => [$this->product->getRef()]]), 'id'));
        self::assertSame($id, $this->read('/api/front/product_sale_elements/'.$saleElementsId)['product']['id']);
        self::assertSame([(int) $this->image->getId()], array_column($this->read('/api/front/product_images', ['product.id' => $id, 'visible' => true]), 'id'));
    }

    public function testATemplateStillReadsAHiddenImage(): void
    {
        $this->image->setVisible(0)->save($this->getPropelConnection());

        self::assertSame((int) $this->image->getId(), $this->read('/api/front/product_images/'.$this->image->getId())['id']);
        self::assertSame([(int) $this->image->getId()], array_column($this->read('/api/front/product_images', ['product.id' => (int) $this->product->getId()]), 'id'));
    }

    public function testATemplateThatAsksForTheOnlineProductsGetsThemAlone(): void
    {
        self::assertSame([], $this->read('/api/front/products', ['ref' => [$this->product->getRef()], 'visible' => true]));
    }

    /**
     * @param array<string, mixed> $parameters
     *
     * @return array<mixed>
     */
    private function read(string $path, array $parameters = []): array
    {
        return (array) $this->getService(DataAccessService::class)->resources($path, $parameters);
    }
}
