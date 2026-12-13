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

namespace Thelia\Core\SharedCache;

use Symfony\Contracts\Service\ResetInterface;

/**
 * Whether the request handed out a CSRF token kept in the session of the visitor: the token of
 * a form whose id is not in `framework.csrf_protection.stateless_token_ids`. The page that holds
 * it is the visitor's own, whatever else it shows: shared, it would hand every other visitor a
 * token their session does not know, and their form would be refused.
 *
 * Told by {@see SessionCsrfTokenStorage}, read by {@see SharedCachePolicy::isShareable()}.
 */
final class SessionCsrfTokens implements ResetInterface
{
    private bool $handedOut = false;

    public function handOut(): void
    {
        $this->handedOut = true;
    }

    public function wereHandedOut(): bool
    {
        return $this->handedOut;
    }

    public function reset(): void
    {
        $this->handedOut = false;
    }
}
