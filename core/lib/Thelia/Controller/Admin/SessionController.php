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

namespace Thelia\Controller\Admin;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Event\Administrator\AdministratorEvent;
use Thelia\Core\Event\Administrator\AdministratorUpdatePasswordEvent;
use Thelia\Core\Event\DefaultActionEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\Security\Authentication\AdminUsernamePasswordFormAuthenticator;
use Thelia\Core\Security\Encryption\EncryptionKeyException;
use Thelia\Core\Security\Encryption\StoredSecret;
use Thelia\Core\Security\Exception\AuthenticationException;
use Thelia\Core\Security\Token\TokenFingerprint;
use Thelia\Core\Security\User\UserInterface;
use Thelia\Domain\Admin\TwoFactor\AdminTwoFactorManager;
use Thelia\Domain\Admin\TwoFactor\TwoFactorChallenge;
use Thelia\Domain\Admin\TwoFactor\TwoFactorVerification;
use Thelia\Domain\Localization\Service\LangService;
use Thelia\Form\AdminLogin;
use Thelia\Form\Definition\AdminForm;
use Thelia\Form\Exception\FormValidationException;
use Thelia\Log\Tlog;
use Thelia\Model\Admin;
use Thelia\Model\AdminLog;
use Thelia\Model\AdminQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Lang;
use Thelia\Model\LangQuery;
use Thelia\Tools\RememberMeTrait;
use Thelia\Tools\URL;

class SessionController extends BaseAdminController
{
    use RememberMeTrait;

    public const ADMIN_TOKEN_SESSION_VAR_NAME = 'thelia_admin_password_renew_token';
    public const TWO_FACTOR_PENDING_SECRET_SESSION_KEY = 'thelia.admin_two_factor_pending_secret';

    public function __construct(
        private readonly LangService $langService,
        private readonly AdminTwoFactorManager $twoFactorManager,
        private readonly TwoFactorChallenge $twoFactorChallenge,
        #[Autowire(service: 'limiter.admin_lost_password')]
        private readonly ?RateLimiterFactoryInterface $lostPasswordLimiter = null,
    ) {
    }

    protected function checkAdminLoggedIn(): ?RedirectResponse
    {
        // Check if user is already authenticate
        if ($this->getSecurityContext()->hasAdminUser()) {
            // Redirect to the homepage
            return new RedirectResponse(URL::getInstance()->absoluteUrl('/admin'));
        }

        return null;
    }

    protected function checkPasswordRecoveryEnabled(): ?Response
    {
        // Check if user is already authenticate
        if (!ConfigQuery::read('enable_lost_admin_password_recovery', false)) {
            AdminLog::append(
                'admin',
                'ADMIN_CREATE_PASSWORD',
                'Lost password recovery function invoked',
                $this->getRequest(),
            );

            // Redirect to the error page
            return $this->errorPage($this->getTranslator()->trans('The lost admin password recovery feature is disabled.'), 403);
        }

        return null;
    }

    public function showLoginAction(): RedirectResponse|Response
    {
        if (($response = $this->checkAdminLoggedIn()) instanceof RedirectResponse) {
            return $response;
        }

        if ($this->twoFactorChallenge->pendingAdmin($this->getSession()) instanceof Admin) {
            return $this->redirectToSessionRoute('admin.two-factor.verify');
        }

        return $this->renderLoginPage();
    }

    public function showLostPasswordAction(): Response|RedirectResponse
    {
        if ((($response = $this->checkPasswordRecoveryEnabled()) instanceof Response) || (($response = $this->checkAdminLoggedIn()) instanceof RedirectResponse)) {
            return $response;
        }

        return $this->render('lost-password');
    }

