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

namespace Thelia\Tests\Integration\Core\Template;

use Thelia\Core\Template\Loop\LoopExecutor;
use Thelia\Model\Country;
use Thelia\Model\State;
use Thelia\Model\Tax;
use Thelia\Model\TaxRule;
use Thelia\Model\TaxRuleCountry;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;

/**
 * The two readings of the `tax-rule-country` loop: the taxes a rule applies in a country or in
 * one of its states, and the places a rule taxes the same way.
 */
final class TaxRuleCountryLoopTest extends IntegrationTestCase
{
    private FixtureFactory $factory;

    private TaxRule $rule;

    private Tax $first;

    private Tax $second;

    protected function setUp(): void
    {
        parent::setUp();

        $this->factory = $this->createFixtureFactory();
        $this->rule = $this->factory->taxRule(['isDefault' => false]);
        $this->first = $this->factory->tax();
        $this->second = $this->factory->tax();
    }

    public function testTheTaxesOfACountryComeInTheirOrder(): void
    {
        $country = $this->country();
        $state = $this->stateOf($country);
        $this->tax($country, null, [$this->second, $this->first]);
        $this->tax($country, $state, [$this->first]);

        self::assertSame(
            [[$this->second->getId(), ''], [$this->first->getId(), '']],
            $this->read(['country' => $country->getId()], 'TAX', 'STATE'),
        );
        self::assertSame(
            [[$this->first->getId(), $state->getId()]],
            $this->read(['country' => $country->getId(), 'state' => $state->getId()], 'TAX', 'STATE'),
        );
    }

    public function testThePlacesTaxedTheSameWayAreListedOnce(): void
    {
        $asked = $this->country();
        $same = $this->country();
        $state = $this->stateOf($same);
        $otherOrder = $this->country();
        $fewerTaxes = $this->country();
        $otherRule = $this->country();

        $this->tax($asked, null, [$this->first, $this->second]);
        $this->tax($same, null, [$this->first, $this->second]);
        $this->tax($same, $state, [$this->first, $this->second]);
        $this->tax($otherOrder, null, [$this->second, $this->first]);
        $this->tax($fewerTaxes, null, [$this->first]);
        $this->tax($otherRule, null, [$this->first, $this->second], $this->factory->taxRule(['isDefault' => false]));

        $expected = [[$asked->getId(), ''], [$same->getId(), ''], [$same->getId(), $state->getId()]];

        self::assertSame($expected, $this->read(['ask' => 'countries', 'country' => $asked->getId()], 'COUNTRY', 'STATE'));
        self::assertSame($expected, $this->read(['ask' => 'countries', 'country' => $same->getId(), 'state' => $state->getId()], 'COUNTRY', 'STATE'));
    }

    /**
     * Taxes of one position add up, taxes of two positions apply one on the other.
     */
    public function testTaxesAddedAreNotTheSameAsTaxesCompounded(): void
    {
        $added = $this->country();
        $addedInAnotherOrder = $this->country();
        $compounded = $this->country();
        $compoundedFurther = $this->country();

        $this->tax($added, null, [$this->first, $this->second], positions: [1, 1]);
        $this->tax($addedInAnotherOrder, null, [$this->second, $this->first], positions: [2, 2]);
        $this->tax($compounded, null, [$this->first, $this->second], positions: [1, 2]);
        $this->tax($compoundedFurther, null, [$this->first, $this->second], positions: [2, 5]);

        self::assertSame(
            [[$added->getId(), ''], [$addedInAnotherOrder->getId(), '']],
            $this->read(['ask' => 'countries', 'country' => $added->getId()], 'COUNTRY', 'STATE'),
        );
        self::assertSame(
            [[$compounded->getId(), ''], [$compoundedFurther->getId(), '']],
            $this->read(['ask' => 'countries', 'country' => $compounded->getId()], 'COUNTRY', 'STATE'),
        );
    }

    public function testACountryTheRuleDoesNotTaxSharesItsTaxesWithNone(): void
    {
        $this->tax($this->country(), null, [$this->first]);

        self::assertSame([], $this->read(['ask' => 'countries', 'country' => $this->country()->getId()], 'COUNTRY', 'STATE'));
    }

    private function country(): Country
    {
        return $this->factory->country(['isocode' => '999', 'shopCountry' => false]);
    }

    private function stateOf(Country $country): State
    {
        $state = (new State())->setCountryId($country->getId())->setIsocode('TS')->setVisible(1);
        $state->save();

        return $state;
    }

    /**
     * @param list<Tax>      $taxes
     * @param list<int>|null $positions
     */
    private function tax(Country $country, ?State $state, array $taxes, ?TaxRule $rule = null, ?array $positions = null): void
    {
        foreach ($taxes as $index => $tax) {
            (new TaxRuleCountry())
                ->setTaxRuleId(($rule ?? $this->rule)->getId())
                ->setCountryId($country->getId())
                ->setStateId($state?->getId())
                ->setTaxId($tax->getId())
                ->setPosition($positions[$index] ?? $index + 1)
                ->save();
        }
    }

    /**
     * @return list<list<mixed>>
     */
    private function read(array $arguments, string ...$outputs): array
    {
        $found = [];

        foreach ($this->getService(LoopExecutor::class)->execute('tax-rule-country', ['tax_rule' => $this->rule->getId()] + $arguments) as $row) {
            $found[] = array_map($row->get(...), $outputs);
        }

        return $found;
    }
}
