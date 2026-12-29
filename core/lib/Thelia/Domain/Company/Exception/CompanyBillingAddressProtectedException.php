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

namespace Thelia\Domain\Company\Exception;

/**
 * The address is the one a company is invoiced at: every order of its buyers depends on it, so
 * whoever may change the address may not take it away from the company.
 */
final class CompanyBillingAddressProtectedException extends CompanyException
{
    public static function onDeletion(): self
    {
        return new self('This address is the billing address of a company: choose another one for the company before deleting it.');
    }

    public static function onIdentityChange(): self
    {
        return new self('The name, the registration number and the VAT number of this address are the ones the company is invoiced under: they are changed on the company, not on the address.');
    }
}
