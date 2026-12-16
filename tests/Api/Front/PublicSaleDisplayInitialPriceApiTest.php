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

namespace Thelia\Tests\Api\Front;

use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Api\Service\DataAccess\ProductSaleElementsAccessService;
use Thelia\Core\Event\Sale\SaleCreateEvent;
use Thelia\Core\Event\Sale\SaleUpdateEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Model\Product;
use Thelia\Model\Sale;
use Thelia\Test\ApiTestCase;

/**
 * A public operation prices the sale elements it covers through their own promo price, and its
 * "Display initial product prices" option decides whether the catalog price is struck through,
 * the way the product loop reads it. The front API has to serve that choice.
 */
final class PublicSaleDisplayInitialPriceApiTest extends ApiTestCase
{
    public function testTheFrontApiServesAnOperationThatHidesTheInitialPrice(): void
    {
        $product = $this->productInPublicSale(false);

        $saleElement = $this->readProduct($product)['productSaleElements'][0];

        self::assertTrue($saleElement['promo']);
        self::assertFalse($saleElement['displayInitialPrice']);
    }

    public function testTheFrontApiServesAnOperationThatShowsTheInitialPrice(): void
    {
        $product = $this->productInPublicSale(true);

        $saleElement = $this->readProduct($product)['productSaleElements'][0];

        self::assertTrue($saleElement['promo']);
        self::assertTrue($saleElement['displayInitialPrice']);
    }

    public function testTheSaleElementsOfAProductPageServeAnOperationThatHidesTheInitialPrice(): void
    {
        $product = $this->productInPublicSale(false);

        $offered = json_decode((string) $this->getService(ProductSaleElementsAccessService::class)->psesByProduct($product->getId()), true, flags: \JSON_THROW_ON_ERROR);

        self::assertTrue($offered[0]['isPromo']);
        self::assertFalse($offered[0]['displayInitialPrice']);
    }

    private function productInPublicSale(bool $displayInitialPrice): Product
    {
        $factory = $this->createFixtureFactory();
        $currency = $factory->currency();
        $product = $factory->product($factory->category(), $factory->taxRule(), $currency, ['basePrice' => 100.0, 'baseQuantity' => 10]);

        $dispatcher = $this->getService(EventDispatcherInterface::class);
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);

        $sale = $dispatcher->dispatch(
            (new SaleCreateEvent())->setLocale('en_US')->setTitle('Operation')->setSaleLabel('OP'),
            TheliaEvents::SALE_CREATE,
        )->getSale();

        $event = new SaleUpdateEvent($sale->getId());
        $event
            ->setLocale('en_US')
            ->setTitle('Operation')
            ->setSaleLabel('OP')
            ->setActive(true)
            ->setStartDate(new \DateTime('-1 day'))
            ->setEndDate(new \DateTime('+1 day'))
            ->setPriceOffsetType(Sale::OFFSET_TYPE_PERCENTAGE)
            ->setDisplayInitialPrice($displayInitialPrice)
            ->setChapo('')
            ->setDescription('')
            ->setPostscriptum('')
            ->setPriceOffsets([$currency->getId() => '10'])
            ->setProducts([$product->getId()])
            ->setProductAttributes([])
            ->setAudienceMode(Sale::AUDIENCE_MODE_PUBLIC)
            ->setHideProducts(false)
            ->setCountdownMode(Sale::COUNTDOWN_MODE_NONE)
            ->setCountdownLeadHours(null)
            ->setCustomerIds([]);
        $dispatcher->dispatch($event, TheliaEvents::SALE_UPDATE);

        return $product;
    }

    /**
     * @return array<string, mixed>
     */
    private function readProduct(Product $product): array
    {
        $response = $this->jsonRequest('GET', '/api/front/products/'.$product->getId());
        self::assertJsonResponseSuccessful($response);

        return json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }
}
