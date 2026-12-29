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

namespace Thelia\Mailer;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Thelia\Core\HttpFoundation\Request as TheliaRequest;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Core\Template\Exception\ResourceNotFoundException;
use Thelia\Core\Template\Parser\ParserResolver;
use Thelia\Core\Template\ParserInterface;
use Thelia\Core\Template\TemplateHelperInterface;
use Thelia\Core\Translation\Translator;
use Thelia\Domain\SaleUnit\Config\SaleUnitConfigService;
use Thelia\Log\Tlog;
use Thelia\Mailer\EventListener\OrderEmailHistoryListener;
use Thelia\Mailer\EventListener\SentMailGuardListener;
use Thelia\Mailer\Exception\EmailNotSentException;
use Thelia\Model\CompanyQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Customer;
use Thelia\Model\CustomerQuery;
use Thelia\Model\Lang;
use Thelia\Model\LangQuery;
use Thelia\Model\Message;
use Thelia\Model\MessageQuery;
use Thelia\Model\OrderQuery;
use Thelia\Tools\URL;

/**
 * Class MailerFactory.
 *
 * @author Manuel Raynaud <manu@raynaud.io>
 * @author Franck Allimant <franck@cqfdev.fr>
 */
class MailerFactory
{
    /**
     * The parameter names an email is written against to name the order it is about.
     *
     * Nothing in the signature of a send says which order a message concerns — the
     * order confirmation, the shop notification, the cheque payment confirmation, the
     * virtual product download and the return status change all pass it as an ordinary
     * template parameter instead. Those two names are the convention every caller in
     * the core and in the shipped modules already follows, so they are what is read
     * here: `order_id` when it is there, and `order_ref` to look the order up when it
     * is the only one passed. A message carrying neither is not about an order and
     * records nothing.
     */
    private const string ORDER_ID_PARAMETER = 'order_id';
    private const string ORDER_REF_PARAMETER = 'order_ref';

    public function __construct(
        private readonly TemplateHelperInterface $templateHelper,
        private readonly ParserResolver $parserResolver,
        private readonly MailerInterface $mailer,
        #[Autowire(service: 'mailer.transports')]
        private readonly TransportInterface $transport,
        private readonly ?SaleUnitConfigService $saleUnitConfig = null,
        private readonly ?MailLinkBaseUrl $linkBaseUrl = null,
    ) {
    }

    /**
     * Hands the message to the mailer: to the queue when the shop has one. The mail
     * gets an identifier that travels with it, so a worker sends it once even when the
     * queue hands it out twice ({@see SentMailGuardListener}). The identifier goes on a
     * copy: a caller that sends the same message again, to someone else, sends a new mail.
     */
    public function send(Email $message): void
    {
        $message = clone $message;

        if (!$message->getHeaders()->has(SentMailGuardListener::MAIL_ID_HEADER)) {
            $message->getHeaders()->addTextHeader(SentMailGuardListener::MAIL_ID_HEADER, SentMailGuardListener::newMailId());
        }

        $this->mailer->send($message);
    }

    /**
     * Hands the message to the mail server now, whether the shop has a queue or not:
     * for a test of the mail configuration, whose only point is the server's answer.
     * Any refusal is thrown to the caller.
     */
    public function sendNow(Email $message): void
    {
        $this->transport->send($message);
    }

    /**
     * Builds a message of the shop and hands it to the mail server now, queue or not:
     * for a test of the message, whose only point is the server's answer. Nothing is
     * written in the history of an order the test variables may name.
     *
     * @param array<string, mixed> $messageParameters
     *
     * @throws EmailNotSentException when the shop has no address to send from
     */
    public function sendTestMessage(string $messageCode, string $recipient, array $messageParameters = [], ?string $locale = null): void
    {
        $this->sendNow($this->createEmailMessage($messageCode, $this->testSender($messageCode), [$recipient => $recipient], $messageParameters, $locale));
    }

