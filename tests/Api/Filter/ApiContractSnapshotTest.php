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

use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Thelia\Domain\Company\CompanyFacade;
use Thelia\Domain\Company\CompanyRoleCode;
use Thelia\Domain\OrderReturn\Service\ReturnEligibilityChecker;
use Thelia\Model\Company;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Customer;
use Thelia\Model\Map\ConfigTableMap;
use Thelia\Model\OrderReturnStatusQuery;
use Thelia\Test\ApiTestCase;

/**
 * The contract of the API as a client reads it: the whole OpenAPI document, and what each
 * collection does with the query parameters it documents (reads them, or refuses a value).
 *
 * The way the collections declare their filters can change (attributes, parameters) without the
 * client seeing it: both references must stay as they are. They live under Fixtures/, as JSON with
 * the keys of every map sorted; the order of a list is kept, it is part of the document.
 *
 * To write the references again, on purpose, run the test with THELIA_UPDATE_FILTER_SNAPSHOT=1:
 * it rewrites the files instead of comparing, and is reported as skipped.
 */
final class ApiContractSnapshotTest extends ApiTestCase
{
    private const UPDATE_VARIABLE = 'THELIA_UPDATE_FILTER_SNAPSHOT';

    private const OPENAPI_REFERENCE = __DIR__.'/Fixtures/openapi-document.json';

    private const PARAMETERS_REFERENCE = __DIR__.'/Fixtures/collection-query-parameters.json';

    /** A value no filter knows: what a collection does with it is what it accepts. */
    private const UNKNOWN_VALUE = 'not-a-known-value';

    protected function setUp(): void
    {
        parent::setUp();

        // The returns collections answer 404 on a shop that did not turn the feature on.
        ConfigQuery::write(ReturnEligibilityChecker::ENABLED_CONFIG_KEY, '1');
    }

    protected function tearDown(): void
    {
        // ConfigQuery keeps a static cache the transaction rollback cannot reach.
        ConfigQuery::resetCache();
        OrderReturnStatusQuery::resetCache();

        try {
            parent::tearDown();
        } finally {
            ConfigTableMap::clearInstancePool();
            ConfigQuery::resetCache();
        }
    }

    public function testTheOpenApiDocumentIsUnchanged(): void
    {
        $document = $this->openApiDocument();

        // The version of the shop moves at every release, not with the contract.
        unset($document['info']['version']);

        $this->compareWithReference(self::OPENAPI_REFERENCE, self::sortKeys($document));
    }

    public function testTheQueryParametersTheCollectionsAcceptAreUnchanged(): void
    {
        $collections = $this->documentedCollections();
        self::assertGreaterThan(50, \count($collections), 'The documentation should list the collections of the API.');

        $answers = [];

        // Anonymous reads first: a client that has signed in keeps a session the open payment
        // collections then refuse, which no storefront visitor meets.
        foreach ($collections as $path => $parameters) {
            if (null === $this->callerOf($path)) {
                $answers[$path] = $this->probe($path, $parameters, null);
            }
        }

        $tokens = [
            'admin' => $this->authenticateAsAdmin(),
            'customer' => $this->authenticateAsCustomer(),
            'company' => $this->authenticateAsCustomer($this->companyAdministrator()),
        ];

        foreach ($collections as $path => $parameters) {
            $caller = $this->callerOf($path);

            if (null !== $caller) {
                $answers[$path] = $this->probe($path, $parameters, $tokens[$caller]);
            }
        }

        ksort($answers);

        $this->compareWithReference(self::PARAMETERS_REFERENCE, self::sortKeys($answers));
    }

    /**
     * @return array<string, mixed>
     */
    private function openApiDocument(): array
    {
        $this->client->request('GET', '/api/docs.jsonopenapi', server: ['HTTP_ACCEPT' => 'application/vnd.openapi+json']);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        $document = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        self::assertNotEmpty($document['paths'] ?? []);

        return $document;
    }

