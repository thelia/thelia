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

namespace Thelia\Action;

use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Exception\PropelException;
use Propel\Runtime\Propel;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Thelia\Core\Event\ActionEvent;
use Thelia\Core\Event\Customer\CustomerCreateOrUpdateEvent;
use Thelia\Core\Event\Customer\CustomerCreateOrUpdateMinimalEvent;
use Thelia\Core\Event\Customer\CustomerGuestCreateEvent;
use Thelia\Core\Event\Customer\CustomerLoginEvent;
use Thelia\Core\Event\Customer\CustomerResetPasswordEvent;
use Thelia\Core\Event\LostPasswordEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\Security\SecurityContext;
use Thelia\Core\Translation\Translator;
use Thelia\Domain\Cart\Service\CartContext;
use Thelia\Domain\Cart\Service\CartRetriever;
use Thelia\Domain\Company\CompanyFacade;
use Thelia\Domain\Customer\Exception\CustomerException;
use Thelia\Domain\Customer\Exception\InvalidCustomerDiscountException;
use Thelia\Domain\Customer\Exception\InvalidPasswordResetTokenException;
use Thelia\Domain\Customer\Service\CustomerAdminLogEraser;
use Thelia\Domain\Customer\Service\CustomerAnonymizer;
use Thelia\Domain\Customer\Service\CustomerCodeManager;
use Thelia\Domain\Customer\Service\CustomerGroupAssignment;
use Thelia\Domain\Customer\Service\CustomerGuestConversionService;
use Thelia\Domain\Customer\Service\CustomerPersonalDataProviderInterface;
use Thelia\Domain\Customer\Service\CustomerTitleService;
use Thelia\Domain\Customer\Service\PasswordResetService;
use Thelia\Domain\Localization\Service\LangService;
use Thelia\Domain\Payment\CustomerPaymentMethodService;
use Thelia\Domain\Quote\Enum\QuoteRevisionAuthor;
use Thelia\Domain\Quote\Enum\QuoteRevisionState;
use Thelia\Mailer\MailerFactory;
use Thelia\Model\CompanyCustomerQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Customer as CustomerModel;
use Thelia\Model\CustomerQuery;
use Thelia\Model\Event\CustomerEvent;
use Thelia\Model\LangQuery;
use Thelia\Model\Map\CustomerTableMap;
use Thelia\Model\QuoteQuery;

/**
 * customer class where all actions are managed.
 *
 * Class Customer
 *
 * @author Manuel Raynaud <manu@raynaud.io>
 */
class Customer extends BaseAction implements EventSubscriberInterface
{
    public function __construct(
        protected SecurityContext $securityContext,
        protected MailerFactory $mailer,
        protected RequestStack $requestStack,
        protected EventDispatcherInterface $dispatcher,
        protected CustomerTitleService $customerTitleService,
        protected LangService $langService,
        protected CartRetriever $cartRetriever,
        protected CartContext $cartContext,
        protected PasswordResetService $passwordResetService,
        protected CustomerCodeManager $customerCodeManager,
        protected CustomerGuestConversionService $customerGuestConversionService,
        protected CustomerPaymentMethodService $customerPaymentMethodService,
        protected CustomerGroupAssignment $customerGroupAssignment,
        protected CompanyFacade $companyFacade,
        /** @var iterable<CustomerPersonalDataProviderInterface> */
        #[AutowireIterator('thelia.customer.personal_data_provider')]
        protected iterable $personalDataProviders = [],
        protected ?CustomerAnonymizer $customerAnonymizer = null,
    ) {
    }

    /**
     * @throws PropelException
     */
    public function create(CustomerCreateOrUpdateEvent $event): void
    {
        $customer = new CustomerModel();

        $this->createOrUpdateCustomer($customer, $event);

        // The password stays out of the mail: a mailbox is no place to keep it, and
        // the customer chooses a new one through the lost password link if needed.
        if ($event->getNotifyCustomerOfAccountCreation()) {
            $this->mailer->sendEmailToCustomer('customer_account_created', $customer);
        }

        $this->dispatcher->dispatch(
            new CustomerEvent($customer),
            TheliaEvents::SEND_ACCOUNT_CONFIRMATION_EMAIL
        );
    }

