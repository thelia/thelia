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

namespace Thelia\Core\Template\Loop;

use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\ActiveQuery\ModelCriteria;
use Thelia\Core\Template\Element\BaseI18nLoop;
use Thelia\Core\Template\Element\LoopResult;
use Thelia\Core\Template\Element\LoopResultRow;
use Thelia\Core\Template\Element\PropelSearchLoopInterface;
use Thelia\Core\Template\Loop\Argument\Argument;
use Thelia\Core\Template\Loop\Argument\ArgumentCollection;
use Thelia\Model\Map\TaxTableMap;
use Thelia\Model\TaxRuleCountry as TaxRuleCountryModel;
use Thelia\Model\TaxRuleCountryQuery;
use Thelia\Type\EnumType;
use Thelia\Type\TypeCollection;

/**
 * TaxRuleCountry loop.
 *
 * Two functions provided by this loop depending of the attribute `ask` :
 * - `countries` : list all country/state having the same taxes configuration (same tax rule, same taxes, added or compounded alike),
 *   the one asked included
 * - `taxes` : list taxes for this tax rule and country/state
 *
 * Class TaxRuleCountry
 *
 * @author Etienne Roudeix <eroudeix@openstudio.fr>
 *
 * @method int      getCountry()
 * @method int|null getState()
 * @method int      getTaxRule()
 * @method string   getAsk()
 */
class TaxRuleCountry extends BaseI18nLoop implements PropelSearchLoopInterface
{
    protected $taxCountForOriginCountry;
    protected $timestampable = true;

    protected function getArgDefinitions(): ArgumentCollection
    {
        return new ArgumentCollection(
            Argument::createIntTypeArgument('country', null, true),
            new Argument(
                'ask',
                new TypeCollection(
                    new EnumType(['taxes', 'countries']),
                ),
                'taxes',
            ),
            Argument::createIntTypeArgument('tax_rule', null, true),
            Argument::createIntTypeArgument('state'),
        );
    }

    public function buildModelCriteria(): ModelCriteria
    {
        $ask = $this->getAsk();
        $search = TaxRuleCountryQuery::create();

        $country = $this->getCountry();
        $state = $this->getState();
        $taxRule = $this->getTaxRule();

        if ('countries' === $ask) {
            return $search
                ->filterById($this->onePerPlaceTaxedAs((int) $taxRule, (int) $country, null === $state ? null : (int) $state), Criteria::IN)
                ->orderByCountryId(Criteria::ASC)
                ->orderByStateId(Criteria::ASC);
        }

        $search->filterByCountryId($country);
        $search->filterByStateId($state);
        $search->filterByTaxRuleId($taxRule);

        /* manage tax translation */
        $this->configureI18nProcessing(
            $search,
            ['TITLE', 'DESCRIPTION'],
            TaxTableMap::TABLE_NAME,
            'TAX_ID',
        );

        $search->orderByPosition(Criteria::ASC);

        return $search;
    }

    public function parseResults(LoopResult $loopResult): LoopResult
    {
        if ('countries' === $this->getAsk()) {
            /** @var TaxRuleCountryModel $taxRuleCountry */
            foreach ($loopResult->getResultDataCollection() as $taxRuleCountry) {
                $loopResultRow = new LoopResultRow($taxRuleCountry);
                $loopResultRow
                    ->set('TAX_RULE', $taxRuleCountry->getTaxRuleId())
                    ->set('COUNTRY', $taxRuleCountry->getCountryId())
                    ->set('STATE', $taxRuleCountry->getStateId());

                $this->addOutputFields($loopResultRow, $taxRuleCountry);
                $loopResult->addRow($loopResultRow);
            }

            return $loopResult;
        }

        /** @var TaxRuleCountryModel $taxRuleCountry */
        foreach ($loopResult->getResultDataCollection() as $taxRuleCountry) {
            $loopResultRow = new LoopResultRow($taxRuleCountry);
            $loopResultRow
                ->set('TAX_RULE', $taxRuleCountry->getTaxRuleId())
                ->set('COUNTRY', $taxRuleCountry->getCountryId())
                ->set('STATE', $taxRuleCountry->getStateId())
                ->set('TAX', $taxRuleCountry->getTaxId())
                ->set('POSITION', $taxRuleCountry->getPosition())
                ->set('TAX_TITLE', $taxRuleCountry->getVirtualColumn(TaxTableMap::TABLE_NAME.'_i18n_TITLE'))
                ->set(
                    'TAX_DESCRIPTION',
                    $taxRuleCountry->getVirtualColumn(TaxTableMap::TABLE_NAME.'_i18n_DESCRIPTION'),
                );

            $this->addOutputFields($loopResultRow, $taxRuleCountry);
            $loopResult->addRow($loopResultRow);
        }

        return $loopResult;
    }

    /**
     * @return list<int> the id of one row of each country/state where the rule applies the taxes it applies in the one asked
     */
    private function onePerPlaceTaxedAs(int $taxRuleId, int $countryId, ?int $stateId): array
    {
        $rows = TaxRuleCountryQuery::create()
            ->filterByTaxRuleId($taxRuleId)
            ->orderByPosition(Criteria::ASC)
            ->orderById(Criteria::ASC)
            ->find();

        // Two taxes of one position add up, a tax of the next position applies to the price they give:
        // the order of the positions counts, neither their number nor the order within one of them.
        $taxes = [];
        $rowIds = [];

        /** @var TaxRuleCountryModel $row */
        foreach ($rows as $row) {
            $place = $row->getCountryId().'-'.$row->getStateId();
            $taxes[$place][$row->getPosition()][] = $row->getTaxId();
            $rowIds[$place] ??= $row->getId();
        }

        foreach ($taxes as $place => $taxesByPosition) {
            $taxes[$place] = array_values(array_map(static function (array $taxIds): array {
                sort($taxIds);

                return $taxIds;
            }, $taxesByPosition));
        }

        $askedTaxes = $taxes[$countryId.'-'.$stateId] ?? null;

        return null === $askedTaxes ? [] : array_values(array_intersect_key($rowIds, array_filter($taxes, static fn (array $placeTaxes): bool => $placeTaxes === $askedTaxes)));
    }
}
