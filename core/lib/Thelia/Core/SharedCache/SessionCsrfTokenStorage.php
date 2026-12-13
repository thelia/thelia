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

use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Security\Csrf\TokenStorage\ClearableTokenStorageInterface;
use Symfony\Component\Security\Csrf\TokenStorage\TokenStorageInterface;

/**
 * The storage of the session-bound CSRF tokens, which tells {@see SessionCsrfTokens} when a token
 * is read or written for the page: the forms of the core (`BaseForm`) and of Symfony both keep
 * their tokens here. The stateless token ids never reach it.
 */
#[AsDecorator('security.csrf.token_storage', onInvalid: ContainerInterface::IGNORE_ON_INVALID_REFERENCE)]
final readonly class SessionCsrfTokenStorage implements ClearableTokenStorageInterface
{
    public function __construct(
        #[AutowireDecorated]
        private TokenStorageInterface $storage,
        private SessionCsrfTokens $tokens,
    ) {
    }

    public function getToken(string $tokenId): string
    {
        $token = $this->storage->getToken($tokenId);
        $this->tokens->handOut();

        return $token;
    }

    public function setToken(string $tokenId, #[\SensitiveParameter] string $token): void
    {
        $this->storage->setToken($tokenId, $token);
        $this->tokens->handOut();
    }

    public function removeToken(string $tokenId): ?string
    {
        return $this->storage->removeToken($tokenId);
    }

    public function hasToken(string $tokenId): bool
    {
        return $this->storage->hasToken($tokenId);
    }

    public function clear(): void
    {
        if ($this->storage instanceof ClearableTokenStorageInterface) {
            $this->storage->clear();
        }
    }
}
