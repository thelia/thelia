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

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use Propel\Runtime\Map\TableMap;
use Symfony\Component\Serializer\Annotation\Groups;
use Thelia\Api\Bridge\Propel\Attribute\Column;
use Thelia\Api\Bridge\Propel\Attribute\Relation;
use Thelia\Api\Controller\Front\CartController;
use Thelia\Api\State\Processor\CartCreationProcessor;
use Thelia\Domain\Pricing\MoneyRounding;
use Thelia\Model\Map\CartTableMap;

#[ApiResource(
    operations: [
        new Post(
            uriTemplate: '/admin/carts',
        ),
        new GetCollection(
            uriTemplate: '/admin/carts',
        ),
        new Get(
            uriTemplate: '/admin/carts/{id}',
            normalizationContext: ['groups' => [self::GROUP_ADMIN_READ, self::GROUP_ADMIN_READ_SINGLE]],
        ),
        new Put(
            uriTemplate: '/admin/carts/{id}',
        ),
        new Patch(
            uriTemplate: '/admin/carts/{id}',
        ),
        new Delete(
            uriTemplate: '/admin/carts/{id}',
        ),
    ],
    normalizationContext: ['groups' => [self::GROUP_ADMIN_READ]],
    denormalizationContext: ['groups' => [self::GROUP_ADMIN_WRITE]],
)]
#[ApiResource(
    operations: [
        new Post(
            uriTemplate: '/front/carts',
            processor: CartCreationProcessor::class,
        ),
        // A guest checking out reaches its own cart with the token it was given, and
        // only the cart that token names — see GuestCartScopeVoter. ROLE_GUEST is
        // outside every hierarchy, so naming it here opens nothing else.
        new Get(
            uriTemplate: '/front/carts/{id}',
            normalizationContext: ['groups' => [self::GROUP_FRONT_READ, self::GROUP_FRONT_READ_SINGLE]],
            security: self::FRONT_OWNER_SECURITY,
        ),
        new Get(
            uriTemplate: '/front/cart',
            controller: CartController::class,
            normalizationContext: ['groups' => [self::GROUP_FRONT_READ, self::GROUP_FRONT_READ_SINGLE]],
        ),
        new Put(
            uriTemplate: '/front/carts/{id}',
            security: self::FRONT_OWNER_SECURITY,
        ),
        new Delete(
            uriTemplate: '/front/carts/{id}',
            security: self::FRONT_OWNER_SECURITY,
        ),
    ],
    normalizationContext: ['groups' => [self::GROUP_FRONT_READ]],
    denormalizationContext: ['groups' => [self::GROUP_FRONT_WRITE]],
)]
class Cart implements PropelResourceInterface
{
    use PropelResourceTrait;

    public const GROUP_ADMIN_READ = 'admin:cart:read';
    public const GROUP_ADMIN_READ_SINGLE = 'admin:cart:read:single';
    public const GROUP_ADMIN_WRITE = 'admin:cart:write';
    public const GROUP_FRONT_READ = 'front:cart:read';
    public const GROUP_FRONT_READ_SINGLE = 'front:cart:read:single';
    public const GROUP_FRONT_WRITE = 'front:cart:write';

    /**
     * Who may act on a cart from the front: the customer it belongs to, or the guest
     * whose token names this very cart. The scope check is what keeps a guest to its
     * own cart even when the guest row it authenticates as is shared with someone else.
     */
    public const FRONT_OWNER_SECURITY = '(is_granted("ROLE_CUSTOMER") or is_granted("ROLE_GUEST")) and object.customer.getId() == user.getId() and is_granted("THELIA_GUEST_CART_SCOPE", object)';

    #[Groups([self::GROUP_ADMIN_READ, CartItem::GROUP_ADMIN_READ, Order::GROUP_ADMIN_READ_SINGLE, self::GROUP_FRONT_READ])]
    public ?int $id = null;

