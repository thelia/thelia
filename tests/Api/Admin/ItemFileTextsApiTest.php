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

use Thelia\Model\BrandDocument;
use Thelia\Model\BrandDocumentQuery;
use Thelia\Model\CategoryImage;
use Thelia\Model\CategoryImageQuery;
use Thelia\Model\Map\BrandDocumentI18nTableMap;
use Thelia\Model\Map\CategoryImageI18nTableMap;
use Thelia\Test\ApiTestCase;

/**
 * The texts of a file are answered by the read, so that writing back what was read keeps them.
 */
final class ItemFileTextsApiTest extends ApiTestCase
{
    public function testTheTextsOfACategoryImageAreReadAndKeptByWritingThemBack(): void
    {
        $category = $this->createFixtureFactory()->category();
        $image = (new CategoryImage())
            ->setCategoryId($category->getId())
            ->setLocale('en_US')
            ->setTitle('Shelf')
            ->setAlt('A shelf of bags')
            ->setVisible(1)
            ->setPosition(1)
            ->setFile('shelf.png');
        $image->save();
        $token = $this->authenticateAsAdmin();
        $url = '/api/admin/category_images/'.$image->getId();

        $texts = json_decode((string) $this->jsonRequest('GET', $url, token: $token)->getContent(), true)['i18ns']['en_US'];
        self::assertSame('Shelf', $texts['title'] ?? null);
        self::assertSame('A shelf of bags', $texts['alt'] ?? null);

        $response = $this->jsonRequest('PATCH', $url, ['i18ns' => ['en_US' => $texts]], $token, 'merge-patch+json');

        self::assertJsonResponseSuccessful($response);
        CategoryImageI18nTableMap::clearInstancePool();
        $reloaded = CategoryImageQuery::create()->findPk($image->getId());
        self::assertSame('Shelf', $reloaded?->setLocale('en_US')->getTitle());
        self::assertSame('A shelf of bags', $reloaded?->setLocale('en_US')->getAlt());
    }

    public function testTheTextsOfABrandDocumentAreRead(): void
    {
        $brand = $this->createFixtureFactory()->brand();
        $document = (new BrandDocument())
            ->setBrandId($brand->getId())
            ->setLocale('en_US')
            ->setTitle('Care guide')
            ->setChapo('How to keep it')
            ->setVisible(1)
            ->setPosition(1)
            ->setFile('care.pdf');
        $document->save();
        BrandDocumentI18nTableMap::clearInstancePool();

        $response = $this->jsonRequest('GET', '/api/admin/brand_documents/'.$document->getId(), token: $this->authenticateAsAdmin());

        self::assertJsonResponseSuccessful($response);
        $texts = json_decode((string) $response->getContent(), true)['i18ns']['en_US'];
        self::assertSame('Care guide', $texts['title'] ?? null);
        self::assertSame('How to keep it', $texts['chapo'] ?? null);
        self::assertNotNull(BrandDocumentQuery::create()->findPk($document->getId()));
    }
}
