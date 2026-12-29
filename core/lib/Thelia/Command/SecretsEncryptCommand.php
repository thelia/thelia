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

namespace Thelia\Command;

use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\ActiveRecord\ActiveRecordInterface;
use Propel\Runtime\Propel;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Thelia\Core\Security\Encryption\EncryptionKeyException;
use Thelia\Core\Security\Encryption\SecretCipher;
use Thelia\Model\AdminTwoFactorQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Model\CustomerPaymentMethodQuery;
use Thelia\Model\Map\ConfigTableMap;
use Thelia\Model\ModuleConfigI18nQuery;
use Thelia\Model\ModuleConfigQuery;
use Thelia\Model\ModuleQuery;
use Thelia\Model\SaleUnitModuleConfigQuery;
use Thelia\Model\WebhookSubscriptionQuery;
use Thelia\Module\ModuleSecretSettings;

/**
 * Brings every stored secret under the current key (THELIA_ENCRYPTION_KEY): encrypts the
 * ones still in clear, written by a previous version or before their module declared them,
 * and re-encrypts the ones a previous key encrypted.
 *
 * The previous key never travels as an argument of the command line (it would show in the
 * process list and the shell history): it is read from THELIA_ENCRYPTION_PREVIOUS_KEY, or
 * from the first line of the standard input with --stdin. The secrets are rewritten by
 * batches, each in its own transaction, and a value the current key already opens is left
 * alone: a run that stopped is resumed by running the command again.
 */
#[AsCommand(name: 'thelia:secrets:encrypt', description: 'Encrypt the stored secrets with THELIA_ENCRYPTION_KEY, after a key change or an update')]
final class SecretsEncryptCommand extends Command
{
    public const string PREVIOUS_KEY_VARIABLE = 'THELIA_ENCRYPTION_PREVIOUS_KEY';

    private const int BATCH_SIZE = 50;

    public function __construct(private readonly SecretCipher $cipher)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('stdin', null, InputOption::VALUE_NONE, 'Read the previous key from the first line of the standard input instead of '.self::PREVIOUS_KEY_VARIABLE)
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Tell what would be encrypted, write nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dryRun = (bool) $input->getOption('dry-run');

        try {
            $this->cipher->keyId();
        } catch (EncryptionKeyException $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }

        try {
            $previous = $this->previousCipher($input);
        } catch (EncryptionKeyException) {
            $io->error(\sprintf('The previous key is not a key: give the base64 value that was in %s.', SecretCipher::ENVIRONMENT_VARIABLE));

            return Command::INVALID;
        }

        $counts = ['encrypted' => 0, 're-encrypted' => 0, 'unchanged' => 0];
        $unreadable = [];

        foreach ($this->locations() as [$label, $rows, $read, $write]) {
            foreach (array_chunk($rows, self::BATCH_SIZE) as $batch) {
                $connection = Propel::getWriteConnection(ConfigTableMap::DATABASE_NAME);
                $connection->beginTransaction();

                try {
                    foreach ($batch as $row) {
                        $stored = $read($row);
                        $where = $label.' #'.$this->rowName($row);
                        $outcome = $this->rewrap($stored, $previous);

                        if (null === $outcome) {
                            $unreadable[] = $where;

                            continue;
                        }

                        [$kind, $value] = $outcome;
                        ++$counts[$kind];

                        if ('unchanged' !== $kind && !$dryRun) {
                            $write($row, $value);
                            $row->save($connection);
                        }
                    }

                    $connection->commit();
                } catch (\Throwable $error) {
                    $connection->rollBack();

                    throw $error;
                }
            }
        }

        ModuleConfigQuery::resetConfigCache();
        ConfigQuery::resetCache();

        $summary = \sprintf(
            '%s%d secret(s) encrypted, %d re-encrypted from the previous key, %d already under the current key.',
            $dryRun ? 'Dry run, nothing written: ' : '',
            $counts['encrypted'],
            $counts['re-encrypted'],
            $counts['unchanged'],
        );

        if ([] !== $unreadable) {
            $io->error([$summary, \sprintf('Not readable with the current or the previous key, left as they are: %s.', implode(', ', $unreadable))]);

            return Command::FAILURE;
        }

        $io->success($summary);

