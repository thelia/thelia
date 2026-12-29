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

use Thelia\Core\HttpFoundation\RequestSecretMasker;

$pdo = $database->getConnection();

// `admin_log`.`request` keeps the request behind each entry. The forms that carry a
// password, a key or a token used to be written there as they were sent: the entries
// written before are masked the way the new ones are.
//
// A masked entry stays as it is, so replaying this script changes nothing. Read by the
// primary key and a few at a time: the table may hold several hundred thousand rows.

$read = $pdo->prepare('SELECT `id`, `request` FROM `admin_log` WHERE `id` > :id AND `request` IS NOT NULL ORDER BY `id` LIMIT 200');
$write = $pdo->prepare('UPDATE `admin_log` SET `request` = :request WHERE `id` = :id');
$lastId = 0;

do {
    $read->execute(['id' => $lastId]);
    $entries = $read->fetchAll(PDO::FETCH_ASSOC);

    foreach ($entries as $entry) {
        $lastId = (int) $entry['id'];
        $masked = RequestSecretMasker::mask((string) $entry['request']);

        if ($masked !== $entry['request']) {
            $write->execute(['request' => $masked, 'id' => $lastId]);
        }
    }
} while ($entries !== []);
