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

namespace Thelia\Tests\Integration\OrderApproval;

use PHPUnit\Framework\Attributes\DataProvider;
use Thelia\Domain\OrderApproval\Service\OrderApprovalReader;
use Thelia\Domain\Taxation\TaxEngine\TaxType\FixAmountTaxType;
use Thelia\Domain\Taxation\TaxEngine\TaxType\PricePercentTaxType;
use Thelia\Model\CartQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Model\TaxRuleCountry;

/**
 * The approver decides on the amount the order will charge, whichever way the shop rounds.
 */
final class OrderApprovalTotalTest extends OrderApprovalTestCase
{
    protected function tearDown(): void
    {
        parent::tearDown();
        ConfigQuery::resetCache();
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function roundings(): iterable
    {
        // 90.27 + 18.05 + 0.13 a unit, 28 times, where the cart rounds 108.456741 to 108.46.
        yield 'by the unit' => [ConfigQuery::ROUNDING_MODE_SUM_OF_ROUNDINGS, '3036.600000'];
        yield 'over the sum' => [ConfigQuery::ROUNDING_MODE_ROUNDING_OF_SUMS, '3036.790000'];
    }

    #[DataProvider('roundings')]
    public function testTheApprovedTotalIsTheOneTheOrderCharges(int $mode, string $goods): void
    {
        ConfigQuery::write('order_rounding_mode', (string) $mode);
        [$buyer, $approver] = $this->buyerAndApprover();
        $cart = $this->readyCart($buyer, '300');
        $rule = $this->fixtures->taxRule(['isDefault' => false]);

        foreach ([[PricePercentTaxType::class, ['percent' => 20]], [FixAmountTaxType::class, ['amount' => 0.13]]] as [$type, $requirements]) {
            (new TaxRuleCountry())
                ->setTaxRuleId($rule->getId())
                ->setCountryId($this->servedCountry()->getId())
                ->setTaxId($this->fixtures->tax(['type' => $type, 'requirements' => $requirements])->getId())
                ->setPosition(1)
                ->save($this->getPropelConnection());
        }

        $product = $this->fixtures->product($this->fixtures->category(), $rule, $this->fixtures->currency(), ['basePrice' => 90.272284, 'baseQuantity' => 100]);
        $this->fixtures->cartItem($cart, $product, null, ['price' => '90.272284', 'promoPrice' => '90.272284', 'quantity' => 28]);
        $cart->clearCartItems();

        $request = $this->submit(CartQuery::create()->findPk($cart->getId()) ?? self::fail('The cart is gone.'), $buyer);
        $view = $this->getService(OrderApprovalReader::class)->view((int) $request->getId());

        self::assertSame($goods, $view->lines[1]->frozenTaxedTotal);
        self::assertEqualsWithDelta((float) $request->getTotalAmount(), 300.0 + (float) $goods, 0.0001, 'The lines add up to the total.');
        self::assertSame($request->getTotalAmount(), $request->getTotalAmountDefaultCurrency());

        $this->accept($request, $approver);

        self::assertEqualsWithDelta((float) $request->getTotalAmount(), $this->place($this->resume($request, $buyer), $buyer)->getTotalAmount(), 0.0001);
    }
}
