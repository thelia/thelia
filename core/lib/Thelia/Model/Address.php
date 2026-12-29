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

use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Connection\ConnectionInterface;
use Thelia\Domain\Company\Exception\CompanyBillingAddressProtectedException;
use Thelia\Domain\Quote\Cart\QuoteCartDiscountSettler;
use Thelia\Model\Base\Address as BaseAddress;
use Thelia\Model\Map\AddressTableMap;

class Address extends BaseAddress
{
    private const array COLUMNS_COPIED_TO_CARTS = [
        AddressTableMap::COL_TITLE_ID,
        AddressTableMap::COL_COMPANY,
        AddressTableMap::COL_SIRET,
        AddressTableMap::COL_VAT_NUMBER,
        AddressTableMap::COL_VAT_VERIFIED_AT,
        AddressTableMap::COL_VAT_VERIFIED_NAME,
        AddressTableMap::COL_FIRSTNAME,
        AddressTableMap::COL_LASTNAME,
        AddressTableMap::COL_ADDRESS1,
        AddressTableMap::COL_ADDRESS2,
        AddressTableMap::COL_ADDRESS3,
        AddressTableMap::COL_ZIPCODE,
        AddressTableMap::COL_CITY,
        AddressTableMap::COL_PHONE,
        AddressTableMap::COL_CELLPHONE,
        AddressTableMap::COL_COUNTRY_ID,
        AddressTableMap::COL_STATE_ID,
    ];

    private bool $cartCopiesAreStale = false;

    /**
     * put the the current address as default one.
     */
    public function makeItDefault(): void
    {
        AddressQuery::create()->filterByCustomerId($this->getCustomerId())
            ->update(['IsDefault' => '0']);

        $this->setIsDefault(1);
        $this->save();
    }

    /**
     * Code to be run before deleting the object in database.
     *
     * @throws CompanyBillingAddressProtectedException when a company is invoiced at this address: its buyers could no longer order
     */
    public function preDelete(?ConnectionInterface $con = null): bool
    {
        parent::preDelete($con);

        if (CompanyQuery::create()->filterByBillingAddressId($this->getId())->exists($con)) {
            throw CompanyBillingAddressProtectedException::onDeletion();
        }

        return !$this->getIsDefault();
    }

    /**
     * @throws CompanyBillingAddressProtectedException when the identity a company is invoiced under would no longer be its own
     */
    public function preUpdate(?ConnectionInterface $con = null): bool
    {
        $this->keepTheIdentityOfTheCompanyInvoicedHere($con);
        $this->dropVatVerificationWhenItsSubjectChanges($con);
        $this->cartCopiesAreStale = [] !== array_intersect($this->getModifiedColumns(), self::COLUMNS_COPIED_TO_CARTS);

        return parent::preUpdate($con);
    }

    public function postUpdate(?ConnectionInterface $con = null): void
    {
        if ($this->cartCopiesAreStale) {
            $this->cartCopiesAreStale = false;

            $invoiceCopyIds = CartQuery::create()
                ->useCartAddressRelatedByAddressInvoiceIdQuery()
                    ->filterByAddressId($this->getId())
                ->endUse()
                ->where('NOT EXISTS (SELECT 1 FROM `order` WHERE `order`.`cart_id` = `cart`.`id`)')
                ->select('AddressInvoiceId')
                ->find($con)
                ->getData();

            foreach (CartAddressQuery::create()->filterById($invoiceCopyIds)->find($con) as $cartAddress) {
                $cartAddress->copyFrom($this)->save($con);
            }

            // The billing address decides whether the VAT is due, and so what the discount of a quote is worth.
            $quoteDiscount = new QuoteCartDiscountSettler();

            foreach (CartQuery::create()->filterByAddressInvoiceId($invoiceCopyIds, Criteria::IN)->filterByQuoteId(null, Criteria::ISNOTNULL)->find($con) as $cart) {
                $quoteDiscount->settle($cart);
            }

            $this->refreshTheDeliveryCopiesStillAtItsPlace($con);
        }

        parent::postUpdate($con);
    }

    /**
     * The delivery copy of an open cart follows another street, name or phone at once: the
     * carrier and its postage were quoted for the same place and still hold. A copy whose
     * country, state, postal code or city the edit moved is left as it was quoted, and the
     * order is refused until the address is chosen again (CartGuard::checkValidDelivery()),
     * which asks the carriers and their postage for the new place. A cart with nothing to
     * ship quoted no postage and is never refused for a move: its copy follows any edit,
     * unless a cart that ships holds the same copy.
     */
    private function refreshTheDeliveryCopiesStillAtItsPlace(?ConnectionInterface $con): void
    {
        $openCarts = CartQuery::create()
            ->useCartAddressRelatedByAddressDeliveryIdQuery()
                ->filterByAddressId($this->getId())
            ->endUse()
            ->where('NOT EXISTS (SELECT 1 FROM `order` WHERE `order`.`cart_id` = `cart`.`id`)')
            ->find($con);

        $copyFollowsAnyMove = [];

        foreach ($openCarts as $cart) {
            $copyId = $cart->getAddressDeliveryId();
            $copyFollowsAnyMove[$copyId] = ($copyFollowsAnyMove[$copyId] ?? true) && $cart->isVirtual();
        }

        foreach (CartAddressQuery::create()->filterById(array_keys($copyFollowsAnyMove))->find($con) as $cartAddress) {
            if ($copyFollowsAnyMove[$cartAddress->getId()] || $cartAddress->isAtThePlaceOf($this)) {
                $cartAddress->copyFrom($this)->save($con);
            }
        }
    }

