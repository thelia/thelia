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

namespace Thelia\Domain\Customer\Service;

use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Connection\ConnectionInterface;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Model\AddressQuery;
use Thelia\Model\AdminLogQuery;
use Thelia\Model\Customer;
use Thelia\Model\CustomerVersionQuery;

/**
 * Takes one customer out of the administrator audit trail.
 *
 * An entry holds the whole posted form, and any screen may have posted the identity of a customer:
 * their own sheet, but also the company they buy for, an address, an order, a search. The entries
 * filed under the customer or their addresses are found by their id; the others by their e-mail
 * address or their full name, those of today and those the shop still remembers. The two names have
 * to be written as one: apart, they are often about two other people.
 *
 * It is built before the erasure, while the identity can still be read, and run within it. What
 * the trail is for survives: who did what, on which resource, and when.
 */
final readonly class CustomerAdminLogEraser
{
    private const int BATCH_SIZE = 200;

    /**
     * @param list<int>                    $addressIds
     * @param list<non-empty-list<string>> $identities an e-mail address, or a first and a last name
     */
    private function __construct(
        private int $customerId,
        private array $addressIds,
        private array $identities,
    ) {
    }

    public static function for(Customer $customer, ConnectionInterface $connection): self
    {
        $customerId = (int) $customer->getId();
        $identities = [[$customer->getEmail()], [$customer->getFirstname(), $customer->getLastname()]];

        foreach (CustomerVersionQuery::create()->filterById($customerId)->find($connection) as $version) {
            $identities[] = [$version->getEmail()];
            $identities[] = [$version->getFirstname(), $version->getLastname()];
        }

        // An address shared with a company is the one of the company, which keeps it.
        $addressIds = array_map(intval(...), AddressQuery::create()->filterByCustomerId($customerId)->filterByCompanyId(null, Criteria::ISNULL)->select(['Id'])->find($connection)->getData());

        return new self($customerId, $addressIds, self::usable($identities));
    }

    public function erase(ConnectionInterface $connection): void
    {
        foreach ([AdminResources::CUSTOMER => [$this->customerId], AdminResources::ADDRESS => $this->addressIds] as $resource => $resourceIds) {
            if ([] !== $resourceIds) {
                AdminLogQuery::create()
                    ->filterByResource($resource)
                    ->filterByResourceId($resourceIds, Criteria::IN)
                    ->update($this->erased(true), $connection);
            }
        }

        // What an administrator did on behalf of the customer: the message names nobody.
        AdminLogQuery::create()
            ->filterByResource(AdminResources::CUSTOMER_IMPERSONATION)
            ->filterByResourceId($this->customerId)
            ->update($this->erased(false), $connection);

        foreach (array_chunk($this->identities, 50) as $identities) {
            $this->eraseEntriesNaming($identities, $connection);
        }
    }

    /**
     * The database gives the entries that may name the customer, whatever the way the form was
     * encoded; each one is then read decoded, to leave alone those about somebody else. LIKE and
     * not REGEXP: MySQL 8 gives up on a long form (error 3699), and the erasure with it.
     *
     * @param non-empty-list<non-empty-list<string>> $identities
     */
    private function eraseEntriesNaming(array $identities, ConnectionInterface $connection): void
    {
        $patterns = [];

        foreach ($identities as $identity) {
            array_push($patterns, ...self::patternsFor(self::longest($identity)));
        }

        $patterns = array_values(array_unique($patterns));
        $statement = $connection->prepare(\sprintf(
            'SELECT `id`, `message`, `request` FROM `admin_log` WHERE `id` > ? AND (%s) ORDER BY `id` LIMIT %d',
            implode(' OR ', array_fill(0, \count($patterns), '`message` LIKE ? OR `request` LIKE ?')),
            self::BATCH_SIZE,
        ));
        $parameters = array_merge(...array_map(static fn (string $pattern): array => [$pattern, $pattern], $patterns));
        $lastId = 0;

        do {
            $statement->execute([$lastId, ...$parameters]);
            $entries = $statement->fetchAll(\PDO::FETCH_ASSOC);
            $namedByTheMessage = [];
            $namedByTheRequest = [];

            foreach ($entries as $entry) {
                $lastId = (int) $entry['id'];
                $message = (string) $entry['message'];

                if (self::names($message, $identities)) {
                    $namedByTheMessage[] = $lastId;
                } elseif (self::names($message."\n".$entry['request'], $identities)) {
                    $namedByTheRequest[] = $lastId;
                }
            }

            if ([] !== $namedByTheMessage) {
                AdminLogQuery::create()->filterById($namedByTheMessage, Criteria::IN)->update($this->erased(true), $connection);
            }

            if ([] !== $namedByTheRequest) {
                AdminLogQuery::create()->filterById($namedByTheRequest, Criteria::IN)->update($this->erased(false), $connection);
            }
        } while (self::BATCH_SIZE === \count($entries));
    }

    /**
     * @return array<string, mixed>
     */
    private function erased(bool $withTheMessage): array
    {
        return [
            ...($withTheMessage ? ['Message' => CustomerAnonymizer::ANONYMIZED_ADMIN_LOG_MESSAGE] : []),
            'Request' => null,
            'UpdatedAt' => new \DateTime(),
        ];
    }

    /**
     * @param list<list<string|null>> $identities
     *
     * @return list<non-empty-list<string>>
     */
    private static function usable(array $identities): array
    {
        $usable = [];

        foreach ($identities as $identity) {
            $identity = array_map(static fn (?string $value): string => self::normalize((string) $value), $identity);

            // An account already anonymized holds the same values as every other one.
            if (\in_array('', $identity, true) || \in_array(CustomerAnonymizer::ANONYMIZED_VALUE, $identity, true) || str_ends_with($identity[0], '@'.CustomerAnonymizer::ANONYMIZED_EMAIL_DOMAIN)) {
                continue;
            }

            $usable[implode("\n", $identity)] = $identity;
        }

        return array_values($usable);
    }

    /**
     * A form writes "Zoé Li" as "Zo%C3%A9+Li", JSON as "Zo\u00e9 Li": only the letters and digits
     * without accent are sure to be there as they are. A value that has too few of them is looked
     * for as each encoding writes it.
     *
     * @return non-empty-list<string>
     */
    private static function patternsFor(string $value): array
    {
        if (\strlen((string) preg_replace('/[^a-z0-9]/', '', $value)) >= 2) {
            return ['%'.trim((string) preg_replace('/[^a-z0-9]+/', '%', $value), '%').'%'];
        }

        $written = [];

        // An encoded letter does not match its capital any more.
        foreach ([$value, mb_convert_case($value, \MB_CASE_TITLE), mb_strtoupper($value)] as $spelling) {
            array_push($written, $spelling, urlencode($spelling), rawurlencode($spelling), trim((string) json_encode($spelling), '"'));
        }

        return array_values(array_map(static fn (string $spelling): string => '%'.addcslashes($spelling, '\\%_').'%', array_unique($written)));
    }

    /**
     * @param non-empty-list<string> $values
     */
    private static function longest(array $values): string
    {
        return array_reduce($values, static fn (string $longest, string $value): string => \strlen($value) > \strlen($longest) ? $value : $longest, '');
    }

    /**
     * @param list<list<string>> $identities
     */
    private static function names(string $text, array $identities): bool
    {
        $unescaped = preg_replace_callback(
            '/(?:\\\\u[0-9a-f]{4})+/i',
            static fn (array $match): string => (string) (json_decode('"'.$match[0].'"') ?? $match[0]),
            $text,
        ) ?? $text;
        // Decoded twice: a field of a form may hold an address with its own parameters.
        $decoded = urldecode($unescaped);
        $readings = array_unique(array_map(self::normalize(...), [$unescaped, $decoded, urldecode($decoded)]));

        foreach ($identities as $identity) {
            $pattern = 2 === \count($identity) ? self::fullNamePattern(...$identity) : '/'.self::whole($identity[0]).'/u';

            foreach ($readings as $reading) {
                if (1 === preg_match($pattern, $reading)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The two names side by side, in either order, or in the two fields of one form.
     */
    private static function fullNamePattern(string $firstname, string $lastname): string
    {
        [$first, $last] = [self::whole($firstname), self::whole($lastname)];
        [$firstField, $lastField] = ['first_?name[^\p{L}\p{N}]{1,6}'.$first, 'last_?name[^\p{L}\p{N}]{1,6}'.$last];
        // Up to the next field, and never past the name of somebody else.
        $gap = '(?:(?!name).){0,60}?';

        return \sprintf('/%1$s[ ,]{1,2}%2$s|%2$s[ ,]{1,2}%1$s|%3$s%5$s%4$s|%4$s%5$s%3$s/su', $first, $last, $firstField, $lastField, $gap);
    }

    /**
     * A whole value: "ann@example.com" is not in "joann@example.com", nor "Li" in "Lille".
     */
    private static function whole(string $value): string
    {
        return '(?<![\p{L}\p{N}._+-])'.preg_quote($value, '/').'(?![\p{L}\p{N}_-]|\.[\p{L}\p{N}])';
    }

    private static function normalize(string $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', mb_strtolower(mb_scrub($value))));
    }
}
