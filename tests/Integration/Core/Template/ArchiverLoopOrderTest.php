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

namespace Thelia\Tests\Integration\Core\Template;

use PHPUnit\Framework\Attributes\TestWith;
use Thelia\Core\Archiver\ArchiverInterface;
use Thelia\Core\Archiver\ArchiverManager;
use Thelia\Core\Template\Loop\LoopExecutor;
use Thelia\Test\IntegrationTestCase;

/**
 * The `archiver` loop ranks the archive formats by id, whether or not `available` narrows the list.
 */
final class ArchiverLoopOrderTest extends IntegrationTestCase
{
    #[TestWith(['alpha'])]
    #[TestWith(['alpha_reverse'])]
    public function testTheOrderHoldsWithTheAvailableArgument(string $order): void
    {
        $manager = $this->getService(ArchiverManager::class);
        $expected = array_map(static fn (ArchiverInterface $archiver): string => $archiver->getId(), $manager->getArchivers(true));
        sort($expected);

        // The formats are registered in the order of the services: a module can add one anywhere.
        $registered = $manager->getArchivers();
        $manager->setArchivers([...\array_slice($registered, 1), ...\array_slice($registered, 0, 1)]);

        if ('alpha_reverse' === $order) {
            $expected = array_reverse($expected);
        }

        self::assertGreaterThan(1, \count($expected));

        $found = [];

        try {
            foreach ($this->getService(LoopExecutor::class)->execute('archiver', ['available' => true, 'order' => $order]) as $row) {
                $found[] = $row->get('ID');
            }
        } finally {
            $manager->setArchivers($registered);
        }

        self::assertSame($expected, $found);
    }
}