    /**
     * Register an account from the shop's own signup form.
     *
     * An address that already carries a passwordless record — someone who ordered
     * without an account — completes that record rather than opening a second one beside
     * it: the orders, the addresses and the history hang off it, and the promise made to
     * a buyer who orders without an account is that signing up later brings them back to
     * what they bought.
     *
     * @throws PropelException
     */
    public function createMinimal(CustomerCreateOrUpdateMinimalEvent $event): void
    {
        $this->assertDiscountIsAPercentage($event->getDiscount());

        $guestRecord = $this->guestRecordOn((string) $event->getEmail());

        // A record completed here keeps its group, whatever group the event names: nothing proves yet
        // that the person who signs up owns the address, and the orders of the record hang off it.
        if ($guestRecord instanceof CustomerModel) {
            $this->completeGuestRecord($guestRecord, $event);
            $event->setCustomer($guestRecord);

            return;
        }

        $customer = new CustomerModel();

        $customer->createOrUpdateWithoutAddress(
            titleId: $event->getTitle(),
            firstname: $event->getFirstname(),
            lastname: $event->getLastname(),
            email: $event->getEmail(),
            plainPassword: $event->getPassword(),
            forceEmailUpdate: $event->isForceEmailUpdate(),
            langId: $event->getLangId(),
            reseller: $event->isReseller(),
            sponsor: $event->getSponsor(),
            discount: $event->getDiscount(),
            ref: $event->getRef(),
            enabled: $event->isEnabled(),
            customerGroupId: $event->getCustomerGroupId(),
        );

        $this->dispatcher->dispatch(
            new CustomerEvent($customer),
            TheliaEvents::SEND_ACCOUNT_CONFIRMATION_EMAIL,
        );

        $event->setCustomer($customer);
    }

    /**
     * The passwordless record an address already carries, if there is one to complete.
     *
     * An anonymized record is not one: its identifying data is gone, so there is nothing
     * left to hand back and nothing that says the person signing up is the one it was
     * emptied for.
     *
     * @throws PropelException
     */
    private function guestRecordOn(string $email): ?CustomerModel
    {
        if ('' === trim($email)) {
            return null;
        }

        return CustomerQuery::create()
            ->filterByEmail($email)
            ->filterByIsGuest(1)
            ->filterByAnonymizedAt(null, Criteria::ISNULL)
            ->orderById(Criteria::DESC)
            ->findOne();
    }

    /**
     * Put the password the signup form asked for on the record the orders hang off.
     *
     * The same path as completing the account from an order tracking link: the record
     * keeps `is_guest` until the activation code is answered, so what is written here
     * opens nothing on its own. Ordering without an account is open to everyone, so an
     * address in that record proves nothing about who typed it, and reading the mailbox
     * is what tells the two apart.
     *
     * @throws PropelException
     */
    private function completeGuestRecord(
        CustomerModel $guestRecord,
        CustomerCreateOrUpdateMinimalEvent $event,
    ): void {
        $guestRecord
            ->setTitleId($event->getTitle())
            ->setFirstname($event->getFirstname())
            ->setLastname($event->getLastname());

        if (null !== $event->getLangId()) {
            $guestRecord->setLangId($event->getLangId());
        }

        $guestRecord->save();

        $this->customerGuestConversionService->convert($guestRecord, (string) $event->getPassword());
    }