        return Command::SUCCESS;
    }

    /**
     * @return array{0: 'encrypted'|'re-encrypted'|'unchanged', 1: string}|null null when no key opens the value
     */
    private function rewrap(?string $stored, ?SecretCipher $previous): ?array
    {
        if (null === $stored || '' === $stored) {
            return ['unchanged', (string) $stored];
        }

        if (!SecretCipher::isEncrypted($stored)) {
            return ['encrypted', $this->cipher->encrypt($stored)];
        }

        $keyId = SecretCipher::keyIdOf($stored);

        if ($keyId === $this->cipher->keyId()) {
            return ['unchanged', $stored];
        }

        if (null === $previous || $keyId !== $previous->keyId()) {
            return null;
        }

        try {
            return ['re-encrypted', $this->cipher->encrypt($previous->decrypt($stored))];
        } catch (\RuntimeException) {
            return null;
        }
    }

    /**
     * Where secrets are stored: a label, the rows, how to read the stored value and how to
     * write a new one. The models seal a value in clear when they save it, and keep an
     * encrypted one as it is.
     *
     * @return iterable<array{0: string, 1: list<ActiveRecordInterface>, 2: \Closure, 3: \Closure}>
     */
    private function locations(): iterable
    {
        $secretConfigIds = [];

        foreach (ModuleQuery::create()->find() as $module) {
            $names = ModuleSecretSettings::namesOf((int) $module->getId());

            if ([] !== $names) {
                $ids = ModuleConfigQuery::create()->filterByModuleId($module->getId())->filterByName($names, Criteria::IN)->select('id')->find()->getData();
                array_push($secretConfigIds, ...$ids);
            }
        }

        $moduleSettings = ModuleConfigI18nQuery::create()
            ->filterById($secretConfigIds, Criteria::IN)
            ->_or()
            ->filterByValue('thelia:enc:%', Criteria::LIKE)
            ->find()
            ->getData();

        yield ['module_config_i18n', $moduleSettings, static fn ($row): ?string => $row->getValue(), static fn ($row, string $value) => $row->setValue($value)];

        $saleUnitSettings = array_values(array_filter(
            SaleUnitModuleConfigQuery::create()->find()->getData(),
            static fn ($row): bool => true === $row->getSecret()
                || ModuleSecretSettings::isSecret((int) $row->getModuleId(), (string) $row->getName())
                || SecretCipher::isEncrypted($row->getValue()),
        ));

        yield ['sale_unit_module_config', $saleUnitSettings, static fn ($row): ?string => $row->getValue(), static fn ($row, string $value) => $row->setValue($value)];

        yield ['config', ConfigQuery::create()->filterByName(ConfigQuery::SECRET_NAMES, Criteria::IN)->find()->getData(), static fn ($row): ?string => $row->getStoredValue(), static fn ($row, string $value) => $row->setValue($value)];

        yield ['admin_two_factor', AdminTwoFactorQuery::create()->find()->getData(), static fn ($row): ?string => $row->getStoredSecret(), static fn ($row, string $value) => $row->setSecret($value)];

        yield ['webhook_subscription', WebhookSubscriptionQuery::create()->find()->getData(), static fn ($row): ?string => $row->getStoredSecret(), static fn ($row, string $value) => $row->setSecret($value)];

        yield ['customer_payment_method', CustomerPaymentMethodQuery::create()->find()->getData(), static fn ($row): ?string => $row->getStoredToken(), static fn ($row, string $value) => $row->setToken($value)];
    }

    private function rowName(ActiveRecordInterface $row): string
    {
        $primaryKey = $row->getPrimaryKey();

        return \is_array($primaryKey) ? implode('/', $primaryKey) : (string) $primaryKey;
    }

    private function previousCipher(InputInterface $input): ?SecretCipher
    {
        $previousKey = $input->getOption('stdin')
            ? trim((string) fgets($input instanceof StreamableInputInterface && null !== $input->getStream() ? $input->getStream() : \STDIN))
            : trim((string) ($_SERVER[self::PREVIOUS_KEY_VARIABLE] ?? $_ENV[self::PREVIOUS_KEY_VARIABLE] ?? getenv(self::PREVIOUS_KEY_VARIABLE)));

        if ('' === $previousKey) {
            return null;
        }

        $previous = new SecretCipher($previousKey);
        $previous->keyId();

        return $previous;
    }
}