    /**
     * Sends a mail of the given subject and body to test the mail settings, handed to the
     * mail server now, queue or not.
     *
     * @throws EmailNotSentException when the shop has no address to send from
     */
    public function sendTestMail(string $recipient, string $subject, string $htmlBody): void
    {
        // The text part is the HTML one without its tags and entities.
        $this->sendNow($this->createSimpleEmailMessage($this->testSender('mail_settings_test'), [$recipient => $recipient], $subject, $htmlBody, html_entity_decode(strip_tags($htmlBody), \ENT_QUOTES | \ENT_HTML5)));
    }

    /**
     * @return array<string, string> the address and the name of the shop
     *
     * @throws EmailNotSentException when the shop has no address to send from
     */
    private function testSender(string $messageCode): array
    {
        $storeEmail = (string) ConfigQuery::getStoreEmail();

        if ('' === $storeEmail) {
            throw EmailNotSentException::storeEmailMissing($messageCode);
        }

        return [$storeEmail => (string) ConfigQuery::getStoreName()];
    }

    /**
     * Send a message to the customer.
     *
     * A message that cannot be sent is logged and swallowed: a mail is never worth
     * breaking the process that asked for it. A caller that has to know uses
     * {@see self::sendEmailToCustomerOrFail()}.
     *
     * @param array $messageParameters an array of (name => value) parameters that will be available in the message
     */
    public function sendEmailToCustomer(string $messageCode, Customer $customer, array $messageParameters = []): void
    {
        try {
            $this->sendEmailToCustomerOrFail($messageCode, $customer, $messageParameters);
        } catch (EmailNotSentException) {
            // Already logged where it was raised.
        }
    }

    /**
     * Send a message to the customer, and tell the caller when it did not leave.
     *
     * @param array $messageParameters an array of (name => value) parameters that will be available in the message
     *
     * @throws EmailNotSentException
     */
    public function sendEmailToCustomerOrFail(string $messageCode, Customer $customer, array $messageParameters = []): void
    {
        // Always add the customer ID to the parameters
        $messageParameters['customer_id'] = $customer->getId();

        $this->inTheSaleUnitOfTheOrder($messageParameters, function () use ($messageCode, $customer, $messageParameters): void {
            $this->sendEmailMessageOrFail(
                $messageCode,
                [ConfigQuery::getStoreEmail() => ConfigQuery::getStoreName()],
                [$customer->getEmail() => $customer->getFirstname().' '.$customer->getLastname()],
                $messageParameters,
                $customer->getCustomerLang()->getLocale(),
            );
        });
    }

    /**
     * Send a message to the shop managers.
     *
     * @param array $messageParameters an array of (name => value) parameters that will be available in the message
     * @param array $replyTo           Reply to addresses. An array of (email-address => name) [optional]
     */
    public function sendEmailToShopManagers(string $messageCode, array $messageParameters = [], array $replyTo = []): void
    {
        try {
            $this->sendEmailToShopManagersOrFail($messageCode, $messageParameters, $replyTo);
        } catch (EmailNotSentException) {
            // Already logged where it was raised.
        }
    }

    /**
     * Send a message to the shop managers, and tell the caller when it did not leave.
     *
     * @param array $messageParameters an array of (name => value) parameters that will be available in the message
     * @param array $replyTo           Reply to addresses. An array of (email-address => name) [optional]
     *
     * @throws EmailNotSentException
     */
    public function sendEmailToShopManagersOrFail(string $messageCode, array $messageParameters = [], array $replyTo = []): void
    {
        $this->inTheSaleUnitOfTheOrder($messageParameters, function () use ($messageCode, $messageParameters, $replyTo): void {
            $this->sendEmailToTheShopManagersOrFail($messageCode, $messageParameters, $replyTo);
        });
    }

