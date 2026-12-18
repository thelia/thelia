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

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Thelia\Core\Security\Encryption\SecretCipher;

/**
 * Prints a new encryption key, alone on its line, so that it can be piped to the Symfony
 * secrets vault without showing on screen, with
 * `php Thelia thelia:secrets:generate-key | php bin/console secrets:set THELIA_ENCRYPTION_KEY -`.
 */
#[AsCommand(name: 'thelia:secrets:generate-key', description: 'Print a new key for THELIA_ENCRYPTION_KEY')]
final class SecretsGenerateKeyCommand extends Command
{
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln(SecretCipher::generateKey(), OutputInterface::OUTPUT_RAW | OutputInterface::VERBOSITY_QUIET);

        return Command::SUCCESS;
    }
}
