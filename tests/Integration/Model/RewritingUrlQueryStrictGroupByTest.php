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

namespace Thelia\Tests\Integration\Model;

use Thelia\Model\RewritingArgument;
use Thelia\Model\RewritingUrl;
use Thelia\Model\RewritingUrlQuery;
use Thelia\Test\IntegrationTestCase;

/**
 * A rewritten URL carrying extra parameters is looked up on a session that may keep
 * ONLY_FULL_GROUP_BY (the kernel only removes it when the server lets it): the URL
 * matching exactly the asked parameters is found without a GROUP BY over columns the
 * query does not aggregate.
 */
final class RewritingUrlQueryStrictGroupByTest extends IntegrationTestCase
{
    private const string VIEW = 'strict_group_by_view';

    private string $originalSqlMode = '';

    protected function setUp(): void
    {
        parent::setUp();

        $connection = $this->getPropelConnection();
        $this->originalSqlMode = (string) $connection->query('SELECT @@SESSION.sql_mode')->fetchColumn();
        $connection->exec("SET SESSION sql_mode = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'");
    }

    protected function tearDown(): void
    {
        $this->getPropelConnection()->exec(\sprintf("SET SESSION sql_mode = '%s'", addslashes($this->originalSqlMode)));

        parent::tearDown();
    }

    public function testTheUrlCarryingExactlyTheAskedParametersIsFound(): void
    {
        $plain = $this->url('plain', []);
        $this->url('one-older', ['color' => 'red']);
        $one = $this->url('one', ['color' => 'red']);
        $two = $this->url('two', ['color' => 'red', 'size' => 'xl']);

        self::assertSame($one->getId(), $this->find(['color' => 'red'])?->getId(), 'the most recent of the two exact matches');
        self::assertSame($two->getId(), $this->find(['size' => 'xl', 'color' => 'red'])?->getId());
        self::assertNull($this->find(['size' => 'xl']), 'a URL carrying more parameters than asked does not match');
        self::assertNull($this->find(['color' => 'red', 'size' => 's']), 'nor one carrying another value');
        self::assertNull($this->find(['color' => 'red', 'size' => 'xl', 'fit' => 'slim']), 'nor one missing a parameter');
        self::assertSame($plain->getId(), $this->find([])?->getId());
    }

    /**
     * @param array<string, string> $parameters
     */
    private function find(array $parameters): ?RewritingUrl
    {
        return RewritingUrlQuery::create()->getSpecificUrlQuery(self::VIEW, 'en_US', '1', $parameters);
    }

    /**
     * @param array<string, string> $arguments
     */
    private function url(string $slug, array $arguments): RewritingUrl
    {
        $url = (new RewritingUrl())
            ->setUrl('strict-group-by/'.$slug.'.html')
            ->setView(self::VIEW)
            ->setViewId('1')
            ->setViewLocale('en_US');
        $url->save($this->getPropelConnection());

        foreach ($arguments as $parameter => $value) {
            (new RewritingArgument())
                ->setRewritingUrlId($url->getId())
                ->setParameter($parameter)
                ->setValue($value)
                ->save($this->getPropelConnection());
        }

        return $url;
    }
}
