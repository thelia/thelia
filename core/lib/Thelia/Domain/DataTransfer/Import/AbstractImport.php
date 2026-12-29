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

use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\Translation\TranslatableMessage;
use Thelia\Core\Translation\Translator;
use Thelia\Domain\DataTransfer\Exception\MissingColumnsException;
use Thelia\Model\Lang;

/**
 * Class AbstractImport.
 *
 * @author Jérôme Billiras <jbilliras@openstudio.fr>
 */
abstract class AbstractImport implements \Iterator
{
    private const float LARGEST_STORABLE_NUMBER = 1e10;

    private ?array $data = null;
    protected File $file;
    protected Lang $language;
    protected array $mandatoryColumns = [];
    protected array $optionalColumns = [];
    protected int $importedRows = 0;

    #[\ReturnTypeWillChange]
    public function current(): mixed
    {
        return current($this->data);
    }

    #[\ReturnTypeWillChange]
    public function key(): int|string|null
    {
        return key($this->data);
    }

    public function next(): void
    {
        next($this->data);
    }

    public function rewind(): void
    {
        reset($this->data);
    }

    public function valid(): bool
    {
        return null !== key($this->data);
    }

    /**
     * Get data.
     *
     * @return array Parsed data
     */
    public function getData(): array
    {
        return $this->data;
    }

    /**
     * Set data.
     *
     * @param array $data Parsed data
     *
     * @return $this Return $this, allow chaining
     */
    public function setData(array $data)
    {
        $this->data = $data;

        return $this;
    }

    /**
     * Get file.
     */
    public function getFile(): File
    {
        return $this->file;
    }

    /**
     * Set file.
     *
     * @return $this Return $this, allow chaining
     */
    public function setFile(File $file)
    {
        $this->file = $file;

        return $this;
    }

    /**
     * Get language.
     *
     * @return Lang A language model
     */
    public function getLang(): Lang
    {
        return $this->language;
    }

    /**
     * Set language.
     *
     * @param Lang|null $language A language model, the default language of the shop when null
     *
     * @return $this Return $this, allow chaining
     */
    public function setLang(?Lang $language = null)
    {
        $this->language = $language ?? Lang::getDefaultLanguage();

        return $this;
    }

    /**
     * Get mandatory columns.
     *
     * @return array Columns the imported file must provide
     */
    public function getMandatoryColumns(): array
    {
        return $this->mandatoryColumns;
    }

    /**
     * Get optional columns.
     *
     * @return array Columns the import handles when they are provided
     */
    public function getOptionalColumns(): array
    {
        return $this->optionalColumns;
    }

    /**
     * Get the columns advertised as the expected file structure, mandatory ones first.
     * Imports computing their columns at runtime may override this.
     *
     * @return array Column names, without duplicates
     */
    public function getTemplateColumns(): array
    {
        return array_values(array_unique(array_merge($this->getMandatoryColumns(), $this->getOptionalColumns())));
    }

    /**
     * Check mandatory columns.
     *
     * @param array $data Data
     *
     * @return bool Data contains mandatory columns or not
     */
    public function checkMandatoryColumns(array $data): void
    {
        $diff = array_diff($this->mandatoryColumns, array_keys($data));

        if ([] !== $diff) {
            throw new MissingColumnsException(Translator::getInstance()->trans('The following columns are missing: %columns', ['%columns' => implode(', ', $diff)]));
        }
    }

    /**
     * Get imported rows.
     *
     * @return int Imported rows count
     */
    public function getImportedRows(): int
    {
        return $this->importedRows;
    }

    /**
     * Set imported rows.
     *
     * @param int $importedRows Imported rows count
     *
     * @return $this Return $this, allow chaining
     */
    public function setImportedRows(int $importedRows)
    {
        $this->importedRows = $importedRows;

        return $this;
    }

    /**
     * Import data.
     *
     * @param array $data Data to import
     *
     * @return string|TranslatableMessage|null why the row is refused, null otherwise; a
     *                                         message is translated when the result is read, in the
     *                                         language of the reader
     */
    abstract public function importData(array $data): string|TranslatableMessage|null;

    /**
     * A cell an import may write as a number: text or a number, within what the columns
     * of the catalog hold (a price is a DECIMAL(16,6)). Anything else refuses its row
     * rather than failing the whole import at the database.
     */
    protected static function isStorableNumber(mixed $value): bool
    {
        return (\is_int($value) || \is_float($value) || \is_string($value))
            && is_numeric($value)
            && abs((float) $value) < self::LARGEST_STORABLE_NUMBER;
    }

    /**
     * The cell as the reason of a refused row quotes it.
     */
    protected static function cellText(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }
}
