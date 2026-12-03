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

namespace Thelia\Api\Resource;

use Propel\Runtime\ActiveRecord\ActiveRecordInterface;

/**
 * A translatable resource some translated fields of which hold a secret: the Propel
 * bridge leaves them out of every read, the writes still reach the model.
 */
interface HidesSecretTranslations
{
    public static function hidesTranslatedField(ActiveRecordInterface $propelModel, string $field): bool;
}
