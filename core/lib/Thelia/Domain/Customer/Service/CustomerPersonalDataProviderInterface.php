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

namespace Thelia\Domain\Customer\Service;

use Thelia\Model\Customer;

/**
 * Declares the personal data a module holds about a customer.
 *
 * Implementations are auto-registered: any service implementing this
 * interface is tagged `thelia.customer.personal_data_provider` and is called
 * by CustomerPersonalDataExporter when the data of a customer is exported,
 * by CustomerAnonymizer when that customer is anonymized, and by the deletion
 * of the account (Thelia\Action\Customer::delete()) just before the row goes.
 *
 * Core covers the sections listed in
 * CustomerPersonalDataExporter::CORE_SECTION_NAMES. Everything else — a
 * loyalty balance, a support ticket — belongs to the module that stores it,
 * hence this interface.
 *
 * A stored payment method is not one of them: the core keeps it, in
 * `customer_payment_method`, and a payment module records it through
 * Thelia\Domain\Payment\CustomerPaymentMethodService rather than in a table
 * of its own.
 */
interface CustomerPersonalDataProviderInterface
{
    /**
     * Key under which this provider appears in the exported data.
     *
     * It must not collide with a core section, listed in
     * CustomerPersonalDataExporter::CORE_SECTION_NAMES, nor with another
     * provider: prefer the module code, for instance `loyalty` or
     * `virtual_product_delivery`.
     */
    public function getPersonalDataSectionName(): string;

    /**
     * Personal data held about this customer, in a structure suitable for
     * JSON serialization. Return an empty array when there is nothing.
     *
     * @return array<int|string, mixed>
     */
    public function exportPersonalData(Customer $customer): array;

    /**
     * Neutralizes or deletes the personal data held about this customer.
     *
     * Runs inside the anonymization transaction, or the deletion one: throwing
     * rolls back the whole operation, including what core already did.
     */
    public function anonymizePersonalData(Customer $customer): void;
}
