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

namespace Thelia\Tests\Integration\Domain\Webhook;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\Chunk\DataChunk;
use Symfony\Component\HttpClient\Exception\TimeoutException;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\Response\ResponseStream;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\StampInterface;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;
use Thelia\Core\Security\Encryption\SecretCipher;
use Thelia\Core\Security\Encryption\StoredSecret;
use Thelia\Core\Translation\StoredMessage;
use Thelia\Domain\Webhook\Message\DeliverWebhook;
use Thelia\Domain\Webhook\Message\DeliverWebhookHandler;
use Thelia\Domain\Webhook\WebhookDeliverer;
use Thelia\Domain\Webhook\WebhookDeliveryTransport;
use Thelia\Domain\Webhook\WebhookRetryPolicy;
use Thelia\Domain\Webhook\WebhookSigner;
use Thelia\Domain\Webhook\WebhookStatus;
use Thelia\Domain\Webhook\WebhookUrlValidator;
use Thelia\Model\WebhookDelivery;
use Thelia\Model\WebhookDeliveryQuery;
use Thelia\Model\WebhookSubscription;
use Thelia\Model\WebhookSubscriptionQuery;
use Thelia\Test\IntegrationTestCase;

final class DeliverWebhookHandlerTest extends IntegrationTestCase
{
    private const SECRET = 'whsec_handler';

    /** @var list<Envelope> */
    private array $dispatched = [];
    private int $requests = 0;
    private int $answerCode = 500;
    private string $answerBody = 'answer';
    private ?\Throwable $throwOnRequest = null;
    private int $chunksServed = 0;
    private bool $endlessClient = false;
    private bool $bodyBreaks = false;

    protected function setUp(): void
    {
        parent::setUp();
        WebhookSubscriptionQuery::create()->deleteAll($this->getPropelConnection());
        $this->dispatched = [];
        $this->requests = 0;
        $this->answerCode = 500;
    }

    public function testAFailureOnAQueueIsRetriedLaterAndTheDeliveryStaysPending(): void
    {
        [$subscription, $delivery] = $this->delivery();

        $this->handler(inline: false)(new DeliverWebhook($delivery->getId()));

        $reread = $this->reread($delivery);
        self::assertSame(WebhookStatus::DELIVERY_PENDING, $reread->getStatus());
        self::assertSame(1, $reread->getAttempts());
        self::assertCount(1, $this->dispatched);
        self::assertEquals(new DeliverWebhook($delivery->getId()), $this->dispatched[0]->getMessage());
        self::assertSame(60000, $this->dispatched[0]->last(DelayStamp::class)?->getDelay());
        self::assertSame(WebhookStatus::SUBSCRIPTION_ACTIVE, $this->subscription($subscription)->getStatus());
    }

    public function testTheDelayGrowsWithTheAttempt(): void
    {
        [, $delivery] = $this->delivery(attempts: 2);

        $this->handler(inline: false)(new DeliverWebhook($delivery->getId()));

        self::assertSame(1800000, $this->dispatched[0]->last(DelayStamp::class)?->getDelay());
    }

    public function testTheLastFailedAttemptFailsTheDeliveryAndPutsTheSubscriptionInError(): void
    {
        [$subscription, $delivery] = $this->delivery(attempts: 4);

        $this->handler(inline: false)(new DeliverWebhook($delivery->getId()));

        $reread = $this->reread($delivery);
        self::assertSame(WebhookStatus::DELIVERY_FAILED, $reread->getStatus());
        self::assertSame(5, $reread->getAttempts());
        self::assertSame([], $this->dispatched);
        $subscription = $this->subscription($subscription);
        self::assertSame(WebhookStatus::SUBSCRIPTION_ERROR, $subscription->getStatus());
        self::assertNotNull($subscription->getFailedAt());
        self::assertStringNotContainsString(self::SECRET, (string) $subscription->getFailureReason());
    }

