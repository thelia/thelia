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

namespace Thelia\Tests\Unit\Config;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The refusals of a subscription cart and the reasons of an order approval reach a buyer: the
 * French catalogue of the core words each of them.
 */
final class CustomerFacingFrenchMessagesTest extends TestCase
{
    private const array SOURCES = [
        'Domain/Subscription/Exception/SubscriptionCartRefusedException.php',
        'Domain/Subscription/SubscriptionCartGuard.php',
        'Domain/OrderApproval/Rule/AlwaysApproveRule.php',
        'Domain/OrderApproval/Rule/CompanyThresholdRule.php',
        'Domain/OrderApproval/EventListener/CloseApprovalRequestsOfADepartingBuyer.php',
    ];

    #[DataProvider('sources')]
    public function testEveryMessageHasItsFrenchWording(string $source): void
    {
        $core = \dirname(__DIR__, 3).'/core/lib/Thelia/';
        $catalogue = require $core.'Config/I18n/fr_FR.php';

        preg_match_all('/trans\(\s*\'((?:[^\'\\\\]|\\\\.)+)\'/', (string) file_get_contents($core.$source), $matches);
        self::assertNotSame([], $matches[1]);

        foreach ($matches[1] as $message) {
            self::assertArrayHasKey(stripslashes($message), $catalogue);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function sources(): iterable
    {
        foreach (self::SOURCES as $source) {
            yield basename($source, '.php') => [$source];
        }
    }
}