    public function getVatVerificationValid(): bool
    {
        $verifiedAt = $this->getVatVerifiedAt();

        if (null === $verifiedAt) {
            return false;
        }

        $expiresAt = \DateTimeImmutable::createFromInterface($verifiedAt)
            ->modify(\sprintf('+%d days', ConfigQuery::getVatVerificationLifetimeDays()));

        return $expiresAt >= new \DateTimeImmutable();
    }

    /**
     * The invoices of a company read its name and its identifiers from this address, where the
     * company writes them ({@see \Thelia\Domain\Company\CompanyFacade::update()}): another value is
     * refused, and one left out, by a delivery form or a partial API payload, stays the company's.
     * An address rebuilt from an API payload does not know what it held, so the row is read.
     */
    private function keepTheIdentityOfTheCompanyInvoicedHere(?ConnectionInterface $con): void
    {
        $identity = [
            AddressTableMap::COL_COMPANY => 'Company',
            AddressTableMap::COL_SIRET => 'Siret',
            AddressTableMap::COL_VAT_NUMBER => 'VatNumber',
        ];

        if ([] === array_intersect($this->getModifiedColumns(), array_keys($identity))) {
            return;
        }

        $company = CompanyQuery::create()->filterByBillingAddressId($this->getId())->select(['Name', 'Siret', 'VatNumber'])->findOne($con);

        if (null === $company) {
            return;
        }

        $ofTheCompany = ['Company' => $company['Name'], 'Siret' => $company['Siret'], 'VatNumber' => $company['VatNumber']];
        $ofTheRow = AddressQuery::create()->filterById($this->getId())->select(array_values($identity))->findOne($con);

        foreach ($identity as $column => $name) {
            if (!$this->isColumnModified($column)) {
                continue;
            }

            $written = self::comparable($this->getByName($name));

            if ('' === $written) {
                $this->setByName($name, $ofTheCompany[$name]);
            } elseif (!\in_array($written, [self::comparable($ofTheCompany[$name]), self::comparable($ofTheRow[$name] ?? null)], true)) {
                throw CompanyBillingAddressProtectedException::onIdentityChange();
            }
        }
    }

    /**
     * The forms and the API write an identifier without its spaces, the company as it was typed.
     */
    private static function comparable(?string $value): string
    {
        return mb_strtoupper((string) preg_replace('/[\s.\-]+/u', '', (string) $value));
    }

    private function dropVatVerificationWhenItsSubjectChanges(?ConnectionInterface $con): void
    {
        $subjectChanged = $this->isColumnModified(AddressTableMap::COL_VAT_NUMBER)
            || $this->isColumnModified(AddressTableMap::COL_COUNTRY_ID);

        if (!$subjectChanged || $this->isColumnModified(AddressTableMap::COL_VAT_VERIFIED_AT)) {
            return;
        }

        if (null === $this->getVatVerifiedAt() && !$this->storedVerificationCoversAnotherSubject($con)) {
            return;
        }

        $this
            ->setVatVerifiedAt(null)
            ->setVatVerifiedName(null);

        // An address rebuilt from an API payload (PUT) never read its verification: both
        // columns are already null in memory, so the setters above change nothing. Marking
        // them modified is what makes the update blank the verification stored in the row.
        $this->modifiedColumns[AddressTableMap::COL_VAT_VERIFIED_AT] = true;
        $this->modifiedColumns[AddressTableMap::COL_VAT_VERIFIED_NAME] = true;
    }

    /**
     * Whether the row holds a verification that was made for another number or country
     * than the ones about to be written. Only asked when the verification is not in memory.
     */
    private function storedVerificationCoversAnotherSubject(?ConnectionInterface $con): bool
    {
        $stored = AddressQuery::create()
            ->filterById($this->getId())
            ->select(['VatNumber', 'CountryId', 'VatVerifiedAt'])
            ->findOne($con);

        if (null === $stored || null === $stored['VatVerifiedAt']) {
            return false;
        }

        return $stored['VatNumber'] !== $this->getVatNumber()
            || (int) $stored['CountryId'] !== (int) $this->getCountryId();
    }
}
