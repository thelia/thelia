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

namespace Thelia\Tests\Api\Filter;

use Thelia\Model\Category;
use Thelia\Test\ApiTestCase;

/**
 * What the filters of the category collection keep, and in which order, through real requests.
 *
 * A parent category holds three children: two visible (positions 30 and 10), one hidden (20).
 * Every request is narrowed to that parent, so what is read is the filter and not the rest of the
 * catalogue.
 */
final class CategoryFilterApiTest extends ApiTestCase
{
    private string $token;

    private Category $parent;

    /** @var array<string, int> */
    private array $children = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->token = $this->authenticateAsAdmin();
        $factory = $this->createFixtureFactory();

        $this->parent = $factory->category();

        foreach (['first' => [30, 1], 'second' => [10, 1], 'hidden' => [20, 0]] as $name => [$position, $visible]) {
            $child = $factory->category(['parent' => $this->parent->getId(), 'visible' => $visible]);
            // A new category is put last among its siblings: its position is set once it exists.
            $child->setPosition($position)->save($this->getPropelConnection());
            $this->children[$name] = (int) $child->getId();
        }
    }

    public function testTheParentKeepsItsChildrenInTheOrderAsked(): void
    {
        self::assertSame([$this->children['second'], $this->children['hidden'], $this->children['first']], $this->ids('order[position]=asc'));
        self::assertSame([$this->children['first'], $this->children['hidden'], $this->children['second']], $this->ids('order[position]=desc'));
    }

    public function testSearchKeepsTheValuesGivenAloneOrAsAList(): void
    {
        self::assertSame([$this->children['first']], $this->ids('id='.$this->children['first']));
        self::assertSame([$this->children['second'], $this->children['first']], $this->ids('id[]='.$this->children['first'].'&id[]='.$this->children['second'].'&order[position]=asc'));
        self::assertSame(
            [$this->children['second'], $this->children['hidden'], $this->children['first']],
            $this->ids('order[position]=asc', 'parent[]='.$this->parent->getId().'&parent[]=999999'),
        );
    }

    public function testBooleanKeepsTheVisibleChildren(): void
    {
        self::assertSame([$this->children['second'], $this->children['first']], $this->ids('visible=true&order[position]=asc'));
        self::assertSame([$this->children['hidden']], $this->ids('visible=false'));
    }

    public function testNotInLeavesTheValuesOut(): void
    {
        self::assertSame([$this->children['second'], $this->children['first']], $this->ids('not_in[id][]='.$this->children['hidden'].'&order[position]=asc'));
        self::assertSame([], $this->ids('not_in[parent][]='.$this->parent->getId()));
    }

    /**
     * @return list<int>
     */
    private function ids(string $query, ?string $parent = null): array
    {
        $uri = '/api/admin/categories?'.($parent ?? 'parent='.$this->parent->getId()).'&'.$query;
        $response = $this->jsonRequest('GET', $uri, token: $this->token);

        self::assertSame(200, $response->getStatusCode(), $uri.' '.$response->getContent());

        return array_column(json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR)['hydra:member'], 'id');
    }
}
