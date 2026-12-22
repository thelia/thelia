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

namespace Thelia\Api\Security;

use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Post;
use Propel\Runtime\ActiveQuery\ModelCriteria;
use Propel\Runtime\ActiveRecord\ActiveRecordInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Thelia\Api\Resource\Module;
use Thelia\Api\Resource\ModuleConfig;
use Thelia\Api\Resource\ModuleImage;
use Thelia\Api\Resource\SaleUnitModuleConfig;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Core\Security\SecurityContext;
use Thelia\Model\Admin;
use Thelia\Model\AdminLog;
use Thelia\Model\ModuleConfig as ModuleConfigModel;
use Thelia\Model\ModuleConfigQuery;
use Thelia\Model\ModuleImage as ModuleImageModel;
use Thelia\Model\ModuleImageQuery;
use Thelia\Model\ModuleQuery;
use Thelia\Model\ProfileModuleQuery;
use Thelia\Model\SaleUnitModuleConfig as SaleUnitModuleConfigModel;
use Thelia\Model\SaleUnitModuleConfigQuery;

/**
 * The access a profile holds on each module, asked by the admin API on top of the right
 * on the modules in general: the configuration screens of the modules ask for it too.
 *
 * It bears on the module of the row a request aims at, and on the module a write names in
 * its body, which is not always the same one.
 */
final readonly class AdminApiModuleAccess
{
    /** @var array<class-string, class-string<ModelCriteria>> the resources that belong to a module */
    private const array MODULE_OWNED = [
        ModuleConfig::class => ModuleConfigQuery::class,
        ModuleImage::class => ModuleImageQuery::class,
        SaleUnitModuleConfig::class => SaleUnitModuleConfigQuery::class,
    ];

    public function __construct(
        private Security $security,
        private SecurityContext $securityContext,
        private RequestStack $requestStack,
    ) {
    }

    /**
     * The code of the module whose access the row asks for, or null when the resource is not
     * bound to a module or the row does not exist. Reading a module or one of its images
     * asks for none: their lists already give the same fields, and the front API publishes
     * the images.
     */
    public function moduleCodeOfRow(string $resourceClass, mixed $id, string $access): ?string
    {
        if (!\is_int($id) && !\is_string($id)) {
            return null;
        }

        if (AccessManager::VIEW === $access && \in_array($resourceClass, [Module::class, ModuleImage::class], true)) {
            return null;
        }

        if (Module::class === $resourceClass) {
            return $this->moduleCode((int) $id);
        }

        $queryClass = self::MODULE_OWNED[$resourceClass] ?? null;

        if (null === $queryClass) {
            return null;
        }

        return $this->moduleCode($queryClass::create()->findPk((int) $id)?->getModuleId());
    }

    /**
     * Refuses the write of a row given to a module the administrator has no access to.
     *
     * Read from the key about to be saved, not from the resource: a body may name one module
     * and carry the identifier of another. A write that comes from elsewhere than the admin API is left alone.
     */
    public function checkWrittenModule(ActiveRecordInterface $model, Operation $operation): void
    {
        if (!$model instanceof ModuleConfigModel && !$model instanceof ModuleImageModel && !$model instanceof SaleUnitModuleConfigModel) {
            return;
        }

        if (!$operation instanceof HttpOperation || !str_starts_with($operation->getUriTemplate() ?? '', '/admin')) {
            return;
        }

        $this->checkModule($model->getModuleId(), $operation instanceof Post ? AccessManager::CREATE : AccessManager::UPDATE);
    }

    /**
     * @throws AccessDeniedHttpException when the current administrator lacks the access on the module
     */
    public function checkModule(?int $moduleId, string $access): void
    {
        $admin = $this->restrictedAdmin();

        if (null === $admin) {
            return;
        }

        $moduleCode = $this->moduleCode($moduleId);

        if (null !== $moduleCode && $this->securityContext->isUserGranted(['ADMIN'], [AdminResources::MODULE], [$moduleCode], [$access], $admin)) {
            return;
        }

        $request = $this->requestStack->getCurrentRequest();

        if (null !== $request) {
            AdminLog::append(
                AdminResources::MODULE,
                $access,
                \sprintf('Admin API: user is not granted for module [%s] with access [%s]', $moduleCode ?? 'unknown', $access),
                $request,
                $admin,
            );
        }

        throw new AccessDeniedHttpException('You are not allowed to perform this action.');
    }

    /**
     * @return list<int>|null the modules the current administrator may view, or null when
     *                        nothing restricts it
     */
    public function viewableModuleIds(): ?array
    {
        $admin = $this->restrictedAdmin();

        if (null === $admin) {
            return null;
        }

        $moduleIds = [];

        foreach (ProfileModuleQuery::create()->filterByProfileId($admin->getProfileId())->find() as $profileModule) {
            if ((new AccessManager($profileModule->getAccess()))->can(AccessManager::VIEW)) {
                $moduleIds[] = (int) $profileModule->getModuleId();
            }
        }

        return $moduleIds;
    }

    private function restrictedAdmin(): ?Admin
    {
        $user = $this->security->getUser();

        return $user instanceof Admin && AdminResources::SUPERADMINISTRATOR !== $user->getPermissions() ? $user : null;
    }

    private function moduleCode(?int $moduleId): ?string
    {
        return null === $moduleId ? null : ModuleQuery::create()->findPk($moduleId)?->getCode();
    }
}
