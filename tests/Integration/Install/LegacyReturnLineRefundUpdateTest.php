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

namespace Thelia\Tests\Integration\Install;

use Propel\Runtime\Propel;
use Thelia\Core\Install\Database;
use Thelia\Domain\OrderReturn\Service\ReturnEligibilityChecker;
use Thelia\Model\Map\OrderTableMap;
use Thelia\Model\OrderProduct;
use Thelia\Model\OrderReturn;
use Thelia\Model\OrderReturnLine;
use Thelia\Model\OrderReturnLineQuery;
use Thelia\Model\OrderReturnStatus;
use Thelia\Model\OrderReturnStatusQuery;
use Thelia\Model\OrderStatus;
use Thelia\Test\ActionIntegrationTestCase;

/**
 * Before 3.5.0 a line of a return kept the refund of the quantity first asked for, whatever was asked
 * or received afterwards. The next return of the same article is capped by it.
 */
final class LegacyReturnLineRefundUpdateTest extends ActionIntegrationTestCase
{
    public function testALineReducedBeforeTheUpdateHoldsWhatItsQuantityIsWorth(): void
    {
        $article = $this->threeUnitsAtTen();
        $reduced = $this->lineOf($article, OrderReturnStatus::CODE_ACCEPTED, 1.0, 0.0);

        $this->runTheUpdateStep();

        self::assertSame('10.000000', $this->refundOf($reduced));
        $checker = $this->getService(ReturnEligibilityChecker::class);
        self::assertSame(10.0, $checker->refundHeldByOtherReturns($article));
        self::assertSame(10.0, $checker->linesRefundHeldByOtherReturns($article->getOrder()), 'The order is capped by the total of the return.');
    }

    public function testALineReceivedInPartHoldsWhatWasReceived(): void
    {
        $line = $this->lineOf($this->threeUnitsAtTen(), OrderReturnStatus::CODE_RECEIVED, 3.0, 2.0);

        $this->runTheUpdateStep();

        self::assertSame('20.000000', $this->refundOf($line));
    }

    public function testALineWorthItsQuantityIsLeftAlone(): void
    {
        $whole = $this->lineOf($this->threeUnitsAtTen(), OrderReturnStatus::CODE_REQUESTED, 3.0, 0.0);
        $lower = $this->lineOf($this->threeUnitsAtTen(), OrderReturnStatus::CODE_REQUESTED, 2.0, 0.0, '15');

        $this->runTheUpdateStep();

        self::assertSame('30.000000', $this->refundOf($whole));
        self::assertSame('15.000000', $this->refundOf($lower));
    }

    private function threeUnitsAtTen(): OrderProduct
    {
        $order = $this->factory->order(null, ['statusCode' => OrderStatus::CODE_SENT]);

        return $this->factory->orderProduct($order, ['price' => '10', 'promoPrice' => '10', 'quantity' => 3]);
    }

    private function lineOf(OrderProduct $article, string $statusCode, float $quantity, float $received, string $refundAmount = '30'): OrderReturnLine
    {
        $connection = $this->getPropelConnection();
        $return = (new OrderReturn())
            ->setOrderId((int) $article->getOrderId())
            ->setCustomerId((int) $article->getOrder()->getCustomerId())
            ->setStatusId((int) OrderReturnStatusQuery::create()->findIdByCode($statusCode))
            ->setRefundAmount($refundAmount);
        $return->save($connection);

        $line = (new OrderReturnLine())
            ->setOrderReturnId((int) $return->getId())
            ->setOrderProductId((int) $article->getId())
            ->setQuantity($quantity)
            ->setQuantityReceived($received)
            ->setRefundAmount($refundAmount);
        $line->save($connection);

        return $line;
    }

    private function refundOf(OrderReturnLine $line): string
    {
        return (string) OrderReturnLineQuery::create()->filterById($line->getId())->select(['RefundAmount'])->findOne();
    }

    private function runTheUpdateStep(): void
    {
        // What Update::updateToVersion() hands the PHP scripts of setup/update/php.
        $database = new Database(Propel::getConnection(OrderTableMap::DATABASE_NAME));

        include \dirname(__DIR__, 3).'/setup/update/php/3.5.0.php';
    }
}
