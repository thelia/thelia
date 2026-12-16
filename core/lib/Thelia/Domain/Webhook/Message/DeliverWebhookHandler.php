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

namespace Thelia\Domain\Webhook\Message;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Translation\TranslatableMessage;
use Thelia\Core\Translation\StoredMessage;
use Thelia\Domain\Webhook\WebhookDeliverer;
use Thelia\Domain\Webhook\WebhookDeliveryTransport;
use Thelia\Domain\Webhook\WebhookRetryPolicy;
use Thelia\Domain\Webhook\WebhookStatus;
use Thelia\Model\WebhookDelivery;
use Thelia\Model\WebhookDeliveryQuery;

#[AsMessageHandler]
final readonly class DeliverWebhookHandler
{
    private const int MAX_LOOKUPS = 5;
    private const int LOOKUP_DELAY_SECONDS = 2;
    private const int FAILURE_REASON_LENGTH = 255;

    private bool $runsInline;

    public function __construct(
        private WebhookDeliverer $deliverer,
        private WebhookRetryPolicy $retryPolicy,
        private MessageBusInterface $bus,
        WebhookDeliveryTransport $transport,
    ) {
        $this->runsInline = $transport->runsInline();
    }

    public function __invoke(DeliverWebhook $message): void
    {
        $delivery = WebhookDeliveryQuery::create()->findPk($message->deliveryId);

        if (null === $delivery) {
            $this->lookAgainLater($message);

            return;
        }

        if (WebhookStatus::DELIVERY_PENDING !== $delivery->getStatus()) {
            return;
        }

        $subscription = $delivery->getWebhookSubscription();

        if (null === $subscription || WebhookStatus::SUBSCRIPTION_ACTIVE !== $subscription->getStatus()) {
            $delivery
                ->setStatus(WebhookStatus::DELIVERY_CANCELLED)
                ->setResponseBody(StoredMessage::encode(new TranslatableMessage(WebhookStatus::SUBSCRIPTION_ERROR === $subscription?->getStatus() ? 'Not sent: the subscription is in error.' : 'Not sent: the subscription is not active.')))
                ->save();

            return;
        }

        if ($this->deliverer->deliver($delivery, $subscription)) {
            return;
        }

        $attempt = $delivery->getAttempts();

        if (!$this->runsInline && null === $delivery->getReplayedAt() && $this->retryPolicy->shouldRetry($attempt)) {
            $this->bus->dispatch(new DeliverWebhook($message->deliveryId), [new DelayStamp(($this->retryPolicy->delayAfter($attempt) ?? 0) * 1000)]);

            return;
        }

        $delivery->setStatus(WebhookStatus::DELIVERY_FAILED)->save();

        if (!$this->runsInline && null === $delivery->getReplayedAt()) {
            $subscription
                ->setStatus(WebhookStatus::SUBSCRIPTION_ERROR)
                ->setFailureReason(self::failureReason($delivery, $attempt))
                ->setFailedAt(new \DateTimeImmutable())
                ->save();
        }
    }

    /**
     * Stored as a message, translated when it is shown ({@see StoredMessage}): the
     * number of attempts and what the last one got, never the delivery identifier.
     */
    private static function failureReason(WebhookDelivery $delivery, int $attempts): string
    {
        // Without an answer, the last attempt recorded why as a message, with its kind.
        $code = $delivery->getResponseCode();
        $recorded = null === $code ? (string) $delivery->getResponseBody() : '';
        $reason = null === $code ? StoredMessage::decode($recorded) : new TranslatableMessage('The address answered with the HTTP status %code.', ['%code' => $code]);
        $kind = null === $reason || null !== $code ? null : (json_decode($recorded, true)['kind'] ?? null);
        $extra = \is_string($kind) ? ['kind' => $kind] : [];

        if (null !== $reason) {
            $stored = StoredMessage::encode(new TranslatableMessage('The last delivery failed after %attempts attempts. %reason', ['%attempts' => $attempts, '%reason' => $reason]), $extra);

            // The column holds 255 characters: a longer reason is left to the delivery log.
            if (mb_strlen($stored) <= self::FAILURE_REASON_LENGTH) {
                return $stored;
            }
        }

        return StoredMessage::encode(new TranslatableMessage('The last delivery failed after %attempts attempts.', ['%attempts' => $attempts]), $extra);
    }

    private function lookAgainLater(DeliverWebhook $message): void
    {
        if ($this->runsInline || $message->lookups >= self::MAX_LOOKUPS) {
            return;
        }

        $this->bus->dispatch(
            new DeliverWebhook($message->deliveryId, $message->lookups + 1),
            [new DelayStamp(self::LOOKUP_DELAY_SECONDS * ($message->lookups + 1) * 1000)],
        );
    }
}
