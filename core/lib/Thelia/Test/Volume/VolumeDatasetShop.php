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

namespace Thelia\Test\Volume;

use Propel\Runtime\Connection\ConnectionInterface;

/**
 * What the generation reads of the shop before writing: whether it holds orders the dataset did
 * not write, and the languages and currencies a dataset is written in by default.
 */
final readonly class VolumeDatasetShop
{
    public function __construct(
        private ConnectionInterface $connection,
    ) {
    }

    /**
     * Orders without the reference prefix of the dataset: a database holding some may be a live shop.
     */
    public function foreignOrders(): int
    {
        $statement = $this->connection->prepare('SELECT COUNT(*) FROM `order` WHERE `ref` IS NULL OR `ref` NOT LIKE ?');
        $statement->execute([VolumeDatasetManifest::REF_PREFIX.'%']);

        return (int) $statement->fetchColumn();
    }

    /**
     * @return list<string> the active languages, the default one first
     */
    public function activeLocales(): array
    {
        $statement = $this->connection->prepare('SELECT locale FROM lang WHERE active = 1 ORDER BY by_default DESC, id');
        $statement->execute();

        return array_map(strval(...), $statement->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * @return list<string> the default currency, and USD for a second one
     */
    public function defaultCurrencyCodes(): array
    {
        $statement = $this->connection->prepare('SELECT code FROM currency ORDER BY by_default DESC, id LIMIT 1');
        $statement->execute();
        $default = (string) $statement->fetchColumn();

        return 'USD' === $default ? [$default] : [$default, 'USD'];
    }
}
