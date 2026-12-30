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

use Propel\Runtime\ActiveQuery\Criteria;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mailer\Exception\TransportException;
use Thelia\Domain\Checkout\Service\GiftWrappingProvider;
use Thelia\Domain\OrderApproval\DTO\OrderApprovalLineView;
use Thelia\Domain\OrderApproval\Exception\OrderApprovalAlreadyDecidedException;
use Thelia\Domain\OrderApproval\Exception\OrderApprovalDecisionRefusedException;
use Thelia\Domain\OrderApproval\Exception\OrderApprovalExpiredException;
use Thelia\Domain\OrderApproval\Exception\OrderApprovalInProgressException;
use Thelia\Domain\OrderApproval\Exception\OrderApprovalLinesUnavailableException;
use Thelia\Domain\OrderApproval\Exception\OrderApprovalNotFoundException;
use Thelia\Domain\OrderApproval\Exception\OrderApprovalResumeRefusedException;
use Thelia\Domain\OrderApproval\OrderApprovalEventAction;
use Thelia\Domain\OrderApproval\OrderApprovalSettings;
use Thelia\Domain\OrderApproval\OrderApprovalStatus;
use Thelia\Domain\OrderApproval\Service\OrderApprovalLinks;
use Thelia\Domain\OrderApproval\Service\OrderApprovalMaintenance;
use Thelia\Domain\OrderApproval\Service\OrderApprovalPlacement;
use Thelia\Domain\OrderApproval\Service\OrderApprovalReader;
use Thelia\Domain\Shipping\Service\PostageHandler;
use Thelia\Model\Cart;
use Thelia\Model\CartItemQuery;
use Thelia\Model\CartQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Customer;
use Thelia\Model\GiftWrapping;
use Thelia\Model\ModuleQuery;
use Thelia\Model\OrderApprovalRequest;
use Thelia\Model\OrderApprovalRequestEventQuery;
use Thelia\Model\OrderApprovalRequestItemQuery;
use Thelia\Model\OrderProduct;
use Thelia\Model\OrderProductQuery;
use Thelia\Model\OrderProductTaxQuery;
use Thelia\Model\OrderQuery;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Module\BaseModule;

/**
 * The cases the US lists for the developers: two decisions at once, a link used twice, a link
 * altered or expired, a buyer who leaves the company, frozen amounts that outlive a change of
 * currency or of taxes, two companies that cannot see each other, an expiry nobody wrote yet.
 */
final class OrderApprovalSafetyTest extends OrderApprovalTestCase
{
    protected function tearDown(): void
    {
        ConfigQuery::write(OrderApprovalSettings::SELF_APPROVAL, '0');

        parent::tearDown();
    }

    public function testTwoAcceptancesAtTheSameMomentGiveOneDecision(): void
    {
        [$buyer, $approver, $company] = $this->buyerAndApprover();
        $secondApprover = $this->buyerOf($company, 'approver');
        $request = $this->submit($this->readyCart($buyer, '300'), $buyer);

        // The other request holds the lock of the request while it decides.
        $held = $this->getService(LockFactory::class)->createLock('thelia.order_approval.'.$request->getId());
        self::assertTrue($held->acquire());

        try {
            $this->accept($request, $secondApprover);
            self::fail('A decision went through while another one held the request.');
        } catch (OrderApprovalInProgressException) {
        } finally {
            $held->release();
        }

        $this->accept($request, $approver);

        try {
            $this->accept($request, $secondApprover);
            self::fail('A request was accepted twice.');
        } catch (OrderApprovalAlreadyDecidedException $alreadyDecided) {
            self::assertSame(OrderApprovalStatus::Accepted, $alreadyDecided->status);
        }

        self::assertSame(1, OrderApprovalRequestEventQuery::create()->filterByOrderApprovalRequestId($request->getId())->filterByAction('accepted')->count());
        self::assertSame((int) $approver->getId(), (int) $this->fresh($request)->getDecidedByCustomerId());
    }

