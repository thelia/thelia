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

namespace Thelia\Domain\DataTransfer\Job;

/**
 * What the messages of the export and import jobs share. A class using it declares a
 * promoted \$postponements property, a promoted \$adminId one, and a constructor taking the id
 * of the row first, the number of times the job was looked at again second and the
 * administrator third, as postponed() and forReplay() build it again that way.
 */
trait DataTransferJobMessageTrait
{
    abstract public function jobId(): int;

    abstract public function jobTable(): JobTable;

    public function describe(): string
    {
        return $this->jobTable()->describe($this->jobId());
    }

    public function postponements(): int
    {
        return $this->postponements;
    }

    public function launchedByAdminId(): ?int
    {
        // A message queued by an earlier version was written without it.
        return $this->adminId ?? null;
    }

    public function postponed(): static
    {
        return new static($this->jobId(), $this->postponements + 1, $this->launchedByAdminId());
    }

    public function forReplay(): static
    {
        return new static($this->jobId(), 0, $this->launchedByAdminId());
    }
}
