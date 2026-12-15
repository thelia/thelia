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

namespace Thelia\Core\EventListener;

use Symfony\Component\HttpFoundation\Request;
use Thelia\Core\HttpFoundation\Session\Session;

trait SessionGuardTrait
{
    protected function isSessionUsable(Request $request): bool
    {
        if (!$request->hasSession(true) || headers_sent()) {
            return false;
        }

        $session = $request->getSession();

        return $session instanceof Session ? $session->isUsable() : $session->isStarted();
    }
}
