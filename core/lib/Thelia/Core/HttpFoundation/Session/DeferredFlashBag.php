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

namespace Thelia\Core\HttpFoundation\Session;

use Symfony\Component\HttpFoundation\Session\Flash\FlashBagInterface;

/**
 * The flash messages of a visitor who has no session yet.
 *
 * Every page reads them, and reading them through the session would start one for every
 * visitor. Until the session exists, there is no message to read: reads answer empty. A
 * message added goes to the flash bag of the session, which starts it.
 */
final readonly class DeferredFlashBag implements FlashBagInterface
{
    /**
     * @param \Closure(): FlashBagInterface $flashBag      the flash bag of the session; asking for it starts the session
     * @param \Closure(): bool              $sessionExists whether the session exists by now
     */
    public function __construct(
        private \Closure $flashBag,
        private \Closure $sessionExists,
    ) {
    }

    public function getName(): string
    {
        return $this->flashBag()->getName();
    }

    public function initialize(array &$array): void
    {
        $this->flashBag()->initialize($array);
    }

    public function getStorageKey(): string
    {
        return $this->flashBag()->getStorageKey();
    }

    public function clear(): mixed
    {
        return $this->readable()?->clear() ?? [];
    }

    public function add(string $type, mixed $message): void
    {
        $this->flashBag()->add($type, $message);
    }

    public function set(string $type, string|array $messages): void
    {
        $this->flashBag()->set($type, $messages);
    }

    public function setAll(array $messages): void
    {
        $this->flashBag()->setAll($messages);
    }

    public function peek(string $type, array $default = []): array
    {
        return $this->readable()?->peek($type, $default) ?? $default;
    }

    public function peekAll(): array
    {
        return $this->readable()?->peekAll() ?? [];
    }

    public function get(string $type, array $default = []): array
    {
        return $this->readable()?->get($type, $default) ?? $default;
    }

    public function all(): array
    {
        return $this->readable()?->all() ?? [];
    }

    public function has(string $type): bool
    {
        return $this->readable()?->has($type) ?? false;
    }

    public function keys(): array
    {
        return $this->readable()?->keys() ?? [];
    }

    private function flashBag(): FlashBagInterface
    {
        return ($this->flashBag)();
    }

    private function readable(): ?FlashBagInterface
    {
        return ($this->sessionExists)() ? $this->flashBag() : null;
    }
}
