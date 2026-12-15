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

namespace Thelia\Form;

use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Thelia\Core\Translation\Translator;
use Thelia\Domain\Promotion\Coupon\Service\CouponSaleUnitScope;
use Thelia\Model\CouponQuery;

/**
 * Class CouponCode.
 *
 * Manage how a coupon is entered by a customer
 *
 * @author  Guillaume MOREL <gmorel@openstudio.fr>
 */
class CouponCode extends BaseForm
{
    protected function buildForm(): void
    {
        $this->formBuilder
            ->add(
                'coupon-code',
                TextType::class,
                [
                    'required' => true,
                    'constraints' => [
                        new NotBlank(),
                        new Callback($this->verifyExistingCode(...)),
                    ],
                ],
            );
    }

    public function verifyExistingCode($value, ExecutionContextInterface $context): void
    {
        // A code names a promotion of the sale unit the cart is priced for, or a national one:
        // the code of another unit is unknown here.
        $coupon = CouponQuery::create()->findOneByCodeForSaleUnit((string) $value, CouponSaleUnitScope::current());

        if (null === $coupon) {
            $context->addViolation(Translator::getInstance()->trans('This coupon does not exists'));
        }
    }

    public static function getName(): string
    {
        return 'thelia_coupon_code';
    }
}
