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

namespace Thelia\Tests\Integration\Api;

use Thelia\Api\Service\DataAccess\DataAccessService;
use Thelia\Test\IntegrationTestCase;
use Thelia\Tests\Support\Trait\CreatesTestFiles;

/**
 * The pages of a theme read the images through resources(), hidden or not: the rule of the
 * public API (HiddenFileApiTest) does not reach the reads a template makes.
 */
final class HiddenFileInProcessReadTest extends IntegrationTestCase
{
    use CreatesTestFiles;

    protected function tearDown(): void
    {
        $this->cleanUpTestFiles();

        parent::tearDown();
    }

    public function testATemplateStillReadsAHiddenImage(): void
    {
        $factory = $this->createFixtureFactory();
        $product = $factory->product($factory->category(), $factory->taxRule(), $factory->currency());
        $image = $factory->productImage($product, ['visible' => 0]);
        $this->trackFileForCleanup($image->getUploadDir().DS.$image->getFile());
        $id = (int) $image->getId();

        self::assertSame($id, $this->read('/api/front/product_images/'.$id)['id']);
        self::assertSame([$id], array_column($this->read('/api/front/product_images', ['product.id' => (int) $product->getId()]), 'id'));
    }

    /**
     * @param array<string, mixed> $parameters
     *
     * @return array<mixed>
     */
    private function read(string $path, array $parameters = []): array
    {
        return (array) $this->getService(DataAccessService::class)->resources($path, $parameters);
    }
}
