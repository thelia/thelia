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

namespace Thelia\Tests\Api\Front;

use PHPUnit\Framework\Attributes\DataProvider;
use Thelia\Model\Brand;
use Thelia\Model\CartItemQuery;
use Thelia\Model\Category;
use Thelia\Model\CategoryDocument;
use Thelia\Model\CategoryImage;
use Thelia\Model\Customer;
use Thelia\Model\Product;
use Thelia\Model\ProductAssociatedContent;
use Thelia\Model\ProductDocument;
use Thelia\Model\ProductSaleElementsProductImage;
use Thelia\Test\ApiTestCase;
use Thelia\Test\FixtureFactory;

/**
 * The public API serves the products, the categories and the brands that are online, with what
 * hangs from them; the admin API reads every state, and a customer
 * keeps their cart and their orders whatever the shop took offline since.
 */
final class OfflineCatalogApiTest extends ApiTestCase
{
    private FixtureFactory $factory;

    private Category $onlineCategory;

    private Category $offlineCategory;

    private Brand $onlineBrand;

    private Brand $offlineBrand;

    private Product $online;

    private Product $offline;

    protected function setUp(): void
    {
        parent::setUp();

        $this->factory = $this->createFixtureFactory();
        $this->onlineCategory = $this->factory->category();
        $this->offlineCategory = $this->factory->category(['visible' => 0]);
        $this->onlineBrand = $this->factory->brand();
        $this->offlineBrand = $this->factory->brand(['visible' => 0]);
        $this->online = $this->productOf($this->onlineCategory, $this->onlineBrand);
        $this->offline = $this->productOf($this->onlineCategory, $this->onlineBrand, ['visible' => 0]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function endpoints(): iterable
    {
        yield 'products' => ['products'];
        yield 'categories' => ['categories'];
        yield 'brands' => ['brands'];
    }

    #[DataProvider('endpoints')]
    public function testARowTakenOfflineIsNotOnTheFrontApi(string $endpoint): void
    {
        [$online, $offline] = match ($endpoint) {
            'products' => [$this->online, $this->offline],
            'categories' => [$this->onlineCategory, $this->offlineCategory],
            'brands' => [$this->onlineBrand, $this->offlineBrand],
        };

        self::assertSame(404, $this->statusOf('/api/front/'.$endpoint.'/'.$offline->getId()));
        self::assertSame(200, $this->statusOf('/api/front/'.$endpoint.'/'.$online->getId()));

        $ids = $this->idsOf('/api/front/'.$endpoint);
        self::assertNotContains((int) $offline->getId(), $ids);
        self::assertContains((int) $online->getId(), $ids);

        // The filter is the caller's, the rule is the shop's.
        self::assertSame([], $this->idsOf('/api/front/'.$endpoint.'?visible=false'));
        self::assertSame([], $this->idsOf('/api/front/'.$endpoint.'?id='.$offline->getId()));
        self::assertContains((int) $online->getId(), $this->idsOf('/api/front/'.$endpoint.'?visible=true'));
    }

    public function testASignedInCustomerReadsNoMoreThanAVisitor(): void
    {
        $token = $this->authenticateAsCustomer($this->customer());

        self::assertSame(404, $this->statusOf('/api/front/products/'.$this->offline->getId(), $token));
        self::assertSame([], $this->idsOf('/api/front/products?visible=false', $token));
    }

    #[DataProvider('endpoints')]
    public function testTheAdminApiReadsEveryState(string $endpoint): void
    {
        $offline = match ($endpoint) {
            'products' => $this->offline,
            'categories' => $this->offlineCategory,
            'brands' => $this->offlineBrand,
        };
        $token = $this->authenticateAsAdmin();

        self::assertSame(200, $this->statusOf('/api/admin/'.$endpoint.'/'.$offline->getId(), $token));
        self::assertContains((int) $offline->getId(), $this->idsOf('/api/admin/'.$endpoint, $token));
        self::assertContains((int) $offline->getId(), $this->idsOf('/api/admin/'.$endpoint.'?visible=false', $token));
    }

    public function testWhatHangsFromAnOfflineProductFollowsIt(): void
    {
        $ofOffline = $this->urisHangingFrom($this->offline);
        $ofOnline = $this->urisHangingFrom($this->online);

        foreach ($ofOffline as $name => $uri) {
            self::assertSame(404, $this->statusOf($uri), $name);
            self::assertSame(200, $this->statusOf($ofOnline[$name]), $name.' of the online product');
        }

        foreach (['product_sale_elements', 'product_images', 'product_documents', 'feature_products', 'product_sale_elements_product_image'] as $endpoint) {
            $ids = $this->idsOf('/api/front/'.$endpoint);
            self::assertNotContains((int) basename($ofOffline[$endpoint]), $ids, $endpoint);
            self::assertContains((int) basename($ofOnline[$endpoint]), $ids, $endpoint);
        }

        self::assertSame(404, $this->statusOf($ofOffline['product_images'].'/file'));
    }

    public function testTheImagesAndTheDocumentsOfAnOfflineCategoryFollowIt(): void
    {
        foreach ([[$this->offlineCategory, 404], [$this->onlineCategory, 200]] as [$category, $status]) {
            $image = new CategoryImage();
            $image->setCategoryId($category->getId())->setFile('none.png')->setVisible(1)->save($this->getPropelConnection());
            $document = new CategoryDocument();
            $document->setCategoryId($category->getId())->setFile('none.pdf')->setVisible(1)->save($this->getPropelConnection());

            self::assertSame($status, $this->statusOf('/api/front/category_images/'.$image->getId()));
            self::assertSame($status, $this->statusOf('/api/front/category_documents/'.$document->getId()));
        }
    }

    /**
     * The rule of the category page: the parents are not asked.
     */
    public function testAnOnlineCategoryUnderAnOfflineOneStaysReachable(): void
    {
        $child = $this->factory->category(['parent' => $this->offlineCategory->getId()]);

        self::assertSame(200, $this->statusOf('/api/front/categories/'.$child->getId()));
        self::assertContains((int) $child->getId(), $this->idsOf('/api/front/categories'));
    }

    public function testAnOnlineProductDoesNotNameTheOfflineCategoryAndBrandItIsIn(): void
    {
        $product = $this->productOf($this->onlineCategory, $this->offlineBrand);
        $this->factory->productCategory($product, $this->offlineCategory);
        $product->getDefaultSaleElements()->setManufacturerBrandId($this->offlineBrand->getId())->save($this->getPropelConnection());

        $data = $this->read('/api/front/products/'.$product->getId());
        self::assertSame([(int) $this->onlineCategory->getId()], array_map(static fn (array $link): int => $link['category']['id'], $data['productCategories']));
        self::assertNull($data['brand'] ?? null);
        self::assertNull($data['productSaleElements'][0]['manufacturerBrand'] ?? null);

        $listed = $this->read('/api/front/products?id='.$product->getId())['hydra:member'][0];
        self::assertCount(1, $listed['productCategories']);

        self::assertSame(404, $this->statusOf('/api/front/product_categories/'.$product->getId().'/categories/'.$this->offlineCategory->getId()));
        self::assertSame(200, $this->statusOf('/api/front/product_categories/'.$product->getId().'/categories/'.$this->onlineCategory->getId()));
        self::assertNotNull($this->read('/api/front/products/'.$this->online->getId())['brand'] ?? null, 'an online brand is still named');
    }

    public function testAFilterThatNamesAnOfflineRowFindsNothing(): void
    {
        $filed = $this->productOf($this->offlineCategory, $this->offlineBrand);

        self::assertSame(200, $this->statusOf('/api/front/products/'.$filed->getId()), 'the product itself is online');
        self::assertSame([], $this->idsOf('/api/front/products?productCategories.category.id='.$this->offlineCategory->getId()));
        self::assertSame([], $this->idsOf('/api/front/products?brand.id='.$this->offlineBrand->getId()));
        self::assertSame([], $this->idsOf('/api/front/products?tfilters[category][]='.$this->offlineCategory->getId()));
        self::assertSame([], $this->idsOf('/api/front/products?tfilters[brand][]='.$this->offlineBrand->getId()));
        self::assertSame([], $this->idsOf('/api/front/brands?products.id='.$this->offline->getId()));

        $online = [(int) $this->online->getId()];
        self::assertSame($online, $this->idsOf('/api/front/products?productCategories.category.id='.$this->onlineCategory->getId()));
        self::assertSame($online, $this->idsOf('/api/front/products?depth=2&productCategories.category.id='.$this->onlineCategory->getId()));
        self::assertSame($online, $this->idsOf('/api/front/products?brand.id='.$this->onlineBrand->getId()));
        self::assertSame($online, $this->idsOf('/api/front/products?tfilters[category][]='.$this->onlineCategory->getId()));
        self::assertSame($online, $this->idsOf('/api/front/products?tfilters[brand][]='.$this->onlineBrand->getId()));
        self::assertSame([(int) $this->onlineBrand->getId()], $this->idsOf('/api/front/brands?products.id='.$this->online->getId()));
    }

    /**
     * An online category stays reachable under an offline one, from its parent too.
     */
    public function testTheOnlineChildrenOfAnOfflineCategoryAreFoundFromIt(): void
    {
        $offlineId = $this->offlineCategory->getId();
        $child = $this->factory->category(['parent' => $offlineId]);
        $this->factory->category(['parent' => $offlineId, 'visible' => 0]);
        $this->productOf($this->offlineCategory, $this->onlineBrand);
        $inChild = [(int) $this->productOf($child, $this->onlineBrand)->getId()];

        self::assertSame([(int) $child->getId()], $this->idsOf('/api/front/categories?parent='.$offlineId));
        self::assertSame($inChild, $this->idsOf('/api/front/products?depth=2&productCategories.category.id='.$offlineId));
        self::assertSame($inChild, $this->idsOf('/api/front/products?category_depth=2&tfilters[category][]='.$offlineId));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function emptySelections(): iterable
    {
        yield 'category facet, list' => ['tfilters[category][]='];
        yield 'category facet, value' => ['tfilters[category]='];
        yield 'category facet, nested list' => ['tfilters[category][category][]='];
        yield 'brand facet, list' => ['tfilters[brand][]='];
        yield 'brand facet, value' => ['tfilters[brand]='];
        yield 'category facet, separator alone' => ['tfilters[category]=,'];
        yield 'both facets' => ['tfilters[category][]=&tfilters[brand][]='];
    }

    #[DataProvider('emptySelections')]
    public function testAFacetEmptiedNarrowsNothing(string $selection): void
    {
        $unbranded = $this->factory->product($this->onlineCategory, $this->factory->taxRule(), $this->factory->currency());

        self::assertEqualsCanonicalizing([(int) $this->online->getId(), (int) $unbranded->getId()], $this->idsOf('/api/front/products?'.$selection));
    }

    public function testAnExclusionThatNamesAnOfflineCategoryExcludesNothing(): void
    {
        $this->factory->productCategory($this->online, $this->offlineCategory);
        $elsewhere = $this->productOf($this->factory->category(), $this->onlineBrand);
        $both = [(int) $this->online->getId(), (int) $elsewhere->getId()];
        $excluding = static fn (Category ...$categories): string => '?not_in[productCategories.category.id]='.json_encode(array_map(static fn (Category $category): int => (int) $category->getId(), $categories));

        self::assertEqualsCanonicalizing($both, $this->idsOf('/api/front/products'.$excluding($this->offlineCategory)));
        self::assertSame([(int) $elsewhere->getId()], $this->idsOf('/api/front/products'.$excluding($this->offlineCategory, $this->onlineCategory)));
        self::assertNotContains((int) $this->online->getId(), $this->idsOf('/api/admin/products'.$excluding($this->offlineCategory), $this->authenticateAsAdmin()));
    }

    public function testASaleListsItsOnlineProducts(): void
    {
        $sale = $this->factory->sale(['active' => true]);
        $this->factory->saleProduct($sale, $this->online);
        $this->factory->saleProduct($sale, $this->offline);
        $online = [(int) $this->online->getId()];
        $productIdsOf = fn (string $uri, ?string $token = null): array => array_column($this->read($uri, $token)['hydra:member'], 'productIds', 'id')[$sale->getId()];

        self::assertSame($online, $this->read('/api/front/sales/'.$sale->getId())['productIds']);
        self::assertSame($online, $productIdsOf('/api/front/sales'));

        $token = $this->authenticateAsAdmin();
        $all = [(int) $this->online->getId(), (int) $this->offline->getId()];
        self::assertEqualsCanonicalizing($all, $this->read('/api/admin/sales/'.$sale->getId(), $token)['productIds']);
        self::assertEqualsCanonicalizing($all, $productIdsOf('/api/admin/sales', $token));
    }

    public function testTheFacetsOfAnOfflineRowAreEmpty(): void
    {
        $template = $this->factory->template()->getId();
        $this->offlineCategory->setDefaultTemplateId($template)->save($this->getPropelConnection());
        $this->onlineCategory->setDefaultTemplateId($template)->save($this->getPropelConnection());
        $this->productOf($this->offlineCategory, $this->onlineBrand);
        $this->productOf($this->onlineCategory, $this->offlineBrand);
        $brandId = $this->offlineBrand->getId();

        self::assertSame([], $this->facets('tfilters[category][]='.$this->offlineCategory->getId()));
        self::assertSame([], $this->facets('tfilters[brand][]='.$brandId));
        self::assertSame([], $this->facets('scope[brand]='.$brandId));
        self::assertSame([], $this->facets('scope[brand]='.$brandId.'&tfilters[brand][]='.$brandId));

        self::assertNotSame([], $this->facets('tfilters[category][]='.$this->onlineCategory->getId()));
        self::assertNotSame([], $this->facets('tfilters[brand][]='.$this->onlineBrand->getId()));
        self::assertNotSame([], $this->facets('scope[brand]='.$this->onlineBrand->getId()));
    }

    public function testTheFacetsDescribeWhatIsOnline(): void
    {
        // Without a template on the category there is no facet at all.
        $this->onlineCategory->setDefaultTemplateId($this->factory->template()->getId())->save($this->getPropelConnection());
        $this->productOf($this->onlineCategory, $this->offlineBrand);
        $this->productOf($this->onlineCategory, $this->factory->brand(['title' => 'Of an offline product']), ['visible' => 0]);

        foreach (['', '&visible=false'] as $visible) {
            $facets = $this->facets('tfilters[category][]='.$this->onlineCategory->getId().$visible);
            $brands = [];
            foreach ($facets as $facet) {
                if ('brand' === $facet['type']) {
                    $brands = array_column($facet['values'], 'id');
                }
            }

            self::assertSame([(int) $this->onlineBrand->getId()], $brands);
        }
    }

    public function testTheCartKeepsAndChangesTheLineOfAProductTakenOffline(): void
    {
        $customer = $this->customer();
        $line = $this->factory->cartItem($this->factory->cart($customer), $this->online);
        $token = $this->authenticateAsCustomer($customer);
        $before = $this->read('/api/front/cart_items/'.$line->getId(), $token);

        $this->online->setVisible(0)->save($this->getPropelConnection());

        $after = $this->read('/api/front/cart_items/'.$line->getId(), $token);
        self::assertSame($before['product']['id'], $after['product']['id']);
        self::assertSame($before['productSaleElements'], $after['productSaleElements']);

        self::assertSame(200, $this->jsonRequest('PUT', '/api/front/cart_items/'.$line->getId(), ['quantity' => 2], $token)->getStatusCode());
        self::assertSame(200, $this->jsonRequest('PUT', '/api/front/cart_items/'.$line->getId(), [
            'quantity' => 3,
            'productSaleElements' => '/api/front/product_sale_elements/'.$this->online->getDefaultSaleElements()->getId(),
        ], $token)->getStatusCode(), 'the line sent back whole');
        self::assertSame(204, $this->jsonRequest('DELETE', '/api/front/cart_items/'.$line->getId(), token: $token)->getStatusCode());
        self::assertNull(CartItemQuery::create()->findPk($line->getId()));
    }

    public function testTheOrderOfAProductTakenOfflineReadsAsBefore(): void
    {
        $customer = $this->customer();
        $order = $this->factory->order($customer);
        $this->factory->orderProduct($order, [
            'productRef' => $this->online->getRef(),
            'productSaleElementsId' => $this->online->getDefaultSaleElements()->getId(),
        ]);
        $token = $this->authenticateAsCustomer($customer);
        $before = $this->read('/api/front/account/orders/'.$order->getId(), $token);

        $this->online->setVisible(0)->save($this->getPropelConnection());

        self::assertNotEmpty($before['orderProducts']);
        self::assertSame($before['orderProducts'], $this->read('/api/front/account/orders/'.$order->getId(), $token)['orderProducts']);
    }

    /**
     * @return array<string, string>
     */
    private function urisHangingFrom(Product $product): array
    {
        $saleElements = $product->getDefaultSaleElements();
        $connection = $this->getPropelConnection();
        $attributeAv = $this->factory->attributeAv($this->factory->attribute());
        $this->factory->attributeCombination($saleElements, $attributeAv);
        $image = $this->factory->productImage($product);
        $imageLink = new ProductSaleElementsProductImage();
        $imageLink->setProductSaleElementsId($saleElements->getId())->setProductImageId($image->getId())->save($connection);
        $document = new ProductDocument();
        $document->setProductId($product->getId())->setFile('none.pdf')->setVisible(1)->save($connection);
        $content = new ProductAssociatedContent();
        $content->setProductId($product->getId())->setContentId($this->factory->content($this->factory->folder())->getId())->setPosition(1)->save($connection);

        return [
            'product_sale_elements' => '/api/front/product_sale_elements/'.$saleElements->getId(),
            'product_prices' => '/api/front/product_prices/'.$saleElements->getId().'/currencies/'.$this->factory->currency()->getId(),
            'attribute_combinations' => '/api/front/attribute_combinations/'.$saleElements->getId().'/attribute_av/'.$attributeAv->getId(),
            'product_images' => '/api/front/product_images/'.$image->getId(),
            'product_documents' => '/api/front/product_documents/'.$document->getId(),
            'product_sale_elements_product_image' => '/api/front/product_sale_elements_product_image/'.$imageLink->getId(),
            'feature_products' => '/api/front/feature_products/'.$this->factory->featureProduct($product, $this->factory->featureAv($this->factory->feature()))->getId(),
            'product_associated_contents' => '/api/front/product_associated_contents/'.$content->getId(),
            'product_categories' => '/api/front/product_categories/'.$product->getId().'/categories/'.$this->onlineCategory->getId(),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function facets(string $query): array
    {
        $response = $this->jsonRequest('GET', '/api/front/tfilters/products?'.$query, format: 'json');
        self::assertSame(200, $response->getStatusCode());

        return json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function productOf(Category $category, Brand $brand, array $overrides = []): Product
    {
        $product = $this->factory->product($category, $this->factory->taxRule(), $this->factory->currency(), $overrides + ['baseQuantity' => 100, 'title' => 'Of the catalog']);
        $product->setBrandId($brand->getId())->save($this->getPropelConnection());

        return $product;
    }

    private function customer(): Customer
    {
        return $this->factory->customer($this->factory->customerTitle(), ['password' => 'password']);
    }

    private function statusOf(string $uri, ?string $token = null): int
    {
        return $this->jsonRequest('GET', $uri, token: $token)->getStatusCode();
    }

    /**
     * @return array<string, mixed>
     */
    private function read(string $uri, ?string $token = null): array
    {
        $response = $this->jsonRequest('GET', $uri, token: $token);
        self::assertJsonResponseSuccessful($response);

        return json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    /**
     * @return list<int>
     */
    private function idsOf(string $uri, ?string $token = null): array
    {
        $payload = $this->read($uri.(str_contains($uri, '?') ? '&' : '?').'itemsPerPage=500', $token);

        return array_map(static fn (array $member): int => (int) $member['id'], $payload['hydra:member']);
    }
}
