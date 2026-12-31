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

namespace Thelia\Tests\Integration\Core\Template;

use PHPUnit\Framework\Attributes\DataProvider;
use Thelia\Core\Security\SecurityContext;
use Thelia\Core\Template\Loop\LoopExecutor;
use Thelia\Model\Customer;
use Thelia\Test\IntegrationTestCase;

/**
 * The customer, address and order loops read the current customer unless told otherwise.
 */
final class CurrentCustomerLoopsTest extends IntegrationTestCase
{
    private Customer $alice;
    private Customer $bob;

    /** @var array<string, array{alice: int, bob: int}> the row of each customer, by loop */
    private array $rowIds;

    protected function setUp(): void
    {
        parent::setUp();

        $factory = $this->createFixtureFactory();
        $this->alice = $factory->customer($factory->customerTitle(), ['lastname' => 'Alpha']);
        $this->bob = $factory->customer($factory->customerTitle(), ['lastname' => 'Beta']);

        $this->rowIds = [
            'customer' => ['alice' => (int) $this->alice->getId(), 'bob' => (int) $this->bob->getId()],
            'address' => ['alice' => (int) $factory->address($this->alice)->getId(), 'bob' => (int) $factory->address($this->bob)->getId()],
            'order' => ['alice' => (int) $factory->order($this->alice)->getId(), 'bob' => (int) $factory->order($this->bob)->getId()],
        ];
    }

    #[DataProvider('loops')]
    public function testNobodyLoggedInReadsNothing(string $loop): void
    {
        self::assertSame([], $this->ids($loop, []));
        self::assertSame([], $this->ids($loop, ['page' => 1, 'limit' => 10]), 'With a page.');
        self::assertSame([], $this->ids($loop, ['id' => $this->rowIds[$loop]['alice']]), 'With the id of a row.');
        self::assertSame(0, $this->getService(LoopExecutor::class)->count($loop, []), 'The count.');
    }

    public function testNobodyLoggedInFindsNothingByASearch(): void
    {
        $search = ['search_mode' => 'sentence', 'search_term' => 'a'];

        self::assertSame([], $this->ids('customer', $search + ['search_in' => 'ref,firstname,lastname,email']));
        self::assertSame([], $this->ids('order', $search + ['search_in' => 'ref,customer_ref,customer_firstname,customer_lastname,customer_email']));
    }

    #[DataProvider('loops')]
    public function testALoggedInCustomerReadsTheirOwnRowsOnly(string $loop): void
    {
        $this->getService(SecurityContext::class)->setCustomerUser($this->alice);

        self::assertSame([$this->rowIds[$loop]['alice']], $this->ids($loop, []));
        self::assertSame([], $this->ids($loop, ['id' => $this->rowIds[$loop]['bob']]));
    }

    /**
     * The back office, the mails and the documents name the rows they want, nobody being logged in.
     */
    public function testTheRowsAskedForExplicitlyAreStillRead(): void
    {
        $both = static fn (array $ids): array => ['id' => implode(',', $ids)];

        self::assertSame(array_values($this->rowIds['customer']), $this->ids('customer', ['current' => false, 'backend_context' => true] + $both($this->rowIds['customer'])));
        self::assertSame(array_values($this->rowIds['order']), $this->ids('order', ['customer' => '*', 'backend_context' => true] + $both($this->rowIds['order'])));
        self::assertSame([$this->rowIds['order']['bob']], $this->ids('order', ['customer' => $this->bob->getId()]));
        self::assertSame([$this->rowIds['address']['bob']], $this->ids('address', ['customer' => $this->bob->getId()]));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function loops(): iterable
    {
        yield 'customer' => ['customer'];
        yield 'address' => ['address'];
        yield 'order' => ['order'];
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return list<int>
     */
    private function ids(string $loop, array $arguments): array
    {
        $ids = [];
        foreach ($this->getService(LoopExecutor::class)->execute($loop, $arguments) as $row) {
            $ids[] = (int) $row->get('ID');
        }
        sort($ids);

        return $ids;
    }
}
