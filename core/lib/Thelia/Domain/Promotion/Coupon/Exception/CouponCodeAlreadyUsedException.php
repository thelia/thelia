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

namespace Thelia\Domain\Promotion\Coupon\Exception;

/**
 * A code names one promotion per sale unit, and one national promotion: a second
 * promotion of the same code in the same scope is refused. The same code on two
 * sale units, or on a unit and nationally, is two promotions and is accepted.
 */
class CouponCodeAlreadyUsedException extends \RuntimeException
{
    public function __construct(
        private readonly string $couponCode,
        private readonly ?int $saleUnitId,
    ) {
        parent::__construct(null === $saleUnitId
            ? \sprintf('The code "%s" is already the code of a national promotion.', $couponCode)
            : \sprintf('The code "%s" is already the code of a promotion of the sale unit %d.', $couponCode, $saleUnitId));
    }

    public function getCouponCode(): string
    {
        return $this->couponCode;
    }

    public function getSaleUnitId(): ?int
    {
        return $this->saleUnitId;
    }
}
