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

namespace Thelia\Model;

use Thelia\Core\Security\Encryption\StoredSecret;
use Thelia\Domain\Media\Service\ImageFormatPolicy;
use Thelia\Domain\SaleUnit\Config\SaleUnitConfigScope;
use Thelia\Model\Base\ConfigQuery as BaseConfigQuery;

/**
 * Skeleton subclass for performing query and update operations on the 'config' table.
 *
 * You should add additional methods to this class to meet the
 * application requirements.  This class will only be generated as
 * long as it does not already exist in the output directory.
 */
class ConfigQuery extends BaseConfigQuery
{
    public const DEFAULT_VAT_VERIFICATION_LIFETIME_DAYS = 90;

    /**
     * Every unit price is rounded to the cent before being multiplied by the
     * quantity. This is the historical Thelia behaviour and stays the default.
     */
    public const ROUNDING_MODE_SUM_OF_ROUNDINGS = 1;

    /**
     * The unit price is multiplied by the quantity at full precision, and only
     * the resulting line total is rounded to the cent. Shops selling by weight
     * or by volume need this: a price stored per gram or per millilitre is
     * meaningless once rounded to the cent.
     */
    public const ROUNDING_MODE_ROUNDING_OF_SUMS = 2;

    /**
     * The settings that hold a secret: encrypted in the database with
     * THELIA_ENCRYPTION_KEY, read in clear by read(), never read back by the admin API.
     *
     * @var list<string>
     */
    public const SECRET_NAMES = [
        'smtp.password',
    ];

    /**
     * The store settings a sale unit may set for itself, read for the sale unit whose
     * configuration is in scope (SaleUnitConfigScope) before the national value: its
     * name, its senders and the identity printed on its documents. Every other
     * setting stays national, the country and the VAT exemption of the store first
     * among them, since the taxes and therefore the prices depend on them.
     *
     * @var list<string>
     */
    public const SALE_UNIT_SCOPED_NAMES = [
        'store_name',
        'store_description',
        'store_email',
        'store_notification_emails',
        'store_business_id',
        'store_phone',
        'store_fax',
        'store_address1',
        'store_address2',
        'store_address3',
        'store_zipcode',
        'store_city',
        'store_siret',
        'store_vat_intracom',
        'store_ape_code',
        'store_eori',
        'store_registration_exempt',
        'store_legal_mentions',
    ];

    protected static $booted = false;

    /**
     * Stored values only, never the environment overrides applied on top of them:
     * this map is handed to a cache shared by every process of the shop, so a
     * variable set for one process must not end up being read by the next one.
     *
     * @var array<string, string|null>
     */
    protected static $cache = [];

    /** @var array<string, string> */
    private static array $envNames = [];

    /**
     * The store settings each sale unit sets for itself, by sale unit id then name,
     * read once per unit the first time one of its scoped settings is asked for.
     *
     * @var array<int, array<string, string>>
     */
    private static array $saleUnitValues = [];

    /**
     * @internal
     *
     * @param mixed[] $configs
     */
    public static function initCache(array $configs): void
    {
        self::$booted = true;
        self::$cache = $configs;
    }

    /**
     * @internal
     */
    public static function resetCache(): void
    {
        self::$booted = false;
        self::$cache = [];
        self::$saleUnitValues = [];
    }

    /**
     * @internal a store setting of a sale unit was written or deleted
     */
    public static function forgetSaleUnitValues(): void
    {
        self::$saleUnitValues = [];
    }

    /**
     * @internal
     *
     * The whole table, name => stored value. It is small enough to load in one
     * go and to hand to {@see initCache()} as an authoritative snapshot: every
     * name absent from the result has no row in the table at all. Environment
     * overrides are deliberately left out, {@see read()} applies them.
     *
     * @return array<string, string|null>
     */
    public static function findAllAsMap(): array
    {
        $configs = [];

        foreach (self::create()->find() as $config) {
            $configs[$config->getName()] = $config->getStoredValue();
        }

        return $configs;
    }