    public function passwordCreateRequestAction(EventDispatcherInterface $eventDispatcher): Response|RedirectResponse|null
    {
        if ((($response = $this->checkPasswordRecoveryEnabled()) instanceof Response) || (($response = $this->checkAdminLoggedIn()) instanceof RedirectResponse)) {
            return $response;
        }

        $adminLostPasswordForm = $this->createForm(AdminForm::ADMIN_LOST_PASSWORD);

        try {
            $form = $this->validateForm($adminLostPasswordForm, 'post');

            $data = $form->getData();

            $this->requestPasswordCreationLink(trim((string) $data['username_or_email']), $eventDispatcher);

            // Redirect to the success URL
            return $this->generateSuccessRedirect($adminLostPasswordForm);
        } catch (FormValidationException $ex) {
            // Validation problem
            $message = $this->createStandardFormValidationErrorMessage($ex);
        } catch (\Exception $ex) {
            // Log failure
            AdminLog::append('admin', 'ADMIN_LOST_PASSWORD', $ex->getMessage(), $this->getRequest());

            $message = $ex->getMessage();
        }

        $this->setupFormErrorContext('Admin password create request', $message, $adminLostPasswordForm, $ex);

        return $this->render('lost-password');
    }

    public function passwordCreateRequestSuccessAction(): Response|RedirectResponse
    {
        if ((($response = $this->checkPasswordRecoveryEnabled()) instanceof Response) || (($response = $this->checkAdminLoggedIn()) instanceof RedirectResponse)) {
            return $response;
        }

        return $this->render('lost-password', ['create_request_success' => true]);
    }

    /**
     * Mails a link that sets a new password to the administrator named, if there is one
     * who can receive it.
     *
     * The visitor is answered the same way whatever happens here: an unknown name, an
     * administrator without an e-mail address and an administrator already mailed too
     * many links are only told to the administration log.
     */
    private function requestPasswordCreationLink(string $usernameOrEmail, EventDispatcherInterface $eventDispatcher): void
    {
        // Both lookups run whatever the first one finds, so that an e-mail address does
        // not come back faster than a login name.
        $byEmail = AdminQuery::create()->findOneByEmail($usernameOrEmail);
        $byLogin = AdminQuery::create()->findOneByLogin($usernameOrEmail);
        $admin = $byEmail ?? $byLogin;

        if (null === $admin) {
            $this->logLostPasswordRequest('Lost password request for an unknown username or email');

            return;
        }

        if (empty($admin->getEmail())) {
            $this->logLostPasswordRequest('Lost password request for an administrator without an email', $admin);

            return;
        }

        // Naming an administrator is not a proof of being them: the administrator named
        // is mailed a few links an hour, whoever asks.
        if ($this->lostPasswordLimiter instanceof RateLimiterFactoryInterface
            && !$this->lostPasswordLimiter->create((string) $admin->getId())->consume()->isAccepted()) {
            $this->logLostPasswordRequest('Too many lost password requests for this administrator', $admin);

            return;
        }

        try {
            $eventDispatcher->dispatch(new AdministratorEvent($admin), TheliaEvents::ADMINISTRATOR_CREATEPASSWORD);
        } catch (\Exception $exception) {
            // A mail that could not leave must not read differently from an unknown name.
            Tlog::getInstance()->error('The lost password link could not be sent: {error}', ['error' => $exception->getMessage()]);
            $this->logLostPasswordRequest('The lost password link could not be sent', $admin);
        }
    }

    private function logLostPasswordRequest(string $message, ?Admin $admin = null): void
    {
        AdminLog::append(
            'admin',
            'ADMIN_LOST_PASSWORD',
            $message,
            $this->getRequest(),
            null,
            true,
            $admin?->getId(),
        );
    }

    /**
     * The administrator a password renewal token was mailed to, or null.
     *
     * A token is what TokenProvider::getToken() writes, 32 lowercase hexadecimal
     * characters: anything else names nobody, without a query.
     */
    private function findAdministratorByPasswordRenewToken(mixed $token): ?Admin
    {
        if (!\is_string($token) || 1 !== preg_match('/^[0-9a-f]{32}$/D', $token)) {
            return null;
        }

        $admin = AdminQuery::create()->findOneByPasswordRenewToken($token);

        if (null === $admin || !TokenFingerprint::matches($admin->getPasswordRenewToken(), $token)) {
            return null;
        }

        return $admin;
    }