    /**
     * Open the passwordless account that carries an order placed without one.
     *
     * Nothing is mailed: the visitor asked for no account, so an activation code or a
     * welcome message would announce one they never wanted. What they hear about is
     * their order, through the order confirmation the checkout already sends.
     *
     * @throws PropelException
     */
    public function createGuest(CustomerGuestCreateEvent $event): void
    {
        $titleId = $event->getTitle() ?? $this->customerTitleService->getDefaultCustomerTitle()?->getId();

        if (null === $titleId) {
            throw new CustomerException('No customer title was given, and the shop has no default one to fall back on.');
        }

        $customer = new CustomerModel();
        $customer
            ->setIsGuest(1)
            ->setTitleId($titleId)
            ->setFirstname((string) $event->getFirstname())
            ->setLastname((string) $event->getLastname())
            ->setEmail($event->getEmail())
            ->setEnable(0);

        if (null !== $event->getLangId()) {
            $customer->setLangId($event->getLangId());
        }

        $customer->save();

        $event->setCustomer($customer);
    }

    /**
     * Send the customer what is needed to activate the account.
     *
     * This mails the activation code, which is the only mechanism the shipped
     * front office knows: the `customer_confirmation` mail this used to send
     * carries the Thelia 2 activation link, whose `/customer/confirm/{token}`
     * route belongs to the Front module and disappears with it.
     *
     * A shop that does not confirm addresses sends nothing from here, as it always has.
     * The guest conversion does not go through this listener: it calls the code manager
     * itself, so its activation code is mailed on every shop whatever the setting says.
     *
     * @throws PropelException
     */
    public function customerConfirmationEmail(CustomerEvent $event): void
    {
        $customer = $event->getModel();

        if (!ConfigQuery::isCustomerEmailConfirmationEnable() || null === $customer->getConfirmationToken()) {
            return;
        }

        // A fresh code on every send: the account was just created, or its owner
        // asked for the code again, and the mail must carry the code the database
        // will accept, not the one of an earlier attempt.
        $this->customerCodeManager->createCodeAndSendIt($customer);
    }

    /**
     * @throws PropelException
     */
    public function modify(CustomerCreateOrUpdateEvent $event): void
    {
        $plainPassword = $event->getPassword();

        $customer = $event->getCustomer();

        $emailChanged = $customer->getEmail() !== $event->getEmail();

        $this->createOrUpdateCustomer($customer, $event);

        if ($event->getNotifyCustomerOfAccountModification()
            && ((null !== $plainPassword && '' !== $plainPassword && '0' !== $plainPassword) || $emailChanged)) {
            $this->mailer->sendEmailToCustomer('customer_account_changed', $customer);
        }
    }

    /**
     * @throws PropelException
     */
    public function updateProfile(CustomerCreateOrUpdateEvent $event): void
    {
        $this->assertDiscountIsAPercentage($event->getDiscount());

        $customer = $event->getCustomer();

        if (null !== $event->getTitle()) {
            $customer->setTitleId((int) $event->getTitle());
        }

        if (null !== $event->getFirstname()) {
            $customer->setFirstname($event->getFirstname());
        }

        if (null !== $event->getLastname()) {
            $customer->setLastname($event->getLastname());
        }

        if (null !== $event->getEmail()) {
            $customer->updateEmail($event->getEmail(), $event->getEmailUpdateAllowed());
        }

        if (null !== $event->getPassword()) {
            $customer->setPassword($event->getPassword());
        }

        if (null !== $event->getReseller()) {
            $customer->setReseller((int) $event->getReseller());
        }

        if (null !== $event->getSponsor()) {
            $customer->setSponsor($event->getSponsor());
        }

        if (null !== $event->getDiscount()) {
            $customer->setDiscount((string) $event->getDiscount());
        }

        if (null !== $event->getLangId()) {
            $customer->setLangId((int) $event->getLangId());
        }

        $customer->save();

        $event->setCustomer($customer);
    }

