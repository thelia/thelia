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

namespace Thelia\Core;

/*
 * Root class of Thelia
 *
 * It extends Symfony\Component\HttpKernel\Kernel for changing some features
 *
 *
 * @author Manuel Raynaud <manu@raynaud.io>
 */

use Composer\Autoload\ClassLoader;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\DataFetcher\PDODataFetcher;
use Propel\Runtime\Propel;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\AI\McpBundle\McpBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\Config\ConfigCache;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerAwareInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\ErrorHandler\Debug;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Form\FormExtensionInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Symfony\Component\VarExporter\VarExporter;
use Symfony\Contracts\EventDispatcher\Event;
use Thelia\Api\Bridge\Propel\Extension\QueryCollectionExtensionInterface;
use Thelia\Api\Bridge\Propel\Extension\QueryItemExtensionInterface;
use Thelia\Api\Bridge\Propel\Filter\FilterInterface;
use Thelia\Api\Resource\ResourceAddonInterface;
use Thelia\Condition\Implementation\ConditionInterface;
use Thelia\Config\DatabaseConfiguration;
use Thelia\Controller\ControllerInterface;
use Thelia\Core\Archiver\ArchiverInterface;
use Thelia\Core\Bundle\TheliaBundle;
use Thelia\Core\Cache\ConfigCacheService;
use Thelia\Core\DependencyInjection\ApiPlatformDefaults;
use Thelia\Core\DependencyInjection\Compiler\RegisterAiToolPass;
use Thelia\Core\DependencyInjection\Compiler\RegisterAiUsagePass;
use Thelia\Core\DependencyInjection\Compiler\RegisterOrderApprovalRulePass;
use Thelia\Core\DependencyInjection\Loader\XmlFileLoader;
use Thelia\Core\DependencyInjection\LoggingDefaults;
use Thelia\Core\DependencyInjection\McpServerConfiguration;
use Thelia\Core\DependencyInjection\TheliaContainer;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\Hook\BaseHookInterface;
use Thelia\Core\HttpFoundation\Request as TheliaRequest;
use Thelia\Core\Propel\PropelInitService;
use Thelia\Core\Propel\Schema\SchemaLocator;
use Thelia\Core\Security\Encryption\SecretCipher;
use Thelia\Core\Security\Encryption\StoredSecret;
use Thelia\Core\Security\Http\Authentication\ThrottledLoginFailureHandler;
use Thelia\Core\Security\RateLimiter\ApiLoginRateLimiter;
use Thelia\Core\Security\UserChecker\CustomerUserChecker;
use Thelia\Core\Security\UserProvider\AdminUserProvider;
use Thelia\Core\Security\UserProvider\CustomerUserProvider;
use Thelia\Core\Serializer\SerializerInterface;
use Thelia\Core\Template\Element\LoopInterface;
use Thelia\Core\Template\Parser\ParserResolver;
use Thelia\Core\Template\TemplateDefinition;
use Thelia\Core\Template\TemplateHelperInterface;
use Thelia\Core\Template\TemplateService;
use Thelia\Core\Translation\Translator;
use Thelia\Domain\Ai\AsAiUsage;
use Thelia\Domain\Ai\Guardrail\AiGuardrailInterface;
use Thelia\Domain\Ai\Guardrail\AiGuardrailRunner;
use Thelia\Domain\Ai\Tool\AiReadToolInterface;
use Thelia\Domain\Ai\Tool\AiWriteToolInterface;
use Thelia\Domain\Ai\Tool\AsAiTool;
use Thelia\Domain\Ai\Tool\Security\AiToolTokenAuthenticator;
use Thelia\Domain\Checkout\Service\Step\CheckoutStepProviderInterface;
use Thelia\Domain\Company\CompanyPermissionProviderInterface;
use Thelia\Domain\Customer\Service\CustomerPersonalDataProviderInterface;
use Thelia\Domain\OrderApproval\Rule\OrderApprovalRuleInterface;
use Thelia\Domain\Promotion\Coupon\Type\CouponInterface;
use Thelia\Domain\Taxation\TaxEngine\TaxTypeInterface;
use Thelia\Form\FormInterface;
use Thelia\Log\Tlog;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Module;
use Thelia\Model\ModuleQuery;
use Thelia\Test\TestToken;

class TheliaKernel extends Kernel
{
    use MicroKernelTrait;

    public const THELIA_VERSION = '3.6.0';

    /** Not imported: the package is optional, and the class is named whether it is installed or not. */
    private const SHOWCASE_BUNDLE = 'OpenStudio\\UxShowcaseBundle\\OpenStudioUxShowcaseBundle';

    private const SHOWCASE_ROUTE_PREFIX = '/_showcase';

    protected SchemaLocator $propelSchemaLocator;
    protected PropelInitService $propelInitService;
    protected ParserResolver $parserResolver;
    protected ConnectionInterface $theliaDatabaseConnection;
    protected bool $propelConnectionAvailable;

    private static ?bool $installed = null;

    public function __construct(string $environment, bool $debug)
    {
        if ('test' === $environment) {
            // bin/console in the test environment (cache:warmup after test-prepare)
            // must compile the container of the same database as the test bootstrap.
            TestToken::useOwnDatabase();
        }

        self::registerModelLoader($environment);

        parent::__construct($environment, $debug);

        if ($debug) {
            Debug::enable();
        }
    }

    /**
     * @throws \Exception
     */
    public function boot(): void
    {
        parent::boot();

        // The models seal and open the stored secrets with the key of the container,
        // which may come from the Symfony secrets vault. Built on first use only.
        $container = $this->getContainer();
        StoredSecret::useCipher(static fn (): SecretCipher => $container->get(SecretCipher::class));

        /** @var EventDispatcherInterface $eventDispatcher */
        $eventDispatcher = $this->getContainer()->get('event_dispatcher');

        if ($this->propelConnectionAvailable) {
            $this->theliaDatabaseConnection->setEventDispatcher($eventDispatcher);
        }

        $this->addModuleTemplateToParsers();

        if (self::isInstalled()) {
            $eventDispatcher->dispatch(new Event(), TheliaEvents::BOOT);
        }
    }

