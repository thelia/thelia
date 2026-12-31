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
use Propel\Runtime\Exception\PropelException;
use Thelia\Core\Template\Element\BaseLoop;
use Thelia\Core\Template\Element\LoopResult;
use Thelia\Core\Template\Element\LoopResultRow;
use Thelia\Core\Template\Element\PropelSearchLoopInterface;
use Thelia\Core\Template\Element\SearchLoopInterface;
use Thelia\Core\Template\Loop\Argument\Argument;
use Thelia\Core\Template\Loop\Argument\ArgumentCollection;
use Thelia\Domain\Taxation\TaxEngine\TaxCalculatorResolverTrait;
use Thelia\Model\AdminQuery;
use Thelia\Model\CustomerGroupQuery;
use Thelia\Model\CustomerQuery;
use Thelia\Model\Map\CustomerTableMap;
use Thelia\Model\Map\OrderAddressTableMap;
use Thelia\Model\OrderAddressQuery;
use Thelia\Model\OrderQuery;
use Thelia\Type\AnyListType;
use Thelia\Type\EnumListType;
use Thelia\Type\EnumType;
use Thelia\Type\IntListType;
use Thelia\Type\IntType;
use Thelia\Type\TypeCollection;

/**
 * @author Franck Allimant <franck@cqfdev.fr>
 * @author Etienne Roudeix <eroudeix@openstudio.fr>
 *
 * @method int[]|null    getId()
 * @method int[]|null    getRef()
 * @method int[]|null    getInvoiceRef()
 * @method int[]|null    getDeliveryRef()
 * @method int[]|null    getTransactionRef()
 * @method string|null   getCustomer()
 * @method string[]|null getStatus()
 * @method int[]|null    getExcludeStatus()
 * @method string[]|null getStatusCode()
 * @method string[]|null getExcludeStatusCode()
 * @method string[]|null getOrder()
 * @method bool|null     getWithPrevNextInfo()
 */
class Order extends BaseLoop implements SearchLoopInterface, PropelSearchLoopInterface
{
    use TaxCalculatorResolverTrait;

    protected $countable = true;
    protected $timestampable = true;
    protected $versionable = false;

    protected function getArgDefinitions(): ArgumentCollection
    {
        return new ArgumentCollection(
            Argument::createIntListTypeArgument('id'),
            Argument::createAnyListTypeArgument('ref'),
            Argument::createAnyListTypeArgument('invoice_ref'),
            Argument::createAnyListTypeArgument('delivery_ref'),
            Argument::createAnyListTypeArgument('transaction_ref'),
            Argument::createBooleanTypeArgument('with_prev_next_info', false),
            new Argument(
                'customer',
                new TypeCollection(
                    new IntType(),
                    new EnumType(['current', '*']),
                ),
                'current',
            ),
            new Argument(
                'status',
                new TypeCollection(
                    new IntListType(),
                    new EnumType(['*']),
                ),
            ),
            Argument::createIntListTypeArgument('exclude_status'),
            new Argument(
                'status_code',
                new TypeCollection(
                    new AnyListType(),
                    new EnumType(['*']),
                ),
            ),
            Argument::createAnyListTypeArgument('exclude_status_code'),
            new Argument(
                'order',
                new TypeCollection(
                    new EnumListType(
                        [
                            'id', 'id-reverse',
                            'reference', 'reference-reverse',
                            'create-date', 'create-date-reverse',
                            'invoice-date', 'invoice-date-reverse',
                            'company', 'company-reverse',
                            'customer-name', 'customer-name-reverse',
                            'status', 'status-reverse',
                        ],
                    ),
                ),
                'create-date-reverse',
            ),
        );
    }

    public function getSearchIn(): array
    {
        return [
            'ref',
            'invoice_ref',
            'delivery_ref',
            'transaction_ref',
            'customer_ref',
            'customer_firstname',
            'customer_lastname',
            'customer_email',
        ];
    }