    /**
     * The stored payment methods go in the deletion's transaction, and their providers
     * are told once it is committed, as the anonymization does: the foreign key cascade
     * would drop the rows without a word to the provider nor to the listeners of
     * CUSTOMER_PAYMENT_METHOD_DELETE.
     *
     * @throws \Throwable
     */
    public function delete(CustomerEvent $event): void
    {
        $customer = $event->getModel();

        if (!$customer instanceof CustomerModel) {
            return;
        }

        if (true === $customer->hasOrder()) {
            throw new CustomerException(Translator::getInstance()->trans('Impossible to delete a customer who already have orders'));
        }

        // The foreign key takes the quotes along with the account, the one a colleague ordered included.
        if ($this->hasAQuoteToKeep($customer)) {
            throw new CustomerException(Translator::getInstance()->trans('Impossible to delete a customer who was sent a quote. Anonymize the account instead: its quotes are kept without its personal data.'));
        }

        $connection = Propel::getWriteConnection(CustomerTableMap::DATABASE_NAME);
        $adminLogEraser = CustomerAdminLogEraser::for($customer, $connection);
        $connection->beginTransaction();

        try {
            // A buyer leaves their company before the account goes: the foreign key cascade
            // would otherwise drop the shared addresses they created, the billing one included.
            if (CompanyCustomerQuery::create()->filterByCustomerId($customer->getId())->exists($connection)) {
                $this->companyFacade->release($customer);
            }

            $tellProvidersToForget = $this->customerPaymentMethodService->forgetAllOf($customer, $connection);

            // What the account leaves in rows that outlive it — the copies of its addresses on an
            // order approval request, a module's own tables — is erased as an anonymization erases
            // it: the foreign keys only empty the column that named the account.
            foreach ($this->personalDataProviders as $provider) {
                $provider->anonymizePersonalData($customer);
            }

            // The foreign key drops the carts, not the addresses copied on them at the checkout.
            $this->customerAnonymizer?->deleteCarts($customer, $connection);

            // The administration log has no foreign key: it would name the customer for ever.
            $adminLogEraser->erase($connection);

            $customer->delete($connection);
            $connection->commit();
        } catch (\Throwable $throwable) {
            $connection->rollBack();

            throw $throwable;
        }

        foreach ($tellProvidersToForget as $tellProviderToForget) {
            $tellProviderToForget();
        }
    }

    /**
     * Whether one of the quotes of the customer may no longer be deleted: the shop sent it, or an
     * order came from it.
     */
    private function hasAQuoteToKeep(CustomerModel $customer): bool
    {
        return QuoteQuery::create()
            ->filterByCustomerId($customer->getId())
            ->useQuoteRevisionExistsQuery()
                ->filterByAuthor(QuoteRevisionAuthor::Admin->value)
                ->filterByState(QuoteRevisionState::Sent->value)
            ->endUse()
            ->exists()
            || QuoteQuery::create()
                ->filterByCustomerId($customer->getId())
                ->useOrderExistsQuery()->endUse()
                ->exists();
    }

    /**
     * The discount of a customer is a percentage, refused before anything is written. The front
     * forms do not carry it: it comes from the back office and the admin API, which validates
     * it too.
     *
     * @throws InvalidCustomerDiscountException
     */
    private function assertDiscountIsAPercentage(?float $discount): void
    {
        if (null !== $discount && !($discount >= 0.0 && $discount <= 100.0)) {
            throw InvalidCustomerDiscountException::outsideTheRange($discount);
        }
    }

    /**
     * @throws PropelException
     */
    private function createOrUpdateCustomer(
        ?CustomerModel $customer,
        CustomerCreateOrUpdateEvent $event,
    ): void {
        if (null === $customer) {
            $customer = new CustomerModel();
        }

        $this->assertDiscountIsAPercentage($event->getDiscount());

        // Checked before anything is written: a group the shop does not have is a refusal, not
        // a foreign key error after the profile was saved.
        $customerGroupId = $event->getCustomerGroupId();

        if (null !== $customerGroupId) {
            $this->customerGroupAssignment->assertGroupExists($customerGroupId);
        }

        // A customer already stored is moved through the assignment, once its profile is
        // written, so that the move is announced; a new one is created in its group.
        $isNew = $customer->isNew();

        $customer->createOrUpdate(
            $event->getTitle() ?? $this->customerTitleService->getDefaultCustomerTitle()?->getId(),
            $event->getFirstname(),
            $event->getLastname(),
            $event->getAddress1(),
            $event->getAddress2(),
            $event->getAddress3(),
            $event->getPhone(),
            $event->getCellphone(),
            $event->getZipcode(),
            $event->getCity(),
            (int) $event->getCountry(),
            $event->getEmail(),
            $event->getPassword(),
            $event->getLangId(),
            $event->getReseller(),
            $event->getSponsor(),
            $event->getDiscount(),
            $event->getCompany(),
            $event->getRef(),
            $event->getEmailUpdateAllowed(),
            $event->getState(),
            siret: $event->getSiret(),
            vatNumber: $event->getVatNumber(),
            customerGroupId: $isNew ? $customerGroupId : null,
        );

        if (!$isNew && null !== $customerGroupId) {
            $this->customerGroupAssignment->assign($customer, $customerGroupId);
        }

        $event->setCustomer($customer);
    }

