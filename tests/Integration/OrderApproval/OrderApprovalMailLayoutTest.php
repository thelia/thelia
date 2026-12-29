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

namespace Thelia\Tests\Integration\OrderApproval;

use Symfony\Component\Mime\Email;
use Thelia\Core\Template\TemplateHelperInterface;
use Thelia\Model\ConfigQuery;

/**
 * The lines of a request read as columns in the e-mail: the quantity, the unit price and the total
 * of a line are kept apart, or "1" and "2.490,00 EUR" read as "12.490,00 EUR".
 */
final class OrderApprovalMailLayoutTest extends OrderApprovalTestCase
{
    public function testTheFiguresOfALineAreKeptApartInTheRequestEmail(): void
    {
        $template = $this->getService(TemplateHelperInterface::class)->getActiveMailTemplate()->getAbsolutePath()
            .\DIRECTORY_SEPARATOR.'order_approval_summary.html.twig';

        if (!is_file($template) || !str_contains((string) file_get_contents($template), 'approval-figure')) {
            self::markTestSkipped('The installed e-mail template writes the figures of a request side by side.');
        }

        ConfigQuery::write('store_email', 'shop@example.com');
        ConfigQuery::resetCache();
        [$buyer] = $this->buyerAndApprover();
        $this->submit($this->readyCart($buyer, '2490'), $buyer);

        $html = null;
        foreach (self::getMailerMessages() as $message) {
            if ($message instanceof Email && str_contains((string) $message->getHtmlBody(), '2,490.00')) {
                $html = (string) $message->getHtmlBody();
            }
        }

        self::assertNotNull($html, 'No e-mail carries the request.');

        $document = new \DOMDocument();
        @$document->loadHTML($html);
        $figures = (new \DOMXPath($document))->query('//td[@class="approval-figure"]');
        self::assertNotFalse($figures);
        self::assertGreaterThanOrEqual(4, $figures->length);

        foreach ($figures as $cell) {
            self::assertInstanceOf(\DOMElement::class, $cell);
            self::assertStringContainsString('padding-left:12px', $cell->getAttribute('style'));
            self::assertStringContainsString('white-space:nowrap', $cell->getAttribute('style'));
        }
    }
}
