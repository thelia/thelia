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
use Thelia\Model\AttributeTemplate;
use Thelia\Model\FeatureTemplate;
use Thelia\Model\Product;
use Thelia\Test\IntegrationTestCase;

/**
 * The attributes and the features of a product come from its template: a product that has
 * none, or that does not exist, has no attribute and no feature.
 */
final class ProductWithoutTemplateLoopTest extends IntegrationTestCase
{
    #[TestWith(['attribute', false])]
    #[TestWith(['attribute', true])]
    #[TestWith(['feature', false])]
    #[TestWith(['feature', true])]
    public function testAProductWithoutTemplateHasNoRow(string $loop, bool $backendContext): void
    {
        $factory = $this->createFixtureFactory();
        $factory->attribute();
        $factory->feature();
        $product = $this->product();

        self::assertSame([], $this->read($loop, ['product' => $product->getId(), 'backend_context' => $backendContext]));
        self::assertSame([], $this->read($loop, ['product' => \PHP_INT_MAX, 'backend_context' => $backendContext]));
        self::assertSame(0, $this->getService(LoopExecutor::class)->count($loop, ['product' => $product->getId(), 'backend_context' => $backendContext]));
    }

    #[TestWith(['attribute'])]
    #[TestWith(['feature'])]
    public function testTheTemplateOfAnotherProductOrOfTheCallStillGivesItsRows(string $loop): void
    {
        $factory = $this->createFixtureFactory();
        $template = $factory->template();

        if ('attribute' === $loop) {
            $row = $factory->attribute();
            (new AttributeTemplate())->setTemplateId($template->getId())->setAttributeId($row->getId())->save($this->getPropelConnection());
        } else {
            $row = $factory->feature();
            (new FeatureTemplate())->setTemplateId($template->getId())->setFeatureId($row->getId())->save($this->getPropelConnection());
        }

        $without = $this->product();
        $with = $this->product();
        $with->setTemplateId($template->getId())->save($this->getPropelConnection());

        $expected = [(int) $row->getId()];
        self::assertSame($expected, $this->read($loop, ['product' => $without->getId().','.$with->getId(), 'backend_context' => true]));
        self::assertSame($expected, $this->read($loop, ['product' => $without->getId(), 'template' => $template->getId(), 'backend_context' => true]));
        self::assertContains($expected[0], $this->read($loop, ['backend_context' => true]));
    }

    private function product(): Product
    {
        $factory = $this->createFixtureFactory();

        return $factory->product($factory->category(), $factory->taxRule(), $factory->currency());
    }

    /**
     * @return list<int>
     */
    private function read(string $loop, array $arguments): array
    {
        $found = [];

        foreach ($this->getService(LoopExecutor::class)->execute($loop, $arguments) as $row) {
            $found[] = (int) $row->get('ID');
        }

        return $found;
    }
}
