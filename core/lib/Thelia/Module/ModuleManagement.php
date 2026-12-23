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

namespace Thelia\Module;

use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Exception\PropelException;
use Propel\Runtime\Propel;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Finder\Exception\DirectoryNotFoundException;
use Symfony\Component\Finder\Finder;
use Thelia\Core\Event\Cache\CacheEvent;
use Thelia\Core\Event\Module\ModuleInstallEvent;
use Thelia\Core\Event\Module\ModuleToggleActivationEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Module\Composer\ComposerHelper;
use Thelia\Domain\Module\Composer\DTO\ComposerTheliaModuleDTO;
use Thelia\Domain\Module\Exception\InvalidModuleException;
use Thelia\Log\Tlog;
use Thelia\Model\Map\ModuleTableMap;
use Thelia\Model\Module;
use Thelia\Model\ModuleQuery;
use Thelia\Module\Validator\ModuleValidator;
use Thelia\Tools\TerminalText;

class ModuleManagement
{
    public const COMPOSER_TYPE_MODULE = 'thelia-module';

    /** template:set names a module the way the rest of its output does: "Module <code> ...". */
    private const string THEME_MANDATORY_INACTIVE_WARNING = 'Module '.ModuleDescriptor::MANDATORY_INACTIVE_WARNING;

    protected ?ModuleDescriptorValidator $descriptorValidator = null;

    public function __construct(
        protected ContainerInterface $container,
        protected EventDispatcherInterface $eventDispatcher,
        protected ?ComposerHelper $composerHelper = null,
        #[Autowire(param: 'kernel.cache_dir')]
        protected ?string $kernelCacheDir = null,
    ) {
    }

    public function updateModules(ContainerInterface $container): void
    {
        $directories = [THELIA_LOCAL_MODULE_DIR, THELIA_MODULE_DIR];

        foreach ($directories as $directory) {
            $this->fetchDirModuleForUpdate($directory, $container);
        }
    }

    private function fetchDirModuleForUpdate(string $dir, ContainerInterface $container): void
    {
        try {
            $finder = new Finder();

            $finder
                ->name('module.xml')
                ->in($dir.'*'.DS.'Config');

            $errors = [];

            $modulesUpdated = [];

            foreach ($finder as $file) {
                $filePath = $file->getRealPath();

                try {
                    $modulesUpdated[] = $this->updateModule($file, $container);
                } catch (\Throwable $ex) {
                    // A module failing on a PHP Error (a stale constant, a missing class) must not
                    // abort the refresh of the other modules.
                    // Guess module code
                    $moduleCode = basename(\dirname($filePath, 2));

                    Tlog::getInstance()->addError('Failed to refresh module '.$moduleCode, $ex);

                    $errors[$moduleCode] = $ex;
                }
            }

            if ([] !== $errors) {
                throw new InvalidModuleException($errors);
            }
        } catch (DirectoryNotFoundException) {
            // No module installed
        }
    }

