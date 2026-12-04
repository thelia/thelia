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

namespace Thelia\Tests\Integration\Domain\Pricing\PriceList;

use PHPUnit\Framework\Attributes\DataProvider;
use Thelia\Domain\Pricing\PriceList\PriceListProductLines;
use Thelia\Domain\Pricing\PriceList\PriceListProductLinesException;
use Thelia\Model\PriceList;
use Thelia\Model\PriceListItemQuery;
use Thelia\Model\Product;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Tests\Integration\Domain\Pricing\PriceList\Import\PriceListImportTestCase;

final class PriceListProductLinesTest extends PriceListImportTestCase
{
    public function testAPriceIsCopiedOnEverySaleElementOfTheProduct(): void
    {
        $priceList = $this->priceList();
        [$product, $saleElementIds] = $this->productWithSaleElements(3);
        $this->item($priceList, $this->saleElementById($saleElementIds[1]), 10, '99.000000');

        $result = $this->service()->apply($priceList, $product->getId(), 5, '85', null);

        self::assertSame(3, $result->created);
        self::assertSame(4, PriceListItemQuery::create()->filterByPriceListId($priceList->getId())->count());

        foreach ($saleElementIds as $saleElementId) {
            $line = $this->line($priceList, $saleElementId, 5);
            self::assertSame('85.000000', $line->getPrice());
            self::assertNull($line->getDiscountPercent());
        }

        self::assertSame('99.000000', $this->line($priceList, $saleElementIds[1], 10)->getPrice(), 'A tier from another quantity is left alone.');
    }

    public function testATierThatOneCombinationAlreadyHasRefusesTheWholeWriteAndWritesNothing(): void
    {
        $priceList = $this->priceList();
        [$product, $saleElementIds] = $this->productWithSaleElements(2);
        $existing = $this->item($priceList, $this->saleElementById($saleElementIds[1]), 5, '99.000000');

        try {
            $this->service()->apply($priceList, $product->getId(), 5, '300', null);
            self::fail('The write should have been refused.');
        } catch (PriceListProductLinesException $refusal) {
            self::assertSame(PriceListProductLinesException::TIER_ALREADY_EXISTS, $refusal->reason);
            self::assertSame('A tier from this quantity already exists for a combination of the product.', $refusal->getMessage());
        }

        self::assertSame(1, PriceListItemQuery::create()->filterByPriceListId($priceList->getId())->count());
        self::assertNull(PriceListItemQuery::create()->filterByPriceListId($priceList->getId())->filterByProductSaleElementsId($saleElementIds[0])->findOne());
        self::assertSame('99.000000', PriceListItemQuery::create()->findPk($existing->getId())?->getPrice());
    }

    public function testAQuantityNoCombinationHasYetIsWrittenOnEveryCombination(): void
    {
        $priceList = $this->priceList();
        [$product, $saleElementIds] = $this->productWithSaleElements(2);
        $this->item($priceList, $this->saleElementById($saleElementIds[1]), 5, '99.000000');

        $result = $this->service()->apply($priceList, $product->getId(), 8, '300', null);

        self::assertSame(2, $result->created);
        self::assertSame(3, PriceListItemQuery::create()->filterByPriceListId($priceList->getId())->count());
        self::assertSame('300.000000', $this->line($priceList, $saleElementIds[0], 8)->getPrice());
        self::assertSame('300.000000', $this->line($priceList, $saleElementIds[1], 8)->getPrice());
    }

    public function testATierOfAnotherListDoesNotRefuseTheWrite(): void
    {
        $priceList = $this->priceList();
        $otherList = $this->priceList();
        [$product, $saleElementIds] = $this->productWithSaleElements(2);
        $this->item($otherList, $this->saleElementById($saleElementIds[0]), 5, '99.000000');

        $result = $this->service()->apply($priceList, $product->getId(), 5, '300', null);

        self::assertSame(2, $result->created);
    }

    public function testADiscountIsCopiedOnEverySaleElement(): void
    {
        $priceList = $this->priceList();
        [$product, $saleElementIds] = $this->productWithSaleElements(3);

        $result = $this->service()->apply($priceList, $product->getId(), 5, null, '10');

        self::assertSame(3, $result->created);

        foreach ($saleElementIds as $saleElementId) {
            $line = $this->line($priceList, $saleElementId, 5);
            self::assertNull($line->getPrice());
            self::assertSame('10.000000', $line->getDiscountPercent());
        }
    }

    public function testAnAmountTypedWithACommaIsAccepted(): void
    {
        $priceList = $this->priceList();
        [$product, $saleElementIds] = $this->productWithSaleElements(2);

        $this->service()->apply($priceList, $product->getId(), 2, '85,5', null);

        self::assertSame('85.500000', $this->line($priceList, $saleElementIds[0], 2)->getPrice());
    }