    public function registerBundles(): iterable
    {
        $contents = $this->coreBundles();

        if (file_exists(THELIA_ROOT.'config/bundles.php')) {
            $contents = array_merge($contents, require THELIA_ROOT.'config/bundles.php');
        }

        foreach ($contents as $class => $envs) {
            if ($envs[$this->environment] ?? $envs['all'] ?? false) {
                yield new $class();
            }
        }
    }

    /**
     * The bundles the core registers itself, before the ones config/bundles.php of the project adds.
     *
     * @internal
     *
     * @return array<class-string, array<string, bool>>
     */
    protected function coreBundles(): array
    {
        $contents = [
            TheliaBundle::class => ['all' => true],
            // The MCP server of the core. Registered here and not left to the Flex recipe of the bundle, which
            // writes config/bundles.php of a project only: a bundle missing there would break the `mcp` key of
            // config/packages/mcp.yaml, the same recipe's file, and a shop would lose its endpoint without a word.
            McpBundle::class => ['all' => true],
        ];

        // The component showcase, when the shop installs it (it is a development tool, `require-dev`). Registered
        // here for the same reason as the MCP server: config/bundles.php of a project is written once, by the Flex
        // recipe of the skeleton, and a shop created before the package would never get the line. A project that
        // lists the bundle itself, to restrict it to some environments, has the last word in registerBundles().
        if ($this->isShowcaseInstalled()) {
            $contents[self::SHOWCASE_BUNDLE] = ['all' => true];
        }

        return $contents;
    }

    /**
     * @internal overridden by the tests that simulate a shop without the showcase package
     */
    protected function isShowcaseInstalled(): bool
    {
        return class_exists(self::SHOWCASE_BUNDLE);
    }

    /**
     * @throws \Exception
     */
    public function handle(Request $request, int $type = HttpKernelInterface::MAIN_REQUEST, bool $catch = true): Response
    {
        if (!$request instanceof TheliaRequest) {
            $request = TheliaRequest::createFromBase($request);
        }

        if (!$this->booted) {
            $container = $this->container ?? $this->preBoot();

            if ($container->has('http_cache')) {
                return $container->get('http_cache')?->handle($request, $type, $catch);
            }
        }

        $this->boot();

        return parent::handle($request, $type, $catch);
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $frontTemplate = $this->propelConnectionAvailable
            ? (string) ConfigQuery::read(TemplateDefinition::FRONT_OFFICE_CONFIG_NAME, 'default')
            : 'default';

        $container->parameters()->set('thelia_front_template', $frontTemplate);
        $container->parameters()->set(
            'thelia_front_template_components_dir',
            self::getFrontTemplateComponentsDir($frontTemplate),
        );
        $container->parameters()->set(
            'thelia_admin_template',
            $this->propelConnectionAvailable
                ? ConfigQuery::read(TemplateDefinition::BACK_OFFICE_CONFIG_NAME, 'default')
                : 'default',
        );

        $container->import(__DIR__.'/../Config/Resources/*.php');

        $container->import(__DIR__.'/../Config/Resources/packages/*.php');
        $container->import(__DIR__.'/../Config/Resources/parameters/*.php');
        $container->import(__DIR__.'/../Config/Resources/services/*.php');
        $container->import(__DIR__.'/../Config/Resources/services/core/*.php');
        $container->import(__DIR__.'/../Config/Resources/services/handlers/*.php');
        $container->import(__DIR__.'/../Config/Resources/services/integrations/*.php');
        $container->import(__DIR__.'/../Config/Resources/services/providers/*.php');
        $container->import(__DIR__.'/../Config/Resources/services/utilities/*.php');
    }

    /**
     * Where the anonymous Twig components of the front office are read from, relative to the
     * templates directory.
     *
     * A template that inherits from another one ships only what it overrides, so the answer is
     * the nearest template of the chain that ships components at all - not the active template,
     * which may ship none.
     */
    private static function getFrontTemplateComponentsDir(string $frontTemplate): string
    {
        $templateChain = TemplateService::getTemplateChainAbsolutePath(
            TemplateDefinition::FRONT_OFFICE_SUBDIR,
            $frontTemplate,
        );

        foreach ($templateChain as $templateDirectory) {
            if (is_dir($templateDirectory.DS.'components')) {
                $frontTemplate = basename($templateDirectory);
                break;
            }
        }

        return TemplateDefinition::FRONT_OFFICE_SUBDIR.'/'.$frontTemplate.'/components/';
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        // Before the routes of the core, of the modules and of the theme: the front theme answers any single
        // segment. Under a prefix, because the index of the showcase is `/` and would take the home page; and
        // without a slash on the root, which the router would redirect to the path without it, again and again.
        if (isset($this->bundles['OpenStudioUxShowcaseBundle'])) {
            $routes->import('@OpenStudioUxShowcaseBundle/config/routes.php')
                ->prefix(self::SHOWCASE_ROUTE_PREFIX, false);
        }

        $routes->import(__DIR__.'/../Config/Resources/routing/*.php');

        $envRouteDir = __DIR__.'/../Config/Resources/routing/'.$this->environment;

        if (is_dir($envRouteDir)) {
            $routes->import($envRouteDir.'/*.php');
        }
    }

    /**
     * @throws \Throwable
     */
    /**
     * Initializes Propel, building its cache if necessary.
     *
     * Idempotent: whether the request or the console gets here first, the
     * database is configured once.
     *
     * @throws \Throwable
     */
    private function initializePropel(): void
    {
        if (isset($this->propelInitService)) {
            return;
        }

        $this->propelSchemaLocator = new SchemaLocator(
            THELIA_CONF_DIR,
            THELIA_MODULE_DIR,
            THELIA_LOCAL_MODULE_DIR,
        );

        $this->propelInitService = new PropelInitService(
            $this->getEnvironment(),
            $this->isDebug(),
            $this->getKernelParameters(),
            $this->propelSchemaLocator,
        );

        $this->propelConnectionAvailable = $this->initializePropelService(false);

        if ($this->propelConnectionAvailable) {
            $this->theliaDatabaseConnection = Propel::getConnection('TheliaMain');
            $this->checkMySQLConfigurations($this->theliaDatabaseConnection);

            // ConfigQuery::read() falls back to a full table read when nothing has
            // warmed it yet, and the debug logger reads its own configuration while
            // the container is still being built. The Base model class this needs
            // only exists once the call above has generated it, so this cannot run
            // any earlier - a cold cache (fresh install, cold CI) has no such class
            // to autoload yet.
            ConfigCacheService::warmFromSharedEntry($this->getCacheDir());
        }
    }

