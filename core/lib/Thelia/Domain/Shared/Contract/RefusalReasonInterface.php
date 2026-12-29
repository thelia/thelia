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

namespace Thelia\Domain\Shared\Contract;

/**
 * A refusal the API names in the "reason" of its error, beside the sentence that explains it.
 */
interface RefusalReasonInterface
{
    /** A stable code, in snake case, whatever the language of the message. */
    public function reason(): string;
}
