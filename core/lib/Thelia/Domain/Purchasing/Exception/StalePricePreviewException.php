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

namespace Thelia\Domain\Purchasing\Exception;

/**
 * A bulk pricing whose preview no longer matches what it would write: a cost, a price or the
 * selection changed between the preview and its application. Nothing is written; the message
 * is meant for the administrator, who runs the preview again.
 */
final class StalePricePreviewException extends \RuntimeException
{
}