    /**
     * Find a config variable and return the value or default value if not founded.
     *
     * Use this method for better performance, a cache is created for each variable already searched
     */
    public static function read(string $search, $default = null, bool $ignoreCache = false)
    {
        self::loadIntoCache($search, $ignoreCache);

        // An environment variable wins over the stored value, but only for the process
        // that has it set. Applying it here rather than caching the result is what
        // keeps the cached snapshot readable by a process started with another
        // environment, and this one readable by no one else. It also overrides a
        // variable that has no row in the table yet.
        $envName = self::$envNames[$search] ??= Config::getEnvNameFor($search);

        if (isset($_ENV[$envName])) {
            return (string) $_ENV[$envName];
        }

        return self::storedValue($search, $default, $ignoreCache);
    }

    /**
     * What {@see read()} gives when no environment variable overrides the setting: for a
     * caller that reads the variable itself and falls back on the store setting when the
     * variable holds nothing it can use.
     */
    public static function readIgnoringEnvironment(string $search, mixed $default = null): mixed
    {
        self::loadIntoCache($search, false);

        return self::storedValue($search, $default, false);
    }

    private static function loadIntoCache(string $search, bool $ignoreCache): void
    {
        if ($ignoreCache) {
            // findOneOrCreate() puts the name in the cache, so the lookup below finds it.
            self::$cache[$search] = self::create()->filterByName($search)->findOneOrCreate()->getStoredValue();
        } elseif (!self::$booted) {
            // Nothing warmed the cache yet (this can run before
            // ConfigCacheService gets a chance to, e.g. a debug logger reading
            // its own config while Propel itself is still being wired up).
            // Load the whole table once instead of paying for every distinct
            // name read from here on, one row at a time.
            self::initCache(self::findAllAsMap());
        }
    }

    private static function storedValue(string $search, mixed $default, bool $ignoreCache): mixed
    {
        // A sale unit in scope answers for the store settings it sets itself. Nothing
        // is read for a single shop, nor for a setting no sale unit can set.
        $saleUnitId = SaleUnitConfigScope::current();

        if (null !== $saleUnitId && \in_array($search, self::SALE_UNIT_SCOPED_NAMES, true)) {
            if ($ignoreCache) {
                unset(self::$saleUnitValues[$saleUnitId]);
            }

            $saleUnitValues = self::$saleUnitValues[$saleUnitId] ??= SaleUnitConfigQuery::findValuesOfSaleUnit($saleUnitId);

            if (\array_key_exists($search, $saleUnitValues)) {
                return $saleUnitValues[$search];
            }
        }

        if (!\array_key_exists($search, self::$cache)) {
            // The snapshot above is exhaustive: a name missing from it has no
            // row in the table, it is not a lookup that has not run yet.
            return $default;
        }

        // The default only applies to a variable that does not exist yet: a stored
        // '0' or '' is a value, and it is returned as such. The cache holds a secret
        // encrypted, as stored: it is decrypted for this read only.
        if (null === self::$cache[$search]) {
            return $default;
        }

        return \in_array($search, self::SECRET_NAMES, true) ? StoredSecret::open(self::$cache[$search]) : self::$cache[$search];
    }

    public static function isSecretName(string $name): bool
    {
        return \in_array($name, self::SECRET_NAMES, true);
    }

    public static function write($configName, $value, $secured = null, $hidden = null): void
    {
        $config = self::create()->findOneByName($configName);

        if (null === $config) {
            $config = new Config();
            $config->setName($configName);
        }

        if (null !== $secured) {
            $config->setSecured($secured ? 1 : 0);
        }

        if (null !== $hidden) {
            $config->setHidden($hidden ? 1 : 0);
        }

        $config->setValue($value !== null ? (string) $value : '');
        $config->save();

        self::$cache[$configName] = $config->getStoredValue();
    }

    public static function getConfiguredShopUrl()
    {
        return self::read('url_site', '');
    }

    /**
     * The stored value is a string ('0' or '1'), cast so that it compares strictly with
     * Lang::STRICTLY_USE_REQUESTED_LANGUAGE and Lang::REPLACE_BY_DEFAULT_LANGUAGE.
     */
    public static function getDefaultLangWhenNoTranslationAvailable(): int
    {
        return (int) self::read('default_lang_without_translation', Lang::REPLACE_BY_DEFAULT_LANGUAGE);
    }

