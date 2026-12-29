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

namespace Thelia\Tests\Integration\Domain\Shipping;

use ApiPlatform\Metadata\GetCollection;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\AbstractLogger;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Thelia\Api\State\Provider\DeliveryModuleProvider;
use Thelia\Core\Event\Delivery\DeliveryPostageEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\HttpFoundation\Request;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Core\Security\SecurityContext;
use Thelia\Core\Template\Loop\LoopExecutor;
use Thelia\Domain\Addressing\Service\AddressService;
use Thelia\Domain\Cart\Service\CartGuard;
use Thelia\Domain\Checkout\Exception\DeliveryAddressMovedException;
use Thelia\Domain\Checkout\Exception\InvalidDeliveryException;
use Thelia\Domain\Shipping\Service\DeliveryModuleEligibilityChecker;
use Thelia\Domain\Shipping\Service\PostageEstimator;
use Thelia\Domain\Shipping\ShippingFacade;
use Thelia\Model\Address;
use Thelia\Model\Area;
use Thelia\Model\AreaDeliveryModule;
use Thelia\Model\AreaDeliveryModuleQuery;
use Thelia\Model\AreaZipCodeRule;
use Thelia\Model\Cart;
use Thelia\Model\Country;
use Thelia\Model\CountryArea;
use Thelia\Model\CountryQuery;
use Thelia\Model\Module;
use Thelia\Model\ModuleQuery;
use Thelia\Model\OrderPostage;
use Thelia\Model\State;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;

/**
 * A delivery zone narrowed down by postal codes: the carriers it brings are offered, quoted
 * and accepted only for the addresses whose postal code the zone accepts.
 */
final class ZipCodeDeliveryZoneTest extends IntegrationTestCase
{
    private FixtureFactory $factory;
    private Module $module;
    private Country $country;

