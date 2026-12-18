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
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use ApiPlatform\Metadata\QueryParameter;
use Propel\Runtime\Map\TableMap;
use Symfony\Component\Serializer\Annotation\Groups;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Range;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Thelia\Api\Bridge\Propel\Attribute\Column;
use Thelia\Api\Bridge\Propel\Attribute\Relation;
use Thelia\Api\Bridge\Propel\Filter\BooleanFilter;
use Thelia\Api\Bridge\Propel\Filter\DateFilter;
use Thelia\Api\Bridge\Propel\Filter\OrderFilter;
use Thelia\Api\Bridge\Propel\Filter\SearchFilter;
use Thelia\Api\Security\SaleUnitScopeVoter;
use Thelia\Api\State\Processor\CustomerDeleteProcessor;
use Thelia\Api\State\Processor\CustomerRegistrationProcessor;
use Thelia\Api\State\Processor\CustomerUpdateProcessor;
use Thelia\Core\Translation\Translator;
use Thelia\Model\ConfigQuery;
use Thelia\Model\CustomerQuery;
use Thelia\Model\Map\CustomerTableMap;

#[ApiResource(
    operations: [
        new Post(
            uriTemplate: '/admin/customers',
            securityPostDenormalize: self::SECURITY_NO_GROUP_CHANGE_FOR_A_NEW_CUSTOMER,
        ),
        new GetCollection(
            uriTemplate: '/admin/customers',
        ),
        new Get(
            uriTemplate: '/admin/customers/{id}',
            normalizationContext: ['groups' => [self::GROUP_ADMIN_READ, self::GROUP_ADMIN_READ_SINGLE]],
        ),
        new Put(
            uriTemplate: '/admin/customers/{id}',
            processor: CustomerUpdateProcessor::class,
            denormalizationContext: ['groups' => [self::GROUP_ADMIN_WRITE, self::GROUP_ADMIN_WRITE_UPDATE]],
            securityPostDenormalize: self::SECURITY_NO_GROUP_CHANGE,
        ),
        new Patch(
            uriTemplate: '/admin/customers/{id}',
            processor: CustomerUpdateProcessor::class,
            denormalizationContext: ['groups' => [self::GROUP_ADMIN_WRITE, self::GROUP_ADMIN_WRITE_UPDATE]],
            securityPostDenormalize: self::SECURITY_NO_GROUP_CHANGE,
        ),
        new Delete(
            uriTemplate: '/admin/customers/{id}',
            processor: CustomerDeleteProcessor::class,
        ),
    ],
    normalizationContext: ['groups' => [self::GROUP_ADMIN_READ]],
    denormalizationContext: ['groups' => [self::GROUP_ADMIN_WRITE]],
)]
#[ApiResource(
    operations: [
        // Open to a visitor, behind the API rate limit of an anonymous caller. The body is the
        // registration input, which has no group: a token resolves the group on the server.
        new Post(
            uriTemplate: '/front/customers',
            input: CustomerRegistrationInput::class,
            denormalizationContext: ['groups' => [self::GROUP_FRONT_REGISTER]],
            validationContext: ['groups' => [self::GROUP_FRONT_REGISTER]],
            processor: CustomerRegistrationProcessor::class,
        ),
        new Get(
            uriTemplate: '/front/account/customers/{id}',
            security: 'is_granted("ROLE_CUSTOMER") and object.getId() == user.getId()',
        ),
        // The customer updates the account in place: what the front write group leaves
        // out (e-mail, reference, discount) keeps its value instead of being emptied.
        new Put(
            uriTemplate: '/front/account/customers/{id}',
            security: 'is_granted("ROLE_CUSTOMER") and object.getId() == user.getId()',
            extraProperties: ['standard_put' => false],
        ),
    ],
    normalizationContext: ['groups' => [self::GROUP_FRONT_READ_SINGLE]],
    denormalizationContext: ['groups' => [self::GROUP_FRONT_WRITE]],
)]
#[QueryParameter(key: 'id', filter: SearchFilter::class, property: 'id')]
#[QueryParameter(key: 'id[]', filter: SearchFilter::class, property: 'id')]
#[QueryParameter(key: 'ref', filter: SearchFilter::class, property: 'ref')]
#[QueryParameter(key: 'ref[]', filter: SearchFilter::class, property: 'ref')]
#[QueryParameter(key: 'firstname', filter: SearchFilter::class, property: 'firstname')]
#[QueryParameter(key: 'firstname[]', filter: SearchFilter::class, property: 'firstname')]
#[QueryParameter(key: 'lastname', filter: SearchFilter::class, property: 'lastname')]
#[QueryParameter(key: 'lastname[]', filter: SearchFilter::class, property: 'lastname')]
#[QueryParameter(key: 'customerGroup.id', filter: SearchFilter::class, property: 'customerGroup.id', filterContext: 'exact')]
#[QueryParameter(key: 'customerGroup.id[]', filter: SearchFilter::class, property: 'customerGroup.id', filterContext: 'exact')]
#[QueryParameter(key: 'order[createdAt]', filter: OrderFilter::class, property: 'createdAt')]
#[QueryParameter(key: 'order[firstname]', filter: OrderFilter::class, property: 'firstname')]
#[QueryParameter(key: 'order[lastname]', filter: OrderFilter::class, property: 'lastname')]
#[QueryParameter(key: 'reseller', filter: BooleanFilter::class, property: 'reseller')]
#[QueryParameter(key: 'createdAt[before]', filter: DateFilter::class, property: 'createdAt', filterContext: 'exclude_null')]
#[QueryParameter(key: 'createdAt[strictly_before]', filter: DateFilter::class, property: 'createdAt', filterContext: 'exclude_null')]
#[QueryParameter(key: 'createdAt[after]', filter: DateFilter::class, property: 'createdAt', filterContext: 'exclude_null')]
#[QueryParameter(key: 'createdAt[strictly_after]', filter: DateFilter::class, property: 'createdAt', filterContext: 'exclude_null')]
#[QueryParameter(key: 'updatedAt[before]', filter: DateFilter::class, property: 'updatedAt', filterContext: 'exclude_null')]
#[QueryParameter(key: 'updatedAt[strictly_before]', filter: DateFilter::class, property: 'updatedAt', filterContext: 'exclude_null')]
#[QueryParameter(key: 'updatedAt[after]', filter: DateFilter::class, property: 'updatedAt', filterContext: 'exclude_null')]
#[QueryParameter(key: 'updatedAt[strictly_after]', filter: DateFilter::class, property: 'updatedAt', filterContext: 'exclude_null')]
class Customer implements PropelResourceInterface
{
    use PropelResourceTrait;