    /**
     * @throws PropelException
     */
    public function doSearch(ModelCriteria $search, $searchTerm, $searchIn, $searchCriteria): void
    {
        $search->_and();

        foreach ($searchIn as $index => $searchInElement) {
            if ($index > 0) {
                $search->_or();
            }

            switch ($searchInElement) {
                case 'ref':
                    $search->filterByRef($searchTerm, $searchCriteria);
                    break;
                case 'invoice_ref':
                    $search->filterByInvoiceRef($searchTerm, $searchCriteria);
                    break;
                case 'delivery_ref':
                    $search->filterByDeliveryRef($searchTerm, $searchCriteria);
                    break;
                case 'transaction_ref':
                    $search->filterByTransactionRef($searchTerm, $searchCriteria);
                    break;
                case 'customer_ref':
                    $search->filterByCustomer(
                        CustomerQuery::create()->filterByRef($searchTerm, $searchCriteria)->find(),
                    );
                    break;
                case 'customer_firstname':
                    $search->filterByOrderAddressRelatedByInvoiceOrderAddressId(
                        OrderAddressQuery::create()->filterByFirstname($searchTerm, $searchCriteria)->find(),
                    );
                    $search->_or();
                    $search->filterByOrderAddressRelatedByDeliveryOrderAddressId(
                        OrderAddressQuery::create()->filterByFirstname($searchTerm, $searchCriteria)->find(),
                    );
                    break;
                case 'customer_lastname':
                    $search->filterByOrderAddressRelatedByInvoiceOrderAddressId(
                        OrderAddressQuery::create()->filterByLastname($searchTerm, $searchCriteria)->find(),
                    );
                    $search->_or();
                    $search->filterByOrderAddressRelatedByDeliveryOrderAddressId(
                        OrderAddressQuery::create()->filterByLastname($searchTerm, $searchCriteria)->find(),
                    );
                    break;
                case 'customer_email':
                    $search->filterByCustomer(
                        CustomerQuery::create()->filterByEmail($searchTerm, $searchCriteria)->find(),
                    );
                    break;
            }
        }
    }

