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

use Thelia\Core\Template\Helper\FormatService;
use Thelia\Domain\OrderApproval\Service\OrderApprovalApprovers;
use Thelia\Domain\OrderApproval\Service\OrderApprovalExpiry;
use Thelia\Domain\OrderApproval\Service\OrderApprovalLineInspector;
use Thelia\Domain\OrderApproval\Service\OrderApprovalLinks;
use Thelia\Domain\OrderApproval\Service\OrderApprovalNotifier;
use Thelia\Domain\OrderApproval\Service\OrderApprovalReader;
use Thelia\Domain\OrderApproval\Service\OrderApprovalReasons;
use Thelia\Mailer\MailerFactory;
use Thelia\Model\GiftWrapping;
use Thelia\Model\LangQuery;
use Thelia\Model\OrderApprovalRequestItemQuery;
use Thelia\Model\ProductSaleElementsQuery;

/**
 * The delivery, the discount and the gift wrapping of a request, which the screen and the e-mails
 * of the approvers state beside the lines so that the total adds up.
 */
final class OrderApprovalChargesTest extends OrderApprovalTestCase
{
    public function testTheScreenAndTheEmailsStateWhatIsAddedToTheLines(): void
    {
        [$buyer] = $this->buyerAndApprover();
        $wrapping = (new GiftWrapping())
            ->setCode('approval-box-'.uniqid())
            ->setPrice('5')
            ->setTaxRuleId((int) $this->fixtures->taxRule(['isDefault' => false])->getId())
            ->setActive(1)
            ->setLocale('en_US')
            ->setTitle('Box');
        $wrapping->save($this->getPropelConnection());
        $this->carrierPostage = 12.0;
        $cart = $this->readyCart($buyer, '300', postage: '12');
        $cart->setGiftWrappingId($wrapping->getId())->save($this->getPropelConnection());

        $request = $this->submit($cart, $buyer);
        // The discount a coupon would have frozen.
        $request->setDiscount('20')->setTotalAmount('297')->save($this->getPropelConnection());
        $view = $this->getService(OrderApprovalReader::class)->view((int) $request->getId());

        self::assertSame('12.000000', $view->deliveryAmount);
        self::assertSame('20.000000', $view->discount);
        self::assertSame('5.000000', $view->giftWrappingAmount);
        self::assertSame('297.000000', $view->totalAmount);

        $sent = [];
        $mailer = $this->createMock(MailerFactory::class);
        $mailer->method('sendEmailToCustomer')->willReturnCallback(static function (string $code, $customer, array $parameters) use (&$sent): void {
            $sent[] = $parameters;
        });
        $this->notifier($mailer)->requestToApprovers($request);

        self::assertCount(1, $sent);
        self::assertStringContainsString('12', (string) $sent[0]['postage']);
        self::assertStringContainsString('20', (string) $sent[0]['discount']);
        self::assertStringContainsString('5', (string) $sent[0]['gift_wrapping']);
        self::assertSame('Box', $sent[0]['gift_wrapping_title']);
    }

    public function testNothingAddedToTheLinesIsStatedAsNoAmountAtAll(): void
    {
        [$buyer] = $this->buyerAndApprover();
        $request = $this->submit($this->readyCart($buyer, '300'), $buyer);

        $sent = [];
        $mailer = $this->createMock(MailerFactory::class);
        $mailer->method('sendEmailToCustomer')->willReturnCallback(static function (string $code, $customer, array $parameters) use (&$sent): void {
            $sent[] = $parameters;
        });
        $this->notifier($mailer)->requestToApprovers($request);

        self::assertCount(1, $sent);
        self::assertNull($sent[0]['postage']);
        self::assertNull($sent[0]['discount']);
        self::assertNull($sent[0]['gift_wrapping']);
    }

    public function testAQuantitySoldByMeasureIsWrittenInTheLanguageOfTheApproverWithItsUnit(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $approver->setLangId((int) LangQuery::create()->findOneByLocale('fr_FR')?->getId())->save($this->getPropelConnection());
        $request = $this->submit($this->readyCart($buyer, '300'), $buyer);
        $line = OrderApprovalRequestItemQuery::create()->filterByOrderApprovalRequestId($request->getId())->findOne($this->getPropelConnection()) ?? self::fail('No line.');
        $line->setQuantity(1.25)->save($this->getPropelConnection());
        ProductSaleElementsQuery::create()->findPk($line->getProductSaleElementsId())?->setQuantityDecimals(2)->setUnitCode('kg')->save($this->getPropelConnection());

        $sent = [];
        $mailer = $this->createMock(MailerFactory::class);
        $mailer->method('sendEmailToCustomer')->willReturnCallback(static function (string $code, $customer, array $parameters) use (&$sent): void {
            $sent[] = $parameters;
        });
        $this->notifier($mailer)->requestToApprovers($request);

        self::assertSame('1,25 kg', $sent[0]['lines'][0]['quantity']);
    }

    public function testTheEmptiedCartKeepsNothingOfTheDeliveryAndTheGiftOfTheFrozenOrder(): void
    {
        [$buyer] = $this->buyerAndApprover();
        $wrapping = (new GiftWrapping())
            ->setCode('approval-box-'.uniqid())
            ->setPrice('5')
            ->setTaxRuleId((int) $this->fixtures->taxRule(['isDefault' => false])->getId())
            ->setActive(1)
            ->setLocale('en_US')
            ->setTitle('Box');
        $wrapping->save($this->getPropelConnection());
        $cart = $this->readyCart($buyer, '300');
        $cart->setGiftWrappingId($wrapping->getId())->setGiftMessage('Happy birthday Paul')->setDeliveryDate('2027-01-15')->save($this->getPropelConnection());

        $request = $this->submit($cart, $buyer);
        $cart->reload();

        self::assertSame('Happy birthday Paul', $request->getGiftMessage());
        self::assertSame([null, null, null], [$cart->getGiftWrappingId(), $cart->getGiftMessage(), $cart->getDeliveryDate()]);
    }

    private function notifier(MailerFactory $mailer): OrderApprovalNotifier
    {
        return new OrderApprovalNotifier(
            $mailer,
            $this->getService(OrderApprovalApprovers::class),
            $this->getService(OrderApprovalLinks::class),
            $this->getService(OrderApprovalLineInspector::class),
            $this->getService(OrderApprovalExpiry::class),
            $this->getService(FormatService::class),
            $this->getService(OrderApprovalReasons::class),
        );
    }
}