    /**
     * @throws EmailNotSentException
     */
    private function sendEmailToTheShopManagersOrFail(string $messageCode, array $messageParameters, array $replyTo): void
    {
        $storeName = ConfigQuery::getStoreName();

        // Build the list of email recipients
        $recipients = ConfigQuery::getNotificationEmailsList();

        $to = [];

        foreach ($recipients as $recipient) {
            $to[$recipient] = $storeName;
        }

        if ([] === $to) {
            $exception = EmailNotSentException::noShopNotificationRecipient($messageCode);
            Tlog::getInstance()->addError($exception->getMessage());

            throw $exception;
        }

        $this->sendEmailMessageOrFail(
            $messageCode,
            [ConfigQuery::getStoreEmail() => $storeName],
            $to,
            $messageParameters,
            null,
            [],
            [],
            $replyTo,
        );
    }

    /**
     * Send a message to the customer.
     *
     * @param array       $from              From addresses. An array of (email-address => name)
     * @param array       $to                To addresses. An array of (email-address => name)
     * @param array       $messageParameters an array of (name => value) parameters that will be available in the message
     * @param string|null $locale            if null, the default store locale is used
     * @param array       $cc                Cc addresses. An array of (email-address => name) [optional]
     * @param array       $bcc               Bcc addresses. An array of (email-address => name) [optional]
     * @param array       $replyTo           Reply to addresses. An array of (email-address => name) [optional]
     */
    public function sendEmailMessage(
        string $messageCode,
        array $from,
        array $to,
        array $messageParameters = [],
        ?string $locale = null,
        array $cc = [],
        array $bcc = [],
        array $replyTo = [],
    ): void {
        try {
            $this->sendEmailMessageOrFail($messageCode, $from, $to, $messageParameters, $locale, $cc, $bcc, $replyTo);
        } catch (EmailNotSentException) {
            // Already logged where it was raised.
        }
    }

    /**
     * Send a message built from a message code, and tell the caller when it did not leave.
     *
     * The single place a message is actually handed to the transport. What went wrong
     * is logged here, with everything the server may need; what the exception carries
     * is what a caller may show, and names neither a recipient nor a transport.
     *
     * With a queue, "sent" means queued: only a mail that could not be built or queued
     * throws here. One the mail server refuses later is set aside with the failed jobs.
     *
     * @param array       $from              From addresses. An array of (email-address => name)
     * @param array       $to                To addresses. An array of (email-address => name)
     * @param array       $messageParameters an array of (name => value) parameters that will be available in the message
     * @param string|null $locale            if null, the default store locale is used
     * @param array       $cc                Cc addresses. An array of (email-address => name) [optional]
     * @param array       $bcc               Bcc addresses. An array of (email-address => name) [optional]
     * @param array       $replyTo           Reply to addresses. An array of (email-address => name) [optional]
     *
     * @throws EmailNotSentException
     */
    public function sendEmailMessageOrFail(
        string $messageCode,
        array $from,
        array $to,
        array $messageParameters = [],
        ?string $locale = null,
        array $cc = [],
        array $bcc = [],
        array $replyTo = [],
    ): void {
        $this->inTheSaleUnitOfTheOrder(
            $messageParameters,
            fn () => $this->sendTheEmailMessageOrFail($messageCode, $from, $to, $messageParameters, $locale, $cc, $bcc, $replyTo),
        );
    }

