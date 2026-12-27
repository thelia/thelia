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

namespace Thelia\Domain\DataTransfer;

/**
 * How often an export or an import reports its progress.
 */
final class DataTransferProgress
{
    /** How many rows are written, or read, between two reports. */
    public const int STEP = 500;
}