    public function buildModelCriteria(): ModelCriteria
    {
        $search = OrderQuery::create();

        if (null !== $id = $this->getId()) {
            $search->filterById($id, Criteria::IN);
        }

        if (null !== $ref = $this->getRef()) {
            $search->filterByRef($ref, Criteria::IN);
        }

        if (null !== $ref = $this->getDeliveryRef()) {
            $search->filterByDeliveryRef($ref, Criteria::IN);
        }

        if (null !== $ref = $this->getInvoiceRef()) {
            $search->filterByInvoiceRef($ref, Criteria::IN);
        }

        if (null !== $ref = $this->getTransactionRef()) {
            $search->filterByTransactionRef($ref, Criteria::IN);
        }

        $customer = $this->getCustomer();

        if ('current' === $customer) {
            $currentCustomer = $this->securityContext->getCustomerUser();

            if (null === $currentCustomer) {
                // Nobody is logged in: there is no current customer to read.
                return $search->where('1 <> 1');
            }

            $search->filterByCustomerId($currentCustomer->getId(), Criteria::EQUAL);
        } elseif ('*' !== $customer) {
            $search->filterByCustomerId($customer, Criteria::EQUAL);
        }

        $status = $this->getStatus();

        if (null !== $status && '*' !== $status) {
            $search->filterByStatusId($status, Criteria::IN);
        }

        if (null !== $excludeStatus = $this->getExcludeStatus()) {
            $search->filterByStatusId($excludeStatus, Criteria::NOT_IN);
        }

        $statusCode = $this->getStatusCode();

        if (null !== $statusCode && '*' !== $statusCode) {
            $search
                ->useOrderStatusQuery()
                ->filterByCode($statusCode, Criteria::IN)
                ->endUse();
        }

        if (null !== $excludeStatusCode = $this->getExcludeStatusCode()) {
            $search
                ->useOrderStatusQuery()
                ->filterByCode($excludeStatusCode, Criteria::NOT_IN)
                ->endUse();
        }

        $orderers = $this->getOrder();

        foreach ($orderers as $orderer) {
            switch ($orderer) {
                case 'id':
                    $search->orderById(Criteria::ASC);
                    break;
                case 'id-reverse':
                    $search->orderById(Criteria::DESC);
                    break;
                case 'reference':
                    $search->orderByRef(Criteria::ASC);
                    break;
                case 'reference-reverse':
                    $search->orderByRef(Criteria::DESC);
                    break;
                case 'create-date':
                    $search->orderByCreatedAt(Criteria::ASC);
                    break;
                case 'create-date-reverse':
                    $search->orderByCreatedAt(Criteria::DESC);
                    break;
                case 'invoice-date':
                    $search->orderByInvoiceDate(Criteria::ASC);
                    break;
                case 'invoice-date-reverse':
                    $search->orderByInvoiceDate(Criteria::DESC);
                    break;
                case 'status':
                    $search->orderByStatusId(Criteria::ASC);
                    break;
                case 'status-reverse':
                    $search->orderByStatusId(Criteria::DESC);
                    break;
                case 'company':
                    $search
                        ->joinOrderAddressRelatedByDeliveryOrderAddressId()
                        ->withColumn(OrderAddressTableMap::COL_COMPANY, 'company')
                        ->orderBy('company', Criteria::ASC);
                    break;
                case 'company-reverse':
                    $search
                        ->joinOrderAddressRelatedByDeliveryOrderAddressId()
                        ->withColumn(OrderAddressTableMap::COL_COMPANY, 'company')
                        ->orderBy('company', Criteria::DESC);
                    break;
                case 'customer-name':
                    $search
                        ->joinCustomer()
                        ->withColumn(CustomerTableMap::COL_FIRSTNAME, 'firstname')
                        ->withColumn(CustomerTableMap::COL_LASTNAME, 'lastname')
                        ->orderBy('lastname', Criteria::ASC)
                        ->orderBy('firstname', Criteria::ASC);
                    break;
                case 'customer-name-reverse':
                    $search
                        ->joinCustomer()
                        ->withColumn(CustomerTableMap::COL_FIRSTNAME, 'firstname')
                        ->withColumn(CustomerTableMap::COL_LASTNAME, 'lastname')
                        ->orderBy('lastname', Criteria::DESC)
                        ->orderBy('firstname', Criteria::DESC);
                    break;
            }
        }

        return $search;
    }

    /**
     * The codes the groups of the page have now, read in one query. The code is not
     * frozen on the order, only the group id is: a group renamed shows its new code on
     * every order it was applied to.
     *
     * @return array<int, string>
     */
    private function customerGroupCodesOf(LoopResult $loopResult): array
    {
        $groupIds = [];

        /** @var \Thelia\Model\Order $order */
        foreach ($loopResult->getResultDataCollection() as $order) {
            if (null !== $order->getCustomerGroupId()) {
                $groupIds[$order->getCustomerGroupId()] = $order->getCustomerGroupId();
            }
        }

        if ([] === $groupIds) {
            return [];
        }

        $codes = [];

        foreach (CustomerGroupQuery::create()->filterById($groupIds, Criteria::IN)->find() as $group) {
            $codes[$group->getId()] = $group->getCode();
        }

        return $codes;
    }

    /**
     * The names of the administrators who placed the orders of the page on behalf of their
     * customers, in one query. An administrator deleted since has no name.
     *
     * @return array<int, string> the first and last name by administrator id
     */
    private function placedByNamesOf(LoopResult $loopResult): array
    {
        $adminIds = [];

        /** @var \Thelia\Model\Order $order */
        foreach ($loopResult->getResultDataCollection() as $order) {
            if (null !== $order->getPlacedByAdminId()) {
                $adminIds[$order->getPlacedByAdminId()] = $order->getPlacedByAdminId();
            }
        }

        if ([] === $adminIds) {
            return [];
        }

        $names = [];

        foreach (AdminQuery::create()->filterById($adminIds, Criteria::IN)->find() as $admin) {
            $names[$admin->getId()] = trim($admin->getFirstname().' '.$admin->getLastname());
        }

        return $names;
    }

