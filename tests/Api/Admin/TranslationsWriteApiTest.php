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

namespace Thelia\Tests\Api\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use Thelia\Model\LangQuery;
use Thelia\Test\ApiTestCase;
use Thelia\Test\Trait\ForgetsPooledModels;

/**
 * What a write of the translations leaves in the database, which the answer of the write does not
 * tell: it is built from the values sent.
 */
final class TranslationsWriteApiTest extends ApiTestCase
{
    use ForgetsPooledModels;

    /**
     * @return iterable<string, array{string, string, array<string, mixed>}>
     */
    public static function translatedResources(): iterable
    {
        yield 'attribute' => ['attribute', 'attributes', []];
        yield 'feature' => ['feature', 'features', []];
        yield 'brand' => ['brand', 'brands', ['visible' => true]];
        yield 'category' => ['category', 'categories', ['visible' => true, 'parent' => 0]];
        yield 'folder' => ['folder', 'folders', ['visible' => true, 'parent' => 0]];
        yield 'content' => ['content', 'contents', ['visible' => true]];
        yield 'product' => ['product', 'products', []];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('translatedResources')]
    public function testAPutKeepsTheTranslationsItSendsAndDropsTheOthers(string $kind, string $path, array $body): void
    {
        $token = $this->authenticateAsAdmin();
        $id = $this->translated($kind);
        $uri = '/api/admin/'.$path.'/'.$id;

        if ('product' === $kind) {
            $read = json_decode((string) $this->jsonRequest('GET', $uri, token: $token, format: 'json')->getContent(), true);
            $body = ['ref' => $read['ref'], 'visible' => true, 'taxRule' => $read['taxRule'], 'productCategories' => $read['productCategories'] ?? []];
            self::forgetPooledModels();
        }

        $response = $this->jsonRequest('PUT', $uri, $body + ['i18ns' => ['en_US' => ['title' => 'New EN', 'description' => 'New description', 'chapo' => 'New summary']]], $token, 'json');

        self::assertSame(200, $response->getStatusCode(), $response->getContent());
        self::assertSame(
            ['en_US' => ['title' => 'New EN', 'description' => 'New description', 'chapo' => 'New summary']],
            $this->storedTranslations($kind, $id),
        );
    }

    #[DataProvider('translatedResources')]
    public function testAPatchOfTheTitleKeepsTheOtherTextsOfTheLanguage(string $kind, string $path): void
    {
        $id = $this->translated($kind);

        $response = $this->jsonRequest('PATCH', '/api/admin/'.$path.'/'.$id, ['i18ns' => ['en_US' => ['title' => 'New EN']]], $this->authenticateAsAdmin(), 'merge-patch+json');

        self::assertSame(200, $response->getStatusCode(), $response->getContent());
        self::assertSame(
            [
                'en_US' => ['title' => 'New EN', 'description' => 'Description en_US', 'chapo' => 'Summary en_US'],
                'fr_FR' => ['title' => 'Title fr_FR', 'description' => 'Description fr_FR', 'chapo' => 'Summary fr_FR'],
            ],
            $this->storedTranslations($kind, $id),
        );
    }

    #[DataProvider('translatedResources')]
    public function testAPatchThatLeavesTheTitleOutKeepsIt(string $kind, string $path): void
    {
        $id = $this->translated($kind);
        $uri = '/api/admin/'.$path.'/'.$id;
        $token = $this->authenticateAsAdmin();

        foreach ([['description' => 'New description'], new \stdClass()] as $translation) {
            $response = $this->jsonRequest('PATCH', $uri, ['i18ns' => ['en_US' => $translation]], $token, 'merge-patch+json');

            self::assertSame(200, $response->getStatusCode(), $response->getContent());
            self::forgetPooledModels();
        }

        self::assertSame(
            ['title' => 'Title en_US', 'description' => 'New description', 'chapo' => 'Summary en_US'],
            $this->storedTranslations($kind, $id)['en_US'],
        );
    }