    protected function initializeContainer(): void
    {
        $this->initializePropel();

        parent::initializeContainer();

        $this->getContainer()->set('thelia.propel.schema.locator', $this->propelSchemaLocator);
        $this->getContainer()->set('thelia.propel.init', $this->propelInitService);
    }

    protected function checkMySQLConfigurations(ConnectionInterface $con): void
    {
        $verdict = $this->readMySQLConfigurationsVerdict();

        if (null === $verdict) {
            $verdict = $this->probeMySQLConfigurations($con);

            foreach ($verdict['logs'] as $log) {
                Tlog::getInstance()->addWarning($log);
            }

            (new Filesystem())->dumpFile(
                $this->getMySQLConfigurationsVerdictFile(),
                '<?php return '.VarExporter::export($verdict).';',
            );
        }

        if (empty($verdict['canUpdate'])) {
            return;
        }

        if (null === $con->query("SET SESSION sql_mode='".implode(',', $verdict['modes'])."';")) {
            throw new \RuntimeException('Failed to set MySQL global and session sql_mode');
        }
    }

    private function getMySQLConfigurationsVerdictFile(): string
    {
        return $this->getCacheDir().DS.'check_mysql_configurations.php';
    }

    /**
     * Reading and writing are kept apart, and the file is never read back right
     * after being written: emptying the cache directory leaves workers whose
     * realpath cache still answers that the file is there, and reading it then
     * raised a warning the error handler turned into a fatal - every back-office
     * action that clears the cache (the button, activating a module) answered 500
     * on the requests that followed until a worker recycled.
     *
     * @return array{modes: list<string>, canUpdate: bool, logs: list<string>}|null
     */
    private function readMySQLConfigurationsVerdict(): ?array
    {
        $file = $this->getMySQLConfigurationsVerdictFile();

        clearstatcache(true, $file);

        if (!is_file($file)) {
            return null;
        }

        $verdict = @include $file;

        if (!\is_array($verdict) || !isset($verdict['modes'], $verdict['canUpdate'], $verdict['logs'])) {
            return null;
        }

        return $verdict;
    }

    /**
     * @return array{modes: list<string>, canUpdate: bool, logs: list<string>}
     */
    private function probeMySQLConfigurations(ConnectionInterface $con): array
    {
        $serverSqlMode = [];
        $canUpdate = false;
        $logs = [];
        // The verdict is cached across requests, so it must describe the
        // server-configured sql_mode (@@GLOBAL, what every fresh connection
        // inherits), never the current session: bin/install boots several
        // kernels over one shared connection, and a session corrected by a
        // previous kernel would cache a "nothing to do" verdict that every
        // later web request would then run with.
        /** @var PDODataFetcher $result */
        $result = $con->query('SELECT VERSION() as version, @@GLOBAL.sql_mode as global_sql_mode');

        if ($result && $data = $result->fetch(\PDO::FETCH_ASSOC)) {
            $serverSqlMode = explode(',', (string) $data['global_sql_mode']);

            if (empty($serverSqlMode[0])) {
                unset($serverSqlMode[0]);
            }

            if (!str_contains((string) $data['version'], 'MariaDB')) {
                // MySQL 5.6+ compatibility
                if (version_compare($data['version'], '5.6.0', '>=')) {
                    // add NO_ENGINE_SUBSTITUTION
                    if (!\in_array('NO_ENGINE_SUBSTITUTION', $serverSqlMode, true)) {
                        $serverSqlMode[] = 'NO_ENGINE_SUBSTITUTION';
                        $canUpdate = true;
                        $logs[] = 'Add sql_mode NO_ENGINE_SUBSTITUTION. Please configure your MySQL server.';
                    }

                    // remove ONLY_FULL_GROUP_BY
                    if (($key = array_search('ONLY_FULL_GROUP_BY', $serverSqlMode, true)) !== false) {
                        unset($serverSqlMode[$key]);
                        $canUpdate = true;
                        $logs[] = 'Remove sql_mode ONLY_FULL_GROUP_BY. Please configure your MySQL server.';
                    }
                }
            } else {
                // MariaDB 10.1.7+ compatibility
                if (version_compare($data['version'], '10.1.7', '>=') && !\in_array('NO_ENGINE_SUBSTITUTION', $serverSqlMode, true)) {
                    $serverSqlMode[] = 'NO_ENGINE_SUBSTITUTION';
                    $canUpdate = true;
                    $logs[] = 'Add sql_mode NO_ENGINE_SUBSTITUTION. Please configure your MySQL server.';
                }

                // Not a default mode of MariaDB, which refuses under it more statements than MySQL does
                if (($key = array_search('ONLY_FULL_GROUP_BY', $serverSqlMode, true)) !== false) {
                    unset($serverSqlMode[$key]);
                    $canUpdate = true;
                    $logs[] = 'Remove sql_mode ONLY_FULL_GROUP_BY. Please configure your MariaDB server.';
                }
            }
        } else {
            $logs[] = 'Failed to get MySQL version and sql_mode';
        }

        return [
            'modes' => array_values($serverSqlMode),
            'canUpdate' => $canUpdate,
            'logs' => $logs,
        ];
    }

    protected function getContainerBaseClass(): string
    {
        return TheliaContainer::class;
    }

    /**
     * @throws \Throwable
     */
    public function initializePropelService(bool $forcePropelCacheGeneration): bool
    {
        return $this->propelInitService->init($forcePropelCacheGeneration);
    }