    public function testTheLastFailedAttemptOfAReplayedDeliveryLeavesTheSubscriptionActive(): void
    {
        [$subscription, $delivery] = $this->delivery(attempts: 4);
        $delivery->setReplayedAt(new \DateTimeImmutable())->save($this->getPropelConnection());

        $this->handler(inline: false)(new DeliverWebhook($delivery->getId()));

        self::assertSame(WebhookStatus::DELIVERY_FAILED, $this->reread($delivery)->getStatus());
        self::assertSame(WebhookStatus::SUBSCRIPTION_ACTIVE, $this->subscription($subscription)->getStatus());
    }

    public function testWithoutAQueueAFailureIsNotRetriedAndDoesNotSilenceTheSubscription(): void
    {
        [$subscription, $delivery] = $this->delivery();

        $this->handler(inline: true)(new DeliverWebhook($delivery->getId()));

        self::assertSame(WebhookStatus::DELIVERY_FAILED, $this->reread($delivery)->getStatus());
        self::assertSame([], $this->dispatched);
        self::assertSame(WebhookStatus::SUBSCRIPTION_ACTIVE, $this->subscription($subscription)->getStatus());
    }

    public function testASuccessfulRetrySettlesTheDelivery(): void
    {
        [, $delivery] = $this->delivery(attempts: 2);
        $this->answerCode = 204;

        $this->handler(inline: false)(new DeliverWebhook($delivery->getId()));

        $reread = $this->reread($delivery);
        self::assertSame(WebhookStatus::DELIVERY_SUCCEEDED, $reread->getStatus());
        self::assertSame(3, $reread->getAttempts());
        self::assertSame([], $this->dispatched);
    }

    public function testAMessageDeliveredTwiceSendsOnce(): void
    {
        [, $delivery] = $this->delivery();
        $this->answerCode = 200;
        $handler = $this->handler(inline: false);

        $handler(new DeliverWebhook($delivery->getId()));
        $handler(new DeliverWebhook($delivery->getId()));

        self::assertSame(1, $this->requests);
    }

    public function testALateMessageForAnAlreadyFailedDeliveryIsNotSent(): void
    {
        [, $delivery] = $this->delivery(attempts: 5);
        $delivery->setStatus(WebhookStatus::DELIVERY_FAILED)->save($this->getPropelConnection());

        $this->handler(inline: false)(new DeliverWebhook($delivery->getId()));

        self::assertSame(0, $this->requests);
        self::assertSame(5, $this->reread($delivery)->getAttempts());
    }

    public function testAnUnexpectedErrorWhileSendingIsRecordedWithoutItsMessage(): void
    {
        [$subscription, $delivery] = $this->delivery();
        $subscription->setUrl('https://hooks.example.com/in')->save($this->getPropelConnection());
        $this->throwOnRequest = new \ValueError('secret '.self::SECRET);

        $this->handler(inline: true)(new DeliverWebhook($delivery->getId()));

        $reread = $this->reread($delivery);
        self::assertSame(1, $reread->getAttempts());
        self::assertStringNotContainsString(\ValueError::class, (string) $reread->getResponseBody());
        self::assertSame('other', json_decode((string) $reread->getResponseBody(), true)['kind'] ?? null);
        self::assertSame('The request could not reach the address.', $reread->getResponseBodyText('en_US'));
    }

    public function testTheFailureOfASubscriptionIsStoredAsAMessageAndReadInTheLanguageOfItsReader(): void
    {
        [$subscription, $delivery] = $this->delivery(attempts: 4);
        $this->throwOnRequest = new TransportException('Failed to connect to 127.0.0.1 port 9 after 0 ms: Couldn\'t connect to server for "https://127.0.0.1:9/".');

        $this->handler(inline: false)(new DeliverWebhook($delivery->getId()));

        $subscription = $this->subscription($subscription);
        $stored = (string) $subscription->getFailureReason();
        self::assertNotNull(StoredMessage::decode($stored), 'The failure is stored as a message, not as a sentence: '.$stored);
        self::assertSame('connection_refused', json_decode($stored, true)['kind'] ?? null);
        self::assertStringNotContainsString((string) $delivery->getDeliveryUuid(), $stored);

        $french = (string) $subscription->getFailureReasonText('fr_FR');
        $english = (string) $subscription->getFailureReasonText('en_US');
        self::assertSame('La dernière livraison a échoué après 5 tentatives. L\'adresse a refusé la connexion.', $french);
        self::assertSame('The last delivery failed after 5 attempts. The address refused the connection.', $english);

        foreach ([$french, $english, (string) $this->reread($delivery)->getResponseBodyText('fr_FR')] as $shown) {
            self::assertStringNotContainsString((string) $delivery->getDeliveryUuid(), $shown);
            self::assertStringNotContainsString('\\', $shown, 'No PHP class name is shown.');
        }
    }