    public function displayCreateFormAction($token): Response|RedirectResponse
    {
        if ((($response = $this->checkPasswordRecoveryEnabled()) instanceof Response) || (($response = $this->checkAdminLoggedIn()) instanceof RedirectResponse)) {
            return $response;
        }

        // Check the token
        if (!$this->findAdministratorByPasswordRenewToken($token) instanceof Admin) {
            return $this->render(
                'lost-password',
                ['token_error' => true],
            );
        }

        $this->getSession()->set(self::ADMIN_TOKEN_SESSION_VAR_NAME, $token);

        return $this->render('create-password');
    }

    public function passwordCreatedAction(EventDispatcherInterface $eventDispatcher): Response|RedirectResponse|null
    {
        if ((($response = $this->checkPasswordRecoveryEnabled()) instanceof Response) || (($response = $this->checkAdminLoggedIn()) instanceof RedirectResponse)) {
            return $response;
        }

        $adminCreatePasswordForm = $this->createForm(AdminForm::ADMIN_CREATE_PASSWORD);

        try {
            $form = $this->validateForm($adminCreatePasswordForm, 'post');

            $data = $form->getData();

            $token = $this->getSession()->get(self::ADMIN_TOKEN_SESSION_VAR_NAME);

            if (null === $admin = $this->findAdministratorByPasswordRenewToken($token)) {
                throw new \Exception($this->getTranslator()->trans('An invalid token was provided, your password cannot be changed'));
            }

            $event = new AdministratorUpdatePasswordEvent($admin);
            $event->setPassword($data['password']);

            $eventDispatcher->dispatch($event, TheliaEvents::ADMINISTRATOR_UPDATEPASSWORD);

            $this->getSession()->set(self::ADMIN_TOKEN_SESSION_VAR_NAME, null);

            return $this->generateSuccessRedirect($adminCreatePasswordForm);
        } catch (FormValidationException $ex) {
            // Validation problem
            $message = $this->createStandardFormValidationErrorMessage($ex);
        } catch (\Exception $ex) {
            // Log authentication failure
            AdminLog::append('admin', 'ADMIN_CREATE_PASSWORD', $ex->getMessage(), $this->getRequest(), null, false);

            $message = $ex->getMessage();
        }

        $this->setupFormErrorContext('Login process', $message, $adminCreatePasswordForm, $ex);

        return $this->render('create-password');
    }

    public function passwordCreatedSuccessAction(): Response|RedirectResponse
    {
        if ((($response = $this->checkPasswordRecoveryEnabled()) instanceof Response) || (($response = $this->checkAdminLoggedIn()) instanceof RedirectResponse)) {
            return $response;
        }

        return $this->render('create-password-success');
    }

    public function checkLogoutAction(EventDispatcherInterface $eventDispatcher): RedirectResponse
    {
        $eventDispatcher->dispatch(new DefaultActionEvent(), TheliaEvents::ADMIN_LOGOUT);

        // The remember-me cookie is checked against the token stored on the account: the
        // browser drops its copy below, the account forgets the token here, so a copy kept
        // elsewhere stops working too.
        $admin = $this->getSecurityContext()->getAdminUser();

        if ($admin instanceof Admin) {
            $admin->setRememberMeToken(null)->save();
        }

        $this->getSecurityContext()->clearAdminUser();
        $this->twoFactorChallenge->clear($this->getSession());
        $this->getSession()->remove(self::TWO_FACTOR_PENDING_SECRET_SESSION_KEY);

        // Clear the remember me cookie, if any
        $this->clearRememberMeCookie($this->getRememberMeCookieName());

        return new RedirectResponse(
            URL::getInstance()->absoluteUrl($this->getRouteFromRouter('router', 'admin.login')),
        );
    }