    public function login(CustomerLoginEvent $event): void
    {
        $customer = $event->getCustomer();
        if (method_exists($customer, 'clearDispatcher')) {
            $customer->clearDispatcher();
        }

        $this->securityContext->setCustomerUser($event->getCustomer());

        // Set the preferred customer language
        if ($this->requestStack instanceof RequestStack
            && $customer->getLangId() !== null
            && (null !== $lang = LangQuery::create()->findPk($customer->getLangId()))
        ) {
            $this->langService->setLang($lang);
        }
        // A cart written here for the first time gets the token of its cookie, as it would on
        // its first line: saved without one, nothing finds it again once the customer signs out.
        $cart = $this->cartRetriever->fromSessionOrCreateNew();
        $cart->setCustomerId($customer->getId());
        $cart->save();
        $this->cartContext->addCartSession($cart);
    }

    /**
     * Perform user logout. The user is redirected to the provided view, if any.
     */
    public function logout(/* @noinspection PhpUnusedParameterInspection */ ActionEvent $event): void
    {
        // The remember-me cookie is checked against the token stored on the account: the
        // account forgets it here, so a copy of the cookie kept elsewhere stops working.
        $customer = $this->securityContext->getCustomerUser();

        if ($customer instanceof CustomerModel) {
            $customer->setRememberMeToken(null)->save();
        }

        $this->securityContext->clearCustomerUser();
    }

    /**
     * Mail the owner of the given address a link to choose a new password.
     *
     * The address comes from whoever asked, so this must not act on the account behind
     * it, and must answer the same way whether or not it names one.
     *
     * @throws PropelException
     */
    public function lostPassword(LostPasswordEvent $event): void
    {
        $this->passwordResetService->requestResetLink((string) $event->getEmail());
    }

    /**
     * Give the account named by a password reset link the password its owner chose.
     *
     * @throws InvalidPasswordResetTokenException when the link can no longer be used
     * @throws PropelException
     */
    public function resetPassword(CustomerResetPasswordEvent $event): void
    {
        $event->setCustomer(
            $this->passwordResetService->resetPassword($event->getToken(), $event->getPassword()),
        );
    }

    public static function getSubscribedEvents(): array
    {
        return [
            TheliaEvents::CUSTOMER_CREATEACCOUNT => ['create', 128],
            TheliaEvents::CREATE_CUSTOMER_MINIMAL => ['createMinimal', 128],
            TheliaEvents::CUSTOMER_GUEST_CREATE => ['createGuest', 128],
            TheliaEvents::CUSTOMER_UPDATEACCOUNT => ['modify', 128],
            TheliaEvents::CUSTOMER_UPDATEPROFILE => ['updateProfile', 128],
            TheliaEvents::CUSTOMER_LOGOUT => ['logout', 128],
            TheliaEvents::CUSTOMER_LOGIN => ['login', 128],
            TheliaEvents::CUSTOMER_DELETEACCOUNT => ['delete', 128],
            TheliaEvents::LOST_PASSWORD => ['lostPassword', 128],
            TheliaEvents::CUSTOMER_RESET_PASSWORD => ['resetPassword', 128],
            TheliaEvents::SEND_ACCOUNT_CONFIRMATION_EMAIL => ['customerConfirmationEmail', 128],
        ];
    }
}