    public function testALinkFollowedTwiceGivesTheSameCartAndASingleOrder(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $request = $this->submit($this->readyCart($buyer, '300'), $buyer);
        $this->accept($request, $approver);
        $url = $this->resumeUrl($request);
        $resumer = $this->resumer();

        $first = $resumer->resume($url, $buyer);
        $second = $resumer->resume($url, $buyer);

        self::assertSame((int) $first->getId(), (int) $second->getId(), 'One request, one cart.');

        $this->place($first, $buyer);

        try {
            $resumer->resume($url, $buyer);
            self::fail('The link rebuilt a cart for a request already ordered.');
        } catch (OrderApprovalResumeRefusedException) {
        }

        self::assertSame(1, OrderQuery::create()->filterByCustomerId($buyer->getId())->count());
    }

    public function testTwoCartsOfTheSameRequestPreparedAtOnceGiveASingleOrder(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $request = $this->submit($this->readyCart($buyer, '300'), $buyer);
        $this->accept($request, $approver);
        $cart = $this->resume($request, $buyer);

        // Another server rebuilt the same cart, and both placements read it approved before either wrote its order.
        $copy = $cart->copy(true);
        $copy->setToken(bin2hex(random_bytes(16)))->save($this->getPropelConnection());
        $placement = $this->getService(OrderApprovalPlacement::class);
        $preparedElsewhere = $placement->prepare(CartQuery::create()->findPk($copy->getId()) ?? $copy);
        self::assertNotNull($preparedElsewhere, 'The copy holds the approved lines.');

        $order = $this->place($cart, $buyer);

        try {
            $placement->claim($preparedElsewhere, $this->fixtures->order($buyer), $this->getPropelConnection());
            self::fail('The request was claimed by a second order.');
        } catch (OrderApprovalAlreadyDecidedException) {
        }

        self::assertSame((int) $order->getId(), (int) $this->fresh($request)->getOrderId());
    }

    public function testAnAlteredAnExpiredOrSomeoneElsesLinkIsRefusedTheSameWay(): void
    {
        [$buyer, $approver, $company] = $this->buyerAndApprover();
        $colleague = $this->buyerOf($company, orderLimit: '200.000000');
        $request = $this->submit($this->readyCart($buyer, '300'), $buyer);
        $this->accept($request, $approver);
        $url = $this->resumeUrl($request);

        $altered = str_replace('request='.$request->getId(), 'request='.($request->getId() + 1), $url);
        $expired = $this->getService(UriSigner::class)->sign(
            strtok($url, '?').'?'.OrderApprovalLinks::REQUEST_PARAMETER.'='.$request->getId(),
            new \DateTimeImmutable('-1 minute'),
        );

        $messages = [];

        foreach ([[$altered, $buyer], [$expired, $buyer], [$url, $colleague]] as [$link, $who]) {
            try {
                $this->resumer()->resume($link, $who);
                self::fail('A link that is not worth anything rebuilt a cart.');
            } catch (OrderApprovalResumeRefusedException $refused) {
                $messages[] = $refused->getMessage();
            }
        }

        self::assertCount(1, array_unique($messages), 'Every refusal reads the same.');
        self::assertSame(0, CartQuery::create()->filterByOrderApprovalRequestId($request->getId())->count(), 'No cart was rebuilt.');
    }

    public function testTheLinkIsRefusedOnceTheClientTriedTooOften(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $request = $this->submit($this->readyCart($buyer, '300'), $buyer);
        $this->accept($request, $approver);
        $resumer = $this->resumer(limit: 1);

        try {
            $resumer->resume('https://shop.test/checkout/approval/resume?request='.$request->getId().'&_hash=forged', $buyer);
            self::fail('A forged link rebuilt a cart.');
        } catch (OrderApprovalResumeRefusedException) {
        }

        $this->expectException(OrderApprovalResumeRefusedException::class);
        $resumer->resume($this->resumeUrl($request), $buyer);
    }

    public function testABuyerWhoLeavesTheCompanyHasTheirRequestsClosed(): void
    {
        [$buyer, $approver, $company] = $this->buyerAndApprover();
        self::assertNotNull($company->getId());
        $pending = $this->submit($this->readyCart($buyer, '300'), $buyer);
        $accepted = $this->submit($this->readyCart($buyer, '400'), $buyer);
        $this->accept($accepted, $approver);
        $cart = $this->resume($accepted, $buyer);

        $this->facade->detach($buyer);

        self::assertSame(OrderApprovalStatus::Cancelled->value, $this->fresh($pending)->getStatus());
        self::assertSame(OrderApprovalStatus::Cancelled->value, $this->fresh($accepted)->getStatus());
        $cart->reload();
        self::assertNull($cart->getOrderApprovalRequestId(), 'The rebuilt cart no longer stands for the request.');
    }

