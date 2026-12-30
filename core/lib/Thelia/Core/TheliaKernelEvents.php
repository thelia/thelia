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

namespace Thelia\Core;

/**
 * Class TheliaKernelEvents.
 *
 * @author manuel raynaud <manu@raynaud.io>
 */
final class TheliaKernelEvents
{
    public const string SESSION = 'thelia_kernel.session';

    // -- Kernel Error Message Handle ---------------------------

    public const string THELIA_HANDLE_ERROR = 'thelia_kernel.handle_error';
}
