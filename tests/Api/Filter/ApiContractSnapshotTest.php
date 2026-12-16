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
 * What the filters of the API publish and accept, as a client reads it: the OpenAPI parameters
 * of every operation, the `hydra:search` of every collection, and what each collection does with
 * the query parameters it documents (reads them, or refuses a value).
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

    private const OPENAPI_REFERENCE = __DIR__.'/Fixtures/openapi-operation-parameters.json';

    private const HYDRA_REFERENCE = __DIR__.'/Fixtures/collection-hydra-search.json';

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

    public function testTheParametersOfEveryOperationAreUnchanged(): void
    {
        $operations = [];

        foreach ($this->openApiDocument()['paths'] as $path => $pathItem) {
            foreach ($pathItem as $method => $operation) {
                if (!\is_array($operation) || !\in_array($method, ['get', 'post', 'put', 'patch', 'delete'], true)) {
                    continue;
                }

                $operations[$method.' '.$path] = array_map(self::describeParameter(...), $operation['parameters'] ?? []);
            }
        }

        ksort($operations);
        self::assertGreaterThan(200, \count($operations), 'The documentation should list the operations of the API.');

        $this->compareWithReference(self::OPENAPI_REFERENCE, $operations);
    }

    public function testTheHydraSearchOfTheCollectionsIsUnchanged(): void
    {
        $searches = $this->readEachCollection(function (string $path, array $parameters, ?string $token): array {
            $response = $this->jsonRequest('GET', $path.'?itemsPerPage=1', token: $token);

            if (200 !== $response->getStatusCode()) {
                return ['status' => $response->getStatusCode()];
            }

            $search = json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR)['hydra:search'] ?? null;

            if (!\is_array($search)) {
                return ['status' => 200, 'search' => null];
            }

            return ['status' => 200, 'search' => [
                // The path is the collection's own: the variables are what the filters publish.
                'variables' => preg_replace('/^[^{]*/', '', (string) ($search['hydra:template'] ?? '')),
                'variableRepresentation' => $search['hydra:variableRepresentation'] ?? null,
                'mapping' => array_map(
                    static fn (array $mapping): array => [
                        'variable' => $mapping['variable'] ?? null,
                        'property' => $mapping['property'] ?? null,
                        'required' => $mapping['required'] ?? null,
                    ],
                    $search['hydra:mapping'] ?? [],
                ),
            ]];
        });

        $this->compareWithReference(self::HYDRA_REFERENCE, self::sortKeys($searches));
    }

    public function testTheQueryParametersTheCollectionsAcceptAreUnchanged(): void
    {
        $answers = $this->readEachCollection($this->probe(...));

        $this->compareWithReference(self::PARAMETERS_REFERENCE, self::sortKeys($answers));
    }

    /**
     * Reads each documented collection as the caller it is meant for. The anonymous reads come
     * first: a client that has signed in keeps a session the open payment collections then refuse,
     * which no storefront visitor meets.
     *
     * @param callable(string, list<string>, ?string): array<string, mixed> $read
     *
     * @return array<string, array<string, mixed>>
     */
    private function readEachCollection(callable $read): array
    {
        $collections = $this->documentedCollections();
        self::assertGreaterThan(50, \count($collections), 'The documentation should list the collections of the API.');

        $answers = [];

        foreach ($collections as $path => $parameters) {
            if (null === $this->callerOf($path)) {
                $answers[$path] = $read($path, $parameters, null);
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
                $answers[$path] = $read($path, $parameters, $tokens[$caller]);
            }
        }

        ksort($answers);

        return $answers;
    }

    /**
     * What a client reads of an OpenAPI parameter, keys sorted. The order of the parameters is
     * kept: it is the order of the document.
     *
     * @param array<string, mixed> $parameter
     *
     * @return array<string, mixed>
     */
    private static function describeParameter(array $parameter): array
    {
        $described = [];

        foreach (['name', 'in', 'required', 'schema', 'style', 'explode', 'description'] as $key) {
            if (\array_key_exists($key, $parameter)) {
                $described[$key] = self::sortKeys($parameter[$key]);
            }
        }

        ksort($described);

        return $described;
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
