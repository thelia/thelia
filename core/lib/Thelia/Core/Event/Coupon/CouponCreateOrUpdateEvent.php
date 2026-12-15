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

namespace Thelia\Core\Event\Coupon;

use Thelia\Condition\ConditionCollection;
use Thelia\Core\Event\ActionEvent;
use Thelia\Model\Coupon;
use Thelia\Model\Exception\InvalidArgumentException;

/**
 * Occurring when a Coupon is created or updated.
 *
 * @author  Guillaume MOREL <gmorel@openstudio.fr>
 */
class CouponCreateOrUpdateEvent extends ActionEvent
{
    protected ConditionCollection $conditions;

    protected float $amount = 0;

    protected array $effects = [];

    protected Coupon $couponModel;

    /**
     * How the promotion is triggered: typed code (the default, what every caller
     * built before trigger modes existed) or automatic.
     */
    protected string $triggerMode = Coupon::TRIGGER_MODE_CODE;

    /**
     * Null until a caller sets it: an update that never mentions the priority
     * leaves the one on file alone.
     */
    protected ?int $priority = null;

    protected ?bool $stopProcessing = null;

    /**
     * Null is a value here, the national promotion: whether a caller set it is
     * kept apart.
     */
    protected ?int $saleUnitId = null;

    protected bool $saleUnitIdSet = false;

    /**
     * The promotions this one never applies with. Null leaves the exclusions
     * on file untouched; an empty list removes them all.
     *
     * @var list<int>|null
     */
    protected ?array $excludedCouponIds = null;

    public function __construct(
        protected $code,
        protected $serviceId,
        protected $title,
        array $effects,
        protected ?string $shortDescription,
        protected ?string $description,
        protected bool $isEnabled,
        protected \DateTime $expirationDate,
        protected bool $isAvailableOnSpecialOffers,
        protected bool $isCumulative,
        protected bool $isRemovingPostage,
        protected $maxUsage,
        protected $locale,
        protected $freeShippingForCountries,
        protected $freeShippingForMethods,
        protected $perCustomerUsageCount,
        protected ?\DateTime $startDate = null,
    ) {
        $this->setEffects($effects);
    }

    /**
     * @param true $perCustomerUsageCount
     */
    public function setPerCustomerUsageCount(bool $perCustomerUsageCount): static
    {
        $this->perCustomerUsageCount = $perCustomerUsageCount;

        return $this;
    }

    public function getPerCustomerUsageCount(): bool
    {
        return $this->perCustomerUsageCount;
    }

    /**
     * @return $this
     */
    public function setFreeShippingForCountries(array $freeShippingForCountries): static
    {
        $this->freeShippingForCountries = $freeShippingForCountries;

        return $this;
    }

    public function getFreeShippingForCountries(): array
    {
        return $this->freeShippingForCountries;
    }

    /**
     * @return $this
     */
    public function setFreeShippingForMethods(array $freeShippingForMethods): static
    {
        $this->freeShippingForMethods = $freeShippingForMethods;

        return $this;
    }

    public function getFreeShippingForMethods(): array
    {
        return $this->freeShippingForMethods;
    }

    public function setTriggerMode(string $triggerMode): static
    {
        $this->triggerMode = $triggerMode;

        return $this;
    }

    public function getTriggerMode(): string
    {
        return $this->triggerMode;
    }

    public function setPriority(int $priority): static
    {
        $this->priority = $priority;

        return $this;
    }

    public function getPriority(): int
    {
        return $this->priority ?? 0;
    }

    public function hasPriority(): bool
    {
        return null !== $this->priority;
    }

    public function setStopProcessing(bool $stopProcessing): static
    {
        $this->stopProcessing = $stopProcessing;

        return $this;
    }

    public function isStopProcessing(): bool
    {
        return $this->stopProcessing ?? false;
    }

    public function hasStopProcessing(): bool
    {
        return null !== $this->stopProcessing;
    }

    /**
     * The sale unit the promotion belongs to, null for a national promotion. An
     * update that never calls it leaves the sale unit on file alone.
     */
    public function setSaleUnitId(?int $saleUnitId): static
    {
        $this->saleUnitId = $saleUnitId;
        $this->saleUnitIdSet = true;

        return $this;
    }

    public function getSaleUnitId(): ?int
    {
        return $this->saleUnitId;
    }

    public function hasSaleUnitId(): bool
    {
        return $this->saleUnitIdSet;
    }

