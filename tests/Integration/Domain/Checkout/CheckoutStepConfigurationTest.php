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

namespace Thelia\Tests\Integration\Domain\Checkout;

use Thelia\Domain\Checkout\Exception\CheckoutStepConfigurationException;
use Thelia\Domain\Checkout\Service\CheckoutStepConfigurationService;
use Thelia\Domain\Checkout\Service\CheckoutStepTitleResolver;
use Thelia\Domain\Checkout\Service\CheckoutTunnelShape;
use Thelia\Domain\Checkout\Service\Step\CheckoutStepProviderInterface;
use Thelia\Model\Cart;
use Thelia\Model\CheckoutStep;
use Thelia\Model\CheckoutStepI18n;
use Thelia\Model\CheckoutStepI18nQuery;
use Thelia\Model\CheckoutStepQuery;
use Thelia\Test\IntegrationTestCase;

/**
 * What the merchant is allowed to change about the steps of the checkout.
 *
 * A tunnel has a shape a shop cannot sell without: it opens on the cart, it takes the
 * money at the next-to-last step and it ends on the confirmation. Everything in
 * between is the merchant's to reorder and to turn off; those three are not.
 */
final class CheckoutStepConfigurationTest extends IntegrationTestCase
{
    public function testAMandatoryStepCannotBeTurnedOff(): void
    {
        $this->expectException(CheckoutStepConfigurationException::class);

        $this->configuration()->setActive('payment', false);
    }

    public function testAnOptionalStepCanBeTurnedOffAndBackOn(): void
    {
        $this->configuration()->setActive('delivery', false);
        self::assertFalse($this->stepNamed('delivery')->isActive());

        $this->configuration()->setActive('delivery', true);
        self::assertTrue($this->stepNamed('delivery')->isActive());
    }

    public function testTheCartStepCannotBeMovedOffTheFirstPlace(): void
    {
        $this->expectException(CheckoutStepConfigurationException::class);

        $this->configuration()->updatePosition('cart', 2);
    }

    public function testAStepCannotBeMovedAheadOfTheCartStep(): void
    {
        $this->expectException(CheckoutStepConfigurationException::class);

        $this->configuration()->updatePosition('delivery', 1);
    }

    public function testAStepCannotBeMovedPastThePaymentStep(): void
    {
        $this->expectException(CheckoutStepConfigurationException::class);

        $this->configuration()->updatePosition('delivery', 3);
    }

    public function testAStepBetweenTheCartAndThePaymentIsMovedAndTheListRenumbered(): void
    {
        $this->createStep('gift-message', 5);

        $this->configuration()->updatePosition('gift-message', 2);

        self::assertSame(
            ['cart' => 1, 'gift-message' => 2, 'delivery' => 3, 'payment' => 4, 'confirmation' => 5],
            $this->orderedPositions(),
        );
    }

    public function testAStepAProviderDeclaresButTheTableIsMissingIsRecreated(): void
    {
        $this->stepNamed('delivery')->delete($this->getPropelConnection());
        self::assertNull(CheckoutStepQuery::create()->findOneByCode('delivery', $this->getPropelConnection()));

        $created = $this->configuration()->synchronize();

        self::assertContains('delivery', $created);

        $delivery = $this->stepNamed('delivery');
        self::assertTrue($delivery->isActive());
        self::assertSame(2, $delivery->getPosition());
    }

    public function testSynchronisationCreatesNothingWhenEveryStepIsAlreadyThere(): void
    {
        $configuration = $this->configuration();

        // The steps of the company account and of the credit account are created when they are first
        // synchronised; every other step comes with the installation.
        self::assertSame(['company.spending_limit', 'credit.on_account'], $configuration->synchronize());
        self::assertSame([], $configuration->synchronize());
        self::assertSame(
            ['cart', 'company.spending_limit', 'confirmation', 'credit.on_account', 'delivery', 'payment'],
            $this->sortedCodes(),
        );
    }

    /**
     * A module is free to say where its step belongs and just as free to get it wrong:
     * `defaultPosition(): 99` would land its screen behind the confirmation, where the
     * buyer has already paid and nothing will ever show it. Synchronisation brings it
     * back into the room the tunnel leaves, between the cart and the payment.
     */
    public function testAProviderAskingForAPlacePastThePaymentIsBroughtBackBeforeIt(): void
    {
        $service = new CheckoutStepConfigurationService(
            [$this->providerFor('gift-wrapping', 99)],
            new CheckoutTunnelShape(),
        );

        self::assertSame(['gift-wrapping'], $service->synchronize());

        $created = CheckoutStepQuery::create()->findOneByCode('gift-wrapping', $this->getPropelConnection());

        self::assertNotNull($created);
        self::assertSame(
            ['cart' => 1, 'delivery' => 2, 'gift-wrapping' => 3, 'payment' => 4, 'confirmation' => 5],
            $this->orderedPositions(),
            'The place before the payment is made, the payment and the confirmation move down.',
        );
    }

