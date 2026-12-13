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

namespace Thelia\Tests\Integration\Command;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Thelia\Model\AdminLog;
use Thelia\Model\AdminLogQuery;
use Thelia\Test\IntegrationTestCase;

final class AdminLogPurgeCommandTest extends IntegrationTestCase
{
    private const string LOGIN = 'admin-log-purge-command-test';

    /**
     * What is deleted cannot be brought back: without an age, or with one out of reason,
     * the command refuses before touching anything.
     */
    public function testAMissingOrUnreasonableAgeIsRefused(): void
    {
        $this->log('-400 days');

        foreach ([[], ['--older-than' => '0'], ['--older-than' => '-5'], ['--older-than' => '99999999999999999999'], ['--older-than' => '30', '--batch-size' => '0']] as $options) {
            self::assertSame(Command::INVALID, $this->tester()->execute($options), json_encode($options, \JSON_THROW_ON_ERROR));
        }

        self::assertSame(1, AdminLogQuery::create()->filterByAdminLogin(self::LOGIN)->count());
    }

    public function testADryRunCountsAndARunDeletesTheEntriesPastTheAge(): void
    {
        $this->log('-400 days');
        $this->log('-1 day');

        $dryRun = $this->tester();
        $dryRun->execute(['--older-than' => '30', '--dry-run' => true]);

        $dryRun->assertCommandIsSuccessful();
        self::assertMatchesRegularExpression('/[1-9]\d* administration log entries older than 30 day\(s\) would be deleted/', $dryRun->getDisplay());
        self::assertSame(2, AdminLogQuery::create()->filterByAdminLogin(self::LOGIN)->count());

        $run = $this->tester();
        $run->execute(['--older-than' => '30', '--batch-size' => '1']);

        $run->assertCommandIsSuccessful();
        self::assertMatchesRegularExpression('/[1-9]\d* administration log entries older than 30 day\(s\) deleted/', $run->getDisplay());
        self::assertSame(1, AdminLogQuery::create()->filterByAdminLogin(self::LOGIN)->count());
    }

    private function tester(): CommandTester
    {
        return new CommandTester((new Application(self::$kernel))->find('admin-log:purge'));
    }

    private function log(string $age): void
    {
        (new AdminLog())
            ->setAdminLogin(self::LOGIN)
            ->setResource('admin.order')
            ->setAction('UPDATE')
            ->setMessage('Purge command test')
            ->setCreatedAt(new \DateTime($age))
            ->save($this->getPropelConnection());
    }
}
