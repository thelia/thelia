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

namespace Thelia\Domain\Taxation\Enum;

use Thelia\Model\ConfigQuery;

/**
 * Which country's VAT a sale to a consumer of the European Union carries.
 *
 * PER_COUNTRY_RULES is the default and is what Thelia has always done: a sale is
 * taxed with the rates the tax rules hold for the country it is delivered to. The
 * two other values are a declaration the merchant makes to the tax office, so they
 * are opt-in: an upgrade must never change the VAT of an order on its own.
 */
enum VatRegime: string
{
    /** The tax rules of the delivery country, whatever the shop declares. */
    case PER_COUNTRY_RULES = 'per_country_rules';

    /** Under the distance selling threshold: a consumer of another member state pays the VAT of the shop's country. */
    case NATIONAL = 'national';

    /** One-stop shop: a consumer of another member state pays the VAT of their own country. */
    case ONE_STOP_SHOP = 'one_stop_shop';

    public const CONFIG_KEY = 'vat_regime';

    /**
     * The regime the shop configured, PER_COUNTRY_RULES when the variable is unset
     * or holds a value this version does not know.
     */
    public static function fromShopConfiguration(): self
    {
        return self::tryFrom((string) ConfigQuery::read(self::CONFIG_KEY, self::PER_COUNTRY_RULES->value))
            ?? self::PER_COUNTRY_RULES;
    }

    /**
     * Whether the regime looks at the European Union at all. Under the per country
     * rules, a line is taxed where it is delivered and nothing else is consulted.
     */
    public function followsTheUnionRules(): bool
    {
        return self::PER_COUNTRY_RULES !== $this;
    }
}