    // Not writable from the front: the token is a bearer secret used to restore
    // an anonymous cart from its cookie. Letting the body choose it opens cart
    // fixation, so it is always generated server-side (Cart::preInsert).
    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE, self::GROUP_FRONT_READ])]
    public ?string $token = null;

    // Not writable from the front: POST /front/carts is anonymous, so a body
    // that names its owner would let anyone file a cart under any account.
    // The cart is bound to its customer server-side, at login.
    #[Relation(targetResource: Customer::class)]
    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE, self::GROUP_FRONT_READ])]
    public ?Customer $customer = null;

    #[Relation(targetResource: CartAddress::class, relationAlias: 'CartAddressRelatedByAddressDeliveryId')]
    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_FRONT_READ])]
    public ?CartAddress $addressDelivery = null;

    #[Relation(targetResource: CartAddress::class, relationAlias: 'CartAddressRelatedByAddressInvoiceId')]
    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_FRONT_READ])]
    public ?CartAddress $addressInvoice = null;

    #[Relation(targetResource: Currency::class)]
    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_FRONT_READ])]
    public ?Currency $currency = null;

    #[Relation(targetResource: CartItem::class, )]
    #[Groups([self::GROUP_ADMIN_READ, Order::GROUP_ADMIN_READ, self::GROUP_FRONT_READ])]
    public ?array $cartItems = [];

    // Not writable from the front either: the discount is subtracted from the
    // cart total, and it is derived from the customer's own rate. A cart created
    // over the API starts without discount: a body that does not name it must not
    // write NULL, which the `cart`.`discount` column of a shop updated from
    // Thelia 2 (NOT NULL) refuses with a 500.
    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE, self::GROUP_FRONT_READ])]
    public ?float $discount = 0.0;

    // What the carrier chosen at checkout actually quoted, as opposed to `delivery`,
    // which is an estimate over every carrier that could serve the cart. Read-only for
    // the same reason the discount is: a body able to name the postage is a body able to
    // choose what the delivery costs.
    #[ApiProperty(description: 'The postage of the carrier chosen, taxes included. Null until a carrier is chosen.')]
    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_FRONT_READ_SINGLE])]
    public ?float $postage = null;

    #[ApiProperty(description: 'The part of `postage` that is tax.')]
    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_FRONT_READ_SINGLE])]
    public ?float $postageTax = null;

    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_FRONT_READ_SINGLE])]
    public ?\DateTime $createdAt = null;

    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_FRONT_READ_SINGLE])]
    public ?\DateTime $updatedAt = null;

    #[ApiProperty(description: 'The lines excluding taxes, the discount taken off, the postage and the gift wrapping left out.')]
    #[Groups([self::GROUP_FRONT_READ_SINGLE])]
    public ?float $totalWithoutTax = null;

    #[ApiProperty(description: 'The part of `delivery` that is tax.')]
    #[Groups([self::GROUP_FRONT_READ_SINGLE])]
    public ?float $deliveryTax = null;

    #[ApiProperty(description: 'The taxes of the lines, before the discount, without the tax of the postage nor of the gift wrapping.')]
    #[Groups([self::GROUP_FRONT_READ_SINGLE])]
    public ?float $taxes = null;

    #[ApiProperty(description: 'The postage, taxes included: the one of the carrier chosen, else the cheapest one the shop estimates.')]
    #[Groups([self::GROUP_FRONT_READ_SINGLE])]
    public ?float $delivery = null;

    #[ApiProperty(description: 'The lines, taxes included, before the discount and without the postage nor the gift wrapping. What the customer pays is `amountToPay`.')]
    #[Groups([self::GROUP_FRONT_READ_SINGLE])]
    public ?float $total = null;

    #[ApiProperty(description: 'What the customer pays, taxes included: the lines less the discount, plus the postage of the carrier chosen and the gift wrapping. Without a carrier, no postage is counted.')]
    #[Groups([self::GROUP_FRONT_READ_SINGLE])]
    public ?float $amountToPay = null;

    #[Groups([self::GROUP_FRONT_READ_SINGLE])]
    public ?bool $virtual = null;

    #[Groups([self::GROUP_FRONT_READ_SINGLE])]
    public ?bool $isVatExempted = null;

    /**
     * The delivery day the buyer picked for the carrier of the cart, as Y-m-d, null while
     * none is picked. Written through the checkout delivery date operation only, which
     * judges it against what the carrier offers.
     */
    #[Column(propelFieldName: 'deliveryDay')]
    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_FRONT_READ_SINGLE])]
    public ?string $deliveryDate = null;

    /**
     * The slot of that day the buyer picked, for a carrier that offers slots.
     */
    #[Column(propelFieldName: 'chosenDeliverySlotId')]
    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_FRONT_READ_SINGLE])]
    public ?int $deliverySlotId = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setId(?int $id): self
    {
        $this->id = $id;

        return $this;
    }

    public function getToken(): ?string
    {
        return $this->token;
    }

    public function setToken(?string $token): self
    {
        $this->token = $token;

        return $this;
    }

    public function getCustomer(): ?Customer
    {
        return $this->customer;
    }

    public function setCustomer(?Customer $customer): self
    {
        $this->customer = $customer;

        return $this;
    }

    public function getAddressDelivery(): ?CartAddress
    {
        return $this->addressDelivery;
    }

    public function setAddressDelivery(?CartAddress $addressDelivery): self
    {
        $this->addressDelivery = $addressDelivery;

        return $this;
    }

    public function getAddressInvoice(): ?CartAddress
    {
        return $this->addressInvoice;
    }

    public function setAddressInvoice(?CartAddress $addressInvoice): self
    {
        $this->addressInvoice = $addressInvoice;

        return $this;
    }

    public function getCurrency(): ?Currency
    {
        return $this->currency;
    }

    public function setCurrency(?Currency $currency): self
    {
        $this->currency = $currency;

        return $this;
    }

    public function getCartItems(): ?array
    {
        return $this->cartItems;
    }

    public function setCartItems(?array $cartItems): self
    {
        $this->cartItems = $cartItems;

        return $this;
    }

    public function getDiscount(): ?float
    {
        return $this->discount;
    }

    public function setDiscount(?float $discount): self
    {
        $this->discount = $discount;

        return $this;
    }

    public function getPostage(): ?float
    {
        return null === $this->postage ? null : MoneyRounding::toTheCent($this->postage);
    }

    public function setPostage(?float $postage): self
    {
        $this->postage = $postage;

        return $this;
    }

    public function getPostageTax(): ?float
    {
        return null === $this->postageTax ? null : MoneyRounding::toTheCent($this->postageTax);
    }

    public function setPostageTax(?float $postageTax): self
    {
        $this->postageTax = $postageTax;

        return $this;
    }

    public function getCreatedAt(): ?\DateTime
    {
        return $this->createdAt;
    }

    public function setCreatedAt(?\DateTime $createdAt): self
    {
        $this->createdAt = $createdAt;

        return $this;
    }

    public function getUpdatedAt(): ?\DateTime
    {
        return $this->updatedAt;
    }

    public function setUpdatedAt(?\DateTime $updatedAt): self
    {
        $this->updatedAt = $updatedAt;

        return $this;
    }

    public function getDelivery(): ?float
    {
        return $this->delivery;
    }

    public function setDelivery(?float $delivery): self
    {
        $this->delivery = $delivery;

        return $this;
    }

    public function getDeliveryTax(): ?float
    {
        return $this->deliveryTax;
    }

    public function setDeliveryTax(?float $deliveryTax): self
    {
        $this->deliveryTax = $deliveryTax;

        return $this;
    }

    public function getTaxes(): ?float
    {
        // Null until something computes it: the field is declared nullable, and rounding
        // a null is a TypeError rather than an answer.
        return null === $this->taxes ? null : MoneyRounding::toTheCent($this->taxes);
    }

    public function setTaxes(?float $taxes): self
    {
        $this->taxes = $taxes;

        return $this;
    }

    public function getTotal(): ?float
    {
        return $this->total;
    }

    public function setTotal(?float $total): self
    {
        $this->total = $total;

        return $this;
    }

    public function getAmountToPay(): ?float
    {
        return $this->amountToPay;
    }

    public function setAmountToPay(?float $amountToPay): self
    {
        $this->amountToPay = $amountToPay;

        return $this;
    }

    public function getTotalWithoutTax(): ?float
    {
        return $this->totalWithoutTax;
    }

    public function setTotalWithoutTax(?float $totalWithoutTax): self
    {
        $this->totalWithoutTax = $totalWithoutTax;

        return $this;
    }

    public function getVirtual(): ?bool
    {
        return $this->virtual;
    }

    public function setVirtual(?bool $virtual): self
    {
        $this->virtual = $virtual;

        return $this;
    }

    public function getIsVatExempted(): ?bool
    {
        return $this->isVatExempted;
    }

    public function setIsVatExempted(?bool $isVatExempted): self
    {
        $this->isVatExempted = $isVatExempted;

        return $this;
    }

    public static function getPropelRelatedTableMap(): ?TableMap
    {
        return new CartTableMap();
    }

    public function getDeliveryDate(): ?string
    {
        return $this->deliveryDate;
    }

    public function setDeliveryDate(?string $deliveryDate): self
    {
        $this->deliveryDate = $deliveryDate;

        return $this;
    }

    public function getDeliverySlotId(): ?int
    {
        return $this->deliverySlotId;
    }

    public function setDeliverySlotId(?int $deliverySlotId): self
    {
        $this->deliverySlotId = $deliverySlotId;

        return $this;
    }
}