    /**
     * @throws EmailNotSentException
     */
    private function sendTheEmailMessageOrFail(
        string $messageCode,
        array $from,
        array $to,
        array $messageParameters,
        ?string $locale,
        array $cc,
        array $bcc,
        array $replyTo,
    ): void {
        $storeEmail = ConfigQuery::getStoreEmail();

        if (empty($storeEmail)) {
            $exception = EmailNotSentException::storeEmailMissing($messageCode);
            Tlog::getInstance()->addError($exception->getMessage());

            throw $exception;
        }
        if ([] === $to) {
            $exception = EmailNotSentException::emptyRecipientList($messageCode);
            Tlog::getInstance()->addWarning($exception->getMessage());

            throw $exception;
        }

        try {
            $cc += $this->copyOfTheCompanyOf($messageParameters, $to, $cc);

            $instance = $this->createEmailMessage($messageCode, $from, $to, $messageParameters, $locale, $cc, $bcc, $replyTo);
            $this->tagWithTheOrderItIsAbout($instance, $messageCode, $messageParameters);

            $this->send($instance);
        } catch (\Exception $ex) {
            // The raw reason names the recipient: the server log is the only place
            // for it. The credentials of the transport are not even wanted there.
            Tlog::getInstance()->addError(
                \sprintf('Error while sending email message %s: ', $messageCode).TransportCredentials::hide($ex->getMessage()),
            );

            throw EmailNotSentException::sendingFailed($messageCode, $ex);
        }
    }

    /**
     * Runs a send with the configuration of the sale unit the order of the message was
     * placed on, so that its sender, its name and its notification recipients are the
     * unit's, from a command as well as from a request. A message about no order, or
     * sent by a shop that sells from no sale unit, runs with the configuration in scope.
     *
     * @param array<string, mixed> $messageParameters
     */
    private function inTheSaleUnitOfTheOrder(array $messageParameters, callable $send): void
    {
        if (null === $this->saleUnitConfig || !$this->saleUnitConfig->isActive()) {
            $send();

            return;
        }

        $this->saleUnitConfig->runForOrderId($this->orderIdFromMessageParameters($messageParameters), $send);
    }

    /**
     * Names, on the mail itself, the order it is about, when it is about one.
     *
     * The line in the order history is written once the mail server has accepted the
     * mail ({@see OrderEmailHistoryListener}), which is in this request when the shop
     * has no queue and in a worker, minutes later, when it has one: an order history
     * saying a customer was written to when nothing left the shop is worse than one
     * that says nothing. Only the order id and the message code travel, never the
     * body or the address, in headers of the mail that the history listener takes
     * off before the mail leaves the shop: the customer never receives them.
     *
     * @param array<string, mixed> $messageParameters
     */
    private function tagWithTheOrderItIsAbout(Email $email, string $messageCode, array $messageParameters): void
    {
        $orderId = $this->orderIdFromMessageParameters($messageParameters);

        if (null === $orderId) {
            return;
        }

        $email->getHeaders()
            ->addTextHeader(OrderEmailHistoryListener::ORDER_ID_HEADER, (string) $orderId)
            ->addTextHeader(OrderEmailHistoryListener::MESSAGE_CODE_HEADER, $messageCode);
    }

    /**
     * The address the company of an order wants a copy of its e-mails at, for a message sent to
     * the customer of that order: the company records one when it wants to follow what its
     * buyers order. This is the single place a message is handed over, so the confirmation, the
     * status changes, the shipping notice and the messages of the modules all get it. The shop
     * managers are not the customer and receive no copy, and a message about no order reads
     * nothing; the message about the order of a customer with no company costs one read of the order.
     *
     * @param array<string, mixed>  $messageParameters
     * @param array<string, string> $to                the recipients of the message
     * @param array<string, string> $cc                the copies it already has
     *
     * @return array<string, string> the copy to add, an array of (email-address => company name), empty for none
     */
    private function copyOfTheCompanyOf(array $messageParameters, array $to, array $cc): array
    {
        $orderId = $this->orderIdFromMessageParameters($messageParameters);

        if (null === $orderId) {
            return [];
        }

        /** @var array{CompanyId: int|string|null, CustomerId: int|string}|null $order */
        $order = OrderQuery::create()->filterById($orderId)->select(['CompanyId', 'CustomerId'])->findOne();

        if (!\is_array($order) || null === $order['CompanyId']) {
            return [];
        }

        /** @var array{Name: string, NotificationEmail: string|null}|null $company */
        $company = CompanyQuery::create()->filterById((int) $order['CompanyId'])->select(['Name', 'NotificationEmail'])->findOne();
        $copy = \is_array($company) ? trim((string) $company['NotificationEmail']) : '';

        if ('' === $copy) {
            return [];
        }

        $customerEmail = (string) CustomerQuery::create()->filterById((int) $order['CustomerId'])->select('Email')->findOne();
        $recipients = array_map(strtolower(...), array_map(strval(...), array_keys($to)));

        if ('' === $customerEmail || !\in_array(strtolower($customerEmail), $recipients, true)) {
            return [];
        }

        $known = array_map(strtolower(...), array_map(strval(...), [...array_keys($to), ...array_keys($cc)]));

        return \in_array(strtolower($copy), $known, true) ? [] : [$copy => (string) $company['Name']];
    }

