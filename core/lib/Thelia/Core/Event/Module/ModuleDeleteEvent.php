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

namespace Thelia\Core\Event\Module;

use Thelia\Model\ModuleQuery;

/**
 * Class ModuleDeleteEvent.
 *
 * @author Manuel Raynaud <manu@raynaud.io>
 */
class ModuleDeleteEvent extends ModuleEvent
{
    protected bool $delete_data = false;

    // Composer installed the module: the delete left its files in place, for `composer remove`.
    protected bool $filesKeptForComposer = false;

    // The Composer package of those files, null when it could not be read.
    protected ?string $composerPackage = null;

    public function __construct(
        protected int $module_id,
        protected bool $assume_delete = false,
    ) {
        $module = ModuleQuery::create()->findPk($module_id);
        if (null === $module) {
            throw new \InvalidArgumentException(\sprintf('Module with id %d does not exist.', $module_id));
        }
        parent::__construct($module);
    }

    public function setModuleId(int $module_id): void
    {
        $this->module_id = $module_id;
    }

    public function getModuleId(): int
    {
        return $this->module_id;
    }

    public function getDeleteData(): bool
    {
        return $this->delete_data;
    }

    public function setDeleteData(bool $delete_data): self
    {
        $this->delete_data = $delete_data;

        return $this;
    }

    public function areFilesKeptForComposer(): bool
    {
        return $this->filesKeptForComposer;
    }

    public function keepFilesForComposer(?string $composerPackage): self
    {
        $this->filesKeptForComposer = true;
        $this->composerPackage = $composerPackage;

        return $this;
    }

    public function getComposerPackage(): ?string
    {
        return $this->composerPackage;
    }

    public function getAssumeDelete(): bool
    {
        return $this->assume_delete;
    }

    public function setAssumeDelete(bool $assume_delete): self
    {
        $this->assume_delete = $assume_delete;

        return $this;
    }
}
