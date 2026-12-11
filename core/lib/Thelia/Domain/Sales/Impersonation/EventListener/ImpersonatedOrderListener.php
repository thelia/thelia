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

namespace Thelia\Domain\Sales\Impersonation\EventListener;

use Propel\Runtime\Propel;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Thelia\Core\Event\Order\OrderEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Sales\Impersonation\ImpersonationService;
use Thelia\Mailer\MailerFactory;
use Thelia\Model\AdminQuery;
use Thelia\Model\ConfigQuery;

/**
 * An order placed by an administrator on behalf of the customer: counted on the line of the log
 * of the impersonation, and told to the customer by e-mail unless the shop turned it off
 * (`impersonation_notify_customer`). That e-mail is the counterpart of the mechanism.
 *
 * Once the order is committed and before the payment module is called, after the history line
 * (192) and before the confirmation e-mails (128).
 */
final readonly class ImpersonatedOrderListener
{
    public const string MESSAGE_CODE = 'order_placed_by_sales_rep';
    public const string NOTIFY_CONFIG_KEY = 'impersonation_notify_customer';

    public function __construct(
        private ImpersonationService $impersonation,
        private MailerFactory $mailer,
    ) {
    }

    #[AsEventListener(event: TheliaEvents::ORDER_BEFORE_PAYMENT, priority: 150)]
    public function onOrderPlaced(OrderEvent $event): void
    {
        $order = $event->getOrder();
        $adminId = $order->getPlacedByAdminId();
        $marker = $this->impersonation->current();

        if (null === $adminId || null === $order->getId() || null === $marker || $marker->adminId !== (int) $adminId) {
            return;
        }

        // Incremented in the database, not read then written: two orders of one impersonation
        // placed at once both count.
        Propel::getConnection('TheliaMain')
            ->prepare('UPDATE `impersonation_log` SET `orders_count` = `orders_count` + 1 WHERE `id` = :id')
            ->execute(['id' => $marker->logId]);

        $customer = $order->getCustomer();

        if (null === $customer || '0' === (string) ConfigQuery::read(self::NOTIFY_CONFIG_KEY, '1')) {
            return;
        }

        $admin = AdminQuery::create()->findPk($adminId);

        $this->mailer->sendEmailToCustomer(self::MESSAGE_CODE, $customer, [
            'order_id' => $order->getId(),
            'order_ref' => $order->getRef(),
            'sales_rep_name' => null === $admin ? '' : trim($admin->getFirstname().' '.$admin->getLastname()),
        ]);
    }
}