    public function testTheOrderCarriesTheFrozenAmountsWhateverTheCurrencyAndTheTaxesBecame(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $frozenIn = $this->fixtures->currency(['code' => 'XTS', 'rate' => 1.0]);
        $request = $this->submit($this->readyCart($buyer, '300', $frozenIn), $buyer);
        $this->accept($request, $approver);
        $cart = $this->resume($request, $buyer);

        // The line was frozen with a tax the product no longer has.
        $item = OrderApprovalRequestItemQuery::create()->filterByOrderApprovalRequestId($request->getId())->findOne();
        $item?->setTaxes(json_encode([['title' => 'Frozen VAT', 'description' => null, 'amount' => '60.000000', 'promo_amount' => '60.000000']]))->save($this->getPropelConnection());

        // The session reads another currency, and the frozen one moved.
        $frozenIn->setRate(2.0)->save($this->getPropelConnection());
        $order = $this->place($cart, $buyer, currency: $this->fixtures->currency(['code' => 'XXX', 'rate' => 3.0]));

        $line = OrderProductQuery::create()->filterByOrderId($order->getId())->findOne();
        self::assertSame((int) $frozenIn->getId(), (int) $order->getCurrencyId(), 'The order is in the currency the request was frozen in.');
        self::assertSame('300.000000', $line?->getPrice());
        self::assertSame(['Frozen VAT' => '60.000000'], OrderProductTaxQuery::create()->filterByOrderProductId($line?->getId())->find()->toKeyValue('Title', 'Amount'));
    }

    public function testTheOrderKeepsTheRateAndTheCountryTheApproverSaw(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $request = $this->submit($this->readyCart($buyer, '300'), $buyer);
        $this->accept($request, $approver);
        $cart = $this->resume($request, $buyer);

        $item = OrderApprovalRequestItemQuery::create()->filterByOrderApprovalRequestId($request->getId())->findOne();
        $item?->setTaxes(json_encode([['title' => 'Frozen VAT', 'description' => null, 'amount' => '57.000000', 'promo_amount' => '57.000000', 'tax_rate' => '19.0000', 'tax_country' => 'DE']]))->save($this->getPropelConnection());

        $order = $this->place($cart, $buyer);

        $line = OrderProductQuery::create()->filterByOrderId($order->getId())->findOne();
        $tax = OrderProductTaxQuery::create()->filterByOrderProductId($line?->getId())->findOne();
        self::assertSame(['19.0000', 'DE'], [(string) $tax?->getTaxRate(), $tax?->getTaxCountry()]);
    }

    public function testTheOrderCarriesTheFrozenPostageAndWrappingWhateverTheCarrierAndTheShopQuoteAtTheResume(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $wrapping = (new GiftWrapping())->setCode('approval-box-'.uniqid())->setPrice('5')->setTaxRuleId((int) $this->fixtures->taxRule(['isDefault' => false])->getId())->setActive(1);
        $wrapping->setLocale('en_US')->setTitle('Box');
        $wrapping->save($this->getPropelConnection());
        $cart = $this->readyCart($buyer, '300', postage: '10');
        $cart->setGiftWrappingId((int) $wrapping->getId())->save($this->getPropelConnection());
        $this->getService(GiftWrappingProvider::class)->forgetCache();

        $request = $this->submit($cart, $buyer);
        $this->accept($request, $approver);

        // The carrier and the wrapping cost more by the time the buyer comes back, and the payment
        // step quotes the carrier again.
        $this->carrierPostage = 25.0;
        $wrapping->setPrice('9')->save($this->getPropelConnection());
        $this->getService(GiftWrappingProvider::class)->forgetCache();
        $rebuilt = $this->resume($request, $buyer);
        $this->getService(PostageHandler::class)->handlePostageOnCart($rebuilt);
        self::assertSame(25.0, (float) $rebuilt->getPostage(), 'The carrier quoted the rebuilt cart again: without that this proves nothing.');

        $order = $this->place($rebuilt, $buyer);

        self::assertSame(10.0, (float) $order->getPostage(), 'The order carries the frozen postage.');
        self::assertSame(5.0, (float) OrderProductQuery::create()->filterByOrderId($order->getId())->filterByLineType(OrderProduct::LINE_TYPE_SERVICE)->findOne()?->getPrice(), 'The wrapping at its frozen price.');
    }