    /**
     * Update module information, and invoke install() for new modules (e.g. modules
     * just discovered), or update() modules for which version number ha changed.
     *
     * @throws \Exception
     * @throws PropelException
     */
    public function updateModule(\SplFileInfo $file, ContainerInterface $container, bool $forceHookRegistration = false): Module
    {
        $descriptorValidator = $this->getDescriptorValidator();

        $content = $descriptorValidator->getDescriptor($file->getRealPath());
        $reflected = new \ReflectionClass((string) $content->fullnamespace);
        $code = basename(\dirname($reflected->getFileName()));
        $version = (string) $content->version;
        $currentVersion = $version;
        $mandatory = (int) $content->mandatory;
        $hidden = (int) $content->hidden;

        $module = ModuleQuery::create()->filterByCode($code)->findOne();

        if (null === $module) {
            $module = new Module();
            $module->setActivate(0);

            $action = 'install';
        } elseif ($version !== $module->getVersion()) {
            $currentVersion = $module->getVersion();
            $action = 'update';
        } else {
            $action = 'none';
        }
        $con = Propel::getWriteConnection(ModuleTableMap::DATABASE_NAME);
        $con->beginTransaction();

        try {
            $module
                ->setCode($code)
                ->setVersion($version)
                ->setFullNamespace((string) $content->fullnamespace)
                ->setType($this->getModuleType($reflected))
                ->setCategory((string) $content->type)
                ->setMandatory($mandatory)
                ->setHidden($hidden)
                ->save($con);

            // Update the module images, title and description when the module is installed, but not after
            // as these data may have been modified byt the administrator
            if ('install' === $action) {
                $this->saveDescription($module, $content, $con);

                if (isset($content->{'images-folder'}) && !$module->isModuleImageDeployed($con)) {
                    /** @var BaseModule $moduleInstance */
                    $moduleInstance = $reflected->newInstance();
                    $imagesFolder = $moduleInstance->getModuleDir().DS.$content->{'images-folder'};
                    $moduleInstance->deployImageFolder($module, $imagesFolder, $con);
                }
            }

            // Tell the module to install() or update()
            $instance = $module->createInstance();

            $instance->setContainer($container);

            if ('install' === $action) {
                ModuleTransactionGuard::run($con, $code, 'install', static function () use ($instance, $con): void {
                    $instance->install($con);
                });
            } elseif ('update' === $action) {
                ModuleTransactionGuard::run($con, $code, 'update', static function () use ($instance, $currentVersion, $version, $con): void {
                    $instance->update($currentVersion, $version, $con);
                });
            }

            // $forceHookRegistration covers the module whose files were just replaced without a
            // version bump: the hooks it now declares still have to be registered.
            // createOrUpdateHook() is idempotent, and the positions the administrator set
            // live in module_hook, which this does not touch.
            if ('none' !== $action || $forceHookRegistration) {
                $instance->registerHooks();
            }

            $con->commit();
        } catch (\Throwable $exception) {
            Tlog::getInstance()->addError('Failed to update module '.$module->getCode(), $exception);

            $con->rollBack();

            throw $exception;
        }

        if ('update' === $action) {
            try {
                // As in BaseModule::activate(): the module finds the models of the tables it ships.
                // An inactive module has none, its activation builds them.
                if (BaseModule::IS_ACTIVATED === $module->getActivate()) {
                    $container->get('kernel')->rebuildPropelModelsWhenSchemasChanged();
                }
            } finally {
                // The new version is recorded: a refresh made after a failed rebuild would not call it.
                $instance->postUpdate($currentVersion, $version);
            }
        }

        return $module;
    }

    public function getDescriptorValidator(): ModuleDescriptorValidator
    {
        if (!$this->descriptorValidator instanceof ModuleDescriptorValidator) {
            $this->descriptorValidator = new ModuleDescriptorValidator();
        }

        return $this->descriptorValidator;
    }

    public function cacheClear(): void
    {
        $cacheEvent = new CacheEvent($this->kernelCacheDir);
        $this->eventDispatcher->dispatch($cacheEvent, TheliaEvents::CACHE_CLEAR);
    }

    private function getModuleType(\ReflectionClass $reflected): int
    {
        if (
            $reflected->implementsInterface(DeliveryModuleInterface::class)
            || $reflected->implementsInterface(DeliveryModuleWithStateInterface::class)
        ) {
            return BaseModule::DELIVERY_MODULE_TYPE;
        }

        if ($reflected->implementsInterface(PaymentModuleInterface::class)) {
            return BaseModule::PAYMENT_MODULE_TYPE;
        }

        return BaseModule::CLASSIC_MODULE_TYPE;
    }

    private function saveDescription(Module $module, \SimpleXMLElement $content, ConnectionInterface $con): void
    {
        foreach ($content->descriptive as $description) {
            $locale = (string) $description->attributes()->locale;

            $module
                ->setLocale($locale)
                ->setTitle(isset($description->title) ? (string) $description->title : null)
                ->setDescription(isset($description->description) ? (string) $description->description : null)
                ->setPostscriptum(isset($description->postscriptum) ? (string) $description->postscriptum : null)
                ->setChapo(isset($description->subtitle) ? (string) $description->subtitle : null)
                ->save($con);
        }
    }