    /**
     * Moving a customer to another group changes what it pays and sees in every sale unit: an
     * administrator restricted to a unit may write the customer, not its group (403 when the group
     * sent is not the one the customer has).
     */
    public const SECURITY_NO_GROUP_CHANGE = 'is_granted("'.SaleUnitScopeVoter::UNRESTRICTED.'") or object.customerGroup === null or object.customerGroup.id === previous_object?.customerGroup?.id';

    /** A new customer has no group to keep: a restricted administrator creates it in the default one. */
    public const SECURITY_NO_GROUP_CHANGE_FOR_A_NEW_CUSTOMER = 'is_granted("'.SaleUnitScopeVoter::UNRESTRICTED.'") or object.customerGroup === null';

    public const GROUP_ADMIN_READ = 'admin:customer:read';
    public const GROUP_ADMIN_READ_SINGLE = 'admin:customer:read:single';
    public const GROUP_ADMIN_WRITE = 'admin:customer:write';
    public const GROUP_ADMIN_WRITE_UPDATE = 'admin:customer:write:update';
    public const GROUP_FRONT_READ_SINGLE = 'front:customer:read:single';
    public const GROUP_FRONT_WRITE = 'front:customer:write';
    public const GROUP_FRONT_REGISTER = 'front:customer:register';

