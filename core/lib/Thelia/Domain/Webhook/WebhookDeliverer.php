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

namespace Thelia\Domain\Webhook;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Thelia\Core\Security\Encryption\EncryptionKeyException;
use Thelia\Core\Security\Encryption\SecretDecryptionException;
use Thelia\Core\Translation\StoredMessage;
use Thelia\Domain\Webhook\Exception\InvalidWebhookUrlException;
use Thelia\Log\Tlog;
use Thelia\Model\WebhookDelivery;
use Thelia\Model\WebhookSubscription;

final readonly class WebhookDeliverer
{
    private const int RESPONSE_BODY_LIMIT = 1000;

    public function __construct(
        #[Autowire(service: 'thelia.webhook.http_client')]
        private HttpClientInterface $client,
        private WebhookSigner $signer,
        private WebhookUrlValidator $urlValidator,
    ) {
    }

    /**
     * Sends one attempt and records its outcome on the delivery.
     */
    public function deliver(WebhookDelivery $delivery, WebhookSubscription $subscription): bool
    {
        $startedAt = hrtime(true);
        $code = null;
        $body = null;

        try {
            $this->urlValidator->validate($subscription->getUrl());

            $response = $this->client->request('POST', $subscription->getUrl(), [
                'headers' => $this->signer->headers($delivery->getPayload(), $subscription->getSecret(), $delivery->getDeliveryUuid(), time()),
                'body' => $delivery->getPayload(),
            ]);
            $code = $response->getStatusCode();
            $body = $this->safeBody($this->readLimited($response), $subscription->getSecret());
        } catch (EncryptionKeyException|SecretDecryptionException $exception) {
            // Nothing was sent: the address is not at fault.
            Tlog::getInstance()->addError(\sprintf('Webhook delivery %s not sent: %s', $delivery->getDeliveryUuid(), $exception->getMessage()));
            $body = StoredMessage::encode(new TranslatableMessage('The signing secret cannot be read: check THELIA_ENCRYPTION_KEY, or set the secret again.'));
        } catch (InvalidWebhookUrlException $exception) {
            // The validator words its refusals as messages to translate.
            $body = StoredMessage::encode(new TranslatableMessage($exception->getMessage()));
        } catch (\Throwable $exception) {
            // Neither the exception nor its message is kept: it quotes the address, and
            // a class name means nothing to a merchant. Its kind is what can be acted on.
            // A body that broke off after the status leaves the status, what the receiver
            // said, and no body: the column then belongs to the receiver, and a message of
            // the shop there would be shown as if it had answered it.
            $failure = WebhookTransportFailure::of($exception);
            $body = null === $code ? StoredMessage::encode($failure->message(), ['kind' => $failure->value]) : null;
        }

        $succeeded = null !== $code && $code >= 200 && $code < 300;

        $delivery
            ->setAttempts($delivery->getAttempts() + 1)
            ->setResponseCode($code)
            ->setDurationMs((int) round((hrtime(true) - $startedAt) / 1_000_000))
            ->setResponseBody($body)
            ->setStatus($succeeded ? WebhookStatus::DELIVERY_SUCCEEDED : $delivery->getStatus())
            ->setDeliveredAt($succeeded ? new \DateTimeImmutable() : null)
            ->save();

        return $succeeded;
    }

    private function readLimited(ResponseInterface $response): string
    {
        $body = '';

        foreach ($this->client->stream($response) as $chunk) {
            $body .= $chunk->getContent();

            if (\strlen($body) >= self::RESPONSE_BODY_LIMIT) {
                $response->cancel();

                break;
            }
        }

        return $body;
    }

    private function safeBody(string $body, string $secret): string
    {
        $body = str_replace($secret, '[redacted]', mb_scrub(mb_strcut($body, 0, self::RESPONSE_BODY_LIMIT)));

        return $body;
    }
}