    public function testASigningSecretThatCannotBeReadIsNamedInsteadOfTheAddress(): void
    {
        [$subscription, $delivery] = $this->delivery(attempts: 4);
        StoredSecret::useCipher(static fn (): SecretCipher => new SecretCipher(SecretCipher::generateKey()));

        try {
            $this->handler(inline: false)(new DeliverWebhook($delivery->getId()));
        } finally {
            StoredSecret::useCipher(static fn (): SecretCipher => static::getContainer()->get(SecretCipher::class));
        }

        self::assertSame(0, $this->requests);
        self::assertSame(
            'The signing secret cannot be read: check THELIA_ENCRYPTION_KEY, or set the secret again.',
            $this->reread($delivery)->getResponseBodyText('en_US'),
        );
        self::assertStringContainsString('THELIA_ENCRYPTION_KEY', (string) $this->subscription($subscription)->getFailureReasonText('fr_FR'));
        self::assertStringContainsString('Le secret de signature', (string) $this->subscription($subscription)->getFailureReasonText('fr_FR'));
    }

    public function testAnAnswerWithAnErrorStatusIsTheReasonOfTheFailure(): void
    {
        [$subscription, $delivery] = $this->delivery(attempts: 4);
        $this->answerCode = 503;

        $this->handler(inline: false)(new DeliverWebhook($delivery->getId()));

        self::assertSame(
            'La dernière livraison a échoué après 5 tentatives. L\'adresse a répondu avec le statut HTTP 503.',
            $this->subscription($subscription)->getFailureReasonText('fr_FR'),
        );
        self::assertSame('answer', $this->reread($delivery)->getResponseBodyText('fr_FR'), 'The answer of the receiver is shown as it came.');
    }

    /**
     * @return iterable<string, array{\Throwable, string, string}>
     */
    public static function transportErrors(): iterable
    {
        yield 'timeout' => [new TimeoutException('Idle timeout reached for "https://hooks.example.com/in".'), 'timeout', 'L\'adresse n\'a pas répondu à temps.'];
        yield 'timeout in words' => [new TransportException('Operation timed out after 10001 milliseconds with 0 bytes received for "https://hooks.example.com/in".'), 'timeout', 'L\'adresse n\'a pas répondu à temps.'];
        yield 'connection refused' => [new TransportException('Connection refused for "https://hooks.example.com/in".'), 'connection_refused', 'L\'adresse a refusé la connexion.'];
        yield 'tls' => [new TransportException('SSL certificate problem: self-signed certificate for "https://hooks.example.com/in".'), 'tls', 'La connexion sécurisée à l\'adresse a échoué (certificat TLS).'];
        yield 'dns' => [new TransportException('Could not resolve host: hooks.example.com for "https://hooks.example.com/in".'), 'dns', 'Le nom d\'hôte de l\'adresse est introuvable.'];
        yield 'refused, at an address whose host says ssl' => [new TransportException('Connection refused for "https://ssl.partenaire.fr/hook".'), 'connection_refused', 'L\'adresse a refusé la connexion.'];
        yield 'refused, curl naming an ssl host' => [new TransportException('Failed to connect to ssl.partenaire.fr port 443 after 3 ms: Couldn\'t connect to server for "https://ssl.partenaire.fr/hook".'), 'connection_refused', 'L\'adresse a refusé la connexion.'];
        yield 'reset, not refused' => [new TransportException('Connection reset by peer for "https://hooks.example.com/in".'), 'other', 'La requête n\'a pas pu atteindre l\'adresse.'];
        yield 'other' => [new TransportException('Unsupported protocol for "https://hooks.example.com/in".'), 'other', 'La requête n\'a pas pu atteindre l\'adresse.'];
    }

