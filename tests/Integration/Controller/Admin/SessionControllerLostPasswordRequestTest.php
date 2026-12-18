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

use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Form;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Controller\Admin\SessionController;
use Thelia\Core\Event\Administrator\AdministratorEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\HttpFoundation\Request as TheliaRequest;
use Thelia\Domain\Admin\TwoFactor\AdminTwoFactorManager;
use Thelia\Domain\Admin\TwoFactor\TwoFactorChallenge;
use Thelia\Domain\Localization\Service\LangService;
use Thelia\Form\BaseForm;
use Thelia\Model\Admin;
use Thelia\Model\AdminLogQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;

/**
 * The lost password form of the core answers a visitor the same way whatever they typed:
 * the answer must not tell which logins and addresses belong to an administrator. Only
 * an administrator who has an e-mail address, and was not mailed too many links already,
 * is sent one; every other case is written to the administration log.
 *
 * The default-twig back office serves the form in its own controller, so the action is
 * called directly, rendering and form replaced by recorders.
 */
final class SessionControllerLostPasswordRequestTest extends IntegrationTestCase
{
    private const PER_ADMINISTRATOR = 5;

    private FixtureFactory $factory;

    /** @var list<array{object, ?string}> */
    private array $dispatched = [];

    /** @var list<string> */
    private array $formErrors = [];

    /** @var list<Admin> */
    private array $limited = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->factory = new FixtureFactory($this->getPropelConnection());
        $this->dispatched = [];
        $this->formErrors = [];
        $this->limited = [];
    }

    protected function tearDown(): void
    {
        // The count of an administrator lives in the cache, outside the test transaction.
        foreach ($this->limited as $admin) {
            $this->limiter()->create((string) $admin->getId())->reset();
        }

        parent::tearDown();
    }

    public function testAnAdministratorWithAnEmailAddressIsSentALink(): void
    {
        $admin = $this->administrator();

        $response = $this->ask((string) $admin->getLogin());

        $this->assertTheSameAnswer($response);
        self::assertCount(1, $this->dispatched);
        [$event, $name] = $this->dispatched[0];
        self::assertSame(TheliaEvents::ADMINISTRATOR_CREATEPASSWORD, $name);
        self::assertInstanceOf(AdministratorEvent::class, $event);
        self::assertSame($admin->getId(), $event->getAdministrator()?->getId());
    }

    public function testTheEmailAddressOfAnAdministratorAlsoNamesThem(): void
    {
        $admin = $this->administrator();

        $this->assertTheSameAnswer($this->ask((string) $admin->getEmail()));
        self::assertCount(1, $this->dispatched);
    }

    public function testAnUnknownLoginIsAnsweredLikeAKnownOne(): void
    {
        $before = $this->logged('Lost password request for an unknown username or email');
        $response = $this->ask('nobody-by-that-name-'.bin2hex(random_bytes(4)));

        $this->assertTheSameAnswer($response);
        self::assertSame([], $this->dispatched, 'Nobody is mailed.');
        self::assertSame($before + 1, $this->logged('Lost password request for an unknown username or email'));
    }

    public function testAnUnknownEmailAddressIsAnsweredLikeAKnownOne(): void
    {
        $before = $this->logged('Lost password request for an unknown username or email');
        $response = $this->ask('nobody-'.bin2hex(random_bytes(4)).'@example.com');

        $this->assertTheSameAnswer($response);
        self::assertSame([], $this->dispatched, 'Nobody is mailed.');
        self::assertSame($before + 1, $this->logged('Lost password request for an unknown username or email'));
    }

    public function testAnAdministratorWithoutAnEmailAddressIsAnsweredLikeAnyOther(): void
    {
        $admin = $this->administrator(['email' => '']);

        $before = $this->logged('Lost password request for an administrator without an email');
        $response = $this->ask((string) $admin->getLogin());

        $this->assertTheSameAnswer($response);
        self::assertSame([], $this->dispatched, 'There is no address to mail.');
        self::assertSame($before + 1, $this->logged('Lost password request for an administrator without an email'));
    }

    public function testAnAdministratorMailedTooManyLinksIsAnsweredLikeAnyOther(): void
    {
        $admin = $this->administrator();
        $this->limited[] = $admin;

        for ($asked = 0; $asked < self::PER_ADMINISTRATOR; ++$asked) {
            $this->assertTheSameAnswer($this->ask((string) $admin->getLogin()));
        }
        self::assertCount(self::PER_ADMINISTRATOR, $this->dispatched);

        $before = $this->logged('Too many lost password requests for this administrator');
        $response = $this->ask((string) $admin->getLogin());

        $this->assertTheSameAnswer($response);
        self::assertCount(self::PER_ADMINISTRATOR, $this->dispatched, 'No link beyond the limit.');
        self::assertSame($before + 1, $this->logged('Too many lost password requests for this administrator'));
    }

    private function assertTheSameAnswer(?Response $response): void
    {
        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/admin/password-create-request-success', $response->getTargetUrl());
        self::assertSame([], $this->formErrors, 'The form must not tell anything.');
    }

    private function logged(string $message): int
    {
        return AdminLogQuery::create()->filterByAction('ADMIN_LOST_PASSWORD')->filterByMessage($message)->count();
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function administrator(array $overrides = []): Admin
    {
        $admin = $this->factory->admin($overrides);
        $this->limited[] = $admin;
        $this->limiter()->create((string) $admin->getId())->reset();

        return $admin;
    }

    private function limiter(): RateLimiterFactoryInterface
    {
        $limiter = $this->getService('limiter.admin_lost_password');
        self::assertInstanceOf(RateLimiterFactoryInterface::class, $limiter);

        return $limiter;
    }

    private function ask(string $usernameOrEmail): ?Response
    {
        $form = $this->createStub(Form::class);
        $form->method('getData')->willReturn(['username_or_email' => $usernameOrEmail]);
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        $controller = new class($this->getService(LangService::class), $this->getService(AdminTwoFactorManager::class), $this->getService(TwoFactorChallenge::class), $this->limiter(), $this->createStub(BaseForm::class), $form, $translator, $this->formErrors) extends SessionController {
            /** @param list<string> $formErrors */
            public function __construct(
                LangService $langService,
                AdminTwoFactorManager $twoFactorManager,
                TwoFactorChallenge $twoFactorChallenge,
                RateLimiterFactoryInterface $lostPasswordLimiter,
                private readonly BaseForm $baseForm,
                private readonly Form $validForm,
                private readonly TranslatorInterface $testTranslator,
                private array &$formErrors,
            ) {
                parent::__construct($langService, $twoFactorManager, $twoFactorChallenge, $lostPasswordLimiter);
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

            protected function getRequest(): Request
            {
                return new TheliaRequest();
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
                $this->formErrors[] = $error_message;
            }

            protected function generateSuccessRedirect(?BaseForm $form = null): ?RedirectResponse
            {
                return new RedirectResponse('/admin/password-create-request-success');
            }
        };

        return $controller->passwordCreateRequestAction($this->dispatcher());
    }

    private function dispatcher(): EventDispatcherInterface
    {
        return new class($this->dispatched) implements EventDispatcherInterface {
            /** @param list<array{object, ?string}> $dispatched */
            public function __construct(private array &$dispatched)
            {
            }

            public function dispatch(object $event, ?string $eventName = null): object
            {
                $this->dispatched[] = [$event, $eventName];

                return $event;
            }
        };
    }
}