    public function testACompanyNeitherSeesNorDecidesTheRequestsOfAnother(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        [$otherBuyer, $otherApprover] = $this->buyerAndApprover();
        $request = $this->submit($this->readyCart($buyer, '300'), $buyer);
        $otherRequest = $this->submit($this->readyCart($otherBuyer, '300'), $otherBuyer);
        $reader = $this->getService(OrderApprovalReader::class);

        foreach ([[$request, $otherApprover], [$otherRequest, $approver]] as [$foreign, $stranger]) {
            try {
                $this->accept($foreign, $stranger);
                self::fail('An approver decided the request of another company.');
            } catch (OrderApprovalNotFoundException) {
            }

            try {
                $reader->viewFor((int) $foreign->getId(), $stranger);
                self::fail('An approver read the request of another company.');
            } catch (OrderApprovalNotFoundException) {
            }
        }

        self::assertSame([(int) $request->getId()], array_map(static fn ($summary): int => $summary->id, $reader->listFor($approver, new \Thelia\Domain\OrderApproval\DTO\OrderApprovalListFilter())->items));
        self::assertSame(OrderApprovalStatus::Pending->value, $this->fresh($request)->getStatus());
    }

    public function testABuyerDoesNotApproveTheirOwnRequestUnlessTheShopAllowsIt(): void
    {
        $company = $this->company();
        $role = $this->roleOf('buyer_approver', $company, ['order.place', 'order.view_own', 'order.approve']);
        $buyer = $this->buyerOf($company, (string) $role->getCode(), orderLimit: '200.000000');
        $plainBuyer = $this->buyerOf($company);
        $request = $this->submit($this->readyCart($buyer, '300'), $buyer);

        try {
            $this->accept($request, $buyer);
            self::fail('A buyer approved their own request.');
        } catch (OrderApprovalDecisionRefusedException) {
        }

        try {
            $this->accept($request, $plainBuyer);
            self::fail('A buyer who neither approves nor sees the orders of the company decided a request.');
        } catch (OrderApprovalNotFoundException) {
        }

        ConfigQuery::write(OrderApprovalSettings::SELF_APPROVAL, '1');
        $this->accept($request, $buyer);

        self::assertSame(OrderApprovalStatus::Accepted->value, $this->fresh($request)->getStatus());
    }

    public function testAnAcceptanceIsRefusedWhenALineIsNoLongerInStockAndNamesIt(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $request = $this->submit($this->readyCart($buyer, '300'), $buyer);
        $item = OrderApprovalRequestItemQuery::create()->filterByOrderApprovalRequestId($request->getId())->findOne();
        ProductSaleElementsQuery::create()->findPk($item?->getProductSaleElementsId())?->setQuantity(0)->save($this->getPropelConnection());

        try {
            $this->accept($request, $approver);
            self::fail('A request was accepted with a line out of stock.');
        } catch (OrderApprovalLinesUnavailableException $unavailable) {
            self::assertCount(1, $unavailable->lines);
            self::assertSame(OrderApprovalLineView::OUT_OF_STOCK, $unavailable->lines[0]->availability);
            self::assertStringContainsString($unavailable->lines[0]->title, $unavailable->getMessage());
        }

        self::assertSame(OrderApprovalStatus::Pending->value, $this->fresh($request)->getStatus());
    }

    public function testARequestPastItsDelayIsRefusedAtAcceptanceBeforeTheCommandRuns(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $request = $this->submit($this->readyCart($buyer, '300'), $buyer);
        $request->setExpiresAt(new \DateTimeImmutable('-1 minute'))->save($this->getPropelConnection());

        self::assertSame(OrderApprovalStatus::Expired, $this->getService(OrderApprovalReader::class)->view((int) $request->getId())->status, 'Read as expired before anything wrote it.');

        try {
            $this->accept($request, $approver);
            self::fail('An expired request was accepted.');
        } catch (OrderApprovalExpiredException) {
        }

        self::assertSame(OrderApprovalStatus::Expired->value, $this->fresh($request)->getStatus());
    }

