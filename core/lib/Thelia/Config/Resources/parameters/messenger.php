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

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

return static function (ContainerConfigurator $container): void {
    $container->parameters()
        // Where the background jobs go when MESSENGER_TRANSPORT_DSN is empty or
        // missing: nowhere. They run at once, in the request or the command that
        // dispatched them, as everything did before the shop had a queue. A shop
        // that runs no worker therefore never leaves a job waiting for one.
        ->set('thelia.messenger.inline_transport_dsn', 'sync://')
        // Where a job lands once it has failed every attempt. In the shop
        // database by default, whatever MESSENGER_TRANSPORT_DSN names, so the
        // back office has one place to read the failures from.
        ->set('env(MESSENGER_FAILURE_TRANSPORT_DSN)', 'doctrine://default?queue_name=failed')
        // The queue of the heavy jobs, when it must not be derived from
        // MESSENGER_TRANSPORT_DSN (see HeavyTransportDsnProcessor).
        ->set('env(MESSENGER_HEAVY_TRANSPORT_DSN)', '')
        // Message classes, outside the core and the active modules, that a
        // project lets through its queues (see AllowedClassesSerializer). A mail is
        // checked for files it would make the worker read only when it travels as
        // Symfony's SendEmailMessage: a listed class that carries an Email of its
        // own must refuse attachments by path itself.
        ->set('thelia.messenger.allowed_message_classes', [])
        // The message classes a handler takes, filled in when the container is
        // built (see HandledMessageClassesPass).
        ->set('thelia.messenger.handled_message_classes', [])
        // The recurring tasks of the core (see TheliaSchedule), as cron
        // expressions read when a worker consumes scheduler_thelia. Empty leaves
        // the task out. The currency rates are left out by default: the update
        // overwrites every rate, the ones set by hand included. The scheduled
        // publication of contents and folders runs every minute, as the sale check:
        // a date is honoured within the minute. The expired stock reservations are
        // cleared every ten minutes: housekeeping, an expired one is never counted.
        // The installments of the subscriptions are billed every fifteen minutes.
        // The unpaid orders are followed up every hour, their steps being counted in
        // hours; nothing is sent while the follow-up schedule of the shop is empty.
        // The return requests left unanswered expire once a day, after the purge.
        // The approval requests of the companies are reminded and expired every
        // hour, their delays being counted in hours; the quotes past their validity
        // expire once a day.
        ->set('env(THELIA_SCHEDULE_SALE_CHECK)', '* * * * *')
        ->set('env(THELIA_SCHEDULE_MAINTENANCE_PURGE)', '30 3 * * *')
        ->set('env(THELIA_SCHEDULE_FAILED_JOBS_PURGE)', '0 4 * * *')
        ->set('env(THELIA_SCHEDULE_CURRENCY_RATES)', '')
        ->set('env(THELIA_SCHEDULE_CONTENT_PUBLICATION)', '* * * * *')
        ->set('env(THELIA_SCHEDULE_STOCK_RESERVATION_PURGE)', '*/10 * * * *')
        ->set('env(THELIA_SCHEDULE_REPORT_MAILS)', '*/15 * * * *')
        ->set('env(THELIA_SCHEDULE_SUBSCRIPTION_BILLING)', '*/15 * * * *')
        ->set('env(THELIA_SCHEDULE_ORDER_UNPAID_FOLLOWUP)', '20 * * * *')
        ->set('env(THELIA_SCHEDULE_ORDER_RETURN_EXPIRY)', '45 3 * * *')
        ->set('env(THELIA_SCHEDULE_ORDER_APPROVAL)', '10 * * * *')
        ->set('env(THELIA_SCHEDULE_QUOTE_EXPIRY)', '50 3 * * *')
        ->set('env(THELIA_SCHEDULE_SUPPLIER_ORDER_SENDING)', '*/5 * * * *');
};