    #[DataProvider('transportErrors')]
    public function testATransportErrorIsRecordedByItsKind(\Throwable $error, string $kind, string $french): void
    {
        [, $delivery] = $this->delivery();
        $this->throwOnRequest = $error;

        $this->handler(inline: true)(new DeliverWebhook($delivery->getId()));

        $reread = $this->reread($delivery);
        $stored = (string) $reread->getResponseBody();
        self::assertSame($kind, json_decode($stored, true)['kind'] ?? null, $stored);
        self::assertStringNotContainsString('hooks.example.com', $stored, 'The address the exception quotes is not kept.');
        self::assertSame($french, $reread->getResponseBodyText('fr_FR'));
    }

    /**
     * The receiver answered with a status, then its body broke off: the status is what it
     * said, and no message of the shop is mixed with what came from the receiver.
     */
    public function testABodyThatBreaksOffAfterTheStatusKeepsTheStatusAndNoMessage(): void
    {
        [, $delivery] = $this->delivery();
        $this->answerCode = 503;
        $this->bodyBreaks = true;

        $this->handler(inline: true)(new DeliverWebhook($delivery->getId()));

        $reread = $this->reread($delivery);
        self::assertSame(503, $reread->getResponseCode());
        self::assertNull(StoredMessage::decode($reread->getResponseBody()), (string) $reread->getResponseBody());
        self::assertStringNotContainsString('{"message"', (string) $reread->getResponseBodyText('fr_FR'));
    }

    /**
     * The column holds 255 characters: a reason too long to fit is left to the delivery
     * log, and what is kept is still a message that reads back.
     */
    public function testAFailureReasonTooLongForItsColumnFallsBackToAMessageThatStillReads(): void
    {
        [, $delivery] = $this->delivery(attempts: 5);
        $delivery->setResponseBody(StoredMessage::encode(new TranslatableMessage(str_repeat('The receiver said something long. ', 10))));

        $reason = (new \ReflectionMethod(DeliverWebhookHandler::class, 'failureReason'))->invoke(null, $delivery, 5);

        self::assertIsString($reason);
        self::assertLessThanOrEqual(255, mb_strlen($reason), $reason);
        $subscription = (new WebhookSubscription())->setFailureReason($reason);
        self::assertSame('La dernière livraison a échoué après 5 tentatives.', $subscription->getFailureReasonText('fr_FR'));
        self::assertSame('The last delivery failed after 5 attempts.', $subscription->getFailureReasonText('en_US'));
    }

    public function testTextsWrittenBeforeAreShownAsTheyAre(): void
    {
        [$subscription, $delivery] = $this->delivery();
        $subscription->setStatus(WebhookStatus::SUBSCRIPTION_ERROR)->setFailureReason('Delivery 0f3a failed after 5 attempts.')->save($this->getPropelConnection());
        $delivery->setResponseBody('Symfony\Component\HttpClient\Exception\TransportException')->save($this->getPropelConnection());

        self::assertSame('Delivery 0f3a failed after 5 attempts.', $this->subscription($subscription)->getFailureReasonText('fr_FR'));
        self::assertSame('Symfony\Component\HttpClient\Exception\TransportException', $this->reread($delivery)->getResponseBodyText('fr_FR'));
    }

    public function testAnAnswerOfTheReceiverThatLooksLikeAMessageIsShownAsItCame(): void
    {
        [, $delivery] = $this->delivery();
        $this->answerBody = '{"message":"The address did not answer in time.","parameters":{}}';

        $this->handler(inline: true)(new DeliverWebhook($delivery->getId()));

        self::assertSame($this->answerBody, $this->reread($delivery)->getResponseBodyText('fr_FR'));
    }

