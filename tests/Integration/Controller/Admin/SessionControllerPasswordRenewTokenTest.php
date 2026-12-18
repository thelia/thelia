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

namespace Thelia\Tests\Integration\Controller\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Form;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Controller\Admin\SessionController;
use Thelia\Core\Event\Administrator\AdministratorUpdatePasswordEvent;
use Thelia\Core\Security\Token\TokenFingerprint;
use Thelia\Form\BaseForm;
use Thelia\Model\Admin;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;
use Thelia\Tools\TokenProvider;

/**
 * The page of the core that sets a new administrator password opens only for the token
 * mailed to that administrator: a token of another form opens nothing and changes nothing.
 *
 * The default-twig back office serves these routes in its own controller, so the actions
 * are called directly, rendering, form and session replaced by recorders.
 */
final class SessionControllerPasswordRenewTokenTest extends IntegrationTestCase
{
    private const NEW_PASSWORD = 'a-new-password-long-enough';

    private FixtureFactory $factory;

    private Session $session;

    /** @var list<object> */
    private array $dispatched = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->factory = new FixtureFactory($this->getPropelConnection());
        $this->session = new Session(new MockArraySessionStorage());
        $this->dispatched = [];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedTokens(): iterable
    {
        yield 'empty' => [''];
        yield 'one space' => [' '];
        yield 'three spaces' => ['   '];
        yield 'uppercase' => [strtoupper(md5('token'))];
        yield 'too short' => [substr(md5('token'), 0, 31)];
    }

    #[DataProvider('refusedTokens')]
    public function testARefusedTokenOpensNoPasswordForm(string $token): void
    {
        $this->administratorWithToken('');
        $this->administratorWithToken(strtolower($token));

        $response = $this->controller()->displayCreateFormAction($token);

        self::assertSame('lost-password', $response->getContent());
        self::assertNull($this->session->get(SessionController::ADMIN_TOKEN_SESSION_VAR_NAME));
    }

    #[DataProvider('refusedTokens')]
    public function testARefusedTokenChangesNoPassword(string $token): void
    {
        $this->administratorWithToken('');
        $this->administratorWithToken(strtolower($token));
        $this->session->set(SessionController::ADMIN_TOKEN_SESSION_VAR_NAME, $token);

        $response = $this->controller()->passwordCreatedAction($this->dispatcher());

        self::assertSame('create-password', $response?->getContent());
        self::assertSame([], $this->dispatched);
    }

    public function testATokenThatDiffersFromTheStoredOneByCaseOpensNothing(): void
    {
        $token = TokenProvider::generateToken();
        $this->administratorWithToken(strtoupper($token));

        $response = $this->controller()->displayCreateFormAction($token);

        self::assertSame('lost-password', $response->getContent());
        self::assertNull($this->session->get(SessionController::ADMIN_TOKEN_SESSION_VAR_NAME));

        $this->session->set(SessionController::ADMIN_TOKEN_SESSION_VAR_NAME, $token);
        $this->controller()->passwordCreatedAction($this->dispatcher());

        self::assertSame([], $this->dispatched);
    }

    public function testTheMailedTokenOpensThePasswordForm(): void
    {
        $token = TokenProvider::generateToken();
        $this->administratorWithToken($token);

        $response = $this->controller()->displayCreateFormAction($token);

        self::assertSame('create-password', $response->getContent());
        self::assertSame($token, $this->session->get(SessionController::ADMIN_TOKEN_SESSION_VAR_NAME));
    }

    public function testTheMailedTokenSetsThePasswordOfItsAdministrator(): void
    {
        $token = TokenProvider::generateToken();
        $admin = $this->administratorWithToken($token);
        $this->session->set(SessionController::ADMIN_TOKEN_SESSION_VAR_NAME, $token);

        $response = $this->controller()->passwordCreatedAction($this->dispatcher());

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertCount(1, $this->dispatched);
        $event = $this->dispatched[0];
        self::assertInstanceOf(AdministratorUpdatePasswordEvent::class, $event);
        self::assertSame($admin->getId(), $event->getAdmin()->getId());
        self::assertSame(self::NEW_PASSWORD, $event->getPassword());
    }

    /**
     * An administrator the token was mailed to: the column holds its fingerprint, as
     * Administrator::createPassword() writes it. An empty token leaves the column empty.
     */
    private function administratorWithToken(string $token): Admin
    {
        $admin = $this->factory->admin();
        $admin->setPasswordRenewToken('' === $token ? '' : TokenFingerprint::of($token))->save($this->getPropelConnection());

        return $admin;
    }

    private function dispatcher(): EventDispatcherInterface
    {
        return new class($this->dispatched) implements EventDispatcherInterface {
            /** @param list<object> $dispatched */
            public function __construct(private array &$dispatched)
            {
            }

            public function dispatch(object $event, ?string $eventName = null): object
            {
                $this->dispatched[] = $event;

                return $event;
            }
        };
    }

    private function controller(): SessionController
    {
        $form = $this->createStub(Form::class);
        $form->method('getData')->willReturn(['password' => self::NEW_PASSWORD]);
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        return new class($this->session, $this->createStub(BaseForm::class), $form, $translator) extends SessionController {
            // The dependencies of the parent serve the login, not the password pages.
            public function __construct(
                private readonly Session $testSession,
                private readonly BaseForm $baseForm,
                private readonly Form $validForm,
                private readonly TranslatorInterface $testTranslator,
            ) {
            }

            protected function checkPasswordRecoveryEnabled(): ?Response
            {
                return null;
            }

            protected function checkAdminLoggedIn(): ?RedirectResponse
            {
                return null;
            }

            protected function render(string $templateName, array $args = [], int $status = 200): Response
            {
                return new Response($templateName, $status);
            }

            protected function getSession(): SessionInterface
            {
                return $this->testSession;
            }

            protected function getRequest(): Request
            {
                return new Request();
            }

            public function getTranslator(): TranslatorInterface
            {
                return $this->testTranslator;
            }

            public function createForm($name, string $type = FormType::class, array $data = [], array $options = []): BaseForm
            {
                return $this->baseForm;
            }

            protected function validateForm(BaseForm $aBaseForm, ?string $expectedMethod = null): Form
            {
                return $this->validForm;
            }

            protected function setupFormErrorContext(string $action, string $error_message, ?BaseForm $form = null, ?\Exception $exception = null): void
            {
            }

            protected function generateSuccessRedirect(?BaseForm $form = null): ?RedirectResponse
            {
                return new RedirectResponse('/admin/password-create-success');
            }
        };
    }
}