    /**
     * @return bool whether the Propel models were rebuilt
     *
     * @throws \Throwable
     */
    public function rebuildPropelModelsWhenSchemasChanged(): bool
    {
        if (!$this->propelInitService->rebuildWhenSchemasChanged()) {
            return false;
        }

        // A loader remembers the classes it did not find, and compiling the container may have
        // looked for the new models before they were written: a new one finds them.
        self::registerModelLoader($this->getEnvironment());

        return true;
    }

    private static function registerModelLoader(string $environment): void
    {
        $loader = new ClassLoader();

        // Same directory as PropelInitService::getPropelCacheDir().
        $propelDirectory = $environment.TestToken::suffix();
        $loader->addPsr4('', THELIA_ROOT.\sprintf('var/propel/%s/model', $propelDirectory));

        $loader->addPsr4('TheliaMain\\', THELIA_ROOT.\sprintf('var/propel/%s/database/TheliaMain', $propelDirectory));
        $loader->register();
    }

    public function getCacheDir(): string
    {
        if (\defined('THELIA_ROOT')) {
            // Test processes running side by side each compile their own container:
            // it holds the database it was built for, and the caches written at
            // runtime (shop configuration, pools, routes) would cross otherwise.
            $suffix = 'test' === $this->environment ? TestToken::suffix() : '';

            return THELIA_CACHE_DIR.$this->environment.$suffix;
        }

        return parent::getCacheDir();
    }

    public function getLogDir(): string
    {
        if (\defined('THELIA_ROOT')) {
            return THELIA_LOG_DIR;
        }

        return parent::getLogDir();
    }

    /**
     * @throws \Exception
     */
    protected function buildContainer(): ContainerBuilder
    {
        $container = parent::buildContainer();

        $this->loadService($container);

        // Prepended once the config/packages of the shop have been read, so
        // that what the shop wrote about logging is what the shop gets.
        LoggingDefaults::prependTo($container);

        $this->loadAutoConfigureInterfaces($container);
        $this->loadUtilsXmlConfiguration($container);

        // Single query for the entire build, shared across sub-methods
        $activatedModules = \defined('THELIA_INSTALL_MODE') ? [] : ModuleQuery::getActivated();

        $this->loadModulesConfiguration($container, $activatedModules);

        // Once every file and module has written its api_platform configuration, so that a
        // project changing one extra property of the core keeps the others.
        ApiPlatformDefaults::mergeFreeFormDefaults($container);

        // Last, so that nothing a module wrote about the `mcp` extension can place a server of its own in front
        // of the one the core serves behind its token firewall (McpServerPass refuses the other HTTP servers).
        McpServerConfiguration::applyTo($container);

        $container->set('thelia.propel.schema.locator', $this->propelSchemaLocator);
        $container->set('thelia.propel.init', $this->propelInitService);
        $this->registerTemplateClassLoader($container, $activatedModules);

        return $container;
    }

    /**
     * The preload file Symfony writes next to the container (opcache.preload) requires
     * the core loops, which extend the Propel models, before any kernel exists: the
     * generated model classes are only autoloadable once the constructor above has
     * registered var/propel/<env>/model. The preload file registers that directory
     * first, so pointing opcache.preload at config/preload.php works.
     */
    protected function dumpContainer(ConfigCache $cache, ContainerBuilder $container, string $class, string $baseClass): void
    {
        parent::dumpContainer($cache, $container, $class, $baseClass);

        $cacheDirectory = \dirname($cache->getPath());
        $preloadFile = $cacheDirectory.'/'.$class.'.preload.php';

        $code = is_file($preloadFile) ? (string) file_get_contents($preloadFile) : '';

        if (!str_starts_with($code, "<?php\n")) {
            return;
        }

        $filesystem = new Filesystem();
        // Relative, like the paths Symfony writes in the file: the project may be moved after the build.
        $modelDirectory = $filesystem->makePathRelative(
            THELIA_ROOT.\sprintf('var/propel/%s/model', $this->environment.TestToken::suffix()),
            $cacheDirectory,
        );

        $autoloader = <<<PHP
            <?php

            // Written by Thelia: the Propel models are generated in var/propel/<env>/model.
            spl_autoload_register(static function (string \$class): void {
                \$file = __DIR__.'/{$modelDirectory}'.strtr(\$class, '\\\\', '/').'.php';

                if (is_file(\$file)) {
                    require \$file;
                }
            });

            PHP;

        $filesystem->dumpFile($preloadFile, $autoloader.substr($code, \strlen("<?php\n")));
    }

    protected function getKernelParameters(): array
    {
        $parameters = parent::getKernelParameters();

        return array_merge($parameters, [
            'kernel.runtime_environment' => $this->environment,
            'thelia.root_dir' => THELIA_ROOT,
            'thelia.core_dir' => \dirname(__DIR__),
            'thelia.module_dir' => THELIA_MODULE_DIR,
            'thelia.local_module_dir' => THELIA_LOCAL_MODULE_DIR,
            'thelia.database_host' => self::resolveEnv('DATABASE_HOST'),
            'thelia.database_port' => self::resolveEnv('DATABASE_PORT'),
            'thelia.database_name' => self::resolveEnv('DATABASE_NAME'),
            'thelia.database_user' => self::resolveEnv('DATABASE_USER'),
            'thelia.database_password' => self::resolveEnv('DATABASE_PASSWORD'),
        ]);
    }

    /**
     * Resolve an environment variable from all available PHP sources.
     *
     * In CLI context (tests, commands), OS-level env vars may live in
     * getenv() or $_ENV but not in $_SERVER. This method checks all
     * sources to work reliably across DDEV, Docker, CI and bare metal.
     */
    public static function resolveEnv(string $name, ?string $default = null): ?string
    {
        if (isset($_SERVER[$name]) && '' !== $_SERVER[$name]) {
            return (string) $_SERVER[$name];
        }

        if (isset($_ENV[$name]) && '' !== $_ENV[$name]) {
            return (string) $_ENV[$name];
        }

        $value = getenv($name);

        if (false !== $value && '' !== $value) {
            return $value;
        }

        return $default;
    }

