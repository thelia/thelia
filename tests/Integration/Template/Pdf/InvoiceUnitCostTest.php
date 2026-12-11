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

namespace Thelia\Tests\Integration\Template\Pdf;

use Thelia\Core\Template\Parser\ParserResolver;
use Thelia\Core\Template\TemplateHelperInterface;
use Thelia\Model\OrderProduct;
use Thelia\Model\OrderStatus;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;

/**
 * The cost frozen on an order line is the shop's business: the invoice the customer gets never
 * prints it, whatever its lines carry.
 */
final class InvoiceUnitCostTest extends IntegrationTestCase
{
    public function testTheInvoiceNeverPrintsTheCostOfALine(): void
    {
        $factory = new FixtureFactory($this->getPropelConnection());
        $order = $factory->order($factory->customer($factory->customerTitle()), ['statusCode' => OrderStatus::CODE_PAID]);

        (new OrderProduct())
            ->setOrderId($order->getId())
            ->setProductRef('INVOICED-REF')
            ->setProductSaleElementsRef('INVOICED-PSE-REF')
            ->setTitle('Invoiced product')
            ->setQuantity(1.0)
            ->setPrice('10.000000')
            ->setWasNew(0)
            ->setWasInPromo(0)
            ->setMpn('MPN-OF-THE-LINE')
            ->setUnitCost('7.654321')
            ->save($this->getPropelConnection());

        $pdfTemplate = $this->getService(TemplateHelperInterface::class)->getActivePdfTemplate();
        $parser = $this->getService(ParserResolver::class)->getParser($pdfTemplate->getAbsolutePath(), 'invoice');
        $parser->setTemplateDefinition($pdfTemplate, true);
        $html = $parser->render('invoice', ['order_id' => $order->getId()]);

        self::assertStringContainsString('Invoiced product', $html, 'The line is printed: the cost is missing from it, not the line.');
        self::assertStringNotContainsString('7.65', $html);
        self::assertStringNotContainsString('7,65', $html);
    }
}
