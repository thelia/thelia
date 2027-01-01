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

namespace Thelia\Domain\Accounting;

use Thelia\Core\Translation\Translator;
use Thelia\Domain\Pricing\MoneyRounding;
use Thelia\Model\ConfigQuery;

/**
 * The accounts the sales entries are written to, as the merchant sets them in the shop
 * settings: the customer account, the shipping account, and for each tax rate the product
 * account and the account of the tax collected. Nothing is guessed: an export refuses to
 * run on a chart that misses one of them.
 *
 * The rate accounts are one setting, "20:706200:445720,5.5:706055:445705,0:706000": the
 * rate in percent, the product account, and the tax account, which a rate of 0 does not
 * need.
 *
 * The account of commercial credit notes is optional: a rebate, a discount or a refund of a
 * difference granted after the invoice is debited to it (709 in the French chart) when it is
 * set, to the sales account of its rate otherwise.
 */
final readonly class AccountingChart
{
    public const string JOURNAL_CODE_KEY = 'accounting_journal_code';
    public const string JOURNAL_LABEL_KEY = 'accounting_journal_label';
    public const string CUSTOMER_ACCOUNT_KEY = 'accounting_customer_account';
    public const string SHIPPING_ACCOUNT_KEY = 'accounting_shipping_account';
    public const string RATE_ACCOUNTS_KEY = 'accounting_rate_accounts';
    public const string COMMERCIAL_CREDIT_ACCOUNT_KEY = 'accounting_commercial_credit_account';

    public const string DEFAULT_JOURNAL_CODE = 'VE';
    public const string DEFAULT_JOURNAL_LABEL = 'Ventes';

    private const string ACCOUNT_PATTERN = '/^[0-9A-Za-z]{1,20}$/';

    private const int JOURNAL_LABEL_MAX_LENGTH = 100;

    /**
     * How far, in points, a rate the frozen amounts of an order make may be from the rate of
     * the chart it is filed under, when the tax itself is more than a cent away.
     */
    public const float RATE_TOLERANCE = 0.1;

    /**
     * Amounts are stored on six decimals, each tax of a line on its own.
     */
    private const float STORED_PRECISION = 0.000005;

    /**
     * @param array<string, array{product: string, tax: ?string}> $rates by rate key
     */
    private function __construct(
        public string $journalCode,
        public string $journalLabel,
        public string $customerAccount,
        public string $shippingAccount,
        private array $rates,
        public ?string $commercialCreditAccount = null,
        private bool $anyRate = false,
    ) {
    }

    /**
     * A chart that books any rate, for a reading of the journal that wants its amounts and
     * not its accounts (the sales by country of taxation): no account is needed and none is
     * written. The rates given are the ones an amount is filed under when it fits one, as
     * with the rates of a chart; an amount that fits none keeps the rate it makes.
     *
     * @param list<string> $rateKeys
     */
    public static function forTaxReturn(array $rateKeys): self
    {
        $rates = [];

        foreach ($rateKeys as $rateKey) {
            $rates[self::rateKey((float) $rateKey)] = ['product' => '', 'tax' => ''];
        }

        return new self(self::DEFAULT_JOURNAL_CODE, self::DEFAULT_JOURNAL_LABEL, '', '', $rates, null, true);
    }

    /**
     * @throws InvalidAccountingChartException
     */
    public static function fromSettings(): self
    {
        return self::fromValues(
            (string) ConfigQuery::read(self::JOURNAL_CODE_KEY, ''),
            (string) ConfigQuery::read(self::JOURNAL_LABEL_KEY, ''),
            (string) ConfigQuery::read(self::CUSTOMER_ACCOUNT_KEY, ''),
            (string) ConfigQuery::read(self::SHIPPING_ACCOUNT_KEY, ''),
            (string) ConfigQuery::read(self::RATE_ACCOUNTS_KEY, ''),
            (string) ConfigQuery::read(self::COMMERCIAL_CREDIT_ACCOUNT_KEY, ''),
        );
    }

    /**
     * @throws InvalidAccountingChartException
     */
    public static function fromValues(string $journalCode, string $journalLabel, string $customerAccount, string $shippingAccount, string $rateAccounts, string $commercialCreditAccount = ''): self
    {
        $customerAccount = trim($customerAccount);
        $commercialCreditAccount = trim($commercialCreditAccount);
        $shippingAccount = trim($shippingAccount);
        $journalCode = trim($journalCode);
        $journalLabel = trim($journalLabel);

        if ('' !== $journalCode && 1 !== preg_match(self::ACCOUNT_PATTERN, $journalCode)) {
            throw new InvalidAccountingChartException(self::trans('The journal code "%code" is not a code: letters and digits only, 20 at most.', ['%code' => $journalCode]));
        }

        if (mb_strlen($journalLabel) > self::JOURNAL_LABEL_MAX_LENGTH || 1 === preg_match('/[\x00-\x1F]/', $journalLabel)) {
            throw new InvalidAccountingChartException(self::trans('The journal label holds %max characters at most, on one line.', ['%max' => (string) self::JOURNAL_LABEL_MAX_LENGTH]));
        }

        if ('' !== $customerAccount && 1 !== preg_match(self::ACCOUNT_PATTERN, $customerAccount)) {
            throw new InvalidAccountingChartException(self::trans('The customer account "%account" is not an account number: letters and digits only, 20 at most.', ['%account' => $customerAccount]));
        }

        if ('' !== $shippingAccount && 1 !== preg_match(self::ACCOUNT_PATTERN, $shippingAccount)) {
            throw new InvalidAccountingChartException(self::trans('The shipping account "%account" is not an account number: letters and digits only, 20 at most.', ['%account' => $shippingAccount]));
        }

        if ('' !== $commercialCreditAccount && 1 !== preg_match(self::ACCOUNT_PATTERN, $commercialCreditAccount)) {
            throw new InvalidAccountingChartException(self::trans('The account of commercial credit notes "%account" is not an account number: letters and digits only, 20 at most.', ['%account' => $commercialCreditAccount]));
        }

        $rates = [];

        foreach (explode(',', $rateAccounts) as $rawRate) {
            $rawRate = trim($rawRate);

            if ('' === $rawRate) {
                continue;
            }

            $parts = array_map(trim(...), explode(':', $rawRate));

            if (!is_numeric($parts[0]) || (float) $parts[0] < 0 || !isset($parts[1]) || 1 !== preg_match(self::ACCOUNT_PATTERN, $parts[1])) {
                throw new InvalidAccountingChartException(self::trans('"%rate" is not the accounts of a tax rate: write the rate in percent, the product account, then the tax account, as in "20:706200:445720".', ['%rate' => $rawRate]));
            }

            $key = self::rateKey((float) $parts[0]);
            $taxAccount = isset($parts[2]) && '' !== $parts[2] ? $parts[2] : null;

            if (null !== $taxAccount && 1 !== preg_match(self::ACCOUNT_PATTERN, $taxAccount)) {
                throw new InvalidAccountingChartException(self::trans('The tax account "%account" of the %rate rate is not an account number.', ['%account' => $taxAccount, '%rate' => $key.'%']));
            }

            if (null === $taxAccount && (float) $key > 0) {
                throw new InvalidAccountingChartException(self::trans('The %rate rate needs the account of the tax it collects.', ['%rate' => $key.'%']));
            }

            if (isset($rates[$key])) {
                throw new InvalidAccountingChartException(self::trans('The %rate rate is given twice.', ['%rate' => $key.'%']));
            }

            $rates[$key] = ['product' => $parts[1], 'tax' => $taxAccount];
        }

        return new self(
            '' !== $journalCode ? $journalCode : self::DEFAULT_JOURNAL_CODE,
            '' !== $journalLabel ? $journalLabel : self::DEFAULT_JOURNAL_LABEL,
            $customerAccount,
            $shippingAccount,
            $rates,
            '' !== $commercialCreditAccount ? $commercialCreditAccount : null,
        );
    }

    /**
     * The rate an amount is filed under: its percentage to the hundredth.
     */
    public static function rateKey(float $percent): string
    {
        return number_format(round($percent, 2), 2, '.', '');
    }

    public const string MISSING_CUSTOMER_ACCOUNT = 'customer_account';
    public const string MISSING_SHIPPING_ACCOUNT = 'shipping_account';
    public const string MISSING_RATE_ACCOUNTS = 'rate_accounts';

    /**
     * What an export needs and the chart does not give, empty when it can run.
     *
     * @return list<self::MISSING_*>
     */
    public function missing(): array
    {
        if ($this->anyRate) {
            return [];
        }

        $missing = [];

        if ('' === $this->customerAccount) {
            $missing[] = self::MISSING_CUSTOMER_ACCOUNT;
        }

        if ('' === $this->shippingAccount) {
            $missing[] = self::MISSING_SHIPPING_ACCOUNT;
        }

        if ([] === $this->rates) {
            $missing[] = self::MISSING_RATE_ACCOUNTS;
        }

        return $missing;
    }

    /**
     * @return array{product: string, tax: ?string}|null
     */
    public function accountsOf(string $rateKey): ?array
    {
        return $this->rates[$rateKey] ?? ($this->anyRate ? ['product' => '', 'tax' => ''] : null);
    }

    /**
     * The rate of the chart an amount and its frozen tax are filed under: the closest one within
     * RATE_TOLERANCE of the rate the two amounts make, or whose tax is within a cent of the frozen
     * tax when the amounts were rounded to the cent (the tax of 0.99 at 20% was rounded to 0.20,
     * which makes 20.20%). Null when none fits.
     *
     * No tax is the rate 0, however low the amount. A chart without an account for it keeps the
     * cent of tolerance, or the orders it books today would be refused.
     *
     * When none fits, the cent of tolerance is given to amounts of six decimals too: a small tax of a
     * fixed amount may hide in the tax of an order that kept no percentage.
     *
     * @param bool $isPercentRecorded the percentage is known and simply missing from the chart: no neighbour stands in for it
     */
    public function rateFor(float $amount, float $tax, bool $isPercentRecorded = false): ?string
    {
        $untaxedRate = self::rateKey(0.0);
        $isUntaxed = abs($tax) < self::STORED_PRECISION;

        if ($isUntaxed && null !== $this->accountsOf($untaxedRate)) {
            return $untaxedRate;
        }

        $wasRoundedToTheCent = $isUntaxed || self::isWholeCents($tax) || self::isWholeCents($amount + $tax);

        return $this->closestRate($amount, $tax, $wasRoundedToTheCent)
            ?? ($isPercentRecorded ? null : $this->closestRate($amount, $tax, true));
    }

    private function closestRate(float $amount, float $tax, bool $toTheCent): ?string
    {
        $computed = 0.0 !== $amount ? $tax / $amount * 100 : 0.0;
        $best = null;
        $bestGap = \PHP_FLOAT_MAX;

        foreach (array_keys($this->rates) as $chartRate) {
            $chartRate = (string) $chartRate;
            $exactTax = $amount * (float) $chartRate / 100;
            $taxFits = $toTheCent
                ? abs($tax - MoneyRounding::toTheCent($exactTax)) <= 0.0101
                : abs($tax - $exactTax) <= self::STORED_PRECISION;
            $rateGap = abs((float) $chartRate - $computed);

            if (!$taxFits && $rateGap > self::RATE_TOLERANCE + 0.0001) {
                continue;
            }

            // Two rates that fit: the one closest to what the amounts make.
            if ($rateGap < $bestGap) {
                $best = $chartRate;
                $bestGap = $rateGap;
            }
        }

        return $best;
    }

    /**
     * The rate of the chart a known percentage is filed under, whatever the amount it taxed.
     */
    public function rateForPercent(float $percent): ?string
    {
        if (null !== $this->accountsOf(self::rateKey($percent))) {
            return self::rateKey($percent);
        }

        $gaps = [];

        foreach (array_keys($this->rates) as $chartRate) {
            $gaps[(string) $chartRate] = abs((float) $chartRate - $percent);
        }

        asort($gaps);
        $closest = array_key_first($gaps);

        return null !== $closest && $gaps[$closest] <= self::RATE_TOLERANCE + 0.0001 ? (string) $closest : null;
    }

    private static function isWholeCents(float $amount): bool
    {
        return abs($amount - round($amount, 2)) < self::STORED_PRECISION;
    }

    public function rateAccountsSetting(): string
    {
        $parts = [];

        foreach ($this->rates as $key => $accounts) {
            $parts[] = rtrim(rtrim($key, '0'), '.').':'.$accounts['product'].(null !== $accounts['tax'] ? ':'.$accounts['tax'] : '');
        }

        return implode(',', $parts);
    }

    /**
     * @param array<string, string> $parameters
     */
    private static function trans(string $message, array $parameters): string
    {
        try {
            return Translator::getInstance()->trans($message, $parameters);
        } catch (\RuntimeException) {
            // Read outside a booted shop (a unit test, a script): the English wording.
            return strtr($message, $parameters);
        }
    }
}