    /**
     * @throws PropelException
     */
    public function parseResults(LoopResult $loopResult): LoopResult
    {
        $customerGroupCodes = $this->customerGroupCodesOf($loopResult);
        $placedByNames = $this->placedByNamesOf($loopResult);

        /** @var \Thelia\Model\Order $order */
        foreach ($loopResult->getResultDataCollection() as $order) {
            $itemsTax = 0;
            $amount = $order->getTotalAmount();
            $itemsAmount = $order->getTotalAmount($itemsTax, false, false);

            $discountWithoutTax = $order->getUntaxedDiscount();

            $hasVirtualDownload = $order->hasVirtualProductWithDocument();

            $loopResultRow = new LoopResultRow($order);
            $loopResultRow
                ->set('ID', $order->getId())
                ->set('REF', $order->getRef())
                ->set('CUSTOMER', $order->getCustomerId())
                ->set('DELIVERY_ADDRESS', $order->getDeliveryOrderAddressId())
                ->set('INVOICE_ADDRESS', $order->getInvoiceOrderAddressId())
                ->set('INVOICE_DATE', $order->getInvoiceDate())
                ->set('DUE_DATE', $order->getDueDate())
                ->set('CURRENCY', $order->getCurrencyId())
                ->set('CURRENCY_RATE', $order->getCurrencyRate())
                ->set('TRANSACTION_REF', $order->getTransactionRef())
                ->set('DELIVERY_REF', $order->getDeliveryRef())
                // Printed on the picking list and the delivery note, never on the invoice.
                ->set('GIFT_MESSAGE', $order->getGiftMessage())
                // The day and the hours the buyer asked for, as Y-m-d and H:i: the documents
                // format them in their own language. Null when the carrier offered no date.
                ->set('DELIVERY_DATE', $order->getDeliveryDate('Y-m-d'))
                ->set('DELIVERY_SLOT_START', $order->getDeliverySlotStart('H:i'))
                ->set('DELIVERY_SLOT_END', $order->getDeliverySlotEnd('H:i'))
                ->set('INVOICE_REF', $order->getInvoiceRef())
                ->set('VIRTUAL', $hasVirtualDownload)
                ->set('POSTAGE', $order->getPostage())
                ->set('POSTAGE_TAX', $order->getPostageTax())
                ->set('POSTAGE_UNTAXED', $order->getUntaxedPostage())
                ->set('POSTAGE_TAX_RULE_TITLE', $order->getPostageTaxRuleTitle())
                ->set('PAYMENT_MODULE', $order->getPaymentModuleId())
                ->set('PAYMENT_MODULE_TITLE', $order->getPaymentModuleTitle())
                ->set('DELIVERY_MODULE', $order->getDeliveryModuleId())
                ->set('DELIVERY_MODULE_TITLE', $order->getDeliveryModuleTitle())
                ->set('STATUS', $order->getStatusId())
                ->set('STATUS_CODE', $order->getOrderStatus()->getCode())
                ->set('LANG', $order->getLangId())
                ->set('DISCOUNT', $order->getDiscount())
                ->set('DISCOUNT_WITHOUT_TAX', $discountWithoutTax)
                ->set('DISCOUNT_TAX', $order->getDiscount() - $discountWithoutTax)
                ->set('CUSTOMER_DISCOUNT_RATE', (float) $order->getCustomerDiscountRate())
                // Frozen on the order: the group id, the rate and the taxed or untaxed display; NULL id once
                // the group is deleted. The code is read on the group as it is now: NULL once it is deleted,
                // another one if the group was renamed.
                ->set('CUSTOMER_GROUP_ID', $order->getCustomerGroupId())
                ->set('CUSTOMER_GROUP_CODE', $customerGroupCodes[$order->getCustomerGroupId() ?? 0] ?? null)
                ->set('CUSTOMER_GROUP_DISCOUNT_RATE', (float) $order->getCustomerGroupDiscountRate())
                ->set('CUSTOMER_GROUP_DISPLAY_TAXED_PRICE', (bool) $order->getCustomerGroupDisplayTaxedPrice())
                // The administrator who placed the order on behalf of the customer, none when the customer placed it.
                ->set('PLACED_BY_ADMIN_ID', $order->getPlacedByAdminId())
                ->set('PLACED_BY_ADMIN_NAME', $placedByNames[$order->getPlacedByAdminId() ?? 0] ?? null)
                ->set('TOTAL_ITEMS_TAX', $itemsTax)
                ->set('TOTAL_ITEMS_AMOUNT', $itemsAmount - $itemsTax)
                ->set('TOTAL_TAXED_ITEMS_AMOUNT', $itemsAmount)
                // The articles alone: TOTAL_ITEMS_AMOUNT counts the service lines (a gift wrapping) in.
                ->set('TOTAL_GOODS_AMOUNT', $order->getTotalGoodsWithoutTaxes())
                ->set('TOTAL_TAXED_GOODS_AMOUNT', $order->getTotalGoodsWithTaxes())
                // The recap of an order without tax: the goods once the discount is off, the postage
                // (POSTAGE_UNTAXED), then TOTAL_AMOUNT, TOTAL_TAX and TOTAL_TAXED_AMOUNT. Each one is
                // read through the method of the model the API reads, to the cent, so that
                // TOTAL_AMOUNT + TOTAL_TAX = TOTAL_TAXED_AMOUNT and the loop and the API agree.
                ->set('TOTAL_AMOUNT_AFTER_DISCOUNT', $order->getTotalAmountWithoutTaxesAfterDiscount())
                ->set('TOTAL_TAXED_AMOUNT_AFTER_DISCOUNT', $order->getTotalAmountWithTaxesAfterDiscount())
                ->set('TOTAL_TAX', $order->getTotalTaxAmount())
                ->set('TOTAL_AMOUNT', $order->getTotalAmountWithoutTaxesWithShipping())
                ->set('TOTAL_TAXED_AMOUNT', $amount)
                ->set('WEIGHT', $order->getWeight())
                ->set('HAS_PAID_STATUS', $order->isPaid())
                ->set('IS_PAID', $order->isPaid(false))
                ->set('IS_CANCELED', $order->isCancelled())
                ->set('IS_NOT_PAID', $order->isNotPaid())
                ->set('IS_SENT', $order->isSent())
                ->set('IS_PROCESSING', $order->isProcessing());

            if ($this->getWithPrevNextInfo()) {
                // Find previous and next category
                $previousQuery = OrderQuery::create()
                    ->filterById($order->getId(), Criteria::LESS_THAN)
                    ->filterByStatusId($order->getStatusId(), Criteria::EQUAL);

                $previous = $previousQuery
                    ->orderById(Criteria::DESC)
                    ->findOne();

                $nextQuery = OrderQuery::create()
                    ->filterById($order->getId(), Criteria::GREATER_THAN)
                    ->filterByStatusId($order->getStatusId(), Criteria::EQUAL);

                $next = $nextQuery
                    ->orderById(Criteria::ASC)
                    ->findOne();

                $loopResultRow
                    ->set('HAS_PREVIOUS', null !== $previous ? 1 : 0)
                    ->set('HAS_NEXT', null !== $next ? 1 : 0)
                    ->set('PREVIOUS', null !== $previous ? $previous->getId() : -1)
                    ->set('NEXT', null !== $next ? $next->getId() : -1);
            }

            $this->addOutputFields($loopResultRow, $order);

            $loopResult->addRow($loopResultRow);
        }

        return $loopResult;
    }
}
