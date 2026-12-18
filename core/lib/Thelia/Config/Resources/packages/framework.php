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

use Symfony\Component\Mailer\Messenger\SendEmailMessage;
use Thelia\Domain\DataTransfer\Job\RunExportJob;
use Thelia\Domain\DataTransfer\Job\RunImportJob;
use Thelia\Domain\Search\Log\Message\MarkSearchConverted;
use Thelia\Domain\Search\Log\Message\RecordSearch;
use Thelia\Domain\Search\Message\IndexDocument;
use Thelia\Domain\Search\Message\RemoveDocument;
use Thelia\Domain\Subscription\Message\BillSubscriptionInstallment;
use Thelia\Domain\Webhook\Message\DeliverWebhook;
use Thelia\Messenger\Middleware\ReplayedJobMiddleware;
use Thelia\Messenger\Serializer\AllowedClassesSerializer;

return static function (ContainerConfigurator $container): void {
    $container->extension('framework', [
        'session' => [
            'save_path' => '%kernel.project_dir%/var/sessions/%kernel.environment%',
        ],
        'cache' => [
            // The hosting decides where the application cache is stored, with
            // THELIA_CACHE_DSN. Empty, it stays on the local file system.
            'app' => 'thelia.cache.adapter',
            // Namespace every pool key with the install path and the
            // environment, so a shared cache server can serve several shops,
            // and dev and prod of one shop, without any of them reading the
            // keys of another. THELIA_CACHE_PREFIX_SEED overrides it when the
            // same shop is deployed under different paths. Symfony inlines the
            // seed when the container is compiled, so a change takes effect on
            // the next cache clear, and no cast may be applied here.
            'prefix_seed' => '%env(THELIA_CACHE_PREFIX_SEED)%',
            'pools' => [
                // Dedicated pool for the in-process data access layer
                // (DataAccessService::resources). Disabled by default; enable
                // per project with THELIA_DATA_ACCESS_CACHE=1. Clearing this
                // pool never affects the rest of the application cache.
                'thelia.cache.data_access' => [
                    'adapter' => 'cache.app',
                ],
                // API refresh tokens. Kept apart because it is the only pool
                // whose eviction is visible to a user: losing an item here
                // signs an API client out. Nothing empties it on a deployment
                // or on a cache clear; each item carries its own lifetime.
                'thelia.cache.security' => [
                    'adapter' => 'cache.app',
                ],
                // The sessions of the MCP server (symfony/mcp-bundle). Out of reach of cache:clear, like the
                // pool above: a client opens its session once and keeps the identifier, so a deployment
                // that emptied the pool would answer every connected client with a 404. A session holds no
                // right: identity and scopes are read from the token of each request.
                'thelia.cache.mcp_session' => [
                    'adapter' => 'cache.app',
                ],
                // The mails a worker handed to the mail server, by the identifier
                // MailerFactory gives them: a job handed out twice by the queue is
                // not mailed twice. A cache clear leaves it in place; each item
                // carries its own lifetime.
                'thelia.cache.sent_mails' => [
                    'adapter' => 'cache.app',
                ],
                'thelia.cache.search_reindex' => [
                    'adapter' => 'cache.app',
                ],
                // What the paid orders of each month that is over add up to, for the
                // sales statistics of the dashboard (SaleTotalsCache). Shared by every
                // process of the shop like cache.app, so a month forgotten by the request
                // that saved one of its orders is forgotten for all of them.
                'thelia.cache.sale_totals' => [
                    'adapter' => 'cache.app',
                ],
            ],
        ],
        'rate_limiter' => [
            // Asking for a new account activation code, or for a new password, sends an
            // email to an address the visitor typed, so an unauthenticated caller can
            // make the shop mail someone else. Both limits are needed: the per-address
            // one protects the owner of a single mailbox, the per-client one stops a
            // single caller from walking a list of addresses. Three an hour leaves room
            // for the usual "it did not arrive, send it again" without a real customer
            // ever noticing the cap.
            'customer_email_request_per_address' => [
                'policy' => 'sliding_window',
                'limit' => 3,
                'interval' => '1 hour',
            ],
            'customer_email_request_per_client' => [
                'policy' => 'sliding_window',
                'limit' => 10,
                'interval' => '1 hour',
            ],
            // Invitations to join a company. An invitation mails an address a buyer typed, so a buyer
            // could otherwise make the shop mail anyone on demand. The per-company window is what a
            // company onboarding its buyers needs and no more; the per-client one stops a single caller
            // from spreading over many companies.
            'company_invitation_per_company' => [
                'policy' => 'sliding_window',
                'limit' => 20,
                'interval' => '1 hour',
            ],
            'company_invitation_per_client' => [
                'policy' => 'sliding_window',
                'limit' => 10,
                'interval' => '1 hour',
            ],
            // Holds of the stock of a cart. A hold locks the stock rows and writes the lines, so
            // a script that keeps adding to a cart, or that walks through many carts, could keep
            // the stock out of every real buyer. The per-cart window is far above what a buyer
            // does (a line added, the steps of the checkout, a few changes of quantity); the
            // per-client one, by address, is for a caller who spreads over many carts. Both
            // figures are operating settings read from the environment (see
            // parameters/stock_reservation_rate_limit.php): a shop whose buyers share one
            // address (an office, a mobile carrier) may need the second one higher.
            'stock_reservation_per_cart' => [
                'policy' => 'sliding_window',
                'limit' => '%env(int:THELIA_STOCK_RESERVATION_RATE_LIMIT_PER_CART)%',
                'interval' => '1 hour',
            ],
            'stock_reservation_per_client' => [
                'policy' => 'sliding_window',
                'limit' => '%env(int:THELIA_STOCK_RESERVATION_RATE_LIMIT_PER_CLIENT)%',
                'interval' => '1 hour',
            ],
            // Signatures tried on the preview of an unpublished content or folder. A
            // signed-in administrator does not spend it; a reviewer opening a shared
            // link a few times does not notice it; a caller forging signatures does.
            'publication_preview_per_client' => [
                'policy' => 'sliding_window',
                'limit' => 60,
                'interval' => '1 hour',
            ],
            // Signatures tried on the download link of an e-mailed report: a recipient
            // opening it a few times does not notice it; a caller forging signatures does.
            'report_mail_download_per_client' => [
                'policy' => 'sliding_window',
                'limit' => 60,
                'interval' => '1 hour',
            ],
            // Links that rebuild the cart of an accepted order approval request: a buyer follows
            // theirs once or twice; a caller forging signatures does not get far.
            'order_approval_resume_per_client' => [
                'policy' => 'sliding_window',
                'limit' => 30,
                'interval' => '1 hour',
            ],
            'admin_two_factor_failures_per_account' => [
                'policy' => 'sliding_window',
                'limit' => 10,
                'interval' => '10 minutes',
            ],
            // Login attempts on the two API login endpoints. The narrow window is
            // per caller and per identifier, the wide one per caller: one stops
            // passwords being tried on a single account, the other stops one
            // password being tried across many. Both figures come from the
            // environment (see parameters/api_rate_limit.php) so an operator can
            // move them without touching the code. A sliding window is used
            // rather than a fixed one so the budget cannot be spent twice around
            // the moment a fixed window would roll over.
            'api_login_per_client_and_identifier' => [
                'policy' => 'sliding_window',
                'limit' => '%env(int:THELIA_API_RATE_LIMIT_LOGIN_ATTEMPTS)%',
                'interval' => '1 minute',
            ],
            'api_login_per_client' => [
                'policy' => 'sliding_window',
                'limit' => '%env(int:THELIA_API_RATE_LIMIT_LOGIN_ATTEMPTS_PER_CLIENT)%',
                'interval' => '1 minute',
            ],
            // Token refreshes. A client asks for one when its access token is
            // about to expire, so a caller asking again and again is either
            // misbuilt or trying refresh tokens one after the other.
            'api_token_refresh_per_client' => [
                'policy' => 'sliding_window',
                'limit' => '%env(int:THELIA_API_RATE_LIMIT_TOKEN_REFRESH)%',
                'interval' => '1 minute',
            ],
            // Everything else under /api. An anonymous caller is counted per
            // address; an authenticated one per account, so a whole office
            // behind a single address is not held to one budget. The
            // administration figure is the highest because one back-office
            // screen fans out into several calls.
            'api_anonymous' => [
                'policy' => 'sliding_window',
                'limit' => '%env(int:THELIA_API_RATE_LIMIT_ANONYMOUS)%',
                'interval' => '1 minute',
            ],
            'api_front_authenticated' => [
                'policy' => 'sliding_window',
                'limit' => '%env(int:THELIA_API_RATE_LIMIT_FRONT_AUTHENTICATED)%',
                'interval' => '1 minute',
            ],
            'api_admin' => [
                'policy' => 'sliding_window',
                'limit' => '%env(int:THELIA_API_RATE_LIMIT_ADMIN)%',
                'interval' => '1 minute',
            ],
            // Captures asked through the admin API, per administrator account. A capture
            // takes money and calls the payment provider: the administration budget above
            // is sized for screens that fan out into reads, far beyond what anyone captures
            // by hand. The same capture asked twice within a minute is refused on its own
            // (409); this caps how many different ones a single account asks for. The figure
            // comes from the environment (see parameters/api_rate_limit.php) so a shop whose
            // reconciliation tool captures in batches can raise it.
            'api_admin_order_capture' => [
                'policy' => 'sliding_window',
                'limit' => '%env(int:THELIA_API_RATE_LIMIT_ORDER_CAPTURE)%',
                'interval' => '1 minute',
            ],
            // What an account writes on the quotes of the shop, per hour: asking for a quote copies a
            // whole cart into the database, and a counter-proposal wakes the shop up. The figures come
            // from the environment (see parameters/api_rate_limit.php).
            'front_quote_request' => [
                'policy' => 'sliding_window',
                'limit' => '%env(int:THELIA_API_RATE_LIMIT_QUOTE_REQUEST)%',
                'interval' => '1 hour',
            ],
            'front_quote_counter_offer' => [
                'policy' => 'sliding_window',
                'limit' => '%env(int:THELIA_API_RATE_LIMIT_QUOTE_COUNTER_OFFER)%',
                'interval' => '1 hour',
            ],
            // A guest order tracking link is the only thing standing between a stranger
            // and someone else's order, and it names the order by a small number, so a
            // caller who cannot guess the signature can still try. Both windows are
            // needed: the per-order one keeps a single order from being hammered, the
            // per-client one stops a single caller from walking the order numbers.
            // Room for someone reloading their own tracking page, none for a sweep.
            'guest_order_access_per_order' => [
                'policy' => 'sliding_window',
                'limit' => 10,
                'interval' => '15 minutes',
            ],
            'guest_order_access_per_client' => [
                'policy' => 'sliding_window',
                'limit' => 30,
                'interval' => '15 minutes',
            ],
            // Opening a guest account takes no credential: it writes a customer row and
            // hands back a token for whatever address it is given. Both windows are
            // needed: the per-address one keeps one mailbox from being used over and
            // over to probe whether it already has an account, the per-client one stops
            // a single caller from walking a list of addresses or filling the table.
            // Room for a visitor correcting a typo and starting over, none for a sweep.
            'guest_registration_per_address' => [
                'policy' => 'sliding_window',
                'limit' => 5,
                'interval' => '1 hour',
            ],
            'guest_registration_per_client' => [
                'policy' => 'sliding_window',
                'limit' => 20,
                'interval' => '1 hour',
            ],
            // Registering an account answers "This email already exists." for an address
            // that has one, so an unauthenticated caller can list the registered
            // addresses. Same two windows and same figures as the guest registration: the
            // per-address one keeps one mailbox from being probed over and over, the
            // per-client one stops a single caller from walking a list. Every attempt
            // counts, successful or not.
            'customer_registration_per_address' => [
                'policy' => 'sliding_window',
                'limit' => 5,
                'interval' => '1 hour',
            ],
            'customer_registration_per_client' => [
                'policy' => 'sliding_window',
                'limit' => 20,
                'interval' => '1 hour',
            ],
            'search_log_per_client' => [
                'policy' => 'sliding_window',
                'limit' => 30,
                'interval' => '1 minute',
            ],
            // Opening a return writes a row and mails the customer, so an
            // unauthenticated flood of requests is worth capping per caller.
            // The limit is generous: a real customer opens a handful of returns,
            // never dozens a minute.
            'order_return_request_per_client' => [
                'policy' => 'sliding_window',
                'limit' => 20,
                'interval' => '1 hour',
            ],
            // A test mail goes to whatever address the administrator types, at once and
            // whatever the queue: ten in ten minutes is more than a configuration needs.
            'admin_test_mail' => [
                'policy' => 'sliding_window',
                'limit' => 10,
                'interval' => '10 minutes',
            ],
            // A lost password request mails the administrator it names a link that sets
            // a new password: whoever knows a login must not be able to flood that
            // administrator's mailbox from as many addresses as they like. Five an hour
            // leaves room for a mail that took time to arrive.
            'admin_lost_password' => [
                'policy' => 'sliding_window',
                'limit' => 5,
                'interval' => '1 hour',
            ],
            // An export reads, an import rewrites, the whole catalog in one job, and a
            // queue runs them one after the other: a form sent over and over would
            // hold the heavy queue for hours. Per administrator, ten in ten minutes is
            // more than anyone runs by hand.
            'admin_data_transfer_launch' => [
                'policy' => 'sliding_window',
                'limit' => 10,
                'interval' => '10 minutes',
            ],
            // Resolving references answers with titles, prices and stock levels for up
            // to five hundred lines at a time: without a cap, a signed-in account walks
            // the catalog and measures its stock. Thirty a minute leaves a buyer room to
            // correct a table line by line.
            'quick_order_per_customer' => [
                'policy' => 'sliding_window',
                'limit' => 30,
                'interval' => '1 minute',
            ],
            // Paying with a stored payment method asks for no card number, so a stolen
            // session, or a client caught in a loop, could charge the customer's card
            // again and again. Counted per customer. A real customer pays a handful of
            // orders an hour at most, a retry after a declined payment included.
            'stored_method_payment' => [
                'policy' => 'sliding_window',
                'limit' => 10,
                'interval' => '1 hour',
            ],
        ],
        'messenger' => [
            // Read and written as JSON through an allow list, never PHP
            // serialization: whoever can write to a queue picks the classes.
            'serializer' => [
                'default_serializer' => AllowedClassesSerializer::class,
            ],
            'failure_transport' => 'failed',
            'default_bus' => 'messenger.bus.default',
            'buses' => [
                'messenger.bus.default' => [
                    // A job replayed by messenger:failed:retry starts afresh, as one
                    // replayed from the back office does.
                    'middleware' => [ReplayedJobMiddleware::class],
                ],
            ],
            'transports' => [
                // The jobs of the shop. Empty, MESSENGER_TRANSPORT_DSN leaves this
                // transport synchronous and every job runs in the request that
                // dispatched it. A worker consumes it once it names a queue:
                // doctrine://default for the shop database, or a Redis or AMQP DSN
                // once symfony/redis-messenger or symfony/amqp-messenger is installed.
                'async' => [
                    'dsn' => '%env(default:thelia.messenger.inline_transport_dsn:MESSENGER_TRANSPORT_DSN)%',
                    // Three more attempts, 30 seconds, 2 minutes then 8 minutes
                    // apart, which outlasts a mail server restarting. Then the job
                    // is set aside in the failure transport: never lost, never
                    // replayed in a loop.
                    'retry_strategy' => [
                        'max_retries' => 3,
                        'delay' => 30000,
                        'multiplier' => 4,
                        'max_delay' => 0,
                    ],
                ],
                // The heavy jobs, exports and imports, on a queue of their own so a
                // long import never holds up the mails. Derived from
                // MESSENGER_TRANSPORT_DSN (see HeavyTransportDsnProcessor), or set
                // with MESSENGER_HEAVY_TRANSPORT_DSN. A job that fails is recorded
                // on its row and set aside at once, whatever failed: running a whole
                // import again on its own is the administrator's call, from the
                // failed jobs.
                'async_heavy' => [
                    'dsn' => '%env(thelia_heavy_queue:MESSENGER_TRANSPORT_DSN)%',
                    'retry_strategy' => [
                        'max_retries' => 0,
                    ],
                ],
                'failed' => '%env(MESSENGER_FAILURE_TRANSPORT_DSN)%',
            ],
            'routing' => [
                // The mail is rendered in the request, where the language and the
                // address of the shop are known; only the delivery to the mail
                // server waits for the worker.
                SendEmailMessage::class => 'async',
                // An export or an import asked for in the back office: its row
                // tells how it went while the page is free.
                RunExportJob::class => 'async_heavy',
                RunImportJob::class => 'async_heavy',
                DeliverWebhook::class => 'async',
                // One installment of one subscription: the job takes a lock on the
                // subscription and reads it again, so a job delivered twice bills nothing twice.
                BillSubscriptionInstallment::class => 'async',
                IndexDocument::class => 'async',
                RemoveDocument::class => 'async',
                RecordSearch::class => 'async',
                MarkSearchConverted::class => 'async',
            ],
        ],
    ], prepend: true);
};