    public static function isInstalled(): bool
    {
        if (self::$installed === true) {
            return true;
        }

        // Do not cache a false from missing DATABASE_HOST: the env can be
        // populated mid-process (thelia:install → publishDatabaseEnvironmentForCurrentProcess).
        $host = self::resolveEnv('DATABASE_HOST');
        if (empty($host)) {
            return false;
        }

        // Once Propel is configured, the question goes to the connection the
        // request is going to work on anyway. Asking it on a connection of its
        // own cost a TCP handshake and a query on every single request,
        // whatever the request did afterwards - the most expensive thing a
        // request needing no data at all could do, on a remote database.
        if (Propel::getServiceContainer()->hasConnectionManager(DatabaseConfiguration::THELIA_CONNECTION_NAME)) {
            try {
                return self::shopHasConfiguration(
                    Propel::getConnection(DatabaseConfiguration::THELIA_CONNECTION_NAME),
                );
            } catch (\Throwable) {
                return false;
            }
        }

        try {
            return self::shopHasConfiguration(new \PDO(
                \sprintf('mysql:host=%s;dbname=%s;port=%s',
                    $host,
                    self::resolveEnv('DATABASE_NAME', ''),
                    self::resolveEnv('DATABASE_PORT', '3306'),
                ),
                self::resolveEnv('DATABASE_USER', ''),
                self::resolveEnv('DATABASE_PASSWORD', ''),
            ));
        } catch (\Exception) {
            return false;
        }
    }

    /**
     * @param ConnectionInterface|\PDO $connection
     */
    private static function shopHasConfiguration(object $connection): bool
    {
        $result = $connection->query('SELECT id FROM `config`');
        $found = $result && (false !== $result->fetch(\PDO::FETCH_ASSOC));

        if ($found) {
            self::$installed = true;
        }

        return $found;
    }

    private function loadAutoConfigureInterfaces(ContainerBuilder $container): void
    {
        $autoconfiguredInterfaces = [
            SerializerInterface::class => 'thelia.serializer',
            ArchiverInterface::class => 'thelia.archiver',
            FormExtensionInterface::class => 'thelia.forms.extension',
            ContainerAwareInterface::class => 'thelia.command',
            ControllerInterface::class => 'controller.service_arguments',
            TaxTypeInterface::class => 'thelia.taxType',
            CustomerPersonalDataProviderInterface::class => 'thelia.customer.personal_data_provider',
            CheckoutStepProviderInterface::class => 'thelia.checkout.step_provider',
            CompanyPermissionProviderInterface::class => 'thelia.company.permission_provider',
            OrderApprovalRuleInterface::class => RegisterOrderApprovalRulePass::TAG,

            QueryCollectionExtensionInterface::class => 'thelia.api.propel.query_extension.collection',
            QueryItemExtensionInterface::class => 'thelia.api.propel.query_extension.item',
            FilterInterface::class => 'thelia.api.propel.filter',
            ResourceAddonInterface::class => 'thelia.api.resource.addon',
        ];

        foreach ($autoconfiguredInterfaces as $interfaceClass => $tag) {
            $container->registerForAutoconfiguration($interfaceClass)
                ->addTag($tag);
        }

        $container->registerForAutoconfiguration(ConditionInterface::class)
            ->setPublic(true)
            ->addTag('thelia.coupon.addCondition');

        $container->registerForAutoconfiguration(CouponInterface::class)
            ->setPublic(true)
            ->addTag('thelia.coupon.addCoupon');

        $container->registerForAutoconfiguration(LoopInterface::class)
            ->setPublic(true)
            ->setShared(false)
            ->addTag('thelia.loop');

        $container->registerForAutoconfiguration(FormInterface::class)
            ->setPublic(true)
            ->setShared(false)
            ->addTag('thelia.form');

        // A service that carries #[AsAiUsage] declares a usage of the AI layer (RegisterAiUsagePass reads it);
        // a module gets this through the autoconfigure(true) of its skeleton.
        $container->registerAttributeForAutoconfiguration(
            AsAiUsage::class,
            static function (ChildDefinition $definition): void {
                $definition->addTag(RegisterAiUsagePass::TAG);
            },
        );

        // A service that carries #[AsAiTool] declares a tool of the AI registry (RegisterAiToolPass checks the declaration);
        // one that implements a tool interface without the attribute stops the build, so that no tool stays invisible by mistake.
        $container->registerAttributeForAutoconfiguration(
            AsAiTool::class,
            static function (ChildDefinition $definition): void {
                $definition->addTag(RegisterAiToolPass::TAG);
            },
        );
        $container->registerForAutoconfiguration(AiReadToolInterface::class)
            ->addTag(RegisterAiToolPass::INTERFACE_TAG);
        $container->registerForAutoconfiguration(AiWriteToolInterface::class)
            ->addTag(RegisterAiToolPass::INTERFACE_TAG);

        // The optional guardrails of the AI layer: a module only implements the interface (AiGuardrailRunner reads the tag).
        $container->registerForAutoconfiguration(AiGuardrailInterface::class)
            ->addTag(AiGuardrailRunner::TAG);

        // We set this particular service with public true to have all of his subscribers after removing type (see TheliaBundle.php)
        $container->registerForAutoconfiguration(BaseHookInterface::class)
            ->addTag('hook.event_listener')
            ->setPublic(true);
    }

    /**
     * @throws \Exception
     */
    private function loadService(ContainerBuilder $container): void
    {
        $fileLocator = new FileLocator(__DIR__.'/../Config/Resources');
        $phpLoader = new PhpFileLoader($container, $fileLocator);
        $phpLoader->load('services.php');
    }

