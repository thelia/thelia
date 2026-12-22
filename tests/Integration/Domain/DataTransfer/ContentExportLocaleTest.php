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

use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Filesystem\Filesystem;
use Thelia\Domain\DataTransfer\Export\Type\ContentExport;
use Thelia\Model\Content;
use Thelia\Model\LangQuery;
use Thelia\Model\RewritingUrl;
use Thelia\Model\RewritingUrlQuery;
use Thelia\Test\IntegrationTestCase;

final class ContentExportLocaleTest extends IntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // getDataJsonCache() writes its row cache there without creating it.
        (new Filesystem())->mkdir(THELIA_CACHE_DIR.'export');
    }

    #[TestWith(['en_US', 'English title'])]
    #[TestWith(['fr_FR', 'Titre français'])]
    public function testAContentIsWrittenOnceWithItsCurrentUrlInTheLanguageOfTheExport(string $locale, string $title): void
    {
        $factory = $this->createFixtureFactory();
        $content = $factory->content($factory->folder(), ['title' => 'English title', 'locale' => 'en_US']);
        $content->setLocale('fr_FR')->setTitle('Titre français')->save($this->getPropelConnection());
        $current = $this->currentUrl($content, $locale);

        // An address the content no longer uses, in the same language: it leads to the current one.
        (new RewritingUrl())
            ->setUrl('0-former-address-'.$locale.'.html')
            ->setView($content->getRewrittenUrlViewName())
            ->setViewId((string) $content->getId())
            ->setViewLocale($locale)
            ->setRedirected($current->getId())
            ->save($this->getPropelConnection());

        $rows = $this->rowsOf($content, $locale);

        self::assertCount(1, $rows);
        self::assertSame($title, $rows[0]['content_i18n_title']);
        self::assertSame($current->getUrl(), $rows[0]['rewriting_url_url']);
    }

    private function currentUrl(Content $content, string $locale): RewritingUrl
    {
        $url = RewritingUrlQuery::create()
            ->filterByView($content->getRewrittenUrlViewName())
            ->filterByViewId($content->getId())
            ->filterByViewLocale($locale)
            ->filterByRedirected(null)
            ->findOne($this->getPropelConnection());
        self::assertNotNull($url);

        return $url;
    }

    /** @return list<array<string, mixed>> */
    private function rowsOf(Content $content, string $locale): array
    {
        $language = LangQuery::create()->findOneByLocale($locale);
        self::assertNotNull($language);
        $export = new ContentExport();
        $export->setLang($language);

        $rows = [];
        foreach ($export as $row) {
            if ((int) ($row['content_id'] ?? 0) === $content->getId()) {
                $rows[] = $row;
            }
        }

        return $rows;
    }
}
