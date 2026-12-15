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

namespace Thelia\Install;

/**
 * The files an install writes secrets to, .env.local (database password, APP_SECRET) and
 * the private key that signs the API tokens, are left readable by their owner only. Written
 * with the default umask they are readable by every account of the host.
 *
 * The owner is the account that ran the install: it has to be the one the shop runs as
 * (the PHP-FPM or web server account), or that account has to be given read access, as the
 * installers say when they restrict a file.
 *
 * @internal
 */
final readonly class SecretFilePermissions
{
    public const int MODE = 0o600;

    /**
     * @return bool false when the file exists and could not be restricted; true when it is
     *              restricted, or does not exist
     */
    public static function restrict(string $path): bool
    {
        if (!is_file($path)) {
            return true;
        }

        if (!@chmod($path, self::MODE)) {
            return false;
        }

        clearstatcache(true, $path);

        return self::MODE === (fileperms($path) & 0o777);
    }
}