    public function testAnEndlessAnswerIsCutShort(): void
    {
        [, $delivery] = $this->delivery();
        $this->answerCode = 200;
        $this->endlessClient = true;

        $this->handler(inline: true)(new DeliverWebhook($delivery->getId()));

        $body = (string) $this->reread($delivery)->getResponseBody();
        self::assertSame(str_repeat('a', 1000), $body);
        self::assertLessThan(10, $this->chunksServed, 'The rest of the answer is not read.');
    }

    public function testASubscriptionTurnedOffMeanwhileIsNotCalled(): void
    {
        [$subscription, $delivery] = $this->delivery();
        $subscription->setStatus(WebhookStatus::SUBSCRIPTION_INACTIVE)->save($this->getPropelConnection());
        $this->answerCode = 200;

        $this->handler(inline: false)(new DeliverWebhook($delivery->getId()));

        self::assertSame(0, $this->requests);
        $reread = $this->reread($delivery);
        self::assertSame(WebhookStatus::DELIVERY_CANCELLED, $reread->getStatus());
        self::assertSame('Not sent: the subscription is not active.', $reread->getResponseBodyText('en_US'));
        self::assertSame('Non envoyé : l\'abonnement n\'est pas actif.', $reread->getResponseBodyText('fr_FR'));
    }

    public function testAMessageQueuedBeforeTheSubscriptionWentInErrorIsCancelledWithoutAFifthAttempt(): void
    {
        [$subscription, $delivery] = $this->delivery(attempts: 4);
        $subscription->setStatus(WebhookStatus::SUBSCRIPTION_ERROR)->save($this->getPropelConnection());
        $this->answerCode = 200;

        $this->handler(inline: false)(new DeliverWebhook($delivery->getId()));

        self::assertSame(0, $this->requests);
        $reread = $this->reread($delivery);
        self::assertSame(WebhookStatus::DELIVERY_CANCELLED, $reread->getStatus());
        self::assertSame(4, $reread->getAttempts());
        self::assertSame('Not sent: the subscription is in error.', $reread->getResponseBodyText('en_US'));
        self::assertSame('Non envoyé : l\'abonnement est en erreur.', $reread->getResponseBodyText('fr_FR'));
    }

    public function testAReplayThatFailsIsNotRetriedAndKeepsTheCountOfEveryAttempt(): void
    {
        [, $delivery] = $this->delivery(attempts: 1);
        $delivery->setReplayedAt(new \DateTimeImmutable())->save($this->getPropelConnection());
        $this->answerCode = 500;

        $this->handler(inline: false)(new DeliverWebhook($delivery->getId()));

        $reread = $this->reread($delivery);
        self::assertSame(WebhookStatus::DELIVERY_FAILED, $reread->getStatus());
        self::assertSame(2, $reread->getAttempts());
        self::assertSame([], $this->dispatched);
    }

    public function testADeliveryNotYetVisibleOnAQueueIsLookedForAgainLater(): void
    {
        $this->handler(inline: false)(new DeliverWebhook(987654321));

        self::assertCount(1, $this->dispatched);
        self::assertEquals(new DeliverWebhook(987654321, 1), $this->dispatched[0]->getMessage());
        $delay = $this->dispatched[0]->last(DelayStamp::class);
        self::assertGreaterThan(0, $delay?->getDelay());
        self::assertSame(0, $this->requests);
    }

    public function testTheLookupsStopAfterAFewTries(): void
    {
        $this->handler(inline: false)(new DeliverWebhook(987654321, 5));

        self::assertSame([], $this->dispatched);
    }

    public function testWithoutAQueueAMissingDeliveryIsNotLookedForAgain(): void
    {
        $this->handler(inline: true)(new DeliverWebhook(987654321));

        self::assertSame([], $this->dispatched);
    }

