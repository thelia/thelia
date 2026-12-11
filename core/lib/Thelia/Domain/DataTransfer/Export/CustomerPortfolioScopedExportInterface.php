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
 * An export that can be narrowed to the customers of a sales representative, and to their orders:
 * the portfolio of the administrator who asked for it. ExportHandler::export() hands it the
 * administrator before the file is written; the scope is a value, never read from a session, as
 * a job runs in a worker.
 */
interface CustomerPortfolioScopedExportInterface
{
    /**
     * @param int|null $adminId the administrator whose portfolio bounds the export, or null for no restriction
     *                          (an administrator who is not a sales representative has no portfolio to apply)
     */
    public function restrictToPortfolioOf(?int $adminId): void;
}