    public function testAPatchEmptiesTheTextItSendsAsNull(): void
    {
        $id = $this->translated('brand');

        $response = $this->jsonRequest('PATCH', '/api/admin/brands/'.$id, ['i18ns' => ['en_US' => ['description' => null]]], $this->authenticateAsAdmin(), 'merge-patch+json');

        self::assertSame(200, $response->getStatusCode(), $response->getContent());
        self::assertSame(
            ['title' => 'Title en_US', 'description' => null, 'chapo' => 'Summary en_US'],
            $this->storedTranslations('brand', $id)['en_US'],
        );
    }

    public function testAPutThatLeavesATitleOutIsAccepted(): void
    {
        $token = $this->authenticateAsAdmin();
        $id = $this->translated('product');
        $uri = '/api/admin/products/'.$id;
        $read = json_decode((string) $this->jsonRequest('GET', $uri, token: $token)->getContent(), true);
        self::forgetPooledModels();
        $read['i18ns']['fr_FR'] = ['description' => 'Nouvelle description'];

        $response = $this->jsonRequest('PUT', $uri, $read, $token);

        self::assertSame(200, $response->getStatusCode(), $response->getContent());
        self::assertSame(['title' => null, 'description' => 'Nouvelle description', 'chapo' => null], $this->storedTranslations('product', $id)['fr_FR']);
    }

    public function testALanguageAddedWithoutItsTitleIsRefused(): void
    {
        $id = $this->translated('product');

        $response = $this->jsonRequest('PATCH', '/api/admin/products/'.$id, ['i18ns' => ['es_ES' => ['description' => 'Descripción']]], $this->authenticateAsAdmin(), 'merge-patch+json');

        self::assertSame(422, $response->getStatusCode(), $response->getContent());
        self::assertStringContainsString('es_ES', (string) $response->getContent());
    }

    public function testAPutOfAProductMissingAnActiveLanguageIsAccepted(): void
    {
        $token = $this->authenticateAsAdmin();
        $id = $this->translated('product');
        $uri = '/api/admin/products/'.$id;
        self::assertGreaterThan(2, LangQuery::create()->filterByActive(1)->count(), 'A language the product is not translated in.');
        $read = json_decode((string) $this->jsonRequest('GET', $uri, token: $token)->getContent(), true);
        self::forgetPooledModels();

        $response = $this->jsonRequest('PUT', $uri, $read, $token);

        self::assertSame(200, $response->getStatusCode(), $response->getContent());
        self::assertSame(['en_US', 'fr_FR'], array_keys($this->storedTranslations('product', $id)));
    }

    private function translated(string $kind): int
    {
        $factory = $this->createFixtureFactory();
        $model = match ($kind) {
            'attribute' => $factory->attribute(),
            'feature' => $factory->feature(),
            'brand' => $factory->brand(),
            'category' => $factory->category(),
            'folder' => $factory->folder(),
            'content' => $factory->content($factory->folder()),
            'product' => $factory->product($factory->category(), $factory->taxRule(), $factory->currency()),
        };

        foreach (['en_US', 'fr_FR'] as $locale) {
            $model->setLocale($locale)->setTitle('Title '.$locale)->setDescription('Description '.$locale)->setChapo('Summary '.$locale);
        }

        $model->save($this->getPropelConnection());
        self::forgetPooledModels();

        return (int) $model->getId();
    }

    /**
     * @return array<string, array{title: ?string, description: ?string, chapo: ?string}>
     */
    private function storedTranslations(string $kind, int $id): array
    {
        $statement = $this->getPropelConnection()->prepare('SELECT locale, title, description, chapo FROM '.$kind.'_i18n WHERE id = ? ORDER BY locale');
        $statement->execute([$id]);

        return $statement->fetchAll(\PDO::FETCH_UNIQUE | \PDO::FETCH_ASSOC);
    }
}