    public function checkLoginAction(EventDispatcherInterface $eventDispatcher): RedirectResponse|Response|null
    {
        // A login form submitted while a session is already open (browser back
        // button, second tab) carries a stale CSRF token and would always be
        // rejected: go straight to the home page instead.
        if (($response = $this->checkAdminLoggedIn()) instanceof RedirectResponse) {
            return $response;
        }

        $request = $this->getRequest();

        /** @var AdminLogin $adminLoginForm */
        $adminLoginForm = $this->createForm('thelia.admin.login');

        $authenticator = null;

        try {
            $form = $this->validateForm($adminLoginForm, 'post');

            $authenticator = new AdminUsernamePasswordFormAuthenticator($request, $adminLoginForm);

            /** @var Admin $user */
            $user = $authenticator->getAuthentifiedUser();
            $rememberMe = (int) $form->get('remember_me')->getData() > 0;
            $successUrl = $this->retrieveSuccessUrl($adminLoginForm);
            $successUrl = \is_string($successUrl) ? $successUrl : null;

            if ($this->twoFactorManager->isEnabledFor($user)) {
                $this->twoFactorChallenge->start($this->getSession(), $user, $rememberMe, $successUrl);

                AdminLog::append('admin', 'LOGIN', 'Password accepted, second factor required', $request, $user, false);

                return $this->redirectToSessionRoute('admin.two-factor.verify');
            }

            return $this->completeLogin($user, $rememberMe, $successUrl, $eventDispatcher);
        } catch (FormValidationException $ex) {
            // Validation problem
            $message = $this->createStandardFormValidationErrorMessage($ex);
        } catch (AuthenticationException|UserNotFoundException $ex) {
            $username = $authenticator instanceof AdminUsernamePasswordFormAuthenticator ? $authenticator->getUsername() : 'unknown';
            // Log authentication failure. The visitor reads the same message whether the
            // name is unknown or the password is wrong: the cause goes to the log only,
            // written by setupFormErrorContext() below.
            AdminLog::append('admin', 'LOGIN', \sprintf("Authentication failure for username '%s'", $username), $request, null, false);

            $message = $this->getTranslator()->trans('Login failed. Please check your username and password.');
        } catch (\Exception $ex) {
            // Log authentication failure
            AdminLog::append('admin', 'LOGIN', \sprintf('Undefined error: %s', $ex->getMessage()), $request, null, false);

            $message = $this->getTranslator()->trans(
                'Unable to process your request. Please try again (%err).',
                ['%err' => $ex->getMessage()],
            );
        }

        $this->setupFormErrorContext('Login process', $message, $adminLoginForm, $ex);

        // Display the login form again
        return $this->renderLoginPage();
    }

    public function showTwoFactorAction(): RedirectResponse|Response
    {
        if (($response = $this->checkAdminLoggedIn()) instanceof RedirectResponse) {
            return $response;
        }

        if (!$this->twoFactorChallenge->pendingAdmin($this->getSession()) instanceof Admin) {
            return $this->redirectToSessionRoute('admin.login');
        }

        return $this->renderTwoFactorPage();
    }

    public function checkTwoFactorAction(EventDispatcherInterface $eventDispatcher): RedirectResponse|Response
    {
        if (($response = $this->checkAdminLoggedIn()) instanceof RedirectResponse) {
            return $response;
        }

        $session = $this->getSession();
        $admin = $this->twoFactorChallenge->pendingAdmin($session);

        if (!$admin instanceof Admin) {
            return $this->redirectToSessionRoute('admin.login');
        }

        $codeForm = $this->createForm(AdminForm::ADMIN_TWO_FACTOR_CODE);

        try {
            $form = $this->validateForm($codeForm, 'post');
        } catch (FormValidationException $exception) {
            $this->setupFormErrorContext('Second factor verification', $exception->getMessage(), $codeForm, $exception);

            return $this->renderTwoFactorPage();
        }

        $verification = $this->twoFactorManager->verify($admin, (string) $form->get('code')->getData());

        if ($verification->isAccepted()) {
            $rememberMe = $this->twoFactorChallenge->rememberMeRequested($session);
            $successUrl = $this->twoFactorChallenge->successUrl($session);
            $this->twoFactorChallenge->clear($session);

            return $this->completeLogin(
                $admin,
                $rememberMe,
                $successUrl,
                $eventDispatcher,
                TwoFactorVerification::BackupCode === $verification ? 'Authentication successful with a backup code' : 'Authentication successful',
            );
        }

        $startedFromRememberMeCookie = $this->twoFactorChallenge->startedFromRememberMeCookie($session);

        if (!$this->twoFactorChallenge->recordFailedAttempt($session)) {
            if ($startedFromRememberMeCookie) {
                $this->forgetRememberMe($admin);
            }

            return $this->redirectToSessionRoute('admin.login');
        }

        // A shop that lost or changed its key: the code is not wrong, it cannot be checked, and
        // the backup codes, which are not encrypted, still sign in. The refusal still counts as
        // an attempt, so backup codes cannot be guessed without limit.
        if (!$this->twoFactorManager->isSecretReadable($admin)) {
            return $this->renderTwoFactorPage(['two_factor_secret_unreadable' => true]);
        }

        $this->setupFormErrorContext(
            'Second factor verification',
            $this->getTranslator()->trans('Login failed. Please check your username and password.'),
            $codeForm,
        );

        return $this->renderTwoFactorPage();
    }