    /**
     * @param array<string, mixed> $messageParameters
     */
    private function orderIdFromMessageParameters(array $messageParameters): ?int
    {
        $orderId = $messageParameters[self::ORDER_ID_PARAMETER] ?? null;

        if (\is_int($orderId) && $orderId > 0) {
            return $orderId;
        }

        if (\is_string($orderId) && ctype_digit($orderId) && (int) $orderId > 0) {
            return (int) $orderId;
        }

        $orderRef = $messageParameters[self::ORDER_REF_PARAMETER] ?? null;

        if (!\is_string($orderRef) || '' === $orderRef) {
            return null;
        }

        return OrderQuery::create()->findOneByRef($orderRef)?->getId();
    }

    /**
     * Create a SwiftMessage instance from a given message code.
     *
     * @param array       $from              From addresses. An array of (email-address => name)
     * @param array       $to                To addresses. An array of (email-address => name)
     * @param array       $messageParameters an array of (name => value) parameters that will be available in the message
     * @param string|null $locale            if null, the default store locale is used
     * @param array       $cc                Cc addresses. An array of (email-address => name) [optional]
     * @param array       $bcc               Bcc addresses. An array of (email-address => name) [optional]
     * @param array       $replyTo           Reply to addresses. An array of (email-address => name) [optional]
     *
     * @throws \Exception
     */
    public function createEmailMessage(string $messageCode, array $from, array $to, array $messageParameters = [], ?string $locale = null, array $cc = [], array $bcc = [], array $replyTo = []): Email
    {
        $message = MessageQuery::getFromName($messageCode);

        if (null === $locale) {
            $locale = Lang::getDefaultLanguage()->getLocale();
        }

        $message->setLocale($locale);
        $parser = $this->parserFor($message);
        $parser->setTemplateDefinition(
            $parser->getTemplateDefinition() ?: $this->templateHelper->getActiveMailTemplate()
        );

        $build = fn (): Email => $this->renderEmailMessage($parser, $message, $locale, $from, $to, $messageParameters, $cc, $bcc, $replyTo);

        // The parser is shared by every email of the process and keeps what it is assigned:
        // what this email assigns must not reach the next one. A parser that cannot give its
        // variables back is used as it is.
        return method_exists($parser, 'runWithIsolatedVariables') ? $parser->runWithIsolatedVariables($build) : $build();
    }