    #[DataProvider('refusals')]
    public function testARefusalWritesNoLineAndLeavesTheExistingOneAlone(int $quantity, ?string $price, ?string $discount, string $reason, string $message): void
    {
        $priceList = $this->priceList();
        [$product, $saleElementIds] = $this->productWithSaleElements(3);
        $this->item($priceList, $this->saleElementById($saleElementIds[1]), 10, '99.000000');

        try {
            $this->service()->apply($priceList, $product->getId(), $quantity, $price, $discount);
            self::fail('The write should have been refused.');
        } catch (PriceListProductLinesException $refusal) {
            self::assertSame($reason, $refusal->reason);
            self::assertSame($message, $refusal->getMessage());
        }

        self::assertSame(1, PriceListItemQuery::create()->filterByPriceListId($priceList->getId())->count());
        self::assertSame('99.000000', $this->line($priceList, $saleElementIds[1], 10)->getPrice());
    }

    /**
     * @return iterable<string, array{int, ?string, ?string, string, string}>
     */
    public static function refusals(): iterable
    {
        yield 'quantity zero' => [0, '85', null, PriceListProductLinesException::INVALID_MINIMUM_QUANTITY, 'The minimum quantity is a whole number, 1 or more.'];
        yield 'quantity negative' => [-3, '85', null, PriceListProductLinesException::INVALID_MINIMUM_QUANTITY, 'The minimum quantity is a whole number, 1 or more.'];
        yield 'price and discount' => [10, '85', '10', PriceListProductLinesException::PRICE_AND_DISCOUNT, 'A line is a price or a discount percentage, not both.'];
        yield 'neither' => [10, null, null, PriceListProductLinesException::PRICE_OR_DISCOUNT_REQUIRED, 'A line needs a price or a discount percentage.'];
        yield 'blank amounts' => [10, ' ', '', PriceListProductLinesException::PRICE_OR_DISCOUNT_REQUIRED, 'A line needs a price or a discount percentage.'];
        yield 'invalid price' => [10, '-5', null, PriceListProductLinesException::INVALID_AMOUNT, 'An amount is a positive number with six decimals at most.'];
        yield 'discount over 100' => [10, null, '100.5', PriceListProductLinesException::INVALID_DISCOUNT, 'The discount is more than 0 and 100 at most.'];
        yield 'discount not a number' => [10, null, 'abc', PriceListProductLinesException::INVALID_AMOUNT, 'An amount is a positive number with six decimals at most.'];
        yield 'discount zero' => [10, null, '0', PriceListProductLinesException::INVALID_DISCOUNT, 'The discount is more than 0 and 100 at most.'];
    }

    public function testAnUnknownProductIsRefused(): void
    {
        $priceList = $this->priceList();

        try {
            $this->service()->apply($priceList, 2147483000, 1, '5', null);
            self::fail('The write should have been refused.');
        } catch (PriceListProductLinesException $refusal) {
            self::assertSame(PriceListProductLinesException::UNKNOWN_PRODUCT, $refusal->reason);
            self::assertSame('The product does not exist.', $refusal->getMessage());
        }
    }

    public function testAProductWithoutSaleElementIsRefused(): void
    {
        $priceList = $this->priceList();
        [$product] = $this->productWithSaleElements(1);
        ProductSaleElementsQuery::create()->filterByProductId($product->getId())->delete();

        try {
            $this->service()->apply($priceList, $product->getId(), 1, '5', null);
            self::fail('The write should have been refused.');
        } catch (PriceListProductLinesException $refusal) {
            self::assertSame(PriceListProductLinesException::PRODUCT_WITHOUT_SALE_ELEMENT, $refusal->reason);
            self::assertSame('The product has no sale element.', $refusal->getMessage());
        }
    }

    public function testASaleElementCreatedLaterDoesNotInheritTheLines(): void
    {
        $priceList = $this->priceList();
        [$product, $saleElementIds] = $this->productWithSaleElements(2);
        $this->service()->apply($priceList, $product->getId(), 10, '85', null);

        $later = $this->createFixtureFactory()->productSaleElement($product);

        self::assertCount(2, $saleElementIds);
        self::assertSame(2, PriceListItemQuery::create()->filterByPriceListId($priceList->getId())->count());
        self::assertNull(PriceListItemQuery::create()->filterByPriceListId($priceList->getId())->filterByProductSaleElementsId($later->getId())->findOne());
    }

    /**
     * @return array{Product, list<int>}
     */
    private function productWithSaleElements(int $count): array
    {
        $factory = $this->createFixtureFactory();
        $product = $factory->product($factory->category(), $factory->taxRule(), $factory->currency());

        for ($index = 1; $index < $count; ++$index) {
            $factory->productSaleElement($product);
        }

        /** @var list<int> $ids */
        $ids = array_map(intval(...), ProductSaleElementsQuery::create()->filterByProductId($product->getId())->orderById()->select('Id')->find()->toArray());
        self::assertCount($count, $ids);

        return [$product, $ids];
    }

    private function saleElementById(int $id): \Thelia\Model\ProductSaleElements
    {
        return ProductSaleElementsQuery::create()->findPk($id) ?? throw new \LogicException('Missing sale element.');
    }

    private function line(PriceList $priceList, int $saleElementId, int $minimumQuantity): \Thelia\Model\PriceListItem
    {
        return PriceListItemQuery::create()
            ->filterByPriceListId($priceList->getId())
            ->filterByProductSaleElementsId($saleElementId)
            ->filterByMinQuantity($minimumQuantity)
            ->findOne() ?? throw new \LogicException('Missing line.');
    }

    private function service(): PriceListProductLines
    {
        return $this->getService(PriceListProductLines::class);
    }
}