    public function cancelTwoFactorAction(): RedirectResponse
    {
        $session = $this->getSession();
        $admin = $this->twoFactorChallenge->pendingAdmin($session);

        if ($admin instanceof Admin && $this->twoFactorChallenge->startedFromRememberMeCookie($session)) {
            $this->forgetRememberMe($admin);
        }

        $this->twoFactorChallenge->clear($session);

        return $this->redirectToSessionRoute('admin.login');
    }

    public function showTwoFactorSetupAction(): RedirectResponse|Response
    {
        $admin = $this->getSecurityContext()->getAdminUser();

        if (!$admin instanceof Admin) {
            return $this->redirectToSessionRoute('admin.login');
        }

        if ($this->twoFactorManager->isEnabledFor($admin)) {
            return $this->redirectToSessionRoute('admin');
        }

        return $this->renderTwoFactorSetupPage($admin);
    }

    public function confirmTwoFactorSetupAction(): RedirectResponse|Response
    {
        $admin = $this->getSecurityContext()->getAdminUser();

        if (!$admin instanceof Admin) {
            return $this->redirectToSessionRoute('admin.login');
        }

        if ($this->twoFactorManager->isEnabledFor($admin)) {
            return $this->redirectToSessionRoute('admin');
        }

        $codeForm = $this->createForm(AdminForm::ADMIN_TWO_FACTOR_CODE);
        $secret = $this->pendingSecretOf($admin);

        try {
            $form = $this->validateForm($codeForm, 'post');
            $backupCodes = null === $secret ? null : $this->twoFactorManager->confirmEnrolment($admin, $secret, (string) $form->get('code')->getData());
        } catch (FormValidationException $exception) {
            $this->setupFormErrorContext('Second factor activation', $exception->getMessage(), $codeForm, $exception);

            return $this->renderTwoFactorSetupPage($admin);
        } catch (EncryptionKeyException $exception) {
            // The page says which key is missing.
            Tlog::getInstance()->addError(\sprintf('Second factor activation refused: %s', $exception->getMessage()));

            return $this->renderTwoFactorSetupPage($admin);
        }

        if (null === $backupCodes) {
            $this->setupFormErrorContext(
                'Second factor activation',
                $this->getTranslator()->trans('This code does not match. Check the time of your device and try again.'),
                $codeForm,
            );

            return $this->renderTwoFactorSetupPage($admin);
        }

        $this->getSession()->remove(self::TWO_FACTOR_PENDING_SECRET_SESSION_KEY);
        $this->clearRememberMeCookie($this->getRememberMeCookieName());

        return $this->noStore($this->render('two-factor-backup-codes', ['backup_codes' => $backupCodes]));
    }

