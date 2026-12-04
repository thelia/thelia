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

namespace Thelia\Api\Resource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\Parameter;
use Propel\Runtime\Map\TableMap;
use Symfony\Component\Serializer\Annotation\Groups;
use Thelia\Api\State\Provider\PaymentModuleProvider;
use Thelia\Model\Map\ModuleTableMap;

#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/front/payment/modules',
            openapi: new Operation(
                parameters: [
                    new Parameter(name: 'moduleId', in: 'query', required: false, schema: ['type' => 'string']),
                ],
            ),
            provider: PaymentModuleProvider::class,
        ),
    ],
    normalizationContext: ['groups' => [self::GROUP_FRONT_READ]],
)]
class PaymentModule extends AbstractTranslatableResource
{
    public const GROUP_FRONT_READ = 'front:payment_module:read';

    #[Groups([
        self::GROUP_FRONT_READ,
    ])]
    public ?int $id = null;

    #[Groups([
        self::GROUP_FRONT_READ,
    ])]
    public ?bool $valid = null;

    #[Groups([
        self::GROUP_FRONT_READ,
    ])]
    public string $code;

    #[Groups([
        self::GROUP_FRONT_READ,
    ])]
    public ?float $minimumAmount = null;

    #[Groups([
        self::GROUP_FRONT_READ,
    ])]
    public ?float $maximumAmount = null;

    #[Groups([
        self::GROUP_FRONT_READ,
    ])]
    public array $optionGroups = [];

    /**
     * Only for a module on account, and only for a customer who has the right to pay on account:
     * `status` (available, blocked or over_limit, never a figure), and the payment delay of their
     * trade terms for the reminder at checkout. Null for every other module and customer.
     *
     * @var array{status: string, paymentDelayDays: int|null, paymentDelayStart: string|null}|null
     */
    #[Groups([
        self::GROUP_FRONT_READ,
    ])]
    public ?array $onAccount = null;

    #[Groups([
        self::GROUP_FRONT_READ,
    ])]
    public array $images = [];

    #[Groups([self::GROUP_FRONT_READ])]
    public I18nCollection $i18ns;

    public function getCode(): string
    {
        return $this->code;
    }

    public function setCode(string $code): self
    {
        $this->code = $code;

        return $this;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setId(?int $id): self
    {
        $this->id = $id;

        return $this;
    }

    public function getImages(): array
    {
        return $this->images;
    }

    public function setImages(array $images): self
    {
        $this->images = $images;

        return $this;
    }

    public function getMaximumAmount(): ?float
    {
        return $this->maximumAmount;
    }

    public function setMaximumAmount(?float $maximumAmount): self
    {
        $this->maximumAmount = $maximumAmount;

        return $this;
    }

    public function getMinimumAmount(): ?float
    {
        return $this->minimumAmount;
    }

    public function setMinimumAmount(?float $minimumAmount): self
    {
        $this->minimumAmount = $minimumAmount;

        return $this;
    }

    public function getOptionGroups(): array
    {
        return $this->optionGroups;
    }

    public function setOptionGroups(array $optionGroups): self
    {
        $this->optionGroups = $optionGroups;

        return $this;
    }

    /**
     * @return array{status: string, paymentDelayDays: int|null, paymentDelayStart: string|null}|null
     */
    public function getOnAccount(): ?array
    {
        return $this->onAccount;
    }

    /**
     * @param array{status: string, paymentDelayDays: int|null, paymentDelayStart: string|null}|null $onAccount
     */
    public function setOnAccount(?array $onAccount): self
    {
        $this->onAccount = $onAccount;

        return $this;
    }

    public function getValid(): ?bool
    {
        return $this->valid;
    }

    public function setValid(?bool $valid): self
    {
        $this->valid = $valid;

        return $this;
    }

    public static function getPropelRelatedTableMap(): ?TableMap
    {
        return new ModuleTableMap();
    }

    public static function getI18nResourceClass(): string
    {
        return ModuleI18n::class;
    }
}
