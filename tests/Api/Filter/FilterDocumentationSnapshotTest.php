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

use Thelia\Test\ApiTestCase;

/**
 * What the API publishes about the query parameters of its collections: the OpenAPI parameters
 * of every collection operation, and the `hydra:search` of the JSON-LD collection it answers.
 *
 * The filters of the collections are declared once and read twice (by the query, by the
 * documentation): a change in how they are declared must leave both documents as they are. The
 * references under Fixtures/ are the documents as published, normalised and sorted.
 *
 * To write the references again, on purpose, run the test with THELIA_UPDATE_FILTER_SNAPSHOT=1:
 * it rewrites the files instead of comparing, and is reported as skipped.
 */
final class FilterDocumentationSnapshotTest extends ApiTestCase
{
    private const UPDATE_VARIABLE = 'THELIA_UPDATE_FILTER_SNAPSHOT';

    private const OPENAPI_REFERENCE = __DIR__.'/Fixtures/openapi-collection-parameters.json';

    private const HYDRA_REFERENCE = __DIR__.'/Fixtures/hydra-search.json';

    public function testTheOpenApiParametersOfTheCollectionsAreUnchanged(): void
    {
        $actual = $this->openApiParameters();

        self::assertGreaterThan(50, \count($actual), 'The documentation should list the collections of the API.');

        $this->compareWithReference(self::OPENAPI_REFERENCE, $actual);
    }

    public function testTheHydraSearchOfTheCollectionsIsUnchanged(): void
    {
        $actual = $this->hydraSearches(array_keys($this->openApiParameters()));

        self::assertGreaterThan(50, \count($actual), 'The documentation should list the collections of the API.');

        $this->compareWithReference(self::HYDRA_REFERENCE, $actual);
    }

    /**
     * Query parameters of each collection operation, by "path", sorted by name then location.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function openApiParameters(): array
    {
        $this->client->request('GET', '/api/docs.jsonopenapi', server: ['HTTP_ACCEPT' => 'application/vnd.openapi+json']);
        $documentation = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);

        $collections = [];

        foreach ($documentation['paths'] as $path => $operations) {
            $operation = $operations['get'] ?? null;

            if (!\is_array($operation) || !$this->isCollection($operation)) {
                continue;
            }

            $parameters = array_map(self::normalizeParameter(...), $operation['parameters'] ?? []);
            usort($parameters, static fn (array $left, array $right): int => [$left['name'], $left['in']] <=> [$right['name'], $right['in']]);

            $collections[(string) $path] = $parameters;
        }

        ksort($collections);

        return self::roundTrip($collections);
    }

    /**
     * @param array<string, mixed> $operation
     */
    private function isCollection(array $operation): bool
    {
        if (str_ends_with((string) ($operation['operationId'] ?? ''), '_get_collection')) {
            return true;
        }

        return \in_array('page', array_column($operation['parameters'] ?? [], 'name'), true);
    }

    /**
     * @param array<string, mixed> $parameter
     *
     * @return array<string, mixed>
     */
    private static function normalizeParameter(array $parameter): array
    {
        $normalized = [
            'name' => $parameter['name'],
            'in' => $parameter['in'],
            'required' => $parameter['required'] ?? false,
            'schema' => self::sortKeys($parameter['schema'] ?? []),
        ];

        foreach (['style', 'explode'] as $key) {
            if (\array_key_exists($key, $parameter)) {
                $normalized[$key] = $parameter[$key];
            }
        }

        return $normalized;
    }

    /**
     * What each collection answers in `hydra:search`, read with a page of one item. The back office
     * collections are read as an administrator, the others anonymously: a collection that does not
     * answer 200 to that is recorded by its status, so the answer a caller gets stays frozen too.
     *
     * @param list<string> $paths
     *
     * @return array<string, array<string, mixed>>
     */
    private function hydraSearches(array $paths): array
    {
        $adminToken = $this->authenticateAsAdmin();
        $searches = [];

        foreach ($paths as $path) {
            if (str_contains($path, '{')) {
                continue;
            }

            $response = $this->jsonRequest('GET', $path.'?itemsPerPage=1', token: str_starts_with($path, '/api/admin/') ? $adminToken : null);

            if (200 !== $response->getStatusCode()) {
                $searches[$path] = ['status' => $response->getStatusCode()];

                continue;
            }

            $search = json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR)['hydra:search'] ?? null;

            $searches[$path] = ['status' => 200, 'search' => null === $search ? null : self::normalizeSearch($search)];
        }

        ksort($searches);

        return self::roundTrip($searches);
    }

    /**
     * @param array<string, mixed> $search
     *
     * @return array<string, mixed>
     */
    private static function normalizeSearch(array $search): array
    {
        $mappings = array_map(
            static fn (array $mapping): array => [
                'variable' => $mapping['variable'] ?? null,
                'property' => $mapping['property'] ?? null,
                'required' => $mapping['required'] ?? null,
            ],
            $search['hydra:mapping'] ?? [],
        );
        usort($mappings, static fn (array $left, array $right): int => [$left['variable'], (string) $left['property']] <=> [$right['variable'], (string) $right['property']]);

        return [
            'variableRepresentation' => $search['hydra:variableRepresentation'] ?? null,
            'mapping' => $mappings,
        ];
    }

    /**
     * @param array<mixed> $actual
     */
    private function compareWithReference(string $file, array $actual): void
    {
        if ('' !== (string) getenv(self::UPDATE_VARIABLE)) {
            if (!is_dir(\dirname($file))) {
                mkdir(\dirname($file), 0o755, true);
            }

            file_put_contents($file, json_encode($actual, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR)."\n");

            self::markTestSkipped(\sprintf('Reference %s rewritten (%s is set).', basename($file), self::UPDATE_VARIABLE));
        }

        self::assertFileExists($file, \sprintf('No reference yet: generate it with %s=1.', self::UPDATE_VARIABLE));

        $reference = json_decode((string) file_get_contents($file), true, flags: \JSON_THROW_ON_ERROR);

        self::assertSame($reference, $actual, \sprintf('The published documentation differs from %s.', basename($file)));
    }

    /**
     * The same value read back from JSON, so a reference and a fresh document compare on the same types.
     *
     * @param array<mixed> $value
     *
     * @return array<mixed>
     */
    private static function roundTrip(array $value): array
    {
        return json_decode(json_encode($value, \JSON_THROW_ON_ERROR), true, flags: \JSON_THROW_ON_ERROR);
    }

    /**
     * Sorts the keys of the maps, not the order of the lists (the order of an enum is part of it).
     */
    private static function sortKeys(mixed $value): mixed
    {
        if (!\is_array($value)) {
            return $value;
        }

        $value = array_map(self::sortKeys(...), $value);

        if (!array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }
}