    #[Groups([self::GROUP_ADMIN_READ,
        Address::GROUP_ADMIN_READ,
        Order::GROUP_ADMIN_READ,
        Cart::GROUP_ADMIN_READ_SINGLE,
        Order::GROUP_ADMIN_WRITE,
        Order::GROUP_FRONT_READ_SINGLE,
        self::GROUP_FRONT_READ_SINGLE,
    ])]
    public ?int $id = null;

    #[Relation(targetResource: CustomerTitle::class)]
    #[Groups([self::GROUP_ADMIN_READ_SINGLE,
        self::GROUP_ADMIN_WRITE,
        Address::GROUP_ADMIN_READ_SINGLE,
        self::GROUP_FRONT_READ_SINGLE,
        self::GROUP_FRONT_WRITE,
    ])]
    #[Column(propelSetter: 'setTitleId')]
    public CustomerTitle $customerTitle;

    /**
     * The group the customer belongs to. An administrator moves the customer to
     * another group; the customer never does, and a new account joins the default
     * group whatever it sends. The front only learns its code and title.
     */
    #[Relation(targetResource: CustomerGroup::class, preload: true)]
    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_ADMIN_READ_SINGLE,
        self::GROUP_ADMIN_WRITE,
        self::GROUP_FRONT_READ_SINGLE,
    ])]
    public ?CustomerGroup $customerGroup = null;

    #[Relation(targetResource: Lang::class, relationAlias: 'LangModel')]
    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_ADMIN_WRITE, self::GROUP_FRONT_READ_SINGLE, self::GROUP_FRONT_WRITE])]
    public ?Lang $lang = null;

    /**
     * Left out of the payload, the model generates the reference on creation.
     * An administration client may set it instead, to keep the code another
     * system knows the customer by. The customer never writes it. A blank
     * reference is refused: the model only generates one for a null.
     */
    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE, Address::GROUP_ADMIN_READ_SINGLE, Order::GROUP_ADMIN_READ, self::GROUP_FRONT_READ_SINGLE])]
    #[NotBlank(allowNull: true, normalizer: 'trim', groups: [self::GROUP_ADMIN_WRITE])]
    #[Length(max: 50, groups: [self::GROUP_ADMIN_WRITE])]
    public ?string $ref = null;

    #[Groups([self::GROUP_ADMIN_READ,
        self::GROUP_ADMIN_WRITE,
        Address::GROUP_ADMIN_READ_SINGLE,
        Order::GROUP_ADMIN_READ,
        Order::GROUP_ADMIN_READ_SINGLE,
        Cart::GROUP_ADMIN_READ_SINGLE,
        self::GROUP_FRONT_READ_SINGLE,
        self::GROUP_FRONT_WRITE,
    ])]
    #[NotBlank(groups: [self::GROUP_ADMIN_WRITE, self::GROUP_FRONT_WRITE])]
    public string $firstname;

    #[Groups([self::GROUP_ADMIN_READ,
        self::GROUP_ADMIN_WRITE,
        Order::GROUP_ADMIN_READ,
        Order::GROUP_ADMIN_READ_SINGLE,
        Cart::GROUP_ADMIN_READ_SINGLE,
        self::GROUP_FRONT_READ_SINGLE,
        self::GROUP_FRONT_WRITE,
    ])]
    #[NotBlank(groups: [self::GROUP_ADMIN_WRITE, self::GROUP_FRONT_WRITE])]
    public string $lastname;

    #[Groups([self::GROUP_ADMIN_READ_SINGLE,
        self::GROUP_ADMIN_WRITE,
        Order::GROUP_ADMIN_READ,
        Order::GROUP_ADMIN_READ_SINGLE,
        self::GROUP_FRONT_READ_SINGLE,
    ])]
    #[NotBlank(groups: [self::GROUP_ADMIN_WRITE])]
    #[Email(groups: [self::GROUP_ADMIN_WRITE])]
    public ?string $email = null;

    #[Groups([self::GROUP_ADMIN_WRITE])]
    #[NotBlank(groups: [self::GROUP_ADMIN_WRITE])]
    public ?string $password = null;

    public ?string $algo = null;

    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_ADMIN_WRITE, self::GROUP_FRONT_READ_SINGLE])]
    public ?bool $reseller = null;

    #[Groups([self::GROUP_FRONT_READ_SINGLE])]
    public ?string $sponsor = null;

    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_ADMIN_WRITE, self::GROUP_FRONT_READ_SINGLE])]
    #[Range(min: 0, max: 100, groups: [self::GROUP_ADMIN_WRITE])]
    public ?float $discount = null;

    public ?string $rememberMeToken = null;
    public ?string $rememberMeSerial = null;
    public ?bool $enable = null;

    public ?string $confirmationToken = null;

    #[Groups([self::GROUP_ADMIN_READ])]
    public ?\DateTime $createdAt = null;

    #[Groups([self::GROUP_ADMIN_READ_SINGLE])]
    public ?\DateTime $updatedAt = null;

    public ?int $version = null;
    public ?\DateTime $versionCreatedAt = null;
    public ?string $versionCreatedBy = null;

    #[Relation(targetResource: Address::class)]
    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_ADMIN_WRITE])]
    public array $addresses = [];

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setId(?int $id): self
    {
        $this->id = $id;

        return $this;
    }

    public function getCustomerTitle(): CustomerTitle
    {
        return $this->customerTitle;
    }

    public function setCustomerTitle(CustomerTitle $customerTitle): self
    {
        $this->customerTitle = $customerTitle;

        return $this;
    }

    public function getCustomerGroup(): ?CustomerGroup
    {
        return $this->customerGroup;
    }

    public function setCustomerGroup(?CustomerGroup $customerGroup): self
    {
        $this->customerGroup = $customerGroup;

        return $this;
    }

    public function getLang(): ?Lang
    {
        return $this->lang;
    }

    public function setLang(?Lang $lang): self
    {
        $this->lang = $lang;

        return $this;
    }

    public function getRef(): ?string
    {
        return $this->ref;
    }

    public function setRef(?string $ref): self
    {
        $this->ref = $ref;

        return $this;
    }

    public function getFirstname(): string
    {
        return $this->firstname;
    }

    public function setFirstname(string $firstname): self
    {
        $this->firstname = $firstname;

        return $this;
    }

    public function getLastname(): string
    {
        return $this->lastname;
    }

    public function setLastname(string $lastname): self
    {
        $this->lastname = $lastname;

        return $this;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function setEmail(?string $email): self
    {
        $this->email = $email;

        return $this;
    }

    public function getPassword(): ?string
    {
        return $this->password;
    }

    public function setPassword(?string $password): self
    {
        $this->password = $password;

        return $this;
    }

    public function getAlgo(): ?string
    {
        return $this->algo;
    }

    public function setAlgo(?string $algo): self
    {
        $this->algo = $algo;

        return $this;
    }

    public function getReseller(): ?bool
    {
        return $this->reseller;
    }

    public function setReseller(?bool $reseller): self
    {
        $this->reseller = $reseller;

        return $this;
    }

    public function getSponsor(): ?string
    {
        return $this->sponsor;
    }

    public function setSponsor(?string $sponsor): self
    {
        $this->sponsor = $sponsor;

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

    public function getRememberMeToken(): ?string
    {
        return $this->rememberMeToken;
    }

    public function setRememberMeToken(?string $rememberMeToken): self
    {
        $this->rememberMeToken = $rememberMeToken;

        return $this;
    }

    public function getRememberMeSerial(): ?string
    {
        return $this->rememberMeSerial;
    }

    public function setRememberMeSerial(?string $rememberMeSerial): self
    {
        $this->rememberMeSerial = $rememberMeSerial;

        return $this;
    }

    public function getEnable(): ?bool
    {
        return $this->enable;
    }

    public function setEnable(?bool $enable): self
    {
        $this->enable = $enable;

        return $this;
    }

    public function getConfirmationToken(): ?string
    {
        return $this->confirmationToken;
    }

    public function setConfirmationToken(?string $confirmationToken): self
    {
        $this->confirmationToken = $confirmationToken;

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

    public function getVersion(): ?int
    {
        return $this->version;
    }

    public function setVersion(?int $version): self
    {
        $this->version = $version;

        return $this;
    }

    public function getVersionCreatedAt(): ?\DateTime
    {
        return $this->versionCreatedAt;
    }

    public function setVersionCreatedAt(?\DateTime $versionCreatedAt): self
    {
        $this->versionCreatedAt = $versionCreatedAt;

        return $this;
    }

    public function getVersionCreatedBy(): ?string
    {
        return $this->versionCreatedBy;
    }

    public function setVersionCreatedBy(?string $versionCreatedBy): self
    {
        $this->versionCreatedBy = $versionCreatedBy;

        return $this;
    }

    public function getAddresses(): array
    {
        return $this->addresses;
    }

    public function setAddresses(array $addresses): self
    {
        $this->addresses = $addresses;

        return $this;
    }

    public static function getPropelRelatedTableMap(): ?TableMap
    {
        return new CustomerTableMap();
    }

    #[Callback(groups: [self::GROUP_ADMIN_WRITE])]
    public function verifyPasswordLength(ExecutionContextInterface $context): void
    {
        $resource = $context->getRoot();

        if (isset($resource->password) && \strlen($resource->password) < ConfigQuery::read('password.length', 4)) {
            $context->addViolation(Translator::getInstance()->trans('The password size is too small.', [], null, 'en_US'));
        }
    }

    #[Callback(groups: [self::GROUP_ADMIN_WRITE])]
    public function verifyExistingEmail(ExecutionContextInterface $context): void
    {
        $resource = $context->getRoot();
        $customer = CustomerQuery::getCustomerByEmail($resource->email);

        if ($customer && $customer->getId() !== $this->getId()) {
            $context->addViolation(Translator::getInstance()->trans('This email already exists.', [], null, 'en_US'));
        }
    }

    /**
     * The reference is unique in the database: a duplicate is a validation
     * error on the field, not the failed write of the unique index.
     */
    #[Callback(groups: [self::GROUP_ADMIN_WRITE])]
    public function verifyExistingRef(ExecutionContextInterface $context): void
    {
        if (null === $this->ref) {
            return;
        }

        $customerId = CustomerQuery::create()
            ->filterByRef($this->ref)
            ->select('Id')
            ->findOne();

        if (null !== $customerId && (int) $customerId !== $this->getId()) {
            $context->buildViolation(Translator::getInstance()->trans('This reference already exists.', [], null, 'en_US'))
                ->atPath('ref')
                ->addViolation();
        }
    }
}