    /**
     * Two modules asking for the same place, the one the delivery stands on: the delivery
     * keeps it, they follow it in the order they were created, nothing shares a position
     * and the payment is still next to last.
     */
    public function testStepsAskingForTheSamePlaceAsAnotherOneFollowItWithoutSharingIt(): void
    {
        $service = new CheckoutStepConfigurationService(
            [$this->providerFor('b-billing', 2), $this->providerFor('c-phone', 2)],
            new CheckoutTunnelShape(),
        );

        self::assertSame(['b-billing', 'c-phone'], $service->synchronize());

        self::assertSame(
            ['cart' => 1, 'delivery' => 2, 'b-billing' => 3, 'c-phone' => 4, 'payment' => 5, 'confirmation' => 6],
            $this->orderedPositions(),
        );
    }

    /**
     * The steps the core adds on its own (the company spending limit, the credit account)
     * are listed in the back office by a title, not by their code.
     */
    public function testTheStepsTheCoreAddsAreCreatedWithATitleInEachLanguage(): void
    {
        $this->configuration()->synchronize();

        $resolver = new CheckoutStepTitleResolver();

        foreach (['company.spending_limit', 'credit.on_account'] as $code) {
            $step = $this->stepNamed($code);

            foreach (['de_DE', 'en_US', 'es_ES', 'fr_FR', 'it_IT'] as $locale) {
                self::assertNotSame($code, $resolver->titleOf($step, $locale), \sprintf('"%s" has no title in %s.', $code, $locale));
            }
        }
    }

    /**
     * A shop that already holds the row of such a step, created before it had a title,
     * gets the missing wording at the next synchronisation; a wording a merchant wrote is
     * left as it is.
     */
    public function testAStepCreatedWithoutATitleGetsItWithoutTouchingTheOnesAMerchantWrote(): void
    {
        $this->configuration()->synchronize();
        $step = $this->stepNamed('credit.on_account');
        $connection = $this->getPropelConnection();
        CheckoutStepI18nQuery::create()->filterById($step->getId())->delete($connection);
        (new CheckoutStepI18n())->setId($step->getId())->setLocale('en_US')->setTitle('On account, my words')->save($connection);

        self::assertSame([], $this->configuration()->synchronize());

        $resolver = new CheckoutStepTitleResolver();
        self::assertSame('On account, my words', $resolver->titleOf($step, 'en_US'));
        self::assertSame(1, CheckoutStepI18nQuery::create()->filterById($step->getId())->filterByLocale('fr_FR')->count($connection));
    }

    /**
     * A module's step that gives no title, as every provider written before the title
     * existed, is still created.
     */
    public function testAProviderWithoutTitlesStillCreatesItsStep(): void
    {
        $service = new CheckoutStepConfigurationService([$this->providerFor('gift-wrapping', 2)], new CheckoutTunnelShape());

        self::assertSame(['gift-wrapping'], $service->synchronize());
        self::assertSame(0, CheckoutStepI18nQuery::create()->filterById($this->stepNamed('gift-wrapping')->getId())->count($this->getPropelConnection()));
    }

    private function providerFor(string $code, int $defaultPosition): CheckoutStepProviderInterface
    {
        return new class($code, $defaultPosition) implements CheckoutStepProviderInterface {
            public function __construct(
                private readonly string $code,
                private readonly int $defaultPosition,
            ) {
            }

            public function code(): string
            {
                return $this->code;
            }

            public function defaultPosition(): int
            {
                return $this->defaultPosition;
            }

            public function isMandatory(): bool
            {
                return false;
            }

            public function isSkippedFor(Cart $cart): bool
            {
                return false;
            }

            public function check(Cart $cart): void
            {
            }

            public function componentName(): ?string
            {
                return null;
            }
        };
    }

    /**
     * @return array<string, int>
     */
    private function orderedPositions(): array
    {
        $positions = [];

        // Two steps may share a position, and the front office settles that tie on the
        // code: the listing here has to read the same way round.
        foreach (CheckoutStepQuery::create()->orderByPosition()->orderByCode()->find($this->getPropelConnection()) as $step) {
            $positions[(string) $step->getCode()] = $step->getPosition();
        }

        return $positions;
    }

    private function createStep(string $code, int $position): CheckoutStep
    {
        $step = (new CheckoutStep())
            ->setCode($code)
            ->setActive(1)
            ->setMandatory(0);
        $step->save($this->getPropelConnection());
        $step->setPosition($position)->save($this->getPropelConnection());

        return $step;
    }

    private function stepNamed(string $code): CheckoutStep
    {
        return CheckoutStepQuery::create()->findOneByCode($code, $this->getPropelConnection())
            ?? throw new \RuntimeException(\sprintf('No step "%s" seeded — run bin/test-prepare.', $code));
    }

    /**
     * @return list<string>
     */
    private function sortedCodes(): array
    {
        $codes = [];

        foreach (CheckoutStepQuery::create()->find($this->getPropelConnection()) as $step) {
            $codes[] = (string) $step->getCode();
        }

        sort($codes);

        return $codes;
    }

    private function configuration(): CheckoutStepConfigurationService
    {
        return $this->getService(CheckoutStepConfigurationService::class);
    }
}
