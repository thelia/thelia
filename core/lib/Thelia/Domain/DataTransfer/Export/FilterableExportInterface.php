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

namespace Thelia\Domain\DataTransfer\Export;

/**
 * An export that can be narrowed by the filters of the screen it is launched from (the due payments
 * export takes the ones of the due payments screen). The filters travel with the job, as plain
 * values: an export launched without any, by a schedule or from the console, runs on everything.
 */
interface FilterableExportInterface
{
    /**
     * @param array<string, scalar> $filters by name; a name the export does not know, or a value it cannot read, is left out
     */
    public function filterWith(array $filters): void;
}