    private function completeLogin(
        Admin $user,
        bool $rememberMe,
        ?string $successUrl,
        EventDispatcherInterface $eventDispatcher,
        string $logMessage = 'Authentication successful',
    ): RedirectResponse {
        // Success -> store user in security context
        $this->getSecurityContext()->setAdminUser($user);

        // Log authentication success
        AdminLog::append('admin', 'LOGIN', $logMessage, $this->getRequest(), $user, false);

        $this->applyUserLocale($user);

        if ($rememberMe) {
            // If a remember me field if present and set in the form, create
            // the cookie thant store "remember me" information
            $this->createRememberMeCookie(
                $user,
                $this->getRememberMeCookieName(),
                $this->getRememberMeCookieExpiration(),
            );
        }

        $eventDispatcher->dispatch(new DefaultActionEvent(), TheliaEvents::ADMIN_LOGIN);

        // Check if we have to ask the user to set its address email.
        // This is the case if Thelia has been updated from a pre 2.3.0 version
        if (!str_contains((string) $user->getEmail(), '@')) {
            return $this->generateRedirectFromRoute('admin.set-email-address');
        }

        // Redirect to the success URL, passing the cookie if one exists.
        return null !== $successUrl ? $this->generateRedirect($successUrl) : $this->redirectToSessionRoute('admin');
    }

    private function renderTwoFactorPage(array $parameters = []): Response
    {
        return $this->noStore($this->render('two-factor-verify', $parameters));
    }

    private function renderTwoFactorSetupPage(Admin $admin): Response
    {
        $secret = $this->pendingSecretOf($admin);

        if (null === $secret) {
            $secret = $this->twoFactorManager->newSecret($admin);
            $this->getSession()->set(self::TWO_FACTOR_PENDING_SECRET_SESSION_KEY, ['admin_id' => (int) $admin->getId(), 'secret' => $secret]);
        }

        return $this->noStore($this->render('two-factor-setup', [
            'two_factor_secret' => $secret,
            'two_factor_provisioning_uri' => $this->twoFactorManager->provisioningUriFor($admin, $secret),
            'two_factor_required' => $this->twoFactorManager->isRequired(),
            'two_factor_key_missing' => !StoredSecret::cipher()->hasKey(),
        ]));
    }

    private function pendingSecretOf(Admin $admin): ?string
    {
        $pending = $this->getSession()->get(self::TWO_FACTOR_PENDING_SECRET_SESSION_KEY);

        return \is_array($pending) && ($pending['admin_id'] ?? null) === (int) $admin->getId() && \is_string($pending['secret'] ?? null)
            ? $pending['secret']
            : null;
    }

    private function forgetRememberMe(Admin $admin): void
    {
        $admin->setRememberMeToken(null)->save();
        $this->clearRememberMeCookie($this->getRememberMeCookieName());
    }

    private function redirectToSessionRoute(string $routeId): RedirectResponse
    {
        return new RedirectResponse(URL::getInstance()->absoluteUrl($this->getRouteFromRouter('router', $routeId)));
    }

    private function noStore(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    protected function renderLoginPage(): Response
    {
        $response = $this->render('login');

        // Keep the login form out of the browser back-forward cache: once
        // logged in, navigating back must fetch the page again and be
        // redirected to the home page, not restore a stale form.
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    /**
     * Give the session the interface language of the administrator who just signed in.
     *
     * The admin language and the shop language are two different session keys, and this
     * used to write the shop one: an administrator whose locale is French was served an
     * English back-office — the back-office reads the admin key, which the anonymous
     * login page had already pinned to the default language — while the storefront they
     * browsed in the same browser was switched to French behind their back.
     */
    protected function applyUserLocale(UserInterface $user): void
    {
        // Set the current language according to locale preference
        $locale = $user->getLocale();

        if (null === $lang = LangQuery::create()->filterByActive(true)->findOneByLocale($locale)) {
            $lang = Lang::getDefaultLanguage();
        }

        $this->langService->setAdminLang($lang);
    }

    protected function getRememberMeCookieName()
    {
        return ConfigQuery::read('admin_remember_me_cookie_name', 'armcn');
    }

    protected function getRememberMeCookieExpiration()
    {
        return ConfigQuery::read('admin_remember_me_cookie_expiration', 2592000 /* 1 month */);
    }
}
