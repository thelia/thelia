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

namespace Thelia\Domain\Search\Log\Statistics;

use Propel\Runtime\Propel;
use Thelia\Domain\Search\Dictionary\SearchTermNormalizer;
use Thelia\Model\Map\SearchLogTableMap;

final readonly class SearchLogStatistics
{
    public const int DEFAULT_PER_PAGE = 25;
    public const int MAX_PER_PAGE = 10000;
    public const int MAX_PAGE = 100000;

    private const string DATE_FORMAT = 'Y-m-d H:i:s';
    // A redirected search is not logged: a term redirected since its last search without results
    // is answered too. A redirection that stops playing logs the search again, and the term returns.
    private const string STILL_WITHOUT_RESULTS = 'MAX(CASE WHEN `result_count` = 0 THEN `created_at` END)'
        .' > COALESCE(MAX(CASE WHEN `result_count` > 0 THEN `created_at` END), \'1000-01-01\')'
        .' AND MAX(CASE WHEN `result_count` = 0 THEN `created_at` END)'
        .' > COALESCE((SELECT MAX(`updated_at`) FROM `search_term_redirect` AS `redirection`'
        .' WHERE `redirection`.`active` = 1 AND `redirection`.`lang_id` = `search_log`.`lang_id`'
        .' AND `redirection`.`term` = `search_log`.`term`), \'1000-01-01\')';

    /**
     * @return SearchLogPage<SearchedTerm>
     */
    public function terms(
        SearchLogFilter $filter,
        SearchLogTermOrder $order = SearchLogTermOrder::Searches,
        bool $descending = true,
        int $page = 1,
        int $perPage = self::DEFAULT_PER_PAGE,
    ): SearchLogPage {
        $perPage = min(max(1, $perPage), self::MAX_PER_PAGE);
        $page = min(max(1, $page), self::MAX_PAGE);
        $rows = $this->termRows($filter, $order, $descending, $page, $perPage);
        [$conditions, $parameters] = $this->conditions($filter);
        $total = $this->count(
            'SELECT COUNT(*) FROM (SELECT 1 FROM `search_log` WHERE `created_at` >= :from AND '.$conditions.' GROUP BY `lang_id`, `term`) AS `searched_terms`',
            [...$parameters, 'from' => $filter->from->format(self::DATE_FORMAT)],
        );

        return new SearchLogPage(
            array_map(static fn (array $row): SearchedTerm => self::searchedTerm($row), $rows),
            $total,
            $page,
            $perPage,
        );
    }

    /**
     * @return SearchLogPage<TermWithoutResults>
     */
    public function termsWithoutResults(SearchLogFilter $filter, int $page = 1, int $perPage = self::DEFAULT_PER_PAGE): SearchLogPage
    {
        $perPage = min(max(1, $perPage), self::MAX_PER_PAGE);
        $page = min(max(1, $page), self::MAX_PAGE);
        [$conditions, $parameters] = $this->conditions($filter);
        $parameters['from'] = $filter->from->format(self::DATE_FORMAT);

        $rows = $this->fetch(
            'SELECT `term`, `lang_id`, SUM(`result_count` = 0) AS `searches`,'
            .' MAX(CASE WHEN `result_count` = 0 THEN `created_at` END) AS `last_searched_at`'
            .' FROM `search_log`'
            .' WHERE `created_at` >= :from AND '.$conditions
            .' GROUP BY `lang_id`, `term`'
            .' HAVING '.self::STILL_WITHOUT_RESULTS
            .' ORDER BY `searches` DESC, `last_searched_at` DESC, `term` ASC, `lang_id` ASC'
            .' LIMIT '.$perPage.' OFFSET '.(($page - 1) * $perPage),
            $parameters,
        );

        $total = $this->count(
            'SELECT COUNT(*) FROM (SELECT 1 FROM `search_log` WHERE `created_at` >= :from AND '.$conditions
            .' GROUP BY `lang_id`, `term` HAVING '.self::STILL_WITHOUT_RESULTS.') AS `terms_without_results`',
            $parameters,
        );

        return new SearchLogPage(
            array_map(static fn (array $row): TermWithoutResults => new TermWithoutResults(
                (string) $row['term'],
                (int) $row['lang_id'],
                (int) $row['searches'],
                new \DateTimeImmutable((string) $row['last_searched_at']),
            ), $rows),
            $total,
            $page,
            $perPage,
        );
    }

    public function searchesWithoutResults(SearchLogFilter $filter): int
    {
        [$conditions, $parameters] = $this->conditions($filter);
        $parameters['from'] = $filter->from->format(self::DATE_FORMAT);

        return $this->count(
            'SELECT COALESCE(SUM(`searches`), 0) FROM (SELECT SUM(`result_count` = 0) AS `searches` FROM `search_log`'
            .' WHERE `created_at` >= :from AND '.$conditions
            .' GROUP BY `lang_id`, `term` HAVING '.self::STILL_WITHOUT_RESULTS.') AS `terms_without_results`',
            $parameters,
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function termRows(SearchLogFilter $filter, SearchLogTermOrder $order, bool $descending, int $page, int $perPage): array
    {
        [$conditions, $parameters] = $this->conditions($filter);
        $parameters['current_from_searches'] = $filter->from->format(self::DATE_FORMAT);
        $parameters['current_from_average'] = $filter->from->format(self::DATE_FORMAT);
        $parameters['current_from_conversions'] = $filter->from->format(self::DATE_FORMAT);
        $parameters['current_from_previous'] = $filter->from->format(self::DATE_FORMAT);
        $parameters['current_from_rate_conversions'] = $filter->from->format(self::DATE_FORMAT);
        $parameters['current_from_rate_searches'] = $filter->from->format(self::DATE_FORMAT);
        $parameters['current_from_trend'] = $filter->from->format(self::DATE_FORMAT);
        $parameters['period_start'] = $filter->previousPeriodStart()->format(self::DATE_FORMAT);
        $direction = $descending ? 'DESC' : 'ASC';

        return $this->fetch(
            'SELECT `term`, `lang_id`,'
            .' SUM(`created_at` >= :current_from_searches) AS `searches`,'
            .' COALESCE(AVG(CASE WHEN `created_at` >= :current_from_average THEN `result_count` END), 0) AS `average_results`,'
            .' SUM(`created_at` >= :current_from_conversions AND `converted` = 1) AS `conversions`,'
            .' SUM(`created_at` >= :current_from_rate_conversions AND `converted` = 1) / SUM(`created_at` >= :current_from_rate_searches) AS `conversion_rate`,'
            .' SUM(`created_at` < :current_from_previous) AS `previous_searches`,'
            .' SUM(CASE WHEN `created_at` >= :current_from_trend THEN 1 ELSE -1 END) AS `trend`'
            .' FROM `search_log`'
            .' WHERE `created_at` >= :period_start AND '.$conditions
            .' GROUP BY `lang_id`, `term`'
            .' HAVING `searches` > 0'
            .' ORDER BY '.$this->orderColumn($order).' '.$direction.', `term` ASC, `lang_id` ASC'
            .' LIMIT '.$perPage.' OFFSET '.(($page - 1) * $perPage),
            $parameters,
        );
    }

    /**
     * @return array{string, array<string, string|int>}
     */
    private function conditions(SearchLogFilter $filter): array
    {
        $conditions = ['`created_at` < :to', "`term` <> ''"];
        $parameters = ['to' => $filter->to->format(self::DATE_FORMAT)];

        if (null !== $filter->langId) {
            $conditions[] = '`lang_id` = :lang_id';
            $parameters['lang_id'] = $filter->langId;
        }

        $term = null === $filter->term ? '' : SearchTermNormalizer::key($filter->term);

        if ('' !== $term) {
            $conditions[] = "`term` LIKE :term ESCAPE '!'";
            $parameters['term'] = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        }

        return [implode(' AND ', $conditions), $parameters];
    }

    private function orderColumn(SearchLogTermOrder $order): string
    {
        return match ($order) {
            SearchLogTermOrder::Searches => '`searches`',
            SearchLogTermOrder::AverageResults => '`average_results`',
            SearchLogTermOrder::ConversionRate => '`conversion_rate`',
            SearchLogTermOrder::Trend => '`trend`',
            SearchLogTermOrder::Term => '`term`',
        };
    }

    /**
     * @param array<string, string|int> $parameters
     *
     * @return list<array<string, mixed>>
     */
    private function fetch(string $sql, array $parameters): array
    {
        $statement = Propel::getReadConnection(SearchLogTableMap::DATABASE_NAME)->prepare($sql);

        foreach ($parameters as $name => $value) {
            $statement->bindValue(':'.$name, $value, \is_int($value) ? \PDO::PARAM_INT : \PDO::PARAM_STR);
        }

        $statement->execute();

        return array_values($statement->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * @param array<string, string|int> $parameters
     */
    private function count(string $sql, array $parameters): int
    {
        $rows = $this->fetch($sql, $parameters);

        return [] === $rows ? 0 : (int) reset($rows[0]);
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function searchedTerm(array $row): SearchedTerm
    {
        $searches = (int) $row['searches'];
        $conversions = (int) $row['conversions'];

        return new SearchedTerm(
            (string) $row['term'],
            (int) $row['lang_id'],
            $searches,
            round((float) $row['average_results'], 2),
            $conversions,
            0 === $searches ? 0.0 : round($conversions / $searches, 4),
            (int) $row['previous_searches'],
        );
    }
}
