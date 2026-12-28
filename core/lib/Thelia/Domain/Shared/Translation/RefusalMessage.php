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

namespace Thelia\Domain\Shared\Translation;

use Thelia\Core\Translation\Translator;

/**
 * The message of a refusal a customer or a merchant reads, in the core catalog and in their
 * language. Without a booted translator (a script, a unit test) the English text is used.
 *
 * @internal
 */
final class RefusalMessage
{
    /**
     * @param array<string, scalar|null> $parameters
     */
    public static function translate(string $message, array $parameters = []): string
    {
        try {
            $translator = Translator::getInstance();
        } catch (\RuntimeException) {
            return strtr($message, array_map(strval(...), $parameters));
        }

        return $translator->trans($message, $parameters);
    }
}
