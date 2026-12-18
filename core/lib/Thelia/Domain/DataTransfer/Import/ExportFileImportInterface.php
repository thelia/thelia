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

namespace Thelia\Domain\DataTransfer\Import;

/**
 * An import that reads back the file of an export: the back office links each one to the
 * other, so that a merchant exports, edits the file in a spreadsheet, and imports it again.
 * The export must give every mandatory column of the import.
 */
interface ExportFileImportInterface
{
    /**
     * @return string the ref of the export, the id it is declared with in export.xml or in the config.xml of a module
     */
    public function exportRef(): string;
}