    public function testAnUnknownDeliveryIsIgnored(): void
    {
        $this->handler(inline: false)(new DeliverWebhook(987654321));

        self::assertSame(0, $this->requests);
    }

    /**
     * @return array{0: WebhookSubscription, 1: WebhookDelivery}
     */
    private function delivery(int $attempts = 0): array
    {
        $subscription = (new WebhookSubscription())
            ->setTitle('Handler')
            ->setUrl('https://hooks.example.com/in')
            ->setSecret(self::SECRET)
            ->setEvents('["order.created"]')
            ->setStatus(WebhookStatus::SUBSCRIPTION_ACTIVE);
        $subscription->save($this->getPropelConnection());

        $delivery = (new WebhookDelivery())
            ->setWebhookSubscription($subscription)
            ->setEvent('order.created')
            ->setDeliveryUuid(bin2hex(random_bytes(16)))
            ->setPayload('{"type":"order.created"}')
            ->setAttempts($attempts)
            ->setStatus(WebhookStatus::DELIVERY_PENDING);
        $delivery->save($this->getPropelConnection());

        return [$subscription, $delivery];
    }

    private function handler(bool $inline): DeliverWebhookHandler
    {
        $client = $this->endlessClient ? $this->endlessAnswerClient() : new MockHttpClient(function (): MockResponse {
            ++$this->requests;

            if (null !== $this->throwOnRequest) {
                throw $this->throwOnRequest;
            }

            $body = $this->bodyBreaks ? (static function (): \Generator {
                yield 'partial';

                throw new \RuntimeException('Connection reset by peer');
            })() : $this->answerBody;

            return new MockResponse($body, ['http_code' => $this->answerCode]);
        });

        $bus = new class($this->dispatched) implements MessageBusInterface {
            /** @param list<Envelope> $dispatched */
            public function __construct(private array &$dispatched)
            {
            }

            /** @param array<StampInterface> $stamps */
            public function dispatch(object $message, array $stamps = []): Envelope
            {
                return $this->dispatched[] = Envelope::wrap($message, $stamps);
            }
        };

        return new DeliverWebhookHandler(
            new WebhookDeliverer($client, new WebhookSigner(), new WebhookUrlValidator()),
            new WebhookRetryPolicy(),
            $bus,
            new WebhookDeliveryTransport($inline ? 'sync://' : 'doctrine://default'),
        );
    }

    private function reread(WebhookDelivery $delivery): WebhookDelivery
    {
        return WebhookDeliveryQuery::create()->findPk($delivery->getId(), $this->getPropelConnection());
    }

    private function subscription(WebhookSubscription $subscription): WebhookSubscription
    {
        return WebhookSubscriptionQuery::create()->findPk($subscription->getId(), $this->getPropelConnection());
    }

    private function endlessAnswerClient(): HttpClientInterface
    {
        $served = &$this->chunksServed;

        return new class($served) implements HttpClientInterface {
            public function __construct(private int &$served)
            {
            }

            public function request(string $method, string $url, array $options = []): ResponseInterface
            {
                return new class implements ResponseInterface {
                    public function getStatusCode(): int
                    {
                        return 200;
                    }

                    public function getHeaders(bool $throw = true): array
                    {
                        return [];
                    }

                    public function getContent(bool $throw = true): string
                    {
                        throw new \LogicException('The whole answer must not be read.');
                    }

                    public function toArray(bool $throw = true): array
                    {
                        return [];
                    }

                    public function cancel(): void
                    {
                    }

                    public function getInfo(?string $type = null): mixed
                    {
                        return null;
                    }
                };
            }

            public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
            {
                $response = is_iterable($responses) ? $responses[0] : $responses;

                return new ResponseStream((function () use ($response): \Generator {
                    for ($chunk = 0; $chunk < 1000; ++$chunk) {
                        ++$this->served;

                        yield $response => new DataChunk($chunk, str_repeat('a', 600));
                    }
                })());
            }

            public function withOptions(array $options): static
            {
                return $this;
            }
        };
    }
}