    /**
     * @param list<int>|null $excludedCouponIds null leaves the exclusions untouched
     */
    public function setExcludedCouponIds(?array $excludedCouponIds): static
    {
        $this->excludedCouponIds = $excludedCouponIds;

        return $this;
    }

    /**
     * @return list<int>|null
     */
    public function getExcludedCouponIds(): ?array
    {
        return $this->excludedCouponIds;
    }

    /**
     * Return Coupon code (ex: XMAS). An automatic promotion has none.
     */
    public function getCode(): ?string
    {
        return $this->code;
    }

    /**
     * Return Coupon title (ex: Coupon for XMAS).
     */
    public function getTitle(): string
    {
        return $this->title;
    }

    /**
     * Return Coupon short description.
     */
    public function getShortDescription(): ?string
    {
        return $this->shortDescription;
    }

    /**
     * Return Coupon description.
     */
    public function getDescription(): ?string
    {
        return $this->description;
    }

    /**
     * If Coupon is cumulative or prevent any accumulation
     * If is cumulative you can sum Coupon effects
     * If not cancel all other Coupon and take the last given.
     */
    public function isCumulative(): bool
    {
        return $this->isCumulative;
    }

    /**
     * If Coupon is removing Checkout Postage.
     */
    public function isRemovingPostage(): bool
    {
        return $this->isRemovingPostage;
    }

    /**
     * Return effects generated by the coupon.
     *
     * @return float Amount removed from the Total Checkout
     */
    public function getAmount(): float
    {
        return $this->amount;
    }

    /**
     * Return Coupon start date.
     */
    public function getStartDate(): ?\DateTime
    {
        if (!$this->startDate instanceof \DateTime) {
            return null;
        }

        return clone $this->startDate;
    }

    /**
     * Return Coupon expiration date.
     */
    public function getExpirationDate(): \DateTime
    {
        return clone $this->expirationDate;
    }

    /**
     * If Coupon is available on special offers.
     */
    public function isAvailableOnSpecialOffers(): bool
    {
        return $this->isAvailableOnSpecialOffers;
    }

    /**
     * Get if Coupon is enabled or not.
     */
    public function isEnabled(): bool
    {
        return $this->isEnabled;
    }

    /**
     * Return how many time the Coupon can be used again
     * Ex : -1 unlimited.
     */
    public function getMaxUsage(): int
    {
        return $this->maxUsage;
    }

    /**
     * Get Coupon Service id (Type).
     */
    public function getServiceId(): string
    {
        return $this->serviceId;
    }

    /**
     * Coupon Language code ISO (ex: fr_FR).
     */
    public function getLocale(): string
    {
        return $this->locale;
    }

    /**
     * Set effects ready to be serialized.
     *
     * @param array $effects Effect ready to be serialized
     *                       Needs at least the key 'amount'
     *                       with the amount removed from the cart
     *
     * @throws InvalidArgumentException
     */
    public function setEffects(array $effects): void
    {
        // Amount is now optionnal.
        $this->amount = isset($effects['amount']) ? (float) $effects['amount'] : .0;

        $this->effects = $effects;
    }

    /**
     * Get effects ready to be serialized.
     */
    public function getEffects(): array
    {
        return $this->effects;
    }

    /**
     * Get if the Coupon will be available on special offers or not.
     */
    public function getIsAvailableOnSpecialOffers(): bool
    {
        return $this->isAvailableOnSpecialOffers;
    }

    /**
     * Get if the Coupon effect cancel other Coupon effects.
     */
    public function getIsCumulative(): bool
    {
        return $this->isCumulative;
    }

    /**
     * Get if Coupon is enabled or not.
     */
    public function getIsEnabled(): bool
    {
        return $this->isEnabled;
    }

    public function getIsRemovingPostage(): bool
    {
        return $this->isRemovingPostage;
    }

    /**
     * Set Coupon Model.
     *
     * @param Coupon $couponModel Coupon Model
     *
     * @return $this
     */
    public function setCouponModel(Coupon $couponModel): static
    {
        $this->couponModel = $couponModel;

        return $this;
    }

    /**
     * Return Coupon Model.
     */
    public function getCouponModel(): Coupon
    {
        return $this->couponModel;
    }

    /**
     * Get Conditions.
     *
     * @return ConditionCollection|null Array of ConditionInterface
     */
    public function getConditions(): ?ConditionCollection
    {
        return $this->conditions;
    }

    /**
     * Set Conditions.
     *
     * @param ConditionCollection $conditions Array of ConditionInterface
     *
     * @return $this
     */
    public function setConditions(ConditionCollection $conditions): static
    {
        $this->conditions = $conditions;

        return $this;
    }
}
