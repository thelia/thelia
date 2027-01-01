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

namespace Thelia\Tests\Integration\Domain\QuickOrder;

use Thelia\Core\Security\SecurityContext;
use Thelia\Domain\Catalog\DTO\ReferenceQuantity;
use Thelia\Domain\Catalog\DTO\ReferenceQuantityLines;
use Thelia\Domain\Catalog\Quantity\QuantityRule;
use Thelia\Domain\QuickOrder\DTO\Candidate;
use Thelia\Domain\QuickOrder\DTO\QuickOrderLine;
use Thelia\Domain\QuickOrder\DTO\QuickOrderTable;
use Thelia\Domain\QuickOrder\Enum\LineStatus;
use Thelia\Domain\QuickOrder\Service\ReferenceResolver;
use Thelia\Model\Country;
use Thelia\Model\Currency;
use Thelia\Model\Customer;
use Thelia\Model\Product;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\TaxRuleCountry;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;
use Thelia\Test\Trait\ForgetsPooledModels;
use Thelia\Test\Trait\RecordsSqlQueries;

final class ReferenceResolverTest extends IntegrationTestCase
{
    use ForgetsPooledModels;
    use RecordsSqlQueries;

    private FixtureFactory $factory;

    private ReferenceResolver $resolver;

    private Currency $currency;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->factory = $this->createFixtureFactory();
        $this->resolver = $this->getService(ReferenceResolver::class);
        $this->currency = $this->factory->currency();
        $this->customer = $this->factory->customer($this->factory->customerTitle());
    }

    public function testASaleElementReferenceResolvesWithItsTitleAndPrice(): void
    {
        $product = $this->product(['title' => 'Nitrile gloves', 'basePrice' => 12.5]);
        $saleElements = $this->defaultSaleElementsOf($product);

        $line = $this->resolveOne((string) $saleElements->getRef(), 3);

        self::assertSame(LineStatus::Resolved, $line->status);
        self::assertSame((int) $saleElements->getId(), $line->productSaleElementsId);
        self::assertSame((int) $product->getId(), $line->productId);
        self::assertSame('Nitrile gloves', $line->title);
        self::assertEqualsWithDelta(12.5, $line->untaxedUnitPrice, 0.0001);
        self::assertSame(3.0, $line->quantity);
    }

    /**
     * 0.6375 taxed at 20% is 0.7649999… as a float: the taxed unit price of a line is published to
     * the cent the cart charges, not printed 0.76 by a theme.
     */
    public function testTheTaxedUnitPriceOfALineIsPublishedToTheCent(): void
    {
        $taxRule = $this->factory->taxRule(['isDefault' => false]);
        $tax = $this->factory->tax(['requirements' => ['percent' => '20.000000'], 'title' => 'VAT 20']);
        (new TaxRuleCountry())
            ->setTaxRuleId($taxRule->getId())
            ->setCountryId(Country::getDefaultCountry()->getId())
            ->setTaxId($tax->getId())
            ->setPosition(1)
            ->save($this->getPropelConnection());
        $product = $this->factory->product($this->factory->category(), $taxRule, $this->currency, ['basePrice' => 0.6375, 'baseQuantity' => 50]);

        $line = $this->resolveOne((string) $this->defaultSaleElementsOf($product)->getRef());

        self::assertSame(LineStatus::Resolved, $line->status);
        self::assertSame(0.77, $line->taxedUnitPrice);
    }

    public function testAQuantityTheRulesOfTheCombinationRefuseIsToldWithTheValidOnes(): void
    {
        $saleElements = $this->defaultSaleElementsOf($this->product());
        (new QuantityRule(minQuantity: 2.0, step: 6.0))->applyTo($saleElements);
        $saleElements->save($this->getPropelConnection());

        $refused = $this->resolveOne((string) $saleElements->getRef(), 7);
        $accepted = $this->resolveOne((string) $saleElements->getRef(), 12);

        self::assertSame(LineStatus::QuantityRefused, $refused->status);
        self::assertSame('Sold by 6: 6, 12, 18…', $refused->refusalReason);
        self::assertSame(LineStatus::Resolved, $accepted->status);
    }

    public function testACombinationSoldByMeasureTakesTheDecimalsItIsSoldWith(): void
    {
        $saleElements = $this->defaultSaleElementsOf($this->product());
        (new QuantityRule(minQuantity: 0.25, step: 0.25, decimals: 2))->applyTo($saleElements);
        $saleElements->save($this->getPropelConnection());

        $line = $this->resolveOne((string) $saleElements->getRef(), 1.25);

        self::assertSame(LineStatus::Resolved, $line->status);
        self::assertSame(1.25, $line->quantity);
    }

    public function testAQuantityWithMoreDecimalsThanTheCombinationIsToldHowManyItTakes(): void
    {
        $saleElements = $this->defaultSaleElementsOf($this->product());
        (new QuantityRule(minQuantity: 0.01, step: 0.01, decimals: 2))->applyTo($saleElements);
        $saleElements->save($this->getPropelConnection());

        $line = $this->resolveOne((string) $saleElements->getRef(), 1.255);

        self::assertSame(LineStatus::QuantityRefused, $line->status);
        self::assertSame('The quantity cannot carry more than 2 decimal places.', $line->refusalReason);
    }

    public function testADecimalQuantityOfACombinationSoldByThePieceIsRefused(): void
    {
        $saleElements = $this->defaultSaleElementsOf($this->product());

        $line = $this->resolveOne((string) $saleElements->getRef(), 1.5);

        self::assertSame(LineStatus::QuantityRefused, $line->status);
        self::assertSame('The quantity must be a whole number.', $line->refusalReason);
    }

    public function testTheCaseOfTheReferenceDoesNotMatter(): void
    {
        $saleElements = $this->defaultSaleElementsOf($this->product(['ref' => 'GLOVE-NITRILE-M']));

        self::assertSame((int) $saleElements->getId(), $this->resolveOne('glove-nitrile-m')->productSaleElementsId);
    }

    public function testAnEanCodeResolvesLikeAReference(): void
    {
        $saleElements = $this->defaultSaleElementsOf($this->product());
        $saleElements->setEanCode('3760123450010')->save($this->getPropelConnection());

        self::assertSame((int) $saleElements->getId(), $this->resolveOne('3760123450010')->productSaleElementsId);
    }

    public function testAProductReferenceNoSaleElementCarriesResolvesToTheDefaultSaleElement(): void
    {
        $product = $this->product(['ref' => 'BOOTS-01']);
        $default = $this->defaultSaleElementsOf($product);
        $default->setRef('BOOTS-01-42')->save($this->getPropelConnection());
        $other = $this->factory->productSaleElement($product, ['ref' => 'BOOTS-01-43', 'quantity' => 50]);
        $this->factory->productPrice($other, $this->currency);

        $line = $this->resolveOne('BOOTS-01');

        self::assertSame(LineStatus::Resolved, $line->status);
        self::assertSame((int) $default->getId(), $line->productSaleElementsId);
    }

    public function testSaleElementsOfOneProductSharingItsReferenceAreAmbiguousWithTheDefaultPreselected(): void
    {
        [$product, $default, $second] = $this->productWithTwoSaleElementsSharingItsReference();
        $size = $this->factory->attribute(['title' => 'Size']);
        $this->factory->attributeCombination($default, $this->factory->attributeAv($size, ['title' => 'S']));
        $this->factory->attributeCombination($second, $this->factory->attributeAv($size, ['title' => 'M']));

        $line = $this->resolveOne((string) $product->getRef());

        self::assertSame(LineStatus::Ambiguous, $line->status);
        self::assertNull($line->productSaleElementsId);
        self::assertSame(
            [[(int) $default->getId(), true], [(int) $second->getId(), false]],
            array_map(static fn (Candidate $candidate): array => [$candidate->productSaleElementsId, $candidate->preselected], $line->candidates),
        );
        self::assertSame([['attribute' => 'Size', 'value' => 'M']], $line->candidates[1]->attributes);
    }

    public function testThePreselectionFollowsTheDefaultFlagRatherThanThePosition(): void
    {
        [$product, $first, $second] = $this->productWithTwoSaleElementsSharingItsReference();
        $first->setIsDefault(false)->save($this->getPropelConnection());
        $second->setIsDefault(true)->save($this->getPropelConnection());

        $line = $this->resolveOne((string) $product->getRef());

        self::assertSame(
            [(int) $second->getId()],
            array_values(array_map(
                static fn (Candidate $candidate): int => $candidate->productSaleElementsId,
                array_filter($line->candidates, static fn (Candidate $candidate): bool => $candidate->preselected),
            )),
        );
    }

    public function testTheSaleElementTheBuyerChoseResolvesTheAmbiguity(): void
    {
        [$product, , $second] = $this->productWithTwoSaleElementsSharingItsReference();

        $line = $this->resolveOne((string) $product->getRef(), 2, (int) $second->getId());

        self::assertSame(LineStatus::Resolved, $line->status);
        self::assertSame((int) $second->getId(), $line->productSaleElementsId);
    }

    public function testASaleElementThatDoesNotCarryTheReferenceIsRefused(): void
    {
        [$product] = $this->productWithTwoSaleElementsSharingItsReference();
        $elsewhere = $this->defaultSaleElementsOf($this->product());

        self::assertSame(LineStatus::Unknown, $this->resolveOne((string) $product->getRef(), 1, (int) $elsewhere->getId())->status);
    }

    public function testAReferenceSharedAcrossProductsIsAmbiguousWithoutPreselection(): void
    {
        $first = $this->defaultSaleElementsOf($this->product());
        $second = $this->defaultSaleElementsOf($this->product());
        $second->setRef((string) $first->getRef())->save($this->getPropelConnection());

        $line = $this->resolveOne((string) $first->getRef());

        self::assertSame(LineStatus::Ambiguous, $line->status);
        self::assertCount(2, $line->candidates);
        self::assertSame([false, false], array_map(static fn (Candidate $candidate): bool => $candidate->preselected, $line->candidates));
    }

    public function testAnUnknownReferenceIsReportedAsSuch(): void
    {
        self::assertSame(LineStatus::Unknown, $this->resolveOne('NOTHING-CARRIES-THIS')->status);
    }

    public function testAHiddenProductOrSaleElementAnswersAsUnknown(): void
    {
        $hiddenProduct = $this->product();
        $hiddenProduct->setVisible(0)->save($this->getPropelConnection());
        $hiddenSaleElements = $this->defaultSaleElementsOf($this->product());
        $hiddenSaleElements->setVisible(false)->save($this->getPropelConnection());

        self::assertSame(LineStatus::Unknown, $this->resolveOne((string) $hiddenProduct->getRef())->status);
        self::assertSame(LineStatus::Unknown, $this->resolveOne((string) $hiddenSaleElements->getRef())->status);
    }

    public function testStockDecidesBetweenUnavailableAndRefusedQuantity(): void
    {
        $empty = $this->defaultSaleElementsOf($this->product(['baseQuantity' => 0]));
        $short = $this->defaultSaleElementsOf($this->product(['baseQuantity' => 4]));

        self::assertSame(LineStatus::Unavailable, $this->resolveOne((string) $empty->getRef())->status);

        $line = $this->resolveOne((string) $short->getRef(), 5);
        self::assertSame(LineStatus::QuantityRefused, $line->status);
        self::assertSame(4.0, $line->availableQuantity);
    }

    public function testTheCustomerDiscountLowersTheUnitPrice(): void
    {
        $saleElements = $this->defaultSaleElementsOf($this->product(['basePrice' => 20.0]));
        $this->customer->setDiscount('10')->save($this->getPropelConnection());

        self::assertEqualsWithDelta(18.0, $this->resolveOne((string) $saleElements->getRef())->untaxedUnitPrice, 0.0001);
    }

    public function testTheDiscountOfTheGroupComesBeforeTheOneOfTheCustomer(): void
    {
        $saleElements = $this->defaultSaleElementsOf($this->product(['basePrice' => 20.0]));
        $group = $this->factory->customerGroup('pro', 15.0);
        $this->factory->assignCustomerGroup($this->customer, $group);
        $this->customer->setDiscount('10')->save($this->getPropelConnection());

        // 20, less 15 % for the group, less 10 % for the customer.
        self::assertEqualsWithDelta(15.3, $this->resolveOne((string) $saleElements->getRef())->untaxedUnitPrice, 0.0000001);
    }

    public function testThePriceTheGroupHasOfItsOwnReplacesTheCatalogPrice(): void
    {
        $saleElements = $this->defaultSaleElementsOf($this->product(['basePrice' => 20.0]));
        $group = $this->factory->customerGroup('pro', 15.0);
        $this->factory->assignCustomerGroup($this->customer, $group);
        $this->factory->customerGroupProductPrice($group, $saleElements, $this->currency, 12.0);

        $line = $this->resolveOne((string) $saleElements->getRef());

        self::assertEqualsWithDelta(12.0, $line->untaxedUnitPrice, 0.0000001);
        self::assertFalse($line->promo, 'A price of the group is not a promotion.');
    }

    public function testTheLinesComeBackInTheOrderTheyWereGiven(): void
    {
        $first = $this->defaultSaleElementsOf($this->product());
        $second = $this->defaultSaleElementsOf($this->product());

        $table = $this->resolver->resolve($this->customer, new ReferenceQuantityLines([
            new ReferenceQuantity((string) $second->getRef(), 1),
            new ReferenceQuantity('UNKNOWN-REF', 1),
            new ReferenceQuantity((string) $first->getRef(), 1),
        ]), $this->currency);

        self::assertSame(
            [(string) $second->getRef(), 'UNKNOWN-REF', (string) $first->getRef()],
            array_map(static fn (QuickOrderLine $line): string => $line->reference, $table->lines),
        );
        self::assertSame(2, $table->summary()['resolved']);
        self::assertSame(1, $table->summary()['unknown']);
    }

    public function testAVirtualProductIsNeverShortOfStock(): void
    {
        $product = $this->product(['baseQuantity' => 0]);
        $product->setVirtual(1)->save($this->getPropelConnection());

        self::assertSame(LineStatus::Resolved, $this->resolveOne((string) $this->defaultSaleElementsOf($product)->getRef())->status);
    }

    public function testAProductReferenceKeptWithAnOldDefaultFindsTheNewOne(): void
    {
        $product = $this->product();
        $old = $this->defaultSaleElementsOf($product);
        $old->setRef('OLD-DEFAULT-'.$old->getId())->setIsDefault(true)->save($this->getPropelConnection());
        $new = $this->factory->productSaleElement($product, ['ref' => 'NEW-DEFAULT-'.$product->getId(), 'quantity' => 50]);
        $this->factory->productPrice($new, $this->currency);
        $old->setIsDefault(false)->save($this->getPropelConnection());
        $new->setIsDefault(true)->save($this->getPropelConnection());

        $line = $this->resolveOne((string) $product->getRef(), 1, (int) $old->getId());

        self::assertSame([LineStatus::Resolved, (int) $new->getId()], [$line->status, $line->productSaleElementsId]);
    }

    /**
     * Measured the way a signed-in buyer of the theme pays for it: a customer in the
     * session whose cart has no delivery address, two tax rules, and nothing pooled.
     */
    public function testTheNumberOfStatementsDoesNotGrowWithTheNumberOfLines(): void
    {
        $this->getService(SecurityContext::class)->setCustomerUser($this->customer);
        $taxRules = [$this->factory->taxRule(), $this->factory->taxRule(['isDefault' => false])];
        $references = [];

        for ($n = 0; $n < 40; ++$n) {
            $product = $this->factory->product($this->factory->category(), $taxRules[$n % 2], $this->currency, ['baseQuantity' => 50]);
            $references[] = (string) $this->defaultSaleElementsOf($product)->getRef();
        }

        // The first resolution also loads what the request keeps for good (the
        // language, the currency, the taxes of each tax rule): it is left out of the count.
        $this->countStatementsResolving(\array_slice($references, 0, 2));
        $few = $this->countStatementsResolving(\array_slice($references, 0, 4));
        $many = $this->countStatementsResolving($references);

        self::assertSame($few, $many, 'Resolving ten times more lines ran more statements.');
    }

    /**
     * @param list<string> $references
     */
    private function countStatementsResolving(array $references): int
    {
        $lines = new ReferenceQuantityLines(array_map(static fn (string $reference): ReferenceQuantity => new ReferenceQuantity($reference, 1), $references));

        return \count($this->recordSqlQueriesWithoutPooledModels(fn (): QuickOrderTable => $this->resolver->resolve($this->customer, $lines, $this->currency)));
    }

    private function resolveOne(string $reference, float $quantity = 1, ?int $productSaleElementsId = null): QuickOrderLine
    {
        $table = $this->resolver->resolve(
            $this->customer,
            new ReferenceQuantityLines([new ReferenceQuantity($reference, $quantity, $productSaleElementsId)]),
            $this->currency,
        );

        return $table->lines[0];
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function product(array $overrides = []): Product
    {
        return $this->factory->product(
            $this->factory->category(),
            $this->factory->taxRule(),
            $this->currency,
            $overrides + ['baseQuantity' => 50],
        );
    }

    private function defaultSaleElementsOf(Product $product): ProductSaleElements
    {
        return $product->getProductSaleElementss()->getFirst()
            ?? throw new \LogicException('The product has no sale element.');
    }

    /**
     * @return array{Product, ProductSaleElements, ProductSaleElements}
     */
    private function productWithTwoSaleElementsSharingItsReference(): array
    {
        $product = $this->product();
        $default = $this->defaultSaleElementsOf($product);
        $default->setIsDefault(true)->save($this->getPropelConnection());
        $second = $this->factory->productSaleElement($product, ['ref' => $product->getRef(), 'quantity' => 50]);
        $this->factory->productPrice($second, $this->currency);

        return [$product, $default, $second];
    }
}
