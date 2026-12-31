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

use PHPUnit\Framework\Attributes\TestWith;
use Thelia\Core\Template\Loop\LoopExecutor;
use Thelia\Model\Category;
use Thelia\Model\CategoryAssociatedContent;
use Thelia\Model\Content;
use Thelia\Model\Product;
use Thelia\Model\ProductAssociatedContent;
use Thelia\Test\IntegrationTestCase;

/**
 * `exclude_product` and `exclude_category` leave out of the `associated-content` loop the
 * contents associated with the products and the categories they name.
 */
final class AssociatedContentLoopExclusionTest extends IntegrationTestCase
{
    #[TestWith(['product', 'exclude_product'])]
    #[TestWith(['product', 'exclude_category'])]
    #[TestWith(['category', 'exclude_product'])]
    #[TestWith(['category', 'exclude_category'])]
    public function testAContentOfTheExcludedRowIsLeftOut(string $owner, string $exclusion): void
    {
        $factory = $this->createFixtureFactory();
        $folder = $factory->folder();
        $category = $factory->category();
        $product = static fn (): Product => $factory->product($category, $factory->taxRule(), $factory->currency());

        $owned = 'product' === $owner ? $product() : $factory->category();
        $excluded = 'exclude_product' === $exclusion ? $product() : $factory->category();
        $withoutContent = 'exclude_product' === $exclusion ? $product() : $factory->category();

        $kept = $factory->content($folder);
        $shared = $factory->content($folder);

        $this->associate($owned, $kept);
        $this->associate($owned, $shared);
        $this->associate($excluded, $shared);

        $both = [(int) $kept->getId(), (int) $shared->getId()];

        self::assertSame($both, $this->contentsOf([$owner => $owned->getId()]));
        self::assertSame([$both[0]], $this->contentsOf([$owner => $owned->getId(), $exclusion => $excluded->getId()]));
        self::assertSame($both, $this->contentsOf([$owner => $owned->getId(), $exclusion => $withoutContent->getId()]));
    }

    private function associate(Product|Category $owner, Content $content): void
    {
        ($owner instanceof Product
            ? (new ProductAssociatedContent())->setProductId($owner->getId())
            : (new CategoryAssociatedContent())->setCategoryId($owner->getId())->setPosition((int) $content->getId())
        )->setContentId($content->getId())->save($this->getPropelConnection());
    }

    /**
     * @return list<int>
     */
    private function contentsOf(array $arguments): array
    {
        $found = [];

        foreach ($this->getService(LoopExecutor::class)->execute('associated-content', $arguments) as $row) {
            $found[] = (int) $row->get('CONTENT_ID');
        }

        return $found;
    }
}
