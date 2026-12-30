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

use Propel\Runtime\ActiveQuery\ModelCriteria;
use Propel\Runtime\Map\TableMap;
use Propel\Runtime\Util\PropelModelPager;
use Thelia\Core\Propel\StableOrder;
use Thelia\Core\Translation\Translator;
use Thelia\Model\Lang;

/**
 * Class AbstractExport.
 *
 * @deprecated since 2.4, please use a specific AbstractExport (like JsonFileAbstractExport).
 *
 * @author Jérôme Billiras <jbilliras@openstudio.fr>
 */
abstract class AbstractExport implements \Iterator
{
    /** @var string Default file name */
    public const FILE_NAME = 'export';

    /** @var bool Export images with data */
    public const EXPORT_IMAGE = false;

    /** @var bool Export documents with data */
    public const EXPORT_DOCUMENT = false;

    /** @var bool Use range date */
    public const USE_RANGE_DATE = false;

    /**
     * @var \SplFileObject|PropelModelPager|array<mixed>|null Data to export, read on the first rewind
     */
    private \SplFileObject|PropelModelPager|array|null $data = null;

    /** @var bool True if data is array, false otherwise */
    private ?bool $dataIsArray = null;

    /** @var bool True if data is a path to a JSON file, false otherwise */
    private ?bool $dataIsJSONFile = null;

    /** @var Lang A language model */
    protected Lang $language;

    protected array $orderAndAliases = [];

    /** @var array|null Keep untranslated */
    private ?array $originalOrderAndAliases = null;

    /** @var bool Whether to export images or not */
    protected bool $exportImages = false;

    /** @var array Images paths list */
    protected array $imagesPaths = [];

    /** @var bool Whether to export documents or not */
    protected bool $exportDocuments = false;

    /** @var array Documents paths list */
    protected array $documentsPaths = [];

    /** @var array|null Export date range */
    protected ?array $rangeDate = null;

    /**
     * @throws \Exception
     */
    #[\ReturnTypeWillChange]
    public function current(): mixed
    {
        if ($this->dataIsJSONFile) {
            $result = json_decode($this->data->current(), true);

            if (null !== $result) {
                return $result;
            }

            return [];
        }

        if ($this->dataIsArray) {
            return current($this->data);
        }

        $data = $this->data->getIterator()->current()->toArray(TableMap::TYPE_COLNAME, true, [], true);

        foreach ($this->data->getQuery()->getWith() as $withKey => $with) {
            $data = array_merge($data, $data[$withKey]);
            unset($data[$withKey]);
        }

        return $data;
    }

    /**
     * @return bool|float|int|string|null
     *
     * @throws \Exception
     */
    #[\ReturnTypeWillChange]
    public function key()
    {
        if ($this->dataIsJSONFile) {
            return $this->data->key();
        }

        if ($this->dataIsArray) {
            return key($this->data);
        }

        if (null !== $this->data->getIterator()->key()) {
            return $this->data->getIterator()->key() + ($this->data->getPage() - 1) * 1000;
        }
    }

    /**
     * @throws \Exception
     */
    public function next(): void
    {
        if ($this->dataIsJSONFile) {
            $this->data->next();
        } elseif ($this->dataIsArray) {
            next($this->data);
        } else {
            $this->data->getIterator()->next();

            if (!$this->valid() && !$this->data->isLastPage()) {
                $this->data = $this->data->getQuery()->paginate($this->data->getNextPage(), 1000);
                $this->data->getIterator()->rewind();
            }
        }
    }

    /**
     * @throws \Exception
     */
    public function rewind(): void
    {
        // Since it's first method call on traversable, we get raw data here
        // but we do not permit to go back

        if (null === $this->data) {
            $data = $this->getData();

            // Check if $data is a path to a json file
            if (\is_string($data)
                && str_ends_with($data, '.json')
                && file_exists($data)
            ) {
                $this->data = new \SplFileObject($data, 'r');
                $this->data->setFlags(\SplFileObject::READ_AHEAD);
                $this->dataIsJSONFile = true;

                $this->data->rewind();

                return;
            }

            if (\is_array($data)) {
                $this->data = $data;
                $this->dataIsArray = true;
                reset($this->data);

                return;
            }

            if ($data instanceof ModelCriteria) {
                StableOrder::apply($data);
                $this->data = $data->setFormatter(ModelCriteria::FORMAT_ON_DEMAND)->keepQuery(false)->paginate(1, 1000);
                $this->data->getIterator()->rewind();

                return;
            }

            throw new \DomainException('Data must an array, an instance of \\Propel\\Runtime\\ActiveQuery\\ModelCriteria or a JSON file ending with.json');
        }

        throw new \LogicException("Export data can't be rewinded");
    }

