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

namespace Thelia\Tests\Integration\Test\Volume;

use Thelia\Test\IntegrationTestCase;
use Thelia\Test\Volume\VolumeDatasetShop;

final class VolumeDatasetShopTest extends IntegrationTestCase
{
    public function testAnOrderTheDatasetDidNotWriteIsCountedAndOneWithItsReferenceIsNot(): void
    {
        $shop = new VolumeDatasetShop($this->getPropelConnection());
        $before = $shop->foreignOrders();

        $order = $this->createFixtureFactory()->order();
        self::assertSame($before + 1, $shop->foreignOrders());

        $this->execute("UPDATE `order` SET ref = 'VOL-O9999999' WHERE id = ".$order->getId());
        self::assertSame($before, $shop->foreignOrders());
    }

    public function testTheActiveLanguagesComeDefaultFirst(): void
    {
        $locales = (new VolumeDatasetShop($this->getPropelConnection()))->activeLocales();

        self::assertSame($this->text('SELECT locale FROM lang WHERE by_default = 1'), $locales[0]);
        self::assertSame((int) $this->text('SELECT COUNT(*) FROM lang WHERE active = 1'), \count($locales));
    }

    public function testTheDefaultCurrencyComesFirstWithUsdForASecondOne(): void
    {
        $this->execute("UPDATE currency SET by_default = (code = 'EUR')");
        self::assertSame(['EUR', 'USD'], (new VolumeDatasetShop($this->getPropelConnection()))->defaultCurrencyCodes());

        $this->execute("UPDATE currency SET by_default = (code = 'USD')");
        self::assertSame(['USD'], (new VolumeDatasetShop($this->getPropelConnection()))->defaultCurrencyCodes());
    }

    private function execute(string $sql): void
    {
        $this->getPropelConnection()->prepare($sql)->execute();
    }

    private function text(string $sql): string
    {
        $statement = $this->getPropelConnection()->prepare($sql);
        $statement->execute();

        return (string) $statement->fetch(\PDO::FETCH_NUM)[0];
    }
}
