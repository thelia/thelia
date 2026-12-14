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

namespace Thelia\Domain\Taxation\Service;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Thelia\Model\Country;
use Thelia\Model\State;

/**
 * The country, and the state when it has some, whose tax rules price a line.
 */
#[Exclude]
final readonly class TaxationPlace
{
    public function __construct(
        public Country $country,
        public ?State $state = null,
    ) {
    }
}
