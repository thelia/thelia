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

namespace Thelia\Condition\Implementation;

use Propel\Runtime\ActiveQuery\Criteria;
use Thelia\Condition\Exception\InvalidConditionValueException;
use Thelia\Condition\Exception\UnmatchableConditionException;
use Thelia\Condition\Operators;
use Thelia\Domain\Promotion\Coupon\FacadeInterface;
use Thelia\Domain\Sales\Service\PortfolioResolver;
use Thelia\Model\Customer;
use Thelia\Model\CustomerQuery;
use Thelia\Model\Map\CustomerTableMap;

/**
 * Check a Checkout against its Product number.
 *
 * @author  Franck Allimant <franck@cqfdev.fr>
 */
class ForSomeCustomers extends ConditionAbstract
{
    public const CUSTOMERS_LIST = 'customers';

    public function __construct(
        FacadeInterface $facade,
        private readonly ?PortfolioResolver $portfolioResolver = null,
    ) {
        $this->availableOperators = [
            self::CUSTOMERS_LIST => [
                Operators::IN,
                Operators::OUT,
            ],
        ];

        parent::__construct($facade);
    }

    public function getServiceId(): string
    {
        return 'thelia.condition.for_some_customers';
    }

    public function setValidatorsFromForm(array $operators, array $values): static
    {
        $this->checkComparisonOperatorValue($operators, self::CUSTOMERS_LIST);

        // Use default values if data is not defined.
        if (!isset($operators[self::CUSTOMERS_LIST]) || !isset($values[self::CUSTOMERS_LIST])) {
            $operators[self::CUSTOMERS_LIST] = Operators::IN;
            $values[self::CUSTOMERS_LIST] = [];
        }

        // Be sure that the value is an array, make one if required
        if (!\is_array($values[self::CUSTOMERS_LIST])) {
            $values[self::CUSTOMERS_LIST] = [$values[self::CUSTOMERS_LIST]];
        }

        // Check that at least one product is selected
        if (empty($values[self::CUSTOMERS_LIST])) {
            throw new InvalidConditionValueException(self::class, self::CUSTOMERS_LIST);
        }

        $this->operators = [self::CUSTOMERS_LIST => $operators[self::CUSTOMERS_LIST]];
        // The back-office posts the ids as strings and the comparison is strict: store them as integers.
        $this->values = [self::CUSTOMERS_LIST => array_map(\intval(...), $values[self::CUSTOMERS_LIST])];

        return $this;
    }

    public function isMatching(): bool
    {
        if (!($customer = $this->facade->getCustomer()) instanceof Customer) {
            throw new UnmatchableConditionException(UnmatchableConditionException::getMissingCustomerMessage());
        }

        return $this->conditionValidator->variableOpComparison(
            $customer->getId(),
            $this->operators[self::CUSTOMERS_LIST],
            $this->values[self::CUSTOMERS_LIST],
        );
    }

    public function getName(): string
    {
        return $this->translator->trans(
            'For one or more customers',
            [],
        );
    }

    public function getToolTip(): string
    {
        return $this->translator->trans(
            'The coupon applies to some customers only',
            [],
        );
    }

    public function getSummary(): string
    {
        $i18nOperator = Operators::getI18n(
            $this->translator,
            $this->operators[self::CUSTOMERS_LIST],
        );

        $custIds = $this->values[self::CUSTOMERS_LIST];

        // A sales representative reads the names of their portfolio only.
        $reached = CustomerQuery::create();
        $this->portfolioResolver?->restrictQuery($reached, CustomerTableMap::COL_ID);

        $entries = [];
        /** @var Customer $cust */
        foreach ($reached->findPks($custIds) as $cust) {
            $entries[] = $this->escapeSummaryValue($cust->getLastname())
                .' '.$this->escapeSummaryValue($cust->getFirstname())
                .' ('.$this->escapeSummaryValue($cust->getRef()).')';
        }

        if ($this->portfolioResolver?->isRestricted()) {
            $outside = CustomerQuery::create()->filterById($custIds, Criteria::IN)->count() - \count($entries);

            if ($outside > 0) {
                $entries[] = $this->translator->trans('%count% customer(s) outside your portfolio', ['%count%' => $outside]);
            }
        }

        return $this->translator->trans(
            'Customer is %op% <strong>%customer_list%</strong>',
            [
                '%customer_list%' => implode(', ', $entries),
                '%op%' => $i18nOperator,
            ],
        );
    }

    protected function generateInputs(): array
    {
        return [
            self::CUSTOMERS_LIST => [
                'availableOperators' => $this->availableOperators[self::CUSTOMERS_LIST],
                'value' => '',
                'selectedOperator' => Operators::IN,
            ],
        ];
    }

    public function drawBackOfficeInputs(): string
    {
        return $this->facade->getParser()->render(
            'coupon/condition-fragments/customers-condition.html',
            [
                'operatorSelectHtml' => $this->drawBackOfficeInputOperators(self::CUSTOMERS_LIST),
                'customers_field_name' => self::CUSTOMERS_LIST,
                'values' => $this->values[self::CUSTOMERS_LIST] ?? [],
            ],
        );
    }
}