    public static function isRewritingEnable(): bool
    {
        return '1' === self::read('rewriting_enable');
    }

    public static function getPageNotFoundView()
    {
        return self::read('page_not_found_view', '404.html');
    }

    public static function getObsoleteRewrittenUrlView()
    {
        return self::read('obsolete_rewriten_url_view', 'obsolete-rewritten-url');
    }

    public static function useTaxFreeAmounts(): bool
    {
        return '1' === self::read('use_tax_free_amounts', 'default');
    }

    public static function checkAvailableStock(): bool
    {
        return '0' !== self::read('check-available-stock', '1');
    }

    public static function getUnknownFlagPath()
    {
        return self::read('unknown-flag-path', '/assets/img/flags/unknown.png');
    }

    public static function getStoreEmail()
    {
        return self::read('store_email', null);
    }

    public static function getStoreName()
    {
        return self::read('store_name', '');
    }

    public static function getStoreDescription()
    {
        return self::read('store_description', '');
    }

    /**
     * @return int|null the store country id
     */
    public static function getStoreCountry(): ?int
    {
        $value = self::read('store_country');

        return null === $value ? null : (int) $value;
    }

    public static function getStoreSiret(): string
    {
        return (string) self::read('store_siret', '');
    }

    public static function getStoreVatIntracom(): string
    {
        return (string) self::read('store_vat_intracom', '');
    }

    public static function getStoreApeCode(): string
    {
        return (string) self::read('store_ape_code', '');
    }

    public static function getStoreEori(): string
    {
        return (string) self::read('store_eori', '');
    }

    public static function isStoreVatExempt(): bool
    {
        return '1' === self::read('store_vat_exempt', '0');
    }

    /**
     * How long a VAT number verification is trusted before it has to be made again.
     *
     * A shop does not run the same risk as the next one, hence a variable rather
     * than a constant. A value that is not a positive number of days falls back
     * to the default instead of disabling the ageing, which would let a
     * verification made years ago keep exempting.
     */
    public static function getVatVerificationLifetimeDays(): int
    {
        $days = (int) self::read('vat_verification_lifetime_days', self::DEFAULT_VAT_VERIFICATION_LIFETIME_DAYS);

        return $days > 0 ? $days : self::DEFAULT_VAT_VERIFICATION_LIFETIME_DAYS;
    }

    public static function isStoreRegistrationExempt(): bool
    {
        return '1' === self::read('store_registration_exempt', '0');
    }

    public static function getStoreLegalMentions(): string
    {
        return (string) self::read('store_legal_mentions', '');
    }

    public static function getNotifyNewsletterSubscription(): bool
    {
        return '0' !== self::read('notify_newsletter_subscription', false);
    }

    /**
     * Whether the shop offers its visitors a newsletter sign-up: the sign-up
     * events record nothing, and the registration form has no box, when it is
     * off. Unsubscribing and the back office stay open whatever the value.
     */
    public static function isNewsletterEnabled(): bool
    {
        return '0' !== (string) self::read('newsletter_enabled', '1');
    }

    public static function isCustomerEmailConfirmationEnable(): bool
    {
        return (bool) self::read('customer_email_confirmation', false);
    }

    /**
     * How far this shop lets a visitor go without creating an account.
     *
     * The raw stored value: {@see \Thelia\Domain\Checkout\Enum\GuestCheckoutMode} turns
     * it into one of the modes, and settles what an unknown value means.
     */
    public static function getGuestCheckoutMode(): string
    {
        return (string) self::read('guest_checkout_mode', 'disabled');
    }

    /**
     * How the theme is asked to lay the checkout out: one screen per step, or the whole
     * tunnel on a single page.
     *
     * The raw stored value: {@see \Thelia\Domain\Checkout\Enum\CheckoutDisplayMode}
     * turns it into one of the modes, and settles what an unknown value means.
     */
    public static function getCheckoutDisplayMode(): string
    {
        return (string) self::read('checkout_display_mode', 'steps');
    }