    private function loadUtilsXmlConfiguration(ContainerBuilder $container): void
    {
        if (\defined('THELIA_INSTALL_MODE')) {
            return;
        }
        $fileLocator = new FileLocator(__DIR__.'/../Config/Resources');

        $loader = new XmlFileLoader($container, $fileLocator);
        $finder = Finder::create()
            ->name('*.xml')
            ->depth(0)
            ->in(__DIR__.'/../Config/Resources');

        /** @var \SplFileInfo $file */
        foreach ($finder as $file) {
            $loader->load($file->getBaseName());
        }
    }

    /**
     * @throws \Exception
     */
    protected function loadModulesConfiguration(ContainerBuilder $container, iterable $modules): void
    {
        if (\defined('THELIA_INSTALL_MODE')) {
            return;
        }

        /** @var Module $module */
        foreach ($modules as $module) {
            try {
                // In case modules want add configuration
                \call_user_func([$module->getFullNamespace(), 'loadConfiguration'], $container);

                $definition = new Definition();
                $definition->setClass($module->getFullNamespace())
                    ->addMethodCall(
                        'setContainer',
                        [new Reference('service_container')],
                    )
                    ->setPublic(true);

                $container->setDefinition(
                    'module.'.$module->getCode(),
                    $definition,
                );

                $compilers = \call_user_func([$module->getFullNamespace(), 'getCompilers']);

                foreach ($compilers as $compiler) {
                    if (\is_array($compiler)) {
                        $container->addCompilerPass($compiler[0], $compiler[1]);
                    } else {
                        $container->addCompilerPass($compiler);
                    }
                }

                $loader = new XmlFileLoader($container, new FileLocator($module->getAbsoluteConfigPath()));

                // config.xml is optional: hooks, loops, forms and services are discovered
                // without it, it only declares what has no other home (exports, imports,
                // parameters, loop aliases).
                $configFile = \sprintf('%s%s%s', $module->getAbsoluteConfigPath(), DS, 'config.xml');

                if (is_file($configFile) && is_readable($configFile)) {
                    $loader->load('config.xml', 'module.'.$module->getCode());
                }

                $envConfigFileName = \sprintf('config_%s.xml', $this->environment);
                $envConfigFile = \sprintf('%s%s%s', $module->getAbsoluteConfigPath(), DS, $envConfigFileName);

                if (is_file($envConfigFile) && is_readable($envConfigFile)) {
                    $loader->load($envConfigFileName, 'module.'.$module->getCode());
                }

                $templateBasePath = $module->getAbsoluteTemplateBasePath();

                if (is_dir($templateBasePath)) {
                    $container->loadFromExtension('twig', [
                        'paths' => [
                            $templateBasePath => $module->getCode().'Module',
                        ],
                    ]);
                }
            } catch (\Throwable $e) {
                // \Throwable, not \Exception: a module whose class is missing from disk
                // (removed from composer while still active in the database) makes
                // call_user_func() throw a TypeError, which must not kill the boot.
                if ($this->debug) {
                    throw $e;
                }

                Tlog::getInstance()->addError(
                    \sprintf('Failed to load module %s: %s', $module->getCode(), $e->getMessage()),
                    $e,
                );
            }
        }
    }

    /**
     * @throws \Exception
     */
    private function registerTemplateClassLoader(ContainerBuilder $container, iterable $modules): void
    {
        if (\defined('THELIA_INSTALL_MODE')) {
            return;
        }

        $translationDirs = [];

        /** @var TemplateHelperInterface $templateHelper */
        $templateHelper = $container->get('thelia.template_helper');

        /** @var Module $module */
        foreach ($modules as $module) {
            try {
                $this->loadModuleTranslationDirectories($module, $translationDirs, $templateHelper);
            } catch (\Throwable $e) {
                if ($this->debug) {
                    throw $e;
                }

                Tlog::getInstance()->addError(
                    \sprintf('Failed to load module %s: %s', $module->getCode(), $e->getMessage()),
                    $e,
                );
            }
        }

        // Load core translation
        $translationDirs['core'] = THELIA_LIB.'Config'.DS.'I18n';

        // Load core translation
        $translationDirs[Translator::GLOBAL_FALLBACK_DOMAIN] = THELIA_LOCAL_DIR.'I18n';

        // Standard templates (front, back, pdf, mail)
        /** @var TemplateDefinition $templateDefinition */
        foreach ($templateHelper->getStandardTemplateDefinitions() as $templateDefinition) {
            // Load parent templates transaltions, the current template translations.
            $templateList = array_merge(
                $templateDefinition->getParentList(),
                [$templateDefinition],
            );

            /** @var TemplateDefinition $tplDef */
            foreach ($templateList as $tplDef) {
                if (is_dir($dir = $tplDef->getAbsoluteI18nPath())) {
                    $translationDirs[$tplDef->getTranslationDomain()] = $dir;
                }
            }
        }

        if ([] !== $translationDirs) {
            $this->loadTranslation($container, $translationDirs);
        }

        $this->loadDefaultSecurityConfig($container);
    }

