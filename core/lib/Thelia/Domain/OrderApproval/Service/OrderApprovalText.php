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

namespace Thelia\Domain\OrderApproval\Service;

/**
 * What a person writes on a request — the comment of the buyer, the reason of a refusal — as it
 * is stored and shown back: plain text, without markup, trimmed, and bounded.
 */
final class OrderApprovalText
{
    public const int MAX_LENGTH = 2000;

    public static function clean(?string $text): ?string
    {
        if (null === $text) {
            return null;
        }

        $plain = trim(html_entity_decode(strip_tags($text), \ENT_QUOTES | \ENT_HTML5, 'UTF-8'));

        return '' === $plain ? null : mb_substr($plain, 0, self::MAX_LENGTH);
    }
}