    /**
     * The query parameters each collection documents, by path, pagination left out.
     *
     * @return array<string, list<string>>
     */
    private function documentedCollections(): array
    {
        $collections = [];

        foreach ($this->openApiDocument()['paths'] as $path => $operations) {
            $operation = $operations['get'] ?? null;

            if (str_contains((string) $path, '{') || !\is_array($operation)) {
                continue;
            }

            $names = array_column(array_filter(
                $operation['parameters'] ?? [],
                static fn (array $parameter): bool => 'query' === ($parameter['in'] ?? null),
            ), 'name');

            if (!\in_array('page', $names, true)) {
                continue;
            }

            $names = array_values(array_unique(array_diff($names, ['page', 'itemsPerPage', 'pagination'])));
            sort($names);
            $collections[(string) $path] = $names;
        }

        ksort($collections);

        return $collections;
    }

    /**
     * How a collection answers a value no filter knows, given to its query parameters: all of them
     * at once, then, when that is refused, each one on its own. A parameter that starts to refuse a
     * value it ignored (or the reverse) changes a status recorded here.
     *
     * @param list<string> $parameters
     *
     * @return array<string, mixed>
     */
    private function probe(string $path, array $parameters, ?string $token): array
    {
        $plain = $this->statusOf($path, [], $token);

        if (200 !== $plain || [] === $parameters) {
            return ['status' => $plain];
        }

        $together = $this->statusOf($path, $parameters, $token);
        $answer = ['status' => $plain, 'all_parameters' => $together];

        if (200 !== $together) {
            foreach ($parameters as $parameter) {
                $answer['parameters'][$parameter] = $this->statusOf($path, [$parameter], $token);
            }
        }

        return $answer;
    }

    /**
     * @param list<string> $parameters
     */
    private function statusOf(string $path, array $parameters, ?string $token): int
    {
        $query = ['itemsPerPage=1'];

        foreach ($parameters as $parameter) {
            $query[] = str_replace(['[', ']'], ['%5B', '%5D'], $parameter).'='.self::UNKNOWN_VALUE;
        }

        // The test client hands over what a shop turns into an error page: read as that page's status.
        try {
            return $this->jsonRequest('GET', $path.'?'.implode('&', $query), token: $token)->getStatusCode();
        } catch (HttpExceptionInterface $exception) {
            return $exception->getStatusCode();
        } catch (\Throwable) {
            return 500;
        }
    }

    /**
     * Who each collection is meant for: an administrator on `/api/admin/*`, a company administrator
     * on the company account, a customer on the rest of the account, nobody elsewhere.
     */
    private function callerOf(string $path): ?string
    {
        return match (true) {
            str_starts_with($path, '/api/admin/') => 'admin',
            str_starts_with($path, '/api/front/account/company/') => 'company',
            str_starts_with($path, '/api/front/account/') => 'customer',
            default => null,
        };
    }

    private function companyAdministrator(): Customer
    {
        $factory = $this->createFixtureFactory();
        $customer = $factory->customer($factory->customerTitle());
        $customer->setEnable(1)->save($this->getPropelConnection());

        $company = new Company();
        $company->setName('Contract snapshot');
        $company->save($this->getPropelConnection());

        $this->getService(CompanyFacade::class)->attach($company, $customer, CompanyRoleCode::ADMINISTRATOR, null, null, null);

        return $customer;
    }

    /**
     * @param array<mixed> $actual
     */
    private function compareWithReference(string $file, array $actual): void
    {
        $encode = static fn (array $value): string => json_encode($value, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);

        if ('' !== (string) getenv(self::UPDATE_VARIABLE)) {
            file_put_contents($file, $encode($actual)."\n");

            self::markTestSkipped(\sprintf('Reference %s rewritten (%s is set).', basename($file), self::UPDATE_VARIABLE));
        }

        self::assertFileExists($file, \sprintf('No reference yet: generate it with %s=1.', self::UPDATE_VARIABLE));

        $reference = json_decode((string) file_get_contents($file), true, flags: \JSON_THROW_ON_ERROR);

        // Compared as text, so a failure shows the lines that moved, not two arrays of thousands of keys.
        self::assertSame($encode($reference), $encode($actual), \sprintf('The API contract differs from %s.', basename($file)));
    }

    /**
     * Sorts the keys of the maps, never the order of the lists.
     */
    private static function sortKeys(mixed $value): mixed
    {
        if (!\is_array($value)) {
            return $value;
        }

        $value = array_map(self::sortKeys(...), $value);

        if (!array_is_list($value)) {
            ksort($value, \SORT_STRING);
        }

        return $value;
    }
}