    private function loadDefaultSecurityConfig(Container $container): void
    {
        $extensionConfigsReflection = new \ReflectionProperty(ContainerBuilder::class, 'extensionConfigs');
        $extensionConfigs = $extensionConfigsReflection->getValue($container);

        $extensionConfigs['security'][0]['providers'] = array_merge(
            [
                'admin_provider' => [
                    'id' => AdminUserProvider::class,
                ],
                'customer_provider' => [
                    'id' => CustomerUserProvider::class,
                ],
                'all_users' => [
                    'chain' => [
                        'providers' => ['admin_provider', 'customer_provider'],
                    ],
                ],
            ],
            $extensionConfigs['security'][0]['providers'] ?? [],
        );

        // Symfony 7.3 deprecates calling eraseCredentials() on the authenticated user, and
        // removes the method from its UserInterface in 8.0. The API firewalls are stateless, so nothing keeps
        // the user after the request; the session login of the shop erases the password
        // itself (SecurityContext). A project can still turn it back on.
        $extensionConfigs['security'][0]['erase_credentials'] ??= false;

        $extensionConfigs['security'][0]['firewalls'] = array_merge(
            [
                'frontLogin' => [
                    'pattern' => '^/api/front/login',
                    'stateless' => true,
                    'provider' => 'customer_provider',
                    // Without it the login checks the password and nothing else, and an
                    // account the shop closed pending its activation code is handed a
                    // token all the same.
                    'user_checker' => CustomerUserChecker::class,
                    'json_login' => [
                        'check_path' => '/api/front/login',
                        'success_handler' => 'lexik_jwt_authentication.handler.authentication_success',
                        'failure_handler' => ThrottledLoginFailureHandler::class,
                    ],
                    // Counts failed attempts, so trying passwords one after the
                    // other stops paying off. The counting itself lives in
                    // ApiLoginRateLimiter, which reads both of its windows from
                    // the environment.
                    'login_throttling' => [
                        'limiter' => ApiLoginRateLimiter::class,
                    ],
                ],
                'adminLogin' => [
                    'pattern' => '^/api/admin/login',
                    'stateless' => true,
                    'provider' => 'admin_provider',
                    'json_login' => [
                        'check_path' => '/api/admin/login',
                        'success_handler' => 'lexik_jwt_authentication.handler.authentication_success',
                        'failure_handler' => ThrottledLoginFailureHandler::class,
                    ],
                    'login_throttling' => [
                        'limiter' => ApiLoginRateLimiter::class,
                    ],
                ],
                // The MCP endpoint takes a dedicated, revocable token of its own, never the JWT of an
                // administrator, and the token opens nothing else: this firewall comes before `api`, which
                // would read the Bearer header as a JWT.
                'mcp' => [
                    'pattern' => '^/api/mcp(/|$)',
                    'stateless' => true,
                    'provider' => 'admin_provider',
                    'custom_authenticators' => [AiToolTokenAuthenticator::class],
                    'entry_point' => AiToolTokenAuthenticator::class,
                ],
                'api' => [
                    'pattern' => '^/api',
                    'stateless' => true,
                    'jwt' => [],
                    'provider' => 'all_users',
                ],
            ],
            $extensionConfigs['security'][0]['firewalls'] ?? [],
        );

        $extensionConfigs['security'][0]['access_control'] = array_merge(
            [
                ['path' => '^/api/front/login', 'roles' => 'PUBLIC_ACCESS'],
                ['path' => '^/api/admin/login', 'roles' => 'PUBLIC_ACCESS'],
                ['path' => '^/api/front/token/refresh', 'roles' => 'PUBLIC_ACCESS'],
                ['path' => '^/api/admin/token/refresh', 'roles' => 'PUBLIC_ACCESS'],
                ['path' => '^/api/docs', 'roles' => 'PUBLIC_ACCESS'],
                ['path' => '^/api/mcp(/|$)', 'roles' => 'ROLE_ADMIN'],
                ['path' => '^/api/admin', 'roles' => 'ROLE_ADMIN'],
                ['path' => '^/api/front/account', 'roles' => 'ROLE_CUSTOMER'],
            ],
            $extensionConfigs['security'][0]['access_control'] ?? [],
        );

        $extensionConfigsReflection->setValue($container, $extensionConfigs);
    }

    private function loadTranslation(ContainerBuilder $container, array $dirs): void
    {
        $translator = $container->getDefinition(Translator::class);

        foreach ($dirs as $domain => $dir) {
            try {
                $finder = Finder::create()
                    ->files()
                    ->depth(0)
                    ->in($dir);

                /** @var \DirectoryIterator $file */
                foreach ($finder as $file) {
                    [$locale, $format] = explode('.', $file->getBaseName(), 2);

                    $translator->addMethodCall('addResource', [$format, (string) $file, $locale, $domain]);
                }
            } catch (\InvalidArgumentException) {
                // Ignore missing I18n directories
                Tlog::getInstance()->addWarning(\sprintf('loadTranslation: missing %s directory', $dir));
            }
        }
    }

    /**
     * @throws \Throwable
     */
    private function preBoot(): ContainerInterface
    {
        if ($this->debug) {
            $this->startTime = microtime(true);
        }

        if ($this->debug && !isset($_ENV['SHELL_VERBOSITY']) && !isset($_SERVER['SHELL_VERBOSITY'])) {
            putenv('SHELL_VERBOSITY=3');
            $_ENV['SHELL_VERBOSITY'] = 3;
            $_SERVER['SHELL_VERBOSITY'] = 3;
        }

        $this->initializeBundles();

        // Configuring Propel is what answers whether the shop is installed,
        // and it answers on the connection the request works on. Asked before,
        // the question opened a connection of its own, ran one query and
        // closed it, on every single request - the most expensive thing a
        // request needing no data at all could do, on a remote database. The
        // container is still not built until the answer is yes: it needs the
        // Propel models a shop that is not installed has not generated.
        $this->initializePropel();

        if (!self::isInstalled()) {
            throw new \RuntimeException('Thelia is not installed');
        }

        $this->initializeContainer();

        $container = $this->container;

        self::configureTrustedRequestSources($container);

        return $container;
    }

    /**
     * Applies framework.trusted_hosts and framework.trusted_proxies to the Request class.
     *
     * FrameworkExtension stores a single trusted host or proxy as a scalar, and trusted
     * headers as the list of header names taken from the configuration, while Request
     * expects an array of host patterns and a bitmask of Request::HEADER_* constants.
     */
    protected static function configureTrustedRequestSources(ContainerInterface $container): void
    {
        if ($container->hasParameter('kernel.trusted_hosts') && $trustedHosts = $container->getParameter('kernel.trusted_hosts')) {
            Request::setTrustedHosts(\is_array($trustedHosts) ? $trustedHosts : preg_split('/\s*+,\s*+(?![^{]*})/', (string) $trustedHosts));
        }

        if ($container->hasParameter('kernel.trusted_proxies') && $container->hasParameter('kernel.trusted_headers') && $trustedProxies = $container->getParameter('kernel.trusted_proxies')) {
            Request::setTrustedProxies(
                \is_array($trustedProxies) ? $trustedProxies : array_map(trim(...), explode(',', (string) $trustedProxies)),
                self::trustedHeaderSet($container->getParameter('kernel.trusted_headers')),
            );
        }
    }