    /** @var list<array{0: string, 1: callable}> */
    private array $registeredListeners = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->factory = $this->createFixtureFactory();
        $this->module = ModuleQuery::create()->filterByType(2)->filterByActivate(1)->orderByPosition()->findOne()
            ?? throw new \RuntimeException('No delivery module installed: run bin/test-prepare.');
        // A country no seeded zone holds, so that only the zones of the test decide.
        $this->country = $this->newCountry('XQ', 'XQX', '990');
        $this->quoteEveryCart();
    }

    protected function tearDown(): void
    {
        foreach ($this->registeredListeners as [$eventName, $listener]) {
            $this->dispatcher()->removeListener($eventName, $listener);
        }
        $this->registeredListeners = [];

        parent::tearDown();
    }

    public function testAnExcludedPrefixHidesTheCarrierFromTheAddressesItMatchesOnly(): void
    {
        $area = $this->zoneServedByTheModule();
        $this->rule($area, '20*', excluded: true);

        self::assertFalse($this->isEligible('20090'), 'An address in Corsica does not see the carrier.');
        self::assertTrue($this->isEligible('69001'), 'An address in Lyon does.');
    }

    public function testARangeAcceptsTheAddressesInsideItOnly(): void
    {
        $area = $this->zoneServedByTheModule();
        $this->rule($area, '75001...75020');

        self::assertTrue($this->isEligible('75 011'));
        self::assertFalse($this->isEligible('75116'));
    }

    public function testAnExclusionWinsOverAnInclusionOfTheSameZone(): void
    {
        $area = $this->zoneServedByTheModule();
        $this->rule($area, '75016', excluded: true);
        $this->rule($area, '75*');

        self::assertFalse($this->isEligible('75016'));
        self::assertTrue($this->isEligible('75015'));
        self::assertFalse($this->isEligible('69001'), 'The inclusion limits the zone to Paris.');
    }

    public function testAnAlphanumericCodeIsComparedInItsNormalForm(): void
    {
        $area = $this->zoneServedByTheModule();
        $this->rule($area, 'K1A*', excluded: true);

        self::assertFalse($this->isEligible('k1a 0b1'));
        self::assertTrue($this->isEligible('M5V 3L9'));
    }

    public function testAnotherZoneOfTheCarrierCanAcceptWhatTheFirstOneRefuses(): void
    {
        $mainland = $this->zoneServedByTheModule();
        $this->rule($mainland, '20*', excluded: true);
        $corsica = $this->zoneServedByTheModule();
        $this->rule($corsica, '20*');

        self::assertTrue($this->isEligible('20090'));
    }

    public function testARuleWrittenForAnotherCountryOfTheZoneDoesNotApply(): void
    {
        $area = $this->zoneServedByTheModule();
        $other = $this->newCountry('XR', 'XRX', '991');
        (new CountryArea())->setAreaId($area->getId())->setCountryId($other->getId())->save($this->getPropelConnection());
        $this->rule($area, '20*', excluded: true, country: $other);

        self::assertTrue($this->isEligible('20090'), 'The exclusion was written for the other country.');
    }

    public function testAnUnknownPostalCodeHidesNoCarrier(): void
    {
        $area = $this->zoneServedByTheModule();
        $this->rule($area, '75*');

        self::assertTrue($this->isEligible(null));
    }

    /**
     * "-" typed for no code: a zone with an inclusion does not take it, a zone with
     * exclusions only or without a rule does. No code at all (null) is still taken.
     */
    public function testAPlaceholderIsTakenOnlyByAZoneWithoutAnInclusion(): void
    {
        $area = $this->zoneServedByTheModule();
        self::assertTrue($this->isEligible('-'), 'A zone without a rule takes it.');

        $exclusion = $this->rule($area, '75*', excluded: true);
        self::assertTrue($this->isEligible('-'), 'A zone with exclusions only takes it.');

        $exclusion->delete($this->getPropelConnection());
        $this->rule($area, '75*');
        self::assertFalse($this->isEligible('-'), 'A zone with an inclusion does not take it.');
        self::assertFalse($this->isEligible(''), 'Nor an empty code.');
        self::assertTrue($this->isEligible(null), 'No code at all is still taken.');
    }

    public function testTheGuardRefusesACartWhosePostalCodeIsAPlaceholderInAZoneWithAnInclusion(): void
    {
        $area = $this->zoneServedByTheModule();
        $this->rule($area, '75*');
        $cart = $this->guestCartShippedTo('-');
        $cart->setDeliveryModuleId($this->module->getId())->save($this->getPropelConnection());

        $this->expectException(InvalidDeliveryException::class);
        $this->getService(CartGuard::class)->checkValidDelivery($cart);
    }

    public function testAPlaceholderIsNotNamed(): void
    {
        $this->onlyTheModuleOfTheTestIsActive();
        $area = $this->zoneServedByTheModule();
        $this->rule($area, '75*');
        $cart = $this->guestCartShippedTo('-');

        self::assertNotContains($this->module->getId(), $this->offeredModuleIds($cart));
        self::assertNull($this->getService(ShippingFacade::class)->postalCodeWithoutCarrier($cart), 'A placeholder gives the buyer nothing to read.');
    }

    public function testAPostalCodeThatCannotBeReadIsNotTakenForAnUnknownOne(): void
    {
        $area = $this->zoneServedByTheModule();
        $this->rule($area, '75*', excluded: true);

        // The database refuses such a code: it can only come from the caller.
        self::assertFalse(
            $this->getService(DeliveryModuleEligibilityChecker::class)->isEligible($this->module, $this->guestCartShippedTo('69001'), $this->country, null, "20\xC3\x28"),
            'An exclusion refuses a code it cannot check.',
        );
    }

    public function testAPostalCodeOfInvisibleCharactersIsNotTakenForAnUnknownOne(): void
    {
        $area = $this->zoneServedByTheModule();
        $this->rule($area, '75*', excluded: true);

        self::assertFalse(
            $this->getService(DeliveryModuleEligibilityChecker::class)->isEligible($this->module, $this->guestCartShippedTo('69001'), $this->country, null, "\u{200B}"),
            'An exclusion refuses a code its normal form empties.',
        );
        self::assertTrue($this->isEligible(' '), 'A blank code is a placeholder, which exclusions do not refuse.');
    }

    public function testTheGuardRefusesACartWhosePostalCodeTheZoneExcludes(): void
    {
        $area = $this->zoneServedByTheModule();
        $this->rule($area, '20*', excluded: true);
        $cart = $this->guestCartShippedTo('20090');
        $cart->setDeliveryModuleId($this->module->getId())->save($this->getPropelConnection());

        $this->expectException(InvalidDeliveryException::class);
        $this->getService(CartGuard::class)->checkValidDelivery($cart);
    }

    public function testTheCheckoutListFollowsThePostalCodeOfTheDeliveryAddress(): void
    {
        $area = $this->zoneServedByTheModule();
        $this->rule($area, '20*', excluded: true);
        $cart = $this->guestCartShippedTo('20090');

        self::assertNotContains($this->module->getId(), $this->offeredModuleIds($cart), 'A guest in Corsica is not offered the carrier.');

        $cart->getCartAddressRelatedByAddressDeliveryId()->setZipcode('69001')->save($this->getPropelConnection());

        self::assertContains($this->module->getId(), $this->offeredModuleIds($cart), 'Changing the postal code offers it again.');
    }

    public function testTheApiListOfCarriersFollowsThePostalCodeToo(): void
    {
        $area = $this->zoneServedByTheModule();
        $this->rule($area, '20*', excluded: true);
        $facade = $this->getService(ShippingFacade::class);
        $ids = static fn (array $resources): array => array_map(static fn ($resource): int => (int) $resource->getId(), $resources);

        self::assertNotContains($this->module->getId(), $ids($facade->listValidMethodsAsResourceApi($this->guestCartShippedTo('20090'))));
        self::assertContains($this->module->getId(), $ids($facade->listValidMethodsAsResourceApi($this->guestCartShippedTo('69001'))));
    }

    public function testThePostalCodeIsNamedWhenItIsWhyNoCarrierIsOffered(): void
    {
        $this->onlyTheModuleOfTheTestIsActive();
        $area = $this->zoneServedByTheModule();
        $this->rule($area, '20*', excluded: true);
        $facade = $this->getService(ShippingFacade::class);

        self::assertSame('20 090', $facade->postalCodeWithoutCarrier($this->guestCartShippedTo('20 090')));
        self::assertNull($facade->postalCodeWithoutCarrier($this->guestCartShippedTo('69001')), 'A carrier is offered.');
    }

    /**
     * The code the tunnel prints is the one nameable() gives: a right-to-left override typed
     * in it would otherwise turn the message around.
     */
    public function testThePostalCodeIsNamedWithoutWhatWouldTurnTheMessageAround(): void
    {
        $this->onlyTheModuleOfTheTestIsActive();
        $area = $this->zoneServedByTheModule();
        $this->rule($area, '20*', excluded: true);

        self::assertSame('20090', $this->getService(ShippingFacade::class)->postalCodeWithoutCarrier($this->guestCartShippedTo("20\u{202E}090")));
    }

    public function testThePostalCodeIsNotBlamedForACarrierThatWouldNotQuoteTheCartAnyway(): void
    {
        $this->onlyTheModuleOfTheTestIsActive();
        $area = $this->zoneServedByTheModule();
        $this->rule($area, '20*', excluded: true);
        $this->listen(TheliaEvents::MODULE_DELIVERY_GET_POSTAGE, static function (DeliveryPostageEvent $event): void {
            $event->setValidModule(false);
            $event->stopPropagation();
        }, 2048);

        self::assertNull($this->getService(ShippingFacade::class)->postalCodeWithoutCarrier($this->guestCartShippedTo('20090')));
    }

    public function testAPostalCodeOfInvisibleCharactersIsNotNamed(): void
    {
        $this->onlyTheModuleOfTheTestIsActive();
        $area = $this->zoneServedByTheModule();
        $this->rule($area, '75*', excluded: true);

        self::assertNull(
            $this->getService(ShippingFacade::class)->postalCodeWithoutCarrier($this->guestCartShippedTo("\u{200B}")),
            'A code its normal form empties gives the buyer nothing to read.',
        );
    }

    public function testThePostalCodeIsNotBlamedWhenNoCarrierServesTheCountry(): void
    {
        $this->onlyTheModuleOfTheTestIsActive();

        self::assertNull($this->getService(ShippingFacade::class)->postalCodeWithoutCarrier($this->guestCartShippedTo('20090')));
    }

    public function testTheFrontApiListsTheCarriersOfAGuestFromThePostalCodeOfItsCart(): void
    {
        $area = $this->zoneServedByTheModule();
        $this->rule($area, '20*', excluded: true);
        $ids = static fn (array $resources): array => array_map(static fn ($resource): int => (int) $resource->getId(), $resources);

        self::assertNotContains($this->module->getId(), $ids($this->frontApiListFor($this->guestCartShippedTo('20090'))));
        self::assertContains($this->module->getId(), $ids($this->frontApiListFor($this->guestCartShippedTo('69001'))));
    }

    /**
     * A signed-in customer chose an address, then edited it from the account: the front API,
     * asked for the carriers of the cart, judges the cart's copy, as the guard will.
     */
    public function testTheFrontApiJudgesTheCartCopyOfACustomerAddressEditedSince(): void
    {
        $area = $this->zoneServedByTheModule();
        $this->rule($area, '20*', excluded: true);
        $customer = $this->factory->customer($this->factory->customerTitle());
        $ids = static fn (array $resources): array => array_map(static fn ($resource): int => (int) $resource->getId(), $resources);

        $excludedSince = $this->factory->address($customer, $this->country, null, ['zipcode' => '69001']);
        $cart = $this->customerCartShippedTo($excludedSince);
        $excludedSince->setZipcode('20090')->save($this->getPropelConnection());
        self::assertContains($this->module->getId(), $ids($this->frontApiListFor($cart)), 'The copy is in Lyon.');

        $movedAbroad = $this->factory->address($customer, $this->country, null, ['zipcode' => '69001']);
        $abroadCart = $this->customerCartShippedTo($movedAbroad);
        $movedAbroad->setCountryId($this->newCountry('XZ', 'XZX', '989')->getId())->save($this->getPropelConnection());
        self::assertContains($this->module->getId(), $ids($this->frontApiListFor($abroadCart)), 'The copy is in the country of the zone.');

        $another = $this->factory->address($customer, $this->country, null, ['zipcode' => '20090']);
        self::assertNotContains(
            $this->module->getId(),
            $ids($this->frontApiListFor($cart, ['addressId' => (string) $another->getId()])),
            'Another address the request names decides.',
        );
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function addressesNamedToTheFrontApi(): iterable
    {
        yield 'an address of another customer' => ['someone else', true];
        yield 'another address of the guest row' => ['guest row', true];
        yield 'another address of the customer' => ['own', false];
    }

    /**
     * The address a request names, in a country no zone of the carrier serves: only another
     * address of the cart's customer is listed for; anything else lists the carriers of the
     * cart's copy, so the country and the state of an address of someone else are never read
     * out through the list.
     */
    #[DataProvider('addressesNamedToTheFrontApi')]
    public function testTheFrontApiListsForANamedAddressOnlyWhenItIsTheCustomers(string $whose, bool $listedForTheCopy): void
    {
        $this->zoneServedByTheModule();
        $title = $this->factory->customerTitle();
        $customer = 'guest row' === $whose ? $this->factory->guestCustomer($title) : $this->factory->customer($title);
        $cart = $this->customerCartShippedTo($this->factory->address($customer, $this->country, null, ['zipcode' => '69001']));
        $owner = 'someone else' === $whose ? $this->factory->customer($title) : $customer;
        $abroad = $this->factory->address($owner, $this->newCountry('XY', 'XYX', '987'), null, ['zipcode' => '69001']);
        $ids = static fn (array $resources): array => array_map(static fn ($resource): int => (int) $resource->getId(), $resources);

        $listed = \in_array((int) $this->module->getId(), $ids($this->frontApiListFor($cart, ['addressId' => (string) $abroad->getId()])), true);

        self::assertSame($listedForTheCopy, $listed, $listedForTheCopy ? 'The list read an address that is not the customer\'s.' : 'An address of the customer decides.');
    }

    /**
     * @return iterable<string, array{string, bool, bool}>
     */
    public static function addressesNamedForACartWithoutACopy(): iterable
    {
        yield 'another address of the customer' => ['own', true, true];
        yield 'an address of another customer' => ['someone else', false, false];
        yield 'an id that reads as none' => ['abc', true, false];
    }

    /**
     * A cart without a delivery address yet. The zone serves the country of the customer's
     * addresses, and the shop's default country is served by none. Each case is listed for
     * one place only:
     *
     * - another address of the customer named: the zone excludes the postal code of their
     *   default address, so only the address named is listed for;
     * - an address of someone else: the default country of the shop, served by none, never
     *   the address named nor the default address of the customer, which the zone serves;
     * - an id that reads as none: the address of the session, here the default address of
     *   the customer, which the zone serves, never the default country of the shop.
     */
    #[DataProvider('addressesNamedForACartWithoutACopy')]
    public function testTheFrontApiListsForACartWithoutACopy(string $named, bool $listed, bool $defaultExcluded): void
    {
        $area = $this->zoneServedByTheModule();

        if ($defaultExcluded) {
            $this->rule($area, '69001', excluded: true);
        }

        CountryQuery::create()->update(['ByDefault' => 0], $this->getPropelConnection());
        $this->newCountry('XR', 'XRX', '986')->setByDefault(1)->save($this->getPropelConnection());
        $title = $this->factory->customerTitle();
        $customer = $this->factory->customer($title);
        $this->factory->address($customer, $this->country, null, ['zipcode' => '69001'])->setIsDefault(1)->save($this->getPropelConnection());
        $cart = $this->factory->cart($customer);
        $this->factory->cartItem($cart, $this->factory->product($this->factory->category(), $this->factory->taxRule(), $this->factory->currency()));
        $addressId = match ($named) {
            'own' => (string) $this->factory->address($customer, $this->country, null, ['zipcode' => '69002'])->getId(),
            'someone else' => (string) $this->factory->address($this->factory->customer($title), $this->country, null, ['zipcode' => '69003'])->getId(),
            default => $named,
        };
        $ids = static fn (array $resources): array => array_map(static fn ($resource): int => (int) $resource->getId(), $resources);

        self::assertSame(
            $listed,
            \in_array((int) $this->module->getId(), $ids($this->frontApiListFor($cart, ['addressId' => $addressId])), true),
            $listed ? 'The list did not follow the one place this case is listed for.' : 'The list read a place this case must not reach.',
        );
    }

    public function testAnEmptyRouteAttributeDoesNotHideTheAddressTheQueryNames(): void
    {
        $area = $this->zoneServedByTheModule();
        $this->rule($area, '20*', excluded: true);
        $customer = $this->factory->customer($this->factory->customerTitle());
        $cart = $this->customerCartShippedTo($this->factory->address($customer, $this->country, null, ['zipcode' => '69001']));
        $another = $this->factory->address($customer, $this->country, null, ['zipcode' => '20090']);
        $ids = static fn (array $resources): array => array_map(static fn ($resource): int => (int) $resource->getId(), $resources);

        self::assertNotContains(
            $this->module->getId(),
            $ids($this->frontApiListFor($cart, ['addressId' => (string) $another->getId()], ['addressId' => ''])),
            'The address the query names decides.',
        );
    }

    /**
     * An `addressId` names an address only when it is a strictly positive integer that
     * resolves to one other than the source of the cart's copy: otherwise the copy judges, as
     * CartGuard will.
     *
     * @return iterable<string, array{string}>
     */
    public static function idsThatNameNoOtherAddress(): iterable
    {
        yield 'empty' => [''];
        yield 'zero' => ['0'];
        yield 'not a number' => ['abc'];
        yield 'an unknown id' => ['999999999'];
        yield 'a negative id' => ['-5'];
        yield 'an id with leading zeros' => ['007'];
        yield 'the id of another address with leading zeros' => ['zeros'];
        yield 'the source of the copy' => ['source'];
    }

    #[DataProvider('idsThatNameNoOtherAddress')]
    public function testTheFrontApiJudgesTheCartCopyWhenTheRequestNamesNoOtherAddress(string $addressId): void
    {
        $area = $this->zoneServedByTheModule();
        $this->rule($area, '20*', excluded: true);
        $customer = $this->factory->customer($this->factory->customerTitle());
        $source = $this->factory->address($customer, $this->country, null, ['zipcode' => '69001']);
        $cart = $this->customerCartShippedTo($source);
        // Edited since it was chosen: read, the source would exclude the carrier.
        $source->setZipcode('20090')->save($this->getPropelConnection());
        $ids = static fn (array $resources): array => array_map(static fn ($resource): int => (int) $resource->getId(), $resources);

        self::assertContains(
            $this->module->getId(),
            $ids($this->frontApiListFor($cart, ['addressId' => match ($addressId) {
                'source' => (string) $source->getId(),
                // Read as an id, it would name an address the zone excludes.
                'zeros' => '00'.$this->factory->address($customer, $this->country, null, ['zipcode' => '20090'])->getId(),
                default => $addressId,
            }])),
            'The copy, in Lyon, judges.',
        );
    }

    public function testAGuestIsListedTheCarriersOfTheZoneOfItsState(): void
    {
        $state = (new State())->setCountryId($this->country->getId())->setIsocode('XQ1')->setVisible(1);
        $state->save($this->getPropelConnection());
        $area = (new Area())->setName('State zone');
        $area->save($this->getPropelConnection());
        (new CountryArea())->setAreaId($area->getId())->setCountryId($this->country->getId())->setStateId($state->getId())->save($this->getPropelConnection());
        (new AreaDeliveryModule())->setAreaId($area->getId())->setDeliveryModuleId($this->module->getId())->save($this->getPropelConnection());
        $cart = $this->guestCartShippedTo('69001');
        $cart->getCartAddressRelatedByAddressDeliveryId()->setStateId($state->getId())->save($this->getPropelConnection());

        self::assertContains($this->module->getId(), $this->offeredModuleIds($cart), 'The list reads the state of the cart, as the guard does.');
    }

    public function testAListForACountryAloneReadsThePostalCodeOfTheCartAddressInIt(): void
    {
        $area = $this->zoneServedByTheModule();
        $this->rule($area, '20*', excluded: true);
        $facade = $this->getService(ShippingFacade::class);
        $ids = static fn (array $offers): array => array_map(static fn ($offer): int => (int) $offer->getDeliveryModule()->getId(), $offers);

        self::assertNotContains($this->module->getId(), $ids($facade->listValidMethods($this->guestCartShippedTo('20090'), $this->country)));
        self::assertContains($this->module->getId(), $ids($facade->listValidMethods($this->guestCartShippedTo('69001'), $this->country)));
    }

    public function testTheApiPassingACountryAndAnAddressFollowsThePostalCodeOfTheAddress(): void
    {
        $area = $this->zoneServedByTheModule();
        $this->rule($area, '20*', excluded: true);
        $customer = $this->factory->customer($this->factory->customerTitle());
        $address = $this->factory->address($customer, $this->country, null, ['zipcode' => '20090']);
        $cart = $this->customerCartShippedTo($this->factory->address($customer, $this->country, null, ['zipcode' => '69001']));
        $facade = $this->getService(ShippingFacade::class);
        $ids = static fn (array $resources): array => array_map(static fn ($resource): int => (int) $resource->getId(), $resources);

        self::assertNotContains(
            $this->module->getId(),
            $ids($facade->listValidMethodsAsResourceApi($cart, $this->country, null, $address->getId())),
            'The address named by the request decides, not the cart.',
        );
    }

    /**
     * GET /api/front/delivery_modules?addressId=N: the carriers offered must not tell whether
     * the postal code of an address of someone else is excluded.
     */
    public function testTheListReadsNoPostalCodeOfAnAddressOfAnotherCustomer(): void
    {
        $area = $this->zoneServedByTheModule();
        $this->rule($area, '20*', excluded: true);
        $title = $this->factory->customerTitle();
        $cart = $this->customerCartShippedTo($this->factory->address($this->factory->customer($title), $this->country, null, ['zipcode' => '69001']));
        $someoneElses = $this->factory->address($this->factory->customer($title), $this->country, null, ['zipcode' => '20090']);
        $facade = $this->getService(ShippingFacade::class);
        $ids = static fn (array $resources): array => array_map(static fn ($resource): int => (int) $resource->getId(), $resources);

        self::assertContains(
            $this->module->getId(),
            $ids($facade->listValidMethodsAsResourceApi($cart, $this->country, null, $someoneElses->getId())),
            'The postal code of the cart decides, not the one of an address of someone else.',
        );
        self::assertContains($this->module->getId(), $ids($facade->listValidMethodsAsResourceApi($cart, null, null, $someoneElses->getId())));
    }

    /**
     * A guest row is reused by whoever types the same e-mail address: an earlier buyer's
     * address hangs off the row, and only the one the cart was copied from is this buyer's.
     */
    public function testAGuestReadsNoPostalCodeOfAnEarlierBuyerOfTheSameRow(): void
    {
        $area = $this->zoneServedByTheModule();
        $this->rule($area, '20*', excluded: true);
        $guest = $this->factory->guestCustomer($this->factory->customerTitle());
        $earlierBuyers = $this->factory->address($guest, $this->country, null, ['zipcode' => '20090']);
        $cart = $this->customerCartShippedTo($this->factory->address($guest, $this->country, null, ['zipcode' => '69001']));
        $ids = static fn (array $resources): array => array_map(static fn ($resource): int => (int) $resource->getId(), $resources);

        self::assertContains(
            $this->module->getId(),
            $ids($this->getService(ShippingFacade::class)->listValidMethodsAsResourceApi($cart, $this->country, null, $earlierBuyers->getId())),
            'The postal code of an earlier buyer of the guest row decides nothing.',
        );
    }

    /**
     * The carriers are asked for a price with the address the request names only when it is
     * an address of the cart's customer: anyone else's never reaches a module.
     */
    public function testNoModuleIsHandedTheAddressOfAnotherCustomer(): void
    {
        $this->zoneServedByTheModule();
        $title = $this->factory->customerTitle();
        $mine = $this->factory->address($this->factory->customer($title), $this->country, null, ['zipcode' => '69001']);
        $someoneElses = $this->factory->address($this->factory->customer($title), $this->country, null, ['zipcode' => '20090']);
        $cart = $this->customerCartShippedTo($mine);
        $addressesHandedOver = [];
        $this->listen(TheliaEvents::MODULE_DELIVERY_GET_POSTAGE, static function (DeliveryPostageEvent $event) use (&$addressesHandedOver): void {
            $addressesHandedOver[] = $event->getAddress()?->getId();
        }, 4096);
        $facade = $this->getService(ShippingFacade::class);
        $ids = static fn (array $resources): array => array_map(static fn ($resource): int => (int) $resource->getId(), $resources);

        $named = $ids($facade->listValidMethodsAsResourceApi($cart, null, null, $someoneElses->getId()));

        self::assertNotContains($someoneElses->getId(), $addressesHandedOver, 'A module was handed the address of another customer.');
        self::assertContains($mine->getId(), $addressesHandedOver);
        self::assertSame($ids($facade->listValidMethodsAsResourceApi($cart)), $named, 'The list is the one of the cart.');
    }

    public function testAnAddressInAnotherCountryLeavesThePostalCodeOfTheCartToSpeak(): void
    {
        $area = $this->zoneServedByTheModule();
        $this->rule($area, '20*', excluded: true);
        $customer = $this->factory->customer($this->factory->customerTitle());
        $abroad = $this->factory->address($customer, $this->newCountry('XN', 'XNX', '988'), null, ['zipcode' => '69001']);
        $cart = $this->customerCartShippedTo($this->factory->address($customer, $this->country, null, ['zipcode' => '20090']));
        $ids = static fn (array $resources): array => array_map(static fn ($resource): int => (int) $resource->getId(), $resources);

        self::assertNotContains(
            $this->module->getId(),
            $ids($this->getService(ShippingFacade::class)->listValidMethodsAsResourceApi($cart, $this->country, null, $abroad->getId())),
            'The cart is in Corsica: an address abroad does not make the code unknown.',
        );
    }

    /**
     * @return iterable<string, array{bool, bool}>
     */
    public static function sourcesOfTheCopy(): iterable
    {
        yield 'a guest, with a country' => [true, true];
        yield 'a guest, without a country' => [true, false];
        yield 'a customer, with a country' => [false, true];
        yield 'a customer, without a country' => [false, false];
    }

    /**
     * The address the cart's copy was taken from, edited since, named by the request: the
     * copy judges, as CartGuard does, whoever calls the facade.
     */
    #[DataProvider('sourcesOfTheCopy')]
    public function testTheSourceOfTheCopyIsJudgedOnTheCopy(bool $guest, bool $withACountry): void
    {
        $area = $this->zoneServedByTheModule();
        $this->rule($area, '20*', excluded: true);
        $title = $this->factory->customerTitle();
        $customer = $guest ? $this->factory->guestCustomer($title) : $this->factory->customer($title);
        $source = $this->factory->address($customer, $this->country, null, ['zipcode' => '69001']);
        $cart = $this->customerCartShippedTo($source);
        $source->setZipcode('20090')->save($this->getPropelConnection());
        $ids = static fn (array $resources): array => array_map(static fn ($resource): int => (int) $resource->getId(), $resources);

        self::assertContains(
            $this->module->getId(),
            $ids($this->getService(ShippingFacade::class)->listValidMethodsAsResourceApi($cart, $withACountry ? $this->country : null, null, $source->getId())),
            'The copy, in Lyon, judges its own source.',
        );
    }

    public function testAGuestCartReadsNoPostalCodeOfACustomerAddress(): void
    {
        $area = $this->zoneServedByTheModule();
        $this->rule($area, '20*', excluded: true);
        $address = $this->factory->address($this->factory->customer($this->factory->customerTitle()), $this->country, null, ['zipcode' => '20090']);
        $ids = static fn (array $resources): array => array_map(static fn ($resource): int => (int) $resource->getId(), $resources);

        self::assertContains(
            $this->module->getId(),
            $ids($this->getService(ShippingFacade::class)->listValidMethodsAsResourceApi($this->guestCartShippedTo('69001'), $this->country, null, $address->getId())),
        );
    }

    /**
     * The customer address moved abroad after it was chosen: the cart's copy, which the order
     * leaves for, still decides the country, the state and the postal code of the list. The
     * guard refuses the order until the address is chosen again, which asks the carriers of
     * the new place.
     */
    public function testTheListJudgesTheCartCopyOfACustomerAddressThatMovedSince(): void
    {
        $area = $this->zoneServedByTheModule();
        $this->rule($area, '20*', excluded: true);
        $customer = $this->factory->customer($this->factory->customerTitle());
        $address = $this->factory->address($customer, $this->country, null, ['zipcode' => '69001']);
        $cart = $this->customerCartShippedTo($address);
        $abroad = $this->newCountry('XS', 'XSX', '992');
        $address->setCountryId($abroad->getId())->setZipcode('20090')->save($this->getPropelConnection());

        self::assertContains($this->module->getId(), $this->offeredModuleIds($cart), 'The list reads the copy, as the guard does.');

        $cart->setDeliveryModuleId($this->module->getId())->save($this->getPropelConnection());
        $this->expectException(DeliveryAddressMovedException::class);
        $this->getService(CartGuard::class)->checkValidDelivery($cart);
    }

    /**
     * A checkout page asks for the carriers of a zone several times over: its rules are read
     * once, until a rule is written.
     */
    public function testTheRulesOfAZoneAreReadOnceUntilARuleIsWritten(): void
    {
        $area = $this->zoneServedByTheModule();
        $this->rule($area, '20*', excluded: true);
        [$country, $module] = [$this->country, $this->module];
        $query = static fn (?string $zipCode): ?AreaDeliveryModule => AreaDeliveryModuleQuery::create()
            ->findByCountryAndModule($country, $module, null, $zipCode);

        $reads = $this->countRuleReads(static function () use ($query): void {
            self::assertNull($query('20090'));
            self::assertNull($query('20090'));
            self::assertNotNull($query('69001'));
        });
        self::assertSame(1, $reads, 'The rules of the zone are read once.');

        self::assertSame(0, $this->countRuleReads(static fn (): ?AreaDeliveryModule => $query(null)), 'Without a postal code no rule is read.');

        $inclusion = $this->rule($area, '75*');

        self::assertSame(1, $this->countRuleReads(static fn () => self::assertNull($query('69001'), 'The rule just written applies.')));

        $inclusion->delete($this->getPropelConnection());

        self::assertSame(1, $this->countRuleReads(static fn () => self::assertNotNull($query('69001'), 'The rule just deleted no longer applies.')));
    }

    public function testTheListsJudgeEachCarrierOnceAndAskNoPriceOfACarrierTheAddressIsRefused(): void
    {
        $this->onlyTheModuleOfTheTestIsActive();
        $area = $this->zoneServedByTheModule();
        $this->rule($area, '20*', excluded: true);
        $facade = $this->getService(ShippingFacade::class);
        $moduleId = (int) $this->module->getId();
        $quotes = 0;
        $countQuotes = static function (DeliveryPostageEvent $event) use (&$quotes, $moduleId): void {
            if ($moduleId === (int) $event->getModule()->getModuleModel()->getId()) {
                ++$quotes;
            }
        };
        $this->listen(TheliaEvents::MODULE_DELIVERY_GET_POSTAGE, $countQuotes, 2048);
        $corsica = $this->guestCartShippedTo('20090');
        $lyon = $this->guestCartShippedTo('69001');

        self::assertSame([], $facade->listValidMethodsAsResourceApi($corsica));
        self::assertSame([], $facade->listValidMethods($corsica));
        self::assertSame(0, $quotes, 'A carrier the address is refused is not asked for a price.');

        self::assertSame(1, $this->countStatementsOn('area_delivery_module', static fn () => self::assertCount(1, $facade->listValidMethods($lyon))), 'The carrier is judged once.');
    }

    public function testTheDeliveryLoopFollowsThePostalCodeOfItsAddress(): void
    {
        $area = $this->zoneServedByTheModule();
        $this->rule($area, '20*', excluded: true);
        $customer = $this->factory->customer($this->factory->customerTitle());
        $corsica = $this->factory->address($customer, $this->country, null, ['zipcode' => '20090']);
        $lyon = $this->factory->address($customer, $this->country, null, ['zipcode' => '69001']);
        $cart = $this->customerCartShippedTo($lyon);

        self::assertNotContains((int) $this->module->getId(), $this->deliveryLoopModuleIds($cart, ['address' => $corsica->getId()]));
        self::assertContains((int) $this->module->getId(), $this->deliveryLoopModuleIds($cart, ['address' => $lyon->getId()]));
    }

    public function testTheDeliveryLoopReadsNoPostalCodeForAnotherCountryThanTheOneOfItsAddress(): void
    {
        $area = $this->zoneServedByTheModule();
        $this->rule($area, '20*', excluded: true);
        $abroad = $this->newCountry('XT', 'XTX', '993');
        $customer = $this->factory->customer($this->factory->customerTitle());
        $address = $this->factory->address($customer, $abroad, null, ['zipcode' => '20090']);

        self::assertContains(
            (int) $this->module->getId(),
            $this->deliveryLoopModuleIds($this->customerCartShippedTo($address), ['address' => $address->getId(), 'country' => $this->country->getId()]),
            'The postal code of an address abroad says nothing of the country listed.',
        );
    }

    public function testTheEstimateForAnotherCountryReadsNoPostalCodeOfTheCartAddress(): void
    {
        $area = $this->zoneServedByTheModule();
        $this->rule($area, '20*', excluded: true);
        $abroad = $this->newCountry('XU', 'XUX', '994');
        $address = $this->factory->cartAddress(null, $abroad, null, ['zipcode' => '20090']);
        $cart = $this->guestCartShippedTo('20090');
        $cart->setAddressDeliveryId($address->getId())->save($this->getPropelConnection());

        self::assertNotNull(
            $this->getService(PostageEstimator::class)->estimatePostageForCountry($cart, $this->country)->getBestPostageAmount(),
            'The postal code of an address abroad says nothing of the country estimated for.',
        );
    }

    public function testTheEstimateOfACartReadsTheStateOfItsCopy(): void
    {
        $state = (new State())->setCountryId($this->country->getId())->setIsocode('XQ2')->setVisible(1);
        $state->save($this->getPropelConnection());
        $area = (new Area())->setName('State zone');
        $area->save($this->getPropelConnection());
        (new CountryArea())->setAreaId($area->getId())->setCountryId($this->country->getId())->setStateId($state->getId())->save($this->getPropelConnection());
        (new AreaDeliveryModule())->setAreaId($area->getId())->setDeliveryModuleId($this->module->getId())->save($this->getPropelConnection());
        $cart = $this->guestCartShippedTo('69001');
        $cart->getCartAddressRelatedByAddressDeliveryId()->setStateId($state->getId())->save($this->getPropelConnection());

        self::assertNotNull(
            $this->getService(ShippingFacade::class)->estimateCartPostage($cart)->totalTtc,
            'The carrier of the zone of the state of the copy is estimated.',
        );
    }

    public function testTheEstimateOfACartOffersNoCarrierItsAddressIsRefused(): void
    {
        $area = $this->zoneServedByTheModule();
        $this->rule($area, '20*', excluded: true);
        $estimator = $this->getService(PostageEstimator::class);

        $corsica = $estimator->estimatePostageForCountry($this->guestCartShippedTo('20090'), $this->country);
        $lyon = $estimator->estimatePostageForCountry($this->guestCartShippedTo('69001'), $this->country);

        self::assertNull($corsica->getBestPostageAmount(), 'No carrier serves the address: no postage to estimate.');
        self::assertNotNull($lyon->getBestPostageAmount());
    }

    /**
     * The queries on the postal code rules the callable runs.
     */
    private function countRuleReads(callable $evaluate): int
    {
        return $this->countStatementsOn('area_zip_code_rule', $evaluate);
    }

    /**
     * The queries naming the table the callable runs.
     */
    private function countStatementsOn(string $table, callable $evaluate): int
    {
        $connection = $this->getPropelConnection();
        $logger = $connection->getLogger();
        $statements = new class extends AbstractLogger {
            /** @var list<string> */
            public array $lines = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->lines[] = (string) $message;
            }
        };
        $connection->setLogger($statements);
        $connection->useDebug(true);

        try {
            $evaluate();
        } finally {
            $connection->useDebug(false);
            $connection->setLogger($logger);
        }

        return \count(array_filter($statements->lines, static fn (string $line): bool => str_contains($line, $table)));
    }

    private function isEligible(?string $zipCode): bool
    {
        return $this->getService(DeliveryModuleEligibilityChecker::class)
            ->isEligible($this->module, $this->guestCartShippedTo($zipCode ?? '00000'), $this->country, null, $zipCode);
    }

    /**
     * @return list<int>
     */
    private function offeredModuleIds(Cart $cart): array
    {
        return array_map(
            static fn ($offer): int => (int) $offer->getDeliveryModule()->getId(),
            $this->getService(ShippingFacade::class)->listValidMethods($cart),
        );
    }

    /**
     * The seeded carriers serve no zone of the test country, but deactivating them keeps
     * the test about the one carrier it configures.
     */
    private function onlyTheModuleOfTheTestIsActive(): void
    {
        ModuleQuery::create()
            ->filterByType(2)
            ->filterById($this->module->getId(), \Propel\Runtime\ActiveQuery\Criteria::NOT_EQUAL)
            ->update(['Activate' => 0], $this->getPropelConnection());
    }

    /**
     * What GET /api/front/delivery_modules answers for a session holding the cart.
     *
     * @param array<string, string> $query
     * @param array<string, string> $attributes
     *
     * @return list<mixed>
     */
    private function frontApiListFor(Cart $cart, array $query = [], array $attributes = []): array
    {
        $session = new Session(new MockArraySessionStorage());
        // The cart of a customer is the session's only once the customer is signed in.
        if (null !== $cart->getCustomer()) {
            $session->setCustomerUser($cart->getCustomer());
        }
        $session->setSessionCart($cart);
        $request = new Request($query, [], $attributes);
        $request->setSession($session);
        $requestStack = new RequestStack();
        $requestStack->push($request);

        $provider = new DeliveryModuleProvider(
            $requestStack,
            $session,
            // The security context of this request, which holds the signed-in customer.
            new SecurityContext($requestStack),
            $this->getService(AddressService::class),
            $this->dispatcher(),
            $this->getService(ShippingFacade::class),
        );

        return array_values((array) $provider->provide(new GetCollection()));
    }

    private function zoneServedByTheModule(): Area
    {
        $area = (new Area())->setName('Postal code zone');
        $area->save($this->getPropelConnection());
        (new CountryArea())->setAreaId($area->getId())->setCountryId($this->country->getId())->save($this->getPropelConnection());
        (new AreaDeliveryModule())->setAreaId($area->getId())->setDeliveryModuleId($this->module->getId())->save($this->getPropelConnection());

        return $area;
    }

    private function rule(Area $area, string $pattern, bool $excluded = false, ?Country $country = null): AreaZipCodeRule
    {
        $rule = (new AreaZipCodeRule())
            ->setAreaId($area->getId())
            ->setCountryId($country?->getId())
            ->setPattern($pattern)
            ->setExcluded($excluded);
        $rule->save($this->getPropelConnection());

        return $rule;
    }

    private function guestCartShippedTo(string $zipCode): Cart
    {
        $address = $this->factory->cartAddress(null, $this->country, null, ['zipcode' => $zipCode]);
        $cart = $this->factory->cart();
        $cart->setAddressDeliveryId($address->getId())->save($this->getPropelConnection());
        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), $this->factory->currency());
        $this->factory->cartItem($cart, $product);

        return $cart;
    }

    /**
     * The carriers the `delivery` loop lists for the cart of the session.
     *
     * @param array<string, mixed> $arguments
     *
     * @return list<int>
     */
    private function deliveryLoopModuleIds(Cart $cart, array $arguments): array
    {
        $session = $this->getService(RequestStack::class)->getMainRequest()?->getSession();
        self::assertInstanceOf(Session::class, $session);
        $session->setSessionCart($cart);

        try {
            $ids = [];

            foreach ($this->getService(LoopExecutor::class)->execute('delivery', $arguments) as $row) {
                $ids[] = (int) $row->get('ID');
            }

            return $ids;
        } finally {
            $session->setSessionCart(null);
        }
    }

    /**
     * The cart of a signed-in customer, delivered to its copy of one of their addresses.
     */
    private function customerCartShippedTo(Address $address): Cart
    {
        $copy = $this->factory->cartAddress($address, $address->getCountry());
        $cart = $this->factory->cart($address->getCustomer());
        $cart->setAddressDeliveryId($copy->getId())->save($this->getPropelConnection());
        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), $this->factory->currency());
        $this->factory->cartItem($cart, $product);

        return $cart;
    }

    private function newCountry(string $alpha2, string $alpha3, string $isoCode): Country
    {
        return $this->factory->country(['isoalpha2' => $alpha2, 'isoalpha3' => $alpha3, 'isocode' => $isoCode]);
    }

    /**
     * Every carrier quotes every cart: the postal code rules alone decide.
     */
    private function quoteEveryCart(): void
    {
        $this->listen(TheliaEvents::MODULE_DELIVERY_GET_POSTAGE, static function (DeliveryPostageEvent $event): void {
            $event->setValidModule(true)->setPostage(new OrderPostage(5.0, 0.0, 'Test'));
            $event->stopPropagation();
        }, 1024);
    }

    private function listen(string $eventName, callable $listener, int $priority): void
    {
        $this->dispatcher()->addListener($eventName, $listener, $priority);
        $this->registeredListeners[] = [$eventName, $listener];
    }

    private function dispatcher(): EventDispatcherInterface
    {
        return static::getContainer()->get('event_dispatcher');
    }
}
