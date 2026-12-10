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

namespace Thelia\Tests\Integration\Domain\Order\UnpaidFollowup;

use Symfony\Component\Mime\Email;
use Thelia\Core\Template\TemplateHelperInterface;
use Thelia\Mailer\MailerFactory;
use Thelia\Model\LangQuery;
use Thelia\Test\ActionIntegrationTestCase;

/**
 * The reminder of an unpaid order, rendered by the installed mail theme. Skipped while the
 * theme does not carry it: the core runs its suites against the theme of main, which gets the
 * templates in its own pull request.
 */
final class UnpaidOrderReminderMailRenderingTest extends ActionIntegrationTestCase
{
    private const array FILES = ['order_unpaid_reminder.html.twig', 'order_unpaid_reminder.txt.twig'];

    public function testTheReminderNamesTheOrderAndLinksBackToItsPayment(): void
    {
        $this->skipWithoutTheTemplateFiles();
        $link = 'https://shop.example.com/checkout/resume-payment/42?_expiration=1&_hash=abc';

        foreach (['en_US' => 'Your order ORD42 ', 'fr_FR' => 'Votre commande ORD42 '] as $locale => $subject) {
            $email = $this->render($locale, $link);

            self::assertStringStartsWith($subject, (string) $email->getSubject(), $locale);

            foreach (['html' => (string) $email->getHtmlBody(), 'text' => (string) $email->getTextBody()] as $part => $body) {
                self::assertStringContainsString('ORD42', $body, $locale.': the reference in the '.$part.' part.');
                self::assertStringContainsString('/checkout/resume-payment/42', $body, $locale.': the link in the '.$part.' part.');
            }
        }
    }

    public function testWithoutALinkTheReminderSendsTheCustomerToTheirAccount(): void
    {
        $this->skipWithoutTheTemplateFiles();

        $email = $this->render('en_US', null);

        foreach (['html' => (string) $email->getHtmlBody(), 'text' => (string) $email->getTextBody()] as $part => $body) {
            self::assertStringContainsString('/account', $body, 'The account in the '.$part.' part.');
            self::assertStringNotContainsString('resume-payment', $body);
        }
    }

    private function render(string $locale, ?string $paymentUrl): Email
    {
        self::assertNotNull(LangQuery::create()->findOneByLocale($locale), $locale.' is an active language.');

        return $this->getService(MailerFactory::class)->createEmailMessage(
            'order_unpaid_reminder',
            ['sender@example.com' => 'Sender'],
            ['recipient@example.com' => 'Recipient'],
            ['order_id' => 42, 'order_ref' => 'ORD42', 'payment_url' => $paymentUrl, 'followup_delay_hours' => 24],
            $locale,
        );
    }

    private function skipWithoutTheTemplateFiles(): void
    {
        $directory = $this->getService(TemplateHelperInterface::class)->getActiveMailTemplate()->getAbsolutePath();

        foreach (self::FILES as $file) {
            if (!is_file($directory.\DIRECTORY_SEPARATOR.$file)) {
                self::markTestSkipped(\sprintf('The installed mail template (%s) does not carry %s yet.', $directory, $file));
            }
        }
    }
}