    private function renderEmailMessage(ParserInterface $parser, Message $message, string $locale, array $from, array $to, array $messageParameters, array $cc, array $bcc, array $replyTo): Email
    {
        // Assign parameters
        foreach ($messageParameters as $name => $value) {
            $parser->assign($name, $value);
        }

        // As the parser uses the lang stored in the session, temporarly set the required language into the session.
        // This is required in the back office when sending emails to customers, that may use a different locale than
        // the current one.
        // There is no session on the command line, where emails are sent from commands and
        // scheduled tasks, so nothing to swap there: the requested locale is then only carried
        // by the message itself.
        $request = $parser->getRequest();
        $session = $request?->hasSession() ? $request->getSession() : null;
        $session = $session instanceof Session ? $session : null;

        $currentLang = null !== $session
            ? (TheliaRequest::$isAdminEnv ? $session->getAdminLang() : $session->getLang())
            : null;

        $languageHandedToParser = false;
        $translator = Translator::getInstance();
        $previousTranslatorLocale = $translator->getLocale();
        $translatorLocaleChanged = false;

        if (null !== $requiredLang = LangQuery::create()->findOneByLocale($locale)) {
            $this->setLanguageSession($session, $requiredLang);

            // Without a session (a command, a scheduled task) the parser has no language to
            // read: the template would be rendered in the default language of the translator
            // whatever the customer speaks. The language of the message is handed over instead.
            if (null === $session) {
                $parser->assign('locale', $requiredLang->getLocale());
                $parser->assign('lang_code', $requiredLang->getCode());
                $parser->assign('lang_id', $requiredLang->getId());
                $languageHandedToParser = true;

                // The loops and the translator have no session either: they read the translator's
                // locale, as an export written in a customer's language does.
                $translator->setLocale($requiredLang->getLocale());
                $translatorLocaleChanged = true;
            }
        }

        try {
            $email = (new Email());

            $this->setupMessageHeaders($email, $from, $to, $cc, $bcc, $replyTo);

            // A mail is read away from the page that sent it: its links are built on the
            // address of the shop, not on a host the request was addressed to.
            $linkBaseUrl = ($this->linkBaseUrl ?? new MailLinkBaseUrl())->resolve($request, $locale);

            if (null === $linkBaseUrl) {
                $message->buildMessage($parser, $email);
            } else {
                URL::getInstance()->withBaseUrl($linkBaseUrl, static fn (): Email => $message->buildMessage($parser, $email));
            }

            return $email;
        } finally {
            // Restore on every path: sendEmailMessage() deliberately swallows a rendering
            // failure so the request survives it, which would otherwise leave the visitor's
            // session in the language of an email they never received.
            $this->setLanguageSession($session, $currentLang);

            // The parser is shared and keeps what it is assigned: the language handed over above
            // must not leak into the next render without a session (another mail, a PDF).
            if ($languageHandedToParser) {
                $parser->assign('locale', null);
                $parser->assign('lang_code', null);
                $parser->assign('lang_id', null);
            }

            if ($translatorLocaleChanged) {
                $translator->setLocale($previousTranslatorLocale);
            }
        }
    }

    /**
     * Session::getLang(), which the parsers and the translator read to localize a render,
     * returns the admin language as soon as the request runs in an admin environment. The
     * language of an email therefore has to be written to that slot there: swapping the front
     * office one would silently do nothing, and a customer email triggered by a back office
     * action would render in the language of the administrator's interface.
     */
    protected function setLanguageSession(?Session $session, ?Lang $lang): void
    {
        if (null === $session || null === $lang) {
            return;
        }

        if (TheliaRequest::$isAdminEnv) {
            $session->setAdminLang($lang);
        } else {
            $session->setLang($lang);
        }
    }

    /**
     * Create a SwiftMessage instance from text.
     *
     * @param array  $from     From addresses. An array of (email-address => name)
     * @param array  $to       To addresses. An array of (email-address => name)
     * @param string $subject  the message subject
     * @param string $htmlBody the HTML message body, or null
     * @param string $textBody the text message body, or null
     * @param array  $cc       Cc addresses. An array of (email-address => name) [optional]
     * @param array  $bcc      Bcc addresses. An array of (email-address => name) [optional]
     * @param array  $replyTo  Reply to addresses. An array of (email-address => name) [optional]
     *
     * @return Email the generated and built message
     */
    public function createSimpleEmailMessage(array $from, array $to, string $subject, string $htmlBody, string $textBody, array $cc = [], array $bcc = [], array $replyTo = []): Email
    {
        $email = (new Email());

        $this->setupMessageHeaders($email, $from, $to, $cc, $bcc, $replyTo);

        $email->subject($subject);
        $email->text($textBody);
        $email->html($htmlBody);

        return $email;
    }

