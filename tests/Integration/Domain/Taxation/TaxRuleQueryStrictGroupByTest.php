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

namespace Thelia\Tests\Integration\Domain\Taxation;

use Thelia\Model\Country;
use Thelia\Model\State;
use Thelia\Model\Tax;
use Thelia\Model\TaxRule;
use Thelia\Model\TaxRuleCountry;
use Thelia\Model\TaxRuleQuery;
use Thelia\Test\IntegrationTestCase;

/**
 * The taxes of a rule are read on a session that may keep ONLY_FULL_GROUP_BY
 * (the kernel only removes it when the server lets it): the read must never
 * rely on a GROUP BY over columns it does not aggregate.
 */
final class TaxRuleQueryStrictGroupByTest extends IntegrationTestCase
{
    private string $originalSqlMode = '';

    protected function setUp(): void
    {
        parent::setUp();

        $connection = $this->getPropelConnection();
        $this->originalSqlMode = (string) $connection->query('SELECT @@SESSION.sql_mode')->fetchColumn();
        $connection->exec("SET SESSION sql_mode = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'");

        TaxRuleQuery::resetCache();
    }

    protected function tearDown(): void
    {
        TaxRuleQuery::resetCache();
        $this->getPropelConnection()->exec(\sprintf("SET SESSION sql_mode = '%s'", addslashes($this->originalSqlMode)));

        parent::tearDown();
    }

    public function testCountryRuleKeepsOneRowPerTaxInPositionOrder(): void
    {
        [$taxRule, $country, $first, $second] = $this->createRuleWithTwoTaxes();

        $taxes = TaxRuleQuery::create()->getTaxCalculatorCollection($taxRule, $country);

        // $first is listed twice (positions 3 then 1): it is kept once, at its lowest position.
        self::assertSame([$first->getId(), $second->getId()], $this->taxIds($taxes));
    }

    public function testStateWithoutRowsFallsBackToTheCountryRows(): void
    {
        [$taxRule, $country, $first, $second] = $this->createRuleWithTwoTaxes();
        $otherState = $this->createState($country, 'ZZ');

        $taxes = TaxRuleQuery::create()->getTaxCalculatorCollection($taxRule, $country, $otherState);

        self::assertSame([$first->getId(), $second->getId()], $this->taxIds($taxes));
    }

    public function testStateWithItsOwnRowsGetsTheTaxesOfThoseRows(): void
    {
        [$taxRule, $country] = $this->createRuleWithTwoTaxes();
        $state = $this->createState($country, 'XS');
        $stateTax = $this->createFixtureFactory()->tax(['title' => 'State', 'requirements' => ['percent' => '8']]);
        $this->createRule($taxRule, $country, $stateTax, 1, $state);

        $taxes = TaxRuleQuery::create()->getTaxCalculatorCollection($taxRule, $country, $state);

        self::assertSame([$stateTax->getId()], $this->taxIds($taxes));
    }

    /**
     * @return array{TaxRule, Country, Tax, Tax}
     */
    private function createRuleWithTwoTaxes(): array
    {
        $factory = $this->createFixtureFactory();
        $taxRule = $factory->taxRule(['isDefault' => false]);
        $country = $factory->country(['isocode' => '998', 'isoalpha2' => 'XA', 'isoalpha3' => 'XXA']);
        $first = $factory->tax(['title' => 'First', 'requirements' => ['percent' => '20']]);
        $second = $factory->tax(['title' => 'Second', 'requirements' => ['percent' => '5']]);

        $this->createRule($taxRule, $country, $second, 2);
        $this->createRule($taxRule, $country, $first, 3);
        $this->createRule($taxRule, $country, $first, 1);

        return [$taxRule, $country, $first, $second];
    }

    private function createState(Country $country, string $isocode): State
    {
        $state = new State();
        $state->setCountryId($country->getId());
        $state->setIsocode($isocode);
        $state->setVisible(1);
        $state->setLocale('en_US');
        $state->setTitle('State '.$isocode);
        $state->save($this->getPropelConnection());

        return $state;
    }

    private function createRule(TaxRule $taxRule, Country $country, Tax $tax, int $position, ?State $state = null): void
    {
        (new TaxRuleCountry())
            ->setTaxRuleId($taxRule->getId())
            ->setCountryId($country->getId())
            ->setStateId($state?->getId())
            ->setTaxId($tax->getId())
            ->setPosition($position)
            ->save($this->getPropelConnection());
    }

    /**
     * @return list<int>
     */
    private function taxIds(iterable $taxes): array
    {
        $ids = [];
        foreach ($taxes as $tax) {
            $ids[] = $tax->getId();
        }

        return $ids;
    }
}
