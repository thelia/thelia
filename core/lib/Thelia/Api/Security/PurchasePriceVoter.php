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

namespace Thelia\Api\Security;

use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Core\Security\SecurityContext;
use Thelia\Model\Admin;

/**
 * Whether the administrator may see, or write, the purchase prices and the margins. The right
 * on the suppliers opens their screens and their API; the prices they hold need this one too,
 * so a profile can manage the suppliers without ever seeing what the shop pays.
 */
final class PurchasePriceVoter extends Voter
{
    public const VIEW = 'THELIA_PURCHASE_PRICE_VIEW';

    public const UPDATE = 'THELIA_PURCHASE_PRICE_UPDATE';

    private const array ACCESSES = [
        self::VIEW => AccessManager::VIEW,
        self::UPDATE => AccessManager::UPDATE,
    ];

    private int $withheld = 0;

    public function __construct(private readonly SecurityContext $securityContext)
    {
    }

    /**
     * Runs the work with the purchase prices refused to everyone, whatever the current token: for
     * what leaves the shop or is kept for other readers, such as the body of a webhook, which must
     * not depend on who triggered it.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public function whileWithheld(callable $work): mixed
    {
        ++$this->withheld;

        try {
            return $work();
        } finally {
            --$this->withheld;
        }
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return isset(self::ACCESSES[$attribute]);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        if ($this->withheld > 0) {
            return false;
        }

        $admin = $token->getUser();

        if (!$admin instanceof Admin) {
            return false;
        }

        return $this->securityContext->isUserGranted(['ADMIN'], [AdminResources::PURCHASE_PRICE], [], [self::ACCESSES[$attribute]], $admin);
    }
}