    public function installModule(string $absolutePathToModule): Module
    {
        return $this->findOrInstall($absolutePathToModule)->module;
    }

    /**
     * The one rule for a module met on disk: the row the shop already holds keeps its state,
     * a module the shop does not know is installed, and activated unless it ships inactive.
     */
    private function findOrInstall(string $absolutePathToModule): ThemeModuleOutcome
    {
        // The validator loads and validates the descriptor and its definition when it is built.
        $moduleValidator = new ModuleValidator($absolutePathToModule);
        $registered = $this->findRegistered($moduleValidator);
        $shipsInactive = $this->shipsInactive($moduleValidator, $absolutePathToModule);

        return new ThemeModuleOutcome(
            $registered ?? $this->install($moduleValidator, $absolutePathToModule, $shipsInactive),
            null === $registered,
            $shipsInactive,
        );
    }

    /**
     * The row the module table already holds for the module the validator describes. The
     * install event matches a row by namespace and installs under the code the namespace
     * starts with; updateModule() and DatabaseSetup's upsert match by code, the name of the
     * module directory. A module whose namespace changed between two releases is still the
     * merchant's row: it is looked up by namespace, then by either code.
     */
    private function findRegistered(ModuleValidator $moduleValidator): ?Module
    {
        $moduleDefinition = $moduleValidator->getModuleDefinition();

        return ModuleQuery::create()->findOneByFullNamespace($moduleDefinition?->getNamespace() ?? '')
            ?? ModuleQuery::create()->findOneByCode($moduleDefinition?->getCode() ?? '')
            ?? ModuleQuery::create()->findOneByCode(basename(rtrim((string) $moduleValidator->getModulePath(), DS)));
    }

    /**
     * Install a module the shop does not know yet, and activate it unless its descriptor
     * says it ships inactive. The validator has already loaded and validated the
     * descriptor: every decision below reads it from there instead of parsing module.xml
     * again.
     */
    private function install(ModuleValidator $moduleValidator, string $absolutePathToModule, bool $shipsInactive): Module
    {
        $moduleDefinition = $moduleValidator->getModuleDefinition();
        if (null === $moduleDefinition) {
            throw new InvalidModuleException((array) 'Module definition is not valid or not found in ');
        }

        $moduleInstallEvent = new ModuleInstallEvent();
        $moduleInstallEvent
            ->setModulePath($absolutePathToModule)
            ->setModuleDefinition($moduleDefinition);

        $this->eventDispatcher->dispatch($moduleInstallEvent, TheliaEvents::MODULE_INSTALL);

        $module = $moduleInstallEvent->getModule();

        if ($shipsInactive) {
            return $module;
        }

        $toggleEvent = new ModuleToggleActivationEvent($module->getId());
        $toggleEvent->setNoCheck(false);
        $toggleEvent->setRecursive(true);

        $this->eventDispatcher->dispatch($toggleEvent, TheliaEvents::MODULE_TOGGLE_ACTIVATION);

        // The activation writes the row through the instance it loads: the same one while
        // Propel pools instances, another one when pooling is off (the test suites). Read it
        // back so the caller never decides on a stale state.
        $module->reload();

        return $module;
    }

    /**
     * The install step honours `<enabled-by-default>0</enabled-by-default>`: a module a
     * theme requires is installed and registered, but not activated on the merchant's behalf.
     * The descriptor read is the copy at the given path: for a module the shop does not know,
     * the copy the install event then installs; for a module the shop knows, which may run
     * from local/modules or vendor/thelia/modules, only the wording of what the theme reports
     * depends on it.
     */
    private function shipsInactive(ModuleValidator $moduleValidator, string $absolutePathToModule): bool
    {
        $descriptor = $moduleValidator->getModuleDescriptor();
        $descriptorPath = rtrim($absolutePathToModule, DS).DS.'Config'.DS.'module.xml';

        // The validator parsed and validated module.xml when it was built, and an invalid
        // file already threw there. Anything but a document here is a validator that no
        // longer loads what it validates: refuse rather than activate on a guess.
        if (!$descriptor instanceof \SimpleXMLElement) {
            throw new \LogicException(\sprintf('The descriptor %s was validated but not loaded: its activation cannot be read.', $descriptorPath));
        }

        return !ModuleDescriptor::enabledByDefault($descriptor, $descriptorPath);
    }

