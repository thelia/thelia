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

namespace Thelia\Domain\Reporting\Mailing;

use Thelia\Exception\UserFacingFailure;

/**
 * A report mailing that may not be sent as it stands.
 */
final class ReportMailingRefusedException extends \RuntimeException implements UserFacingFailure
{
}