    public function testTheCommandExpiresAndRemindsOnceWhateverTheNumberOfRuns(): void
    {
        ConfigQuery::write('url_site', 'https://shop.example.com');
        ConfigQuery::write('store_email', 'shop@example.com');
        [$buyer] = $this->buyerAndApprover();
        $due = $this->submit($this->readyCart($buyer, '300'), $buyer);
        $soon = $this->submit($this->readyCart($buyer, '300'), $buyer);
        $later = $this->submit($this->readyCart($buyer, '300'), $buyer);
        $due->setExpiresAt(new \DateTimeImmutable('-1 hour'))->save($this->getPropelConnection());
        $soon->setExpiresAt(new \DateTimeImmutable('+2 hours'))->save($this->getPropelConnection());
        $maintenance = $this->getService(OrderApprovalMaintenance::class);

        self::assertSame(1, $maintenance->expireDue(1));
        self::assertSame(1, $maintenance->remindDue(1));
        self::assertSame(0, $maintenance->expireDue(1), 'Run again, it expires nothing more.');
        self::assertSame(0, $maintenance->remindDue(1), 'Run again, it reminds nobody twice.');

        self::assertSame(OrderApprovalStatus::Expired->value, $this->fresh($due)->getStatus());
        self::assertNotNull($this->fresh($soon)->getRemindedAt());
        self::assertNull($this->fresh($later)->getRemindedAt());
        self::assertSame(OrderApprovalStatus::Pending->value, $later->getStatus());
    }

    public function testAReminderThatDidNotLeaveIsTriedAgainForTheApproversItMissedOnly(): void
    {
        [$buyer, $first, $company] = $this->buyerAndApprover();
        $second = $this->buyerOf($company, 'approver');
        $request = $this->submit($this->readyCart($buyer, '300'), $buyer);
        $request->setExpiresAt(new \DateTimeImmutable('+2 hours'))->save($this->getPropelConnection());
        ConfigQuery::write('url_site', 'https://shop.example.com');
        ConfigQuery::write('store_email', 'shop@example.com');
        $refused = [$first->getEmail(), $second->getEmail()];
        $sent = [];
        $this->listen(MessageEvent::class, static function (MessageEvent $event) use (&$refused, &$sent): void {
            if ($event->isQueued()) {
                return;
            }

            $recipient = $event->getEnvelope()->getRecipients()[0]->getAddress();

            if (\in_array($recipient, $refused, true)) {
                throw new TransportException('Connection refused.');
            }

            $sent[] = $recipient;
        }, -1000);
        $maintenance = $this->getService(OrderApprovalMaintenance::class);

        self::assertSame(0, $maintenance->remindDue(1), 'Nothing left: the request is still to be reminded.');
        self::assertNull($this->fresh($request)->getRemindedAt());
        self::assertSame(0, $this->remindersInTheHistoryOf($request));

        $refused = [$second->getEmail()];
        self::assertSame(1, $maintenance->remindDue(1));
        self::assertSame([$first->getEmail()], $sent);
        self::assertNull($this->fresh($request)->getRemindedAt());

        $refused = [];
        self::assertSame(1, $maintenance->remindDue(1));
        self::assertSame([$first->getEmail(), $second->getEmail()], $sent, 'The one already reminded is not written to again.');
        self::assertNotNull($this->fresh($request)->getRemindedAt());
        self::assertSame(1, $this->remindersInTheHistoryOf($request));
        self::assertSame(0, $maintenance->remindDue(1));
    }

    public function testARunStartedWhileAReminderLeavesDoesNotSendItTwice(): void
    {
        [$buyer] = $this->buyerAndApprover();
        $request = $this->submit($this->readyCart($buyer, '300'), $buyer);
        $request->setExpiresAt(new \DateTimeImmutable('+2 hours'))->save($this->getPropelConnection());
        ConfigQuery::write('url_site', 'https://shop.example.com');
        ConfigQuery::write('store_email', 'shop@example.com');
        $maintenance = $this->getService(OrderApprovalMaintenance::class);
        $sent = 0;
        $remindedByTheOtherRun = null;
        $this->listen(MessageEvent::class, static function (MessageEvent $event) use ($maintenance, &$sent, &$remindedByTheOtherRun): void {
            if (!$event->isQueued() && 1 === ++$sent) {
                $remindedByTheOtherRun = $maintenance->remindDue();
            }
        }, -1000);

        self::assertSame(1, $maintenance->remindDue());
        self::assertSame(0, $remindedByTheOtherRun);
        self::assertSame(1, $sent);
    }

