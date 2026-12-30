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

use Thelia\Core\File\HiddenDocument;

// The public document cache holds the copies of the shown documents alone: the copies of the
// hidden ones, and those of the files replaced since, are removed. The others stay, their
// addresses are in pages, mails and search engines. Replaying this script changes nothing.
//
// A copy that cannot be removed does not stop the update: the shop is told which one it is.
// Nothing is removed from a public folder that is also where the documents are stored.

try {
    $messages = HiddenDocument::withdrawEveryUnusedCopy();
} catch (Throwable $throwable) {
    $messages = [sprintf('The public copies of hidden or replaced documents could not be checked (%s). Look for them in the document cache directory.', $throwable->getMessage())];
}

foreach ($messages as $message) {
    $this->setMessage($message, 'warning');
}