    /**
     * The modern image formats the shop offers on top of the source one.
     *
     * The raw stored value, a comma-separated list:
     * {@see \Thelia\Domain\Media\Enum\ImageFormat} turns it into formats and drops what
     * it does not know, and {@see ImageFormatPolicy} drops
     * what the server cannot write. Empty means the shop serves the source format only,
     * which is what a shop upgrading from an earlier version keeps.
     */
    public static function getImageFormats(): string
    {
        return (string) self::read(ImageFormatPolicy::FORMATS_CONFIG_NAME, '');
    }

    /**
     * @return array a list of email addresses to send the shop's notifications
     */
    public static function getNotificationEmailsList(): array
    {
        $contactEmail = self::getStoreEmail();

        $list = preg_split('/[,;]/', (string) self::read('store_notification_emails', $contactEmail));

        $addresses = [];

        foreach ($list as $item) {
            // The setting holds an empty row on a fresh install, and a hand written list can
            // carry a stray separator. An empty recipient is not an address: sent as one it
            // fails the whole message on "does not comply with addr-spec of RFC 2822".
            if ('' !== $address = trim((string) $item)) {
                $addresses[] = $address;
            }
        }

        return $addresses;
    }

    /* smtp config */
    public static function isSmtpInEnv(): bool
    {
        return isset($_ENV['SMTP_ENABLED']) || isset($_ENV['SMTP_HOST']) || isset($_ENV['MAILER_DSN']);
    }

    public static function isSmtpEnable(): bool
    {
        return '1' === self::read('smtp.enabled');
    }

    public static function getSmtpHost()
    {
        return self::read('smtp.host', 'localhost');
    }

    public static function getSmtpPort()
    {
        return self::read('smtp.port', 25);
    }

    public static function getSmtpEncryption()
    {
        return self::read('smtp.encryption');
    }

    public static function getSmtpUsername()
    {
        return self::read('smtp.username');
    }

    public static function getSmtpPassword()
    {
        return self::read('smtp.password');
    }

    public static function getSmtpAuthMode()
    {
        return self::read('smtp.authmode');
    }

    public static function getSmtpTimeout()
    {
        return self::read('smtp.timeout', 30);
    }

    public static function getSmtpSourceIp()
    {
        return self::read('smtp.sourceip');
    }

    public static function enableSmtp(): void
    {
        self::write('smtp.enabled', 1, 1, 1);
    }

    public static function disableSmtp(): void
    {
        self::write('smtp.enabled', 0, 1, 1);
    }

    public static function setSmtpHost($value): void
    {
        self::write('smtp.host', $value, 1, 1);
    }

    public static function setSmtpPort($value): void
    {
        self::write('smtp.port', $value, 1, 1);
    }

    public static function setSmtpEncryption($value): void
    {
        self::write('smtp.encryption', $value, 1, 1);
    }

    public static function setSmtpUsername($value): void
    {
        self::write('smtp.username', $value, 1, 1);
    }

    public static function setSmtpPassword($value): void
    {
        self::write('smtp.password', $value, 1, 1);
    }

    public static function setSmtpAuthMode($value): void
    {
        self::write('smtp.authmode', $value, 1, 1);
    }

    public static function setSmtpTimeout($value): void
    {
        self::write('smtp.timeout', $value, 1, 1);
    }

    public static function setSmtpSourceIp($value): void
    {
        self::write('smtp.sourceip', $value, 1, 1);
    }

    /* end smtp config */

    /* Thelia version */
    public static function getTheliaSimpleVersion()
    {
        $majorVersion = self::read('thelia_major_version');
        $minorVersion = self::read('thelia_minus_version');
        $releaseVersion = self::read('thelia_release_version');

        return $majorVersion.'.'.$minorVersion.'.'.$releaseVersion;
    }

    public static function isShowingErrorMessage()
    {
        return (bool) static::read('error_message.show', false);
    }

    public static function setShowingErrorMessage(bool $v): void
    {
        static::write('error_message.show', (int) (@(bool) $v));
    }

    public static function getErrorMessagePageName()
    {
        return static::read('error_message.page_name');
    }

    public static function setErrorMessagePageName($v): void
    {
        static::write('error_message.page_name', $v);
    }

    public static function getAdminCacheHomeStatsTTL()
    {
        return (int) static::read('admin_cache_home_stats_ttl', 600);
    }