    private function remindersInTheHistoryOf(OrderApprovalRequest $request): int
    {
        return OrderApprovalRequestEventQuery::create()
            ->filterByOrderApprovalRequestId($request->getId())
            ->filterByAction(OrderApprovalEventAction::Reminded->value)
            ->count($this->getPropelConnection());
    }

    public function testAChangedRebuiltCartLosesItsFrozenPricesAndGoesThroughTheRulesAgain(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $request = $this->submit($this->readyCart($buyer, '300'), $buyer);
        $this->accept($request, $approver);
        $cart = $this->resume($request, $buyer);

        $line = CartItemQuery::create()->filterByCartId($cart->getId())->findOne();
        $line?->setQuantity(2)->save($this->getPropelConnection());
        $this->theCatalogAsks('300', $cart);

        $second = $this->submit(CartQuery::create()->findPk($cart->getId()) ?? $cart, $buyer);

        self::assertNotSame((int) $request->getId(), (int) $second->getId(), 'A cart that no longer holds what was approved is sent to an approver again.');
        self::assertSame(OrderApprovalStatus::Accepted->value, $this->fresh($request)->getStatus());
        self::assertNull($this->fresh($request)->getOrderId());
    }

    public function testARebuiltCartShippedToAnotherAddressGoesToAnApproverAgain(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $request = $this->submit($this->readyCart($buyer, '300'), $buyer);
        $this->accept($request, $approver);
        $cart = $this->resume($request, $buyer);
        self::assertTrue($this->getService(OrderApprovalPlacement::class)->isStillApproved($cart), 'The rebuilt cart is approved as it stands: without that this proves nothing.');

        $frozen = $cart->getCartAddressRelatedByAddressDeliveryId();
        $elsewhere = $this->fixtures->cartAddress(null, $frozen?->getCountry(), overrides: ['address1' => '1 Somewhere Else Street', 'city' => 'Lyon', 'zipcode' => '69001']);
        $cart->setAddressDeliveryId((int) $elsewhere->getId())->save($this->getPropelConnection());

        $this->assertSentToAnApproverAgain($request, $cart, $buyer);
    }

    public function testARebuiltCartWhoseDeliveryAddressWasEditedGoesToAnApproverAgain(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $request = $this->submit($this->readyCart($buyer, '300'), $buyer);
        $this->accept($request, $approver);
        $cart = $this->resume($request, $buyer);

        $cart->getCartAddressRelatedByAddressDeliveryId()?->setAddress1('1 Somewhere Else Street')->save($this->getPropelConnection());

        $this->assertSentToAnApproverAgain($request, $cart, $buyer);
    }

    public function testARebuiltCartShippedByAnotherCarrierGoesToAnApproverAgain(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $request = $this->submit($this->readyCart($buyer, '300'), $buyer);
        $this->accept($request, $approver);
        $cart = $this->resume($request, $buyer);

        $otherCarrier = ModuleQuery::create()
            ->filterByType(BaseModule::DELIVERY_MODULE_TYPE)
            ->filterById((int) $cart->getDeliveryModuleId(), Criteria::NOT_EQUAL)
            ->findOne() ?? self::markTestSkipped('A second delivery module is needed.');
        $cart->setDeliveryModuleId((int) $otherCarrier->getId())->save($this->getPropelConnection());

        self::assertFalse($this->getService(OrderApprovalPlacement::class)->isStillApproved($cart), 'The frozen postage was quoted by the carrier the approver saw.');
    }

    private function assertSentToAnApproverAgain(OrderApprovalRequest $request, Cart $cart, Customer $buyer): void
    {
        $cart = CartQuery::create()->findPk($cart->getId()) ?? $cart;
        self::assertFalse($this->getService(OrderApprovalPlacement::class)->isStillApproved($cart), 'The approver saw another delivery address.');
        $this->theCatalogAsks('300', $cart);

        $second = $this->submit($cart, $buyer);

        self::assertNotSame((int) $request->getId(), (int) $second->getId(), 'The approval is asked again for the new address.');
        self::assertStringContainsString('1 Somewhere Else Street', (string) $second->getDeliveryAddress());
        self::assertSame(OrderApprovalStatus::Accepted->value, $this->fresh($request)->getStatus());
        self::assertNull($this->fresh($request)->getOrderId(), 'The accepted request is not consumed by an order it did not approve.');
    }
}