    /**
     * @param array  $from     From addresses. An array of (email-address => name)
     * @param array  $to       To addresses. An array of (email-address => name)
     * @param string $subject  the message subject
     * @param string $htmlBody the HTML message body, or null
     * @param string $textBody the text message body, or null
     * @param array  $cc       Cc addresses. An array of (email-address => name) [optional]
     * @param array  $bcc      Bcc addresses. An array of (email-address => name) [optional]
     * @param array  $replyTo  Reply to addresses. An array of (email-address => name) [optional]
     */
    public function sendSimpleEmailMessage(array $from, array $to, string $subject, string $htmlBody, string $textBody, array $cc = [], array $bcc = [], array $replyTo = []): void
    {
        $email = $this->createSimpleEmailMessage($from, $to, $subject, $htmlBody, $textBody, $cc, $bcc, $replyTo);

        $this->send($email);
    }

    /**
     * @param array $from    From addresses. An array of (email-address => name)
     * @param array $to      To addresses. An array of (email-address => name)
     * @param array $cc      Cc addresses. An array of (email-address => name) [optional]
     * @param array $bcc     Bcc addresses. An array of (email-address => name) [optional]
     * @param array $replyTo Reply to addresses. An array of (email-address => name) [optional]
     */
    protected function setupMessageHeaders(Email $email, array $from, array $to, array $cc = [], array $bcc = [], array $replyTo = []): void
    {
        // Add from addresses
        foreach ($from as $address => $name) {
            $email->addFrom(new Address($address, $name));
        }

        // Add to addresses
        foreach ($to as $address => $name) {
            $email->addTo(new Address($address, $name));
        }

        // Add cc addresses
        foreach ($cc as $address => $name) {
            $email->addCc(new Address($address, $name));
        }

        // Add bcc addresses
        foreach ($bcc as $address => $name) {
            $email->addBcc(new Address($address, $name));
        }

        // Add reply to addresses
        foreach ($replyTo as $address => $name) {
            $email->addReplyTo(new Address($address, $name));
        }
    }

    /**
     * The parser that renders the message: the one that claims its template file, or the
     * default parser for a message with no template file at all, which renders from its
     * body stored in the database. The back office previews a message with it, so that
     * what it shows is what would be sent. Its template definition is the caller's to set.
     *
     * @throws \Exception when no parser claims the template file and the message has no body of its own
     */
    public function parserFor(Message $message): ParserInterface
    {
        // The parser is chosen by testing whether a matching template file exists: by the
        // base name of that file (e.g. "password"), never by the message code (e.g.
        // "lost_password"), the two frequently differ. A message with no template file has
        // no file for a parser to claim: asking the resolver for one would report a missing
        // resource, and sendEmailMessage() would swallow it, the mail silently lost.
        $templateFileName = (string) ($message->getHtmlTemplateFileName() ?: $message->getTextTemplateFileName());

        if ('' === $templateFileName) {
            return $this->parserResolver->getDefaultParser();
        }

        try {
            return $this->parserResolver->getParser(
                $this->templateHelper->getActiveMailTemplate()->getAbsolutePath(),
                pathinfo($templateFileName, \PATHINFO_FILENAME),
            );
        } catch (ResourceNotFoundException $noParserClaimsTheFile) {
            // The mail theme in use may be older than the message (a shop updated before its
            // theme): a message that carries a body of its own is then rendered from it, as
            // Message::buildMessage() does for a template file it cannot load.
            if ('' !== trim((string) $message->getHtmlMessage()) || '' !== trim((string) $message->getTextMessage())) {
                return $this->parserResolver->getDefaultParser();
            }

            throw $noParserClaimsTheFile;
        }
    }
}
