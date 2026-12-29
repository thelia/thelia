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

namespace Thelia\Tests\Integration\Install;

use Thelia\Core\HttpFoundation\Request;
use Thelia\Core\Install\Database;
use Thelia\Model\AdminLog;
use Thelia\Model\AdminLogQuery;
use Thelia\Model\Map\AdminLogTableMap;
use Thelia\Test\IntegrationTestCase;

/**
 * The entries written before the administration log masked the secrets are masked by the update.
 */
final class AdminLogSecretsUpdateTest extends IntegrationTestCase
{
    public function testTheUpdateMasksTheSecretsKeptInTheLogAndLeavesTheRest(): void
    {
        $withASecret = $this->entry('login=jane&password=S3cret');
        $without = $this->entry('title=A+shirt');
        $empty = $this->entry(null);
        $untouched = (string) $without->getRequest();

        $this->playUpdate();
        $this->playUpdate();
        AdminLogTableMap::clearInstancePool();

        self::assertStringEndsWith('login=jane&password=***', $this->requestOf($withASecret));
        self::assertSame($untouched, $this->requestOf($without));
        self::assertSame('', $this->requestOf($empty));
    }

    private function playUpdate(): void
    {
        $database = new Database($this->getPropelConnection());

        include THELIA_SETUP_DIRECTORY.'update'.\DIRECTORY_SEPARATOR.'php'.\DIRECTORY_SEPARATOR.'3.5.0.php';
    }

    private function entry(?string $body): AdminLog
    {
        $request = null === $body ? null : Request::create('/admin/save', 'POST', server: ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], content: $body)->toString();
        $entry = (new AdminLog())->setAdminLogin('jane')->setMessage('saved')->setRequest($request);
        $entry->save($this->getPropelConnection());

        return $entry;
    }

    private function requestOf(AdminLog $entry): string
    {
        return (string) AdminLogQuery::create()->findPk($entry->getId(), $this->getPropelConnection())?->getRequest();
    }
}
