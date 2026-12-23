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

namespace Thelia\Domain\Customer\Validator;

use Symfony\Component\Validator\Constraint;

/**
 * A customer password meets {@see \Thelia\Domain\Customer\Service\CustomerPasswordRule}.
 * An empty value is left to NotBlank.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
final class CustomerPassword extends Constraint
{
}