    /**
     * check if Thelia multi domain is activated. (Means one domain for each language).
     */
    public static function isMultiDomainActivated(): bool
    {
        return (bool) self::read('one_domain_foreach_lang', false);
    }

    public static function getMinimuAdminPasswordLength()
    {
        return self::read('minimum_admin_password_length', 4);
    }

    /**
     * Orders placed before Thelia 2.4 were totalled without any rounding at all.
     * Their amount is frozen: reading them back with a newer rule would restate
     * an invoice the customer has already paid.
     */
    public static function isOrderWithLegacyRounding(int $orderId): bool
    {
        return $orderId <= (int) self::read('last_legacy_rounding_order_id', 0);
    }

    /**
     * The last order that keeps a sum-of-roundings total whatever
     * order_rounding_mode says. A shop switching to rounding of sums writes its
     * current maximum order id here, exactly the way the 2.4 upgrade wrote
     * last_legacy_rounding_order_id, so that the orders already invoiced are
     * left alone. Zero, the default, means the shop has nothing to protect.
     */
    public static function isOrderWithSumOfRoundings(int $orderId): bool
    {
        return $orderId <= (int) self::read('last_sum_of_roundings_order_id', 0);
    }

    /**
     * The last order placed while order_product.promo_price was a text, as it is
     * on a shop created by Thelia 2. The conversion of the column to a decimal
     * (setup/update/sql/3.3.0.sql) writes the highest order id here, so that the
     * orders already invoiced keep the total they were invoiced with: reading
     * them back with the new type would restate an invoice the customer has
     * already paid. Zero, the default, means the shop has nothing to protect.
     */
    public static function isOrderWithTextPromoPrice(int $orderId): bool
    {
        return $orderId <= (int) self::read('last_text_promo_price_order_id', 0);
    }

    /**
     * The last order placed before the line totals were rounded as decimals under the
     * rounding of sums. The quantity column is a binary floating point number, and a line
     * of 3 x 1.005 was rounded from 3.01499… to 3.01: setup/update/sql/3.4.0.sql writes the
     * highest order id here, so that the orders already invoiced keep that total. Zero,
     * the default and the value of a new shop, means the shop has nothing to protect.
     */
    public static function isOrderWithFloatLineRounding(int $orderId): bool
    {
        return $orderId <= (int) self::read('last_float_line_rounding_order_id', 0);
    }

    /**
     * The last order whose discount was untaxed at the plain average of the rates of its
     * lines, whatever each rate weighed: setup/update/sql/3.5.0.sql writes the highest order
     * id here, so that the orders already invoiced keep their tax. Zero, the default and the
     * case of a new shop, means the shop has nothing to protect.
     */
    public static function isOrderWithUnweightedDiscountTax(int $orderId): bool
    {
        return $orderId <= (int) self::read('last_unweighted_discount_tax_order_id', 0);
    }

    /**
     * Tells how a line total has to be built from a unit price and a quantity.
     *
     * Pass the id of a persisted order to get the mode that order was invoiced
     * with; pass nothing for a cart, which is always priced with the mode the
     * shop runs today.
     *
     * Any value other than the two known modes reads as the historical one: a
     * typo in a configuration variable must not restate an invoice.
     */
    public static function getOrderRoundingMode(?int $orderId = null): int
    {
        if (null !== $orderId && self::isOrderWithSumOfRoundings($orderId)) {
            return self::ROUNDING_MODE_SUM_OF_ROUNDINGS;
        }

        $configuredMode = (int) self::read('order_rounding_mode', self::ROUNDING_MODE_SUM_OF_ROUNDINGS);

        return self::ROUNDING_MODE_ROUNDING_OF_SUMS === $configuredMode
            ? self::ROUNDING_MODE_ROUNDING_OF_SUMS
            : self::ROUNDING_MODE_SUM_OF_ROUNDINGS;
    }

    public static function isRoundingModeRoundingOfSums(?int $orderId = null): bool
    {
        return self::ROUNDING_MODE_ROUNDING_OF_SUMS === self::getOrderRoundingMode($orderId);
    }
}

// ConfigQuery
