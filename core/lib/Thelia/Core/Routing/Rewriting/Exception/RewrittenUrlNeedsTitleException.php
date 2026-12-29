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

namespace Thelia\Core\Routing\Rewriting\Exception;

/**
 * A language was given to an object without the title its rewritten url is built from.
 */
class RewrittenUrlNeedsTitleException extends \RuntimeException
{
    public function __construct(public readonly string $locale)
    {
        parent::__construct('Impossible to create an url if title is null');
    }
}
