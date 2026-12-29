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

namespace Thelia\Domain\Pricing\PriceList\Import;

use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;
use Thelia\Config\DatabaseConfiguration;
use Thelia\Domain\Pricing\PriceList\PriceListLineRules;
use Thelia\Model\PriceList;
use Thelia\Model\PriceListItem;
use Thelia\Model\PriceListItemQuery;
use Thelia\Model\ProductQuery;
use Thelia\Model\ProductSaleElementsQuery;

/**
 * Loads the lines of a price list from a CSV file: preview() says what apply() would do and
 * writes nothing, apply() does it.
 *
 * A line is identified by (price list, sale element, minimum quantity): it is updated when it
 * exists and created otherwise. A line of the file that names a product (product_ref) stands for
 * every sale element of the product, each with the same rule. A line in error is not written, the others are; the report says
 * which and why, with the line number of the file. The writes go by batches of BATCH_SIZE lines,
 * each in its own transaction: a failure of the database rolls back the batch it hit, the earlier
 * ones stay, and the exception says so. A batch counts lines of the file, never the sale elements they stand for:
 * a line that names a product is written whole, in one transaction.
 */
final readonly class PriceListLineImport
{
    public const int BATCH_SIZE = 500;

    public function __construct(private PriceListCsvReader $reader, private PriceListLineRules $rules)
    {
    }

    /**
     * @throws PriceListImportException
     */
    public function preview(PriceList $priceList, \SplFileInfo $file): PriceListImportReport
    {
        return $this->run($priceList, $file, false);
    }

    /**
     * @throws PriceListImportException
     */
    public function apply(PriceList $priceList, \SplFileInfo $file): PriceListImportReport
    {
        return $this->run($priceList, $file, true);
    }

    private function run(PriceList $priceList, \SplFileInfo $file, bool $apply): PriceListImportReport
    {
        $created = 0;
        $updated = 0;
        $errorCount = 0;
        $errors = [];
        /** @var array<string, int> $seen the line of the file that first carried a (sale element, minimum quantity) */
        $seen = [];
        $batch = [];
        $writtenBatches = 0;

        foreach ($this->reader->read($file) as $row) {
            $batch[] = $row;

            if (\count($batch) >= self::BATCH_SIZE) {
                $this->processBatch($priceList, $batch, $seen, $apply, $writtenBatches, $created, $updated, $errorCount, $errors);
                $batch = [];
                ++$writtenBatches;
            }
        }

        if ([] !== $batch) {
            $this->processBatch($priceList, $batch, $seen, $apply, $writtenBatches, $created, $updated, $errorCount, $errors);
        }

        return new PriceListImportReport($apply, $created, $updated, $errorCount, $errors);
    }

    /**
     * @param list<PriceListCsvRow>          $rows
     * @param array<string, int>             $seen
     * @param list<PriceListImportLineError> $errors
     */
    private function processBatch(
        PriceList $priceList,
        array $rows,
        array &$seen,
        bool $apply,
        int $writtenBatches,
        int &$created,
        int &$updated,
        int &$errorCount,
        array &$errors,
    ): void {
        $connection = $apply ? Propel::getWriteConnection(DatabaseConfiguration::THELIA_CONNECTION_NAME) : null;
        $connection?->beginTransaction();

        try {
            $plans = $this->plan($priceList, $rows, $seen, $errorCount, $errors);

            foreach ($plans as $plan) {
                if (null === $plan['existing']) {
                    ++$created;
                } else {
                    ++$updated;
                }

                if (null !== $connection) {
                    $this->write($priceList, $plan, $connection);
                }
            }

            $connection?->commit();
        } catch (\Throwable $exception) {
            $connection?->rollBack();

            throw new PriceListImportException('The database refused a batch of lines (lines %first to %last); %batches earlier batch(es) of %size lines were written.', previous: $exception, parameters: ['%first' => $rows[0]->line, '%last' => $rows[array_key_last($rows)]->line, '%batches' => $writtenBatches, '%size' => self::BATCH_SIZE]);
        }
    }

    /**
     * @param list<PriceListCsvRow>          $rows
     * @param array<string, int>             $seen
     * @param list<PriceListImportLineError> $errors
     *
     * @return list<array{saleElementId: int, minimumQuantity: int, price: ?string, discountPercent: ?string, existing: ?PriceListItem}>
     */
    private function plan(PriceList $priceList, array $rows, array &$seen, int &$errorCount, array &$errors): array
    {
        $saleElementIdsByReference = $this->saleElementIdsByReference($rows);
        $saleElementIdsByProduct = $this->saleElementIdsByProductReference($rows);
        $knownIds = $this->knownSaleElementIds($rows);
        /** @var list<array{line: int, saleElementId: int, minimumQuantity: int, price: ?string, discountPercent: ?string}> $valid */
        $valid = [];

        foreach ($rows as $row) {
            $failure = $row->error;
            $saleElementIds = [];
            $minimumQuantity = 1;
            $price = null;
            $discountPercent = null;

            if (null === $failure) {
                $failure = $this->targetFailure($row, $saleElementIdsByReference, $saleElementIdsByProduct, $knownIds, $saleElementIds)
                    ?? $this->quantityFailure($row, $minimumQuantity)
                    ?? $this->amountFailure($row, $price, $discountPercent);
            }

            if (null === $failure && [] !== $saleElementIds) {
                foreach ($saleElementIds as $saleElementId) {
                    $firstLine = $seen[$saleElementId.':'.$minimumQuantity] ?? null;

                    if (null !== $firstLine) {
                        $failure = new PriceListImportLineError($row->line, PriceListImportLineError::DUPLICATE_IN_FILE, (string) $firstLine);

                        break;
                    }
                }

                if (null === $failure) {
                    foreach ($saleElementIds as $saleElementId) {
                        $seen[$saleElementId.':'.$minimumQuantity] = $row->line;
                    }
                }
            }

            if (null !== $failure || [] === $saleElementIds) {
                ++$errorCount;

                if (\count($errors) < PriceListImportReport::MAX_REPORTED_ERRORS) {
                    $errors[] = $failure ?? new PriceListImportLineError($row->line, PriceListImportLineError::NO_SALE_ELEMENT);
                }

                continue;
            }

            foreach ($saleElementIds as $saleElementId) {
                $valid[] = ['line' => $row->line, 'saleElementId' => $saleElementId, 'minimumQuantity' => $minimumQuantity, 'price' => $price, 'discountPercent' => $discountPercent];
            }
        }

        $existing = $this->existingItems($priceList, array_column($valid, 'saleElementId'));
        $plans = [];

        foreach ($valid as $line) {
            $plans[] = [
                'saleElementId' => $line['saleElementId'],
                'minimumQuantity' => $line['minimumQuantity'],
                'price' => $line['price'],
                'discountPercent' => $line['discountPercent'],
                'existing' => $existing[$line['saleElementId'].':'.$line['minimumQuantity']] ?? null,
            ];
        }

        return $plans;
    }

    /**
     * @param array{saleElementId: int, minimumQuantity: int, price: ?string, discountPercent: ?string, existing: ?PriceListItem} $plan
     */
    private function write(PriceList $priceList, array $plan, ConnectionInterface $connection): void
    {
        $item = $plan['existing'] ?? (new PriceListItem())
            ->setPriceListId($priceList->getId())
            ->setProductSaleElementsId($plan['saleElementId'])
            ->setMinQuantity($plan['minimumQuantity']);

        $item
            ->setPrice($plan['price'])
            ->setDiscountPercent($plan['discountPercent'])
            ->save($connection);
    }

    /**
     * @param list<PriceListCsvRow> $rows
     *
     * @return array<string, list<int>> lower-cased reference => ids of the sale elements that carry it
     */
    private function saleElementIdsByReference(array $rows): array
    {
        $references = array_values(array_unique(array_filter(array_map(static fn (PriceListCsvRow $row): ?string => $row->saleElementReference, $rows))));

        if ([] === $references) {
            return [];
        }

        $found = [];

        /** @var list<array{Id: int|string, Ref: string}> $matches */
        $matches = ProductSaleElementsQuery::create()->filterByRef($references, Criteria::IN)->select(['Id', 'Ref'])->find()->toArray();

        foreach ($matches as $match) {
            $found[mb_strtolower($match['Ref'])][] = (int) $match['Id'];
        }

        return $found;
    }

    /**
     * @param list<PriceListCsvRow> $rows
     *
     * @return array<string, list<int>> lower-cased product reference => ids of its sale elements (empty when it has none)
     */
    private function saleElementIdsByProductReference(array $rows): array
    {
        $references = array_values(array_unique(array_filter(array_map(static fn (PriceListCsvRow $row): ?string => $row->productReference, $rows))));

        if ([] === $references) {
            return [];
        }

        $productReferences = [];

        /** @var list<array{Id: int|string, Ref: string}> $products */
        $products = ProductQuery::create()->filterByRef($references, Criteria::IN)->select(['Id', 'Ref'])->find()->toArray();

        foreach ($products as $product) {
            $productReferences[(int) $product['Id']] = mb_strtolower($product['Ref']);
        }

        $found = array_fill_keys(array_values($productReferences), []);

        if ([] === $productReferences) {
            return $found;
        }

        /** @var list<array{Id: int|string, ProductId: int|string}> $saleElements */
        $saleElements = ProductSaleElementsQuery::create()->filterByProductId(array_keys($productReferences), Criteria::IN)->orderById()->select(['Id', 'ProductId'])->find()->toArray();

        foreach ($saleElements as $saleElement) {
            $found[$productReferences[(int) $saleElement['ProductId']]][] = (int) $saleElement['Id'];
        }

        return $found;
    }

    /**
     * @param list<PriceListCsvRow> $rows
     *
     * @return array<int, true>
     */
    private function knownSaleElementIds(array $rows): array
    {
        $ids = [];

        foreach ($rows as $row) {
            if (null !== $row->saleElementId && 1 === preg_match('/^\d{1,10}$/', $row->saleElementId)) {
                $ids[] = (int) $row->saleElementId;
            }
        }

        if ([] === $ids) {
            return [];
        }

        $known = [];

        foreach (ProductSaleElementsQuery::create()->filterById(array_values(array_unique($ids)), Criteria::IN)->select('Id')->find()->toArray() as $id) {
            $known[(int) $id] = true;
        }

        return $known;
    }

    /**
     * @param list<int> $saleElementIds
     *
     * @return array<string, PriceListItem>
     */
    private function existingItems(PriceList $priceList, array $saleElementIds): array
    {
        if ([] === $saleElementIds) {
            return [];
        }

        $items = [];

        foreach (PriceListItemQuery::create()->filterByPriceListId($priceList->getId())->filterByProductSaleElementsId(array_values(array_unique($saleElementIds)), Criteria::IN)->find() as $item) {
            $items[$item->getProductSaleElementsId().':'.$item->getMinQuantity()] = $item;
        }

        return $items;
    }

    /**
     * The sale elements a line stands for: the one it names (pse_ref, pse_id), or every one of the
     * product it names (product_ref, which excludes the two others).
     *
     * @param array<string, list<int>> $saleElementIdsByReference
     * @param array<string, list<int>> $saleElementIdsByProduct
     * @param array<int, true>         $knownIds
     * @param list<int>                $saleElementIds
     */
    private function targetFailure(PriceListCsvRow $row, array $saleElementIdsByReference, array $saleElementIdsByProduct, array $knownIds, array &$saleElementIds): ?PriceListImportLineError
    {
        if (null !== $row->productReference) {
            if (null !== $row->saleElementReference || null !== $row->saleElementId) {
                return new PriceListImportLineError($row->line, PriceListImportLineError::PRODUCT_AND_SALE_ELEMENT);
            }

            $matches = $saleElementIdsByProduct[mb_strtolower($row->productReference)] ?? null;

            if (null === $matches) {
                return new PriceListImportLineError($row->line, PriceListImportLineError::UNKNOWN_PRODUCT_REFERENCE, $this->printable($row->productReference));
            }

            if ([] === $matches) {
                return new PriceListImportLineError($row->line, PriceListImportLineError::PRODUCT_WITHOUT_SALE_ELEMENT, $this->printable($row->productReference));
            }

            $saleElementIds = $matches;

            return null;
        }

        $saleElementId = null;
        $failure = $this->saleElementFailure($row, $saleElementIdsByReference, $knownIds, $saleElementId);

        if (null === $failure && null !== $saleElementId) {
            $saleElementIds = [$saleElementId];
        }

        return $failure;
    }

    /**
     * @param array<string, list<int>> $saleElementIdsByReference
     * @param array<int, true>         $knownIds
     */
    private function saleElementFailure(PriceListCsvRow $row, array $saleElementIdsByReference, array $knownIds, ?int &$saleElementId): ?PriceListImportLineError
    {
        $fromReference = null;
        $fromId = null;
        $sharedBy = [];

        if (null !== $row->saleElementReference) {
            $matches = $saleElementIdsByReference[mb_strtolower($row->saleElementReference)] ?? [];

            if ([] === $matches) {
                return new PriceListImportLineError($row->line, PriceListImportLineError::UNKNOWN_REFERENCE, $this->printable($row->saleElementReference));
            }

            if (\count($matches) > 1) {
                // The reference is shared (nothing makes it unique): only the identifier of the line can tell which one it names.
                if (null === $row->saleElementId) {
                    return new PriceListImportLineError($row->line, PriceListImportLineError::AMBIGUOUS_REFERENCE, $this->printable($row->saleElementReference));
                }

                $sharedBy = $matches;
            } else {
                $fromReference = $matches[0];
            }
        }

        if (null !== $row->saleElementId) {
            if (1 !== preg_match('/^\d{1,10}$/', $row->saleElementId) || !isset($knownIds[(int) $row->saleElementId])) {
                return new PriceListImportLineError($row->line, PriceListImportLineError::UNKNOWN_SALE_ELEMENT_ID, $this->printable($row->saleElementId));
            }

            $fromId = (int) $row->saleElementId;
        }

        if (null === $fromReference && null === $fromId) {
            return new PriceListImportLineError($row->line, PriceListImportLineError::NO_SALE_ELEMENT);
        }

        if (null !== $fromReference && null !== $fromId && $fromReference !== $fromId) {
            return new PriceListImportLineError($row->line, PriceListImportLineError::REFERENCE_AND_ID_DISAGREE);
        }

        if ([] !== $sharedBy && !\in_array($fromId, $sharedBy, true)) {
            return new PriceListImportLineError($row->line, PriceListImportLineError::REFERENCE_AND_ID_DISAGREE);
        }

        $saleElementId = $fromReference ?? $fromId;

        return null;
    }

    private function quantityFailure(PriceListCsvRow $row, int &$minimumQuantity): ?PriceListImportLineError
    {
        if (null === $row->minimumQuantity) {
            $minimumQuantity = 1;

            return null;
        }

        if (!$this->rules->isMinimumQuantity($row->minimumQuantity)) {
            return new PriceListImportLineError($row->line, PriceListImportLineError::INVALID_MINIMUM_QUANTITY, $this->printable($row->minimumQuantity));
        }

        $minimumQuantity = (int) $row->minimumQuantity;

        return null;
    }

    private function amountFailure(PriceListCsvRow $row, ?string &$price, ?string &$discountPercent): ?PriceListImportLineError
    {
        if (null !== $row->price && null !== $row->discountPercent) {
            return new PriceListImportLineError($row->line, PriceListImportLineError::TWO_AMOUNTS);
        }

        if (null === $row->price && null === $row->discountPercent) {
            return new PriceListImportLineError($row->line, PriceListImportLineError::NO_AMOUNT);
        }

        if (null !== $row->price) {
            $price = $this->rules->decimal($row->price);

            return null === $price ? new PriceListImportLineError($row->line, PriceListImportLineError::INVALID_PRICE, $this->printable($row->price)) : null;
        }

        $discountPercent = $this->rules->discount((string) $row->discountPercent);

        if (null === $discountPercent) {
            return new PriceListImportLineError($row->line, PriceListImportLineError::INVALID_DISCOUNT_PERCENT, $this->printable((string) $row->discountPercent));
        }

        return null;
    }

    private function printable(string $value): string
    {
        return mb_strimwidth(preg_replace('/[^\x20-\x7E]/', '?', $value) ?? '', 0, 40, '...');
    }
}
