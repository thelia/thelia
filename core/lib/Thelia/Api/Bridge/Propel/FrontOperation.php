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

namespace Thelia\Api\Bridge\Propel;

use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Operation;

/**
 * Whether an operation is one of the storefront ("/front/..."), as opposed to the admin ones:
 * what the query extensions and the filters that hide the catalog from a visitor ask first.
 */
final class FrontOperation
{
    /**
     * Context flag of a read a template or a service makes in-process, through
     * DataAccessService::resources(): the shop asks for itself, not a caller of the API.
     */
    public const string IN_PROCESS_READ = 'thelia_in_process_read';

    private const string URI_PREFIX = '/front/';

    public static function isFront(?Operation $operation): bool
    {
        return $operation instanceof HttpOperation && str_starts_with((string) $operation->getUriTemplate(), self::URI_PREFIX);
    }

    /**
     * Whether a front operation answers a caller of the API, anybody then, as opposed to a
     * read the shop makes in-process to render a page.
     *
     * @param array<string, mixed> $context
     */
    public static function isPublicRead(?Operation $operation, array $context): bool
    {
        return self::isFront($operation) && true !== ($context[self::IN_PROCESS_READ] ?? false);
    }
}