    /**
     * @throws \Exception
     */
    public function valid(): bool
    {
        if ($this->dataIsJSONFile) {
            return $this->data->valid();
        }

        if ($this->dataIsArray) {
            return null !== key($this->data);
        }

        return $this->data->getIterator()->valid();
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
     * @param Lang|null $language A language model
     *
     * @return $this Return $this, allow chaining
     */
    public function setLang(?Lang $language = null)
    {
        // A job whose language was deleted while it waited holds none: it is written in
        // the default language, as an import is.
        $this->language = $language ?? Lang::getDefaultLanguage();

        if (null === $this->originalOrderAndAliases) {
            $this->originalOrderAndAliases = $this->orderAndAliases;
        }

        if ($this->language instanceof Lang && null !== $this->orderAndAliases) {
            // The locale is given, not set: the Translator answers with the locale of the
            // session of the request when there is one, whatever it was set to.
            foreach ($this->orderAndAliases as &$alias) {
                $alias = Translator::getInstance()->trans($alias, [], null, $this->language->getLocale());
            }
        }

        return $this;
    }

    /**
     * Check if export is empty.
     *
     * @return bool true if export is empty, else false
     */
    public function isEmpty(): bool
    {
        return empty($this->data);
    }

    /**
     * Whether images has to be exported as data.
     */
    public function hasImages(): bool
    {
        return static::EXPORT_IMAGE;
    }

    /**
     * Get export images.
     *
     * @return bool Whether to export images or not
     */
    public function isExportImages(): bool
    {
        return $this->exportImages;
    }

    /**
     * Set export images.
     *
     * @param bool $exportImages Whether to export images or not
     *
     * @return $this Return $this, allow chaining
     */
    public function setExportImages(bool $exportImages)
    {
        $this->exportImages = $exportImages;

        return $this;
    }

    /**
     * Get images paths.
     *
     * @return array|null Images paths list
     */
    public function getImagesPaths(): ?array
    {
        return $this->imagesPaths;
    }

    /**
     * Set images paths.
     *
     * @param array $imagesPaths Images paths list
     *
     * @return $this Return $this, allow chaining
     */
    public function setImagesPaths(array $imagesPaths)
    {
        $this->imagesPaths = $imagesPaths;

        return $this;
    }

    /**
     * Whether documents has to be exported as data.
     */
    public function hasDocuments(): bool
    {
        return static::EXPORT_DOCUMENT;
    }

    /**
     * Get export documents.
     *
     * @return bool Whether to export documents or not
     */
    public function isExportDocuments(): bool
    {
        return $this->exportDocuments;
    }

    /**
     * Set export documents.
     *
     * @param bool $exportDocuments Whether to export documents or not
     *
     * @return $this Return $this, allow chaining
     */
    public function setExportDocuments(bool $exportDocuments)
    {
        $this->exportDocuments = $exportDocuments;

        return $this;
    }

    /**
     * Get documents paths.
     *
     * @return array|null Documents paths list
     */
    public function getDocumentsPaths(): ?array
    {
        return $this->documentsPaths;
    }

    /**
     * Set documents paths.
     *
     * @param array $documentsPaths Documents paths list
     *
     * @return $this Return $this, allow chaining
     */
    public function setDocumentsPaths(array $documentsPaths)
    {
        $this->documentsPaths = $documentsPaths;

        return $this;
    }

    /**
     * Get range date.
     *
     * @return array|null Array with date range
     */
    public function getRangeDate(): ?array
    {
        return $this->rangeDate;
    }

    /**
     * Set range date.
     *
     * @param array|null $rangeDate Array with date range
     *
     * @return $this Return $this, allow chaining
     */
    public function setRangeDate(?array $rangeDate = null)
    {
        $this->rangeDate = $rangeDate;

        return $this;
    }

    /**
     * Whether export bounded with date.
     */
    public function useRangeDate(): bool
    {
        return static::USE_RANGE_DATE;
    }

    /**
     * Get file name.
     *
     * @return string Export file name
     */
    public function getFileName(): string
    {
        return static::FILE_NAME;
    }

    /**
     * Apply order and aliases on data.
     *
     * @param array $data Raw data
     *
     * @return array Ordered and aliased data
     */
    public function applyOrderAndAliases(array $data): array
    {
        if (null === $this->orderAndAliases || [] === $this->orderAndAliases) {
            return $data;
        }

        $processedData = [];

        foreach ($this->orderAndAliases as $key => $value) {
            if (\is_int($key)) {
                $fieldName = $value;
                $fieldAlias = $value;
            } else {
                $fieldName = $key;
                $fieldAlias = $value;
            }

            if ($this->dataIsJSONFile) {
                $fieldName = substr((string) $fieldName, strripos((string) $fieldName, '.'));
                $fieldName = str_replace('.', '', $fieldName);
                $fieldName = strtolower($fieldName);
            }

            $processedData[$fieldAlias] = null;

            if (\array_key_exists($fieldName, $data)) {
                $processedData[$fieldAlias] = $data[$fieldName];
            }
        }

        return $processedData;
    }

    /**
     * Process data before serialization.
     *
     * @param array $data Data before serialization
     *
     * @return array Processed data before serialization
     */
    public function beforeSerialize(array $data): array
    {
        foreach ($data as &$value) {
            if ($value instanceof \DateTimeInterface) {
                $value = $value->format('Y-m-d H:i:s');
            }
        }

        return $data;
    }

    /**
     * Process data after serialization.
     *
     * @param string $data Data after serialization
     *
     * @return string Processed after before serialization
     */
    public function afterSerialize(string $data): string
    {
        return $data;
    }

    /**
     * Get data to export.
     *
     * @return string|array|ModelCriteria Data to export
     */
    abstract protected function getData(): string|array|ModelCriteria;
}
