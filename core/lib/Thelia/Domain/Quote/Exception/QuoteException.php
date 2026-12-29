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

namespace Thelia\Domain\Quote\Exception;

use Thelia\Domain\Shared\Contract\RefusalReasonInterface;

/**
 * A quote operation the shop refuses.
 *
 * The message is a sentence of the core, translated where it is shown; reason() is the stable
 * code an API or a screen answers with, and does not depend on the language.
 */
abstract class QuoteException extends \RuntimeException implements RefusalReasonInterface
{
    abstract public function reason(): string;
}