    /**
     * @throws \JsonException
     */
    public function listModulesFromTemplatePath(string $directory): array
    {
        $composerJson = $this->composerHelper?->getComposerPackagesFromPath($directory);
        $vendorDir = $composerJson['config']['vendor-dir'] ?? THELIA_ROOT.'vendor';
        $modules = [];

        $installedJsonPath = $vendorDir.'/composer/installed.json';

        if (!file_exists($installedJsonPath)) {
            return $modules;
        }

        $installed = json_decode(file_get_contents($installedJsonPath), true, 512, \JSON_THROW_ON_ERROR);

        $packages = $installed['packages'] ?? $installed;

        foreach ($packages as $package) {
            if (!isset($package['type'], $composerJson['require'][$package['name']])
               || self::COMPOSER_TYPE_MODULE !== $package['type']) {
                continue;
            }

            $installPath = str_replace('..', '', $package['install-path']);
            $packagePath = $vendorDir.$installPath;
            $package['path'] = $packagePath;
            $modules[] = ComposerTheliaModuleDTO::fromArray($package);
        }

        return $modules;
    }

    /**
     * @throws \JsonException
     */
    public function installModulesFromTemplatePath(
        string $path,
        ?OutputInterface $output = null,
    ): array {
        $modulesInstalled = [];

        if (!file_exists($path.DS.'composer.json')) {
            return [];
        }

        $outcomes = [];

        foreach ($this->listModulesFromTemplatePath($path) as $composerModuleDTO) {
            $outcome = $this->findOrInstall($composerModuleDTO->getPath());
            $this->eventDispatcher->dispatch(new CacheEvent($this->kernelCacheDir), TheliaEvents::CACHE_CLEAR);

            $modulesInstalled[] = $outcome->module;
            $outcomes[] = $outcome;
        }

        $this->reportThemeModules($outcomes, $output);

        return $modulesInstalled;
    }

    /**
     * Activating a module through install() activates its <required> modules too (one level
     * deep, not for a module that ships inactive; the back-office and module:activate do
     * not), and the theme lists its modules in no dependency order: a module met inactive
     * early in the loop may have been activated by a later one. The states are read and
     * reported once every module has been handled, on the modules handed back to the caller.
     *
     * @param ThemeModuleOutcome[] $outcomes
     */
    private function reportThemeModules(array $outcomes, ?OutputInterface $output): void
    {
        foreach ($outcomes as $outcome) {
            $module = $outcome->module;
            $module->reload();
            // The code is the name of a module directory the theme ships: printed as text, never as markup.
            $code = OutputFormatter::escape(TerminalText::singleLine($module->getCode()));

            if (BaseModule::IS_ACTIVATED === $module->getActivate()) {
                if ($outcome->installedNow) {
                    $output?->writeln(\sprintf('<fg=gray>Module %s successfully installed and activated.</>', $code));
                }

                continue;
            }

            // Only a module the theme brings is activated on its behalf. A module the shop
            // already knows keeps its state: the descriptor asked for it, the merchant switched
            // it off, or module:refresh registered it inactive, and applying a theme is not the
            // moment to overrule any of them. Nothing in the module table tells the last two
            // apart, so the output states the fact, not its author, and says which module the
            // theme is missing.
            $output?->writeln(\sprintf(
                $outcome->shipsInactive
                    ? '<comment>Module %s is required by the theme but ships inactive: left for the merchant to activate it from the back-office.</comment>'
                    : '<comment>Module %s is required by the theme but is registered inactive: left as it is, and the theme goes on without it; activate it from the back-office if the theme needs it.</comment>',
                $code,
            ));

            // The install warns about a mandatory module it leaves inactive; so does a theme.
            if (BaseModule::IS_MANDATORY === $module->getMandatory()) {
                $output?->writeln(\sprintf('<comment>'.self::THEME_MANDATORY_INACTIVE_WARNING.'</comment>', $code));
            }
        }
    }
}
