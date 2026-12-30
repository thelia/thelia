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

namespace Thelia\Tests\Support\Install;

/**
 * A database user as a shared host gives one: every right on its own database but TRIGGER.
 * Creating it takes an account that may, as creating a database does.
 */
final readonly class UserWithoutTriggerPrivilege
{
    public string $name;
    public string $password;

    public function __construct(private \PDO $administrator, string $database)
    {
        $this->name = 'notrig_'.bin2hex(random_bytes(4));
        $this->password = bin2hex(random_bytes(12)).'-Aa1';

        $administrator->exec("CREATE USER '{$this->name}'@'%' IDENTIFIED BY '{$this->password}'");
        $administrator->exec("GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, INDEX, ALTER, REFERENCES, LOCK TABLES ON `{$database}`.* TO '{$this->name}'@'%'");
    }

    public function drop(): void
    {
        $this->administrator->exec("DROP USER '{$this->name}'@'%'");
    }
}
