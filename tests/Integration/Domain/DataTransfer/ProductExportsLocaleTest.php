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

namespace Thelia\Tests\Integration\Domain\DataTransfer;

use Symfony\Component\Filesystem\Filesystem;
use Thelia\Domain\DataTransfer\Export\AbstractExport;
use Thelia\Domain\DataTransfer\Export\Type\ProductPricesExport;
use Thelia\Domain\DataTransfer\Export\Type\ProductSEOExport;
use Thelia\Model\Lang;
use Thelia\Model\Product;
use Thelia\Model\RewritingUrl;
use Thelia\Model\RewritingUrlQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;

/**
 * The product exports write one row per line in the language they are asked in, whatever
 * other translations or URLs the product holds.
 */
final class ProductExportsLocaleTest extends IntegrationTestCase
{
    private FixtureFactory $factory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->factory = $this->createFixtureFactory();

        // getDataJsonCache() writes its row cache there without creating it.
        (new Filesystem())->mkdir(THELIA_CACHE_DIR.'export');
    }

    public function testThePricesExportWritesACombinationOnceWithTheTitleOfTheChosenLanguage(): void
    {
        $product = $this->translatedProduct();
        $combination = $this->factory->productSaleElement($product);

        $rows = array_values(array_filter(
            $this->rawRows(new ProductPricesExport()),
            static fn (array $row): bool => (int) ($row['product_sale_elements_id'] ?? 0) === $combination->getId(),
        ));

        self::assertCount(1, $rows, 'A combination must appear once per currency, not once per product translation.');
        self::assertSame('English title', $rows[0]['product_i18n_title']);
    }

    public function testTheSeoExportWritesAProductOnceWithItsCurrentUrlInTheChosenLanguage(): void
    {
        $product = $this->translatedProduct();
        // Saving the translations gave the product a current URL in each language.
        $current = RewritingUrlQuery::create()
            ->filterByView($product->getRewrittenUrlViewName())
            ->filterByViewId($product->getId())
            ->filterByViewLocale('en_US')
            ->findOne($this->getPropelConnection());
        self::assertNotNull($current);
        $this->rewrite($product, 'en_US', 'english-old-url.html', $current->getId());

        $rows = array_values(array_filter(
            $this->rawRows(new ProductSEOExport()),
            static fn (array $row): bool => (int) ($row['product_id'] ?? 0) === $product->getId(),
        ));

        self::assertCount(1, $rows, 'A product must appear once.');
        self::assertSame($current->getUrl(), $rows[0]['rewriting_url_url']);
    }

    private function translatedProduct(): Product
    {
        $product = $this->factory->product(
            $this->factory->category(),
            $this->factory->taxRule(),
            $this->factory->currency(),
            ['title' => 'English title', 'locale' => 'en_US'],
        );
        $product->setLocale('fr_FR')->setTitle('Titre francais')->save($this->getPropelConnection());

        return $product;
    }

    private function rewrite(Product $product, string $locale, string $url, ?int $redirectedTo = null): RewritingUrl
    {
        $rewriting = new RewritingUrl();
        $rewriting
            ->setUrl($url)
            ->setView($product->getRewrittenUrlViewName())
            ->setViewId((string) $product->getId())
            ->setViewLocale($locale)
            ->setRedirected($redirectedTo)
            ->save($this->getPropelConnection());

        return $rewriting;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rawRows(AbstractExport $export): array
    {
        $english = Lang::getDefaultLanguage();
        self::assertSame('en_US', $english->getLocale(), 'The fixtures assume an English default language.');
        $export->setLang($english);

        $rows = [];
        foreach ($export as $row) {
            $rows[] = $row;
        }

        return $rows;
    }
}
