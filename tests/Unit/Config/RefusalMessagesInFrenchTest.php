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

namespace Thelia\Tests\Unit\Config;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Thelia\Domain\Company\CompanyPermission;

/**
 * The refusals of the companies, the returns, the quotes, the order approvals, the payment on
 * account, the price rules and the purchasing are read by a buyer or a merchant: the catalogues
 * of the core word each of them, with the same placeholders.
 */
final class RefusalMessagesInFrenchTest extends TestCase
{
    /** The exceptions whose message is a key of the catalogue, whole or once its label is filled in. */
    private const string THROWN = '/(?:new (?:self|ReturnNotAllowedException|InvalidCompanyDataException|InvalidCatalogPriceRuleException|PriceListImportException|InvalidSupplierDataException)|parent::__construct|(?:trans|translate))\(\s*(?:self::[A-Z_]+,\s*)?\'((?:[^\'\\\\]|\\\\.)+)\'/';

    /** The constants and the branches that hold a message rather than a call. */
    private const string HELD = '/(?:_MESSAGE = |MESSAGE = |EffectType::\w+ => |\$byAdmin \? )\'((?:[^\'\\\\]|\\\\.)+)\'/';

    private const array DIRECTORIES = [
        'Domain/OrderReturn',
        'Domain/Company',
        'Domain/OrderApproval/Exception',
        'Domain/Quote/Exception',
        'Domain/Credit/Checkout/Exception',
        'Domain/Pricing/Rule',
        'Domain/Pricing/PriceList/Import',
        'Domain/Purchasing/Exception',
    ];

    private const array FILES = [
        'Action/OrderReturn.php',
        'Api/Service/OrderReturnHydrator.php',
        'Api/Serializer/FrontOrderReturnRelationDenormalizer.php',
        'Domain/Purchasing/Supplier/SupplierLinkService.php',
        'Domain/Purchasing/Supplier/SupplierAmount.php',
    ];

    #[DataProvider('messages')]
    public function testEveryRefusalHasItsWordingWithTheSamePlaceholders(string $message): void
    {
        foreach (['fr_FR', 'en_US'] as $locale) {
            $catalogue = self::catalogue($locale);
            self::assertArrayHasKey($message, $catalogue, $locale);
            self::assertSame(self::placeholders($message), self::placeholders($catalogue[$message]), $locale);
        }

        self::assertNotSame($message, self::catalogue('fr_FR')[$message]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function messages(): iterable
    {
        $core = self::core();
        $files = array_map(static fn (string $file): string => $core.$file, self::FILES);

        foreach (self::DIRECTORIES as $directory) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($core.$directory, \FilesystemIterator::SKIP_DOTS)) as $file) {
                $files[] = $file->getPathname();
            }
        }

        $messages = array_values(CompanyPermission::labels());

        foreach (['SIRET', 'VAT number'] as $label) {
            $messages[] = \sprintf('The %s of a company holds 20 characters at most.', $label);
        }

        foreach (['order limit', 'period limit'] as $label) {
            $messages[] = \sprintf('The %s must be an amount of zero or more, with six decimals at most.', $label);
        }

        foreach ($files as $file) {
            $source = (string) file_get_contents($file);
            preg_match_all(self::THROWN, $source, $thrown);
            preg_match_all(self::HELD, $source, $held);
            array_push($messages, ...array_map(stripslashes(...), [...$thrown[1], ...$held[1]]));
        }

        foreach (array_unique($messages) as $message) {
            yield $message => [$message];
        }
    }

    /**
     * @return array<string, string>
     */
    private static function catalogue(string $locale): array
    {
        return require self::core().'Config/I18n/'.$locale.'.php';
    }

    private static function core(): string
    {
        return \dirname(__DIR__, 3).'/core/lib/Thelia/';
    }

    /**
     * @return list<string>
     */
    private static function placeholders(string $message): array
    {
        preg_match_all('/%[a-zA-Z_]+/', $message, $matches);
        sort($matches[0]);

        return $matches[0];
    }
}