    private static function trustedHeaderSet(array|bool|float|int|string|\UnitEnum|null $trustedHeaders): int
    {
        if (\is_int($trustedHeaders)) {
            return $trustedHeaders;
        }

        if (\is_string($trustedHeaders)) {
            $trustedHeaders = array_map(trim(...), explode(',', $trustedHeaders));
        }

        if (!\is_array($trustedHeaders)) {
            return Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PROTO;
        }

        $trustedHeaderSet = 0;

        foreach ($trustedHeaders as $trustedHeader) {
            $constant = Request::class.'::HEADER_'.strtr(strtoupper((string) $trustedHeader), '-', '_');

            if (!\defined($constant)) {
                throw new \InvalidArgumentException(\sprintf('The trusted header "%s" is not supported.', $trustedHeader));
            }

            $trustedHeaderSet |= \constant($constant);
        }

        return $trustedHeaderSet;
    }

    private function loadModuleTranslationDirectories(
        Module $module,
        array &$translationDirs,
        TemplateHelperInterface $templateHelper,
    ): void {
        // Core module translation
        if (is_dir($dir = $module->getAbsoluteI18nPath())) {
            $translationDirs[$module->getTranslationDomain()] = $dir;
        }

        // Admin includes translation
        if (is_dir($dir = $module->getAbsoluteAdminIncludesI18nPath())) {
            $translationDirs[$module->getAdminIncludesTranslationDomain()] = $dir;
        }

        $templateTypes = [
            TemplateDefinition::BACK_OFFICE => 'getBackOfficeTemplateTranslationDomain',
            TemplateDefinition::FRONT_OFFICE => 'getFrontOfficeTemplateTranslationDomain',
            TemplateDefinition::PDF => 'getPdfTemplateTranslationDomain',
            TemplateDefinition::EMAIL => 'getEmailTemplateTranslationDomain',
        ];

        foreach ($templateTypes as $type => $translationMethod) {
            $templates = $templateHelper->getList($type, $module->getAbsoluteTemplateBasePath());

            foreach ($templates as $template) {
                $templateName = $template->getName();
                $typeName = ucfirst((string) TemplateDefinition::$standardTemplatesSubdirs[$type]);
                $moduleMethod = 'getAbsolute'.$typeName.'I18nTemplatePath';

                if (!method_exists($module, $moduleMethod)) {
                    continue;
                }

                $translationDirs[$module->{$translationMethod}($templateName)] =
                    $module->{$moduleMethod}($templateName);
            }
        }

        // Back-office templates translate in `<module>.bo.default` whatever theme folder ships them
        // (default-twig included): register that catalogue even when the module has no `default` folder.
        if (is_dir($dir = $module->getAbsoluteBackOfficeI18nTemplatePath('default'))) {
            $translationDirs[$module->getBackOfficeTemplateTranslationDomain('default')] = $dir;
        }
    }

    private function addModuleTemplateToParsers(): void
    {
        $parserResolver = $this->container->get('thelia.parser.resolver');
        $parsers = $parserResolver->getParsers();

        if (empty($parsers)) {
            return;
        }

        $templateDirs = $this->getModuleTemplateDirs();

        foreach ($parsers as $parser) {
            if (!\is_object($parser)) {
                continue;
            }

            foreach ($templateDirs as [$templateType, $dirName, $dirPath, $moduleCode]) {
                $parser->addTemplateDirectory($templateType, $dirName, $dirPath, $moduleCode);
            }
        }
    }

    /**
     * @return list<array{int, string, string, string}>
     */
    private function getModuleTemplateDirs(): array
    {
        $cacheFile = $this->getCacheDir().DS.'module_template_dirs.php';

        if (file_exists($cacheFile)) {
            return self::templateDirsStillOnDisk(require $cacheFile);
        }

        $dirs = [];
        $modules = ModuleQuery::getActivated();

        foreach ($modules as $module) {
            $code = ucfirst($module->getCode());
            $stdTpls = TemplateDefinition::getStandardTemplatesSubdirsIterator();

            foreach ($stdTpls as $templateType => $templateSubdirName) {
                $templateDirectory = $module->getAbsoluteTemplateDirectoryPath($templateSubdirName);

                try {
                    $browser = new \DirectoryIterator($templateDirectory);
                    foreach ($browser as $item) {
                        if ($item->isDir() && !$item->isDot()) {
                            $dirs[] = [$templateType, $item->getFilename(), $item->getPathName(), $code];
                        }
                    }
                } catch (\UnexpectedValueException) {
                    // Directory does not exist, skip
                }
            }
        }

        (new Filesystem())->dumpFile(
            $cacheFile,
            '<?php return '.VarExporter::export($dirs).';',
        );

        if (\function_exists('opcache_invalidate')) {
            opcache_invalidate($cacheFile, true);
        }

        return $dirs;
    }

    /**
     * Drops the directories a module has taken away since the list was written.
     *
     * The list is written once and read on every request afterwards, so it
     * outlives what it describes: a template directory removed by an upgrade,
     * or a module deleted from the disk while its row stays. A parser handed a
     * directory that is not there refuses to load anything at all, which takes
     * the whole back office down with a message naming a path rather than the
     * stale list. Leaving the entry out keeps the shop standing, and the log
     * says which module to clear the cache for.
     *
     * @param list<array{int, string, string, string}> $templateDirs
     *
     * @return list<array{int, string, string, string}>
     */
    private static function templateDirsStillOnDisk(array $templateDirs): array
    {
        $stillOnDisk = [];

        foreach ($templateDirs as $templateDir) {
            if (is_dir($templateDir[2])) {
                $stillOnDisk[] = $templateDir;
                continue;
            }

            Tlog::getInstance()->addWarning(\sprintf(
                'Template directory "%s" of module %s is no longer on disk: it is left out of the parsers until the cache is cleared.',
                $templateDir[2],
                $templateDir[3],
            ));
        }

        return $stillOnDisk;
    }
}
