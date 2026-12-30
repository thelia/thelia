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

namespace Thelia\Core\File;

use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\ActiveQuery\ModelCriteria;
use Thelia\Log\Tlog;
use Thelia\Model\BrandDocumentQuery;
use Thelia\Model\CategoryDocumentQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Model\ContentDocumentQuery;
use Thelia\Model\FolderDocumentQuery;
use Thelia\Model\ProductDocumentQuery;

/**
 * A document the merchant hid has no copy in the public document cache.
 *
 * Only the documents of the core are looked at, by the folder they are stored in. A module
 * publishes its own files under its own rules.
 */
final class HiddenDocument
{
    public const string ADMIN_ROUTE = 'admin.document.file';

    public const array TYPES = ['brand', 'category', 'content', 'folder', 'product'];

    /**
     * @return array{type: string, id: int}|null the hidden document that stores this file, null
     *                                           when a shown document stores it too or when it
     *                                           belongs to no document of the core
     */
    public static function storing(string $sourceFile): ?array
    {
        $directory = realpath(\dirname($sourceFile));

        if (false === $directory) {
            return null;
        }

        $hidden = null;

        foreach (self::TYPES as $type) {
            // The folder of a type may be a link to a directory of another name.
            $storage = realpath(self::storageDirectory($type));

            if (false === $storage || !str_starts_with($directory.DS, $storage.DS)) {
                continue;
            }

            // The name may carry a folder.
            $file = ltrim(substr($directory, \strlen($storage)).DS.basename($sourceFile), DS);

            foreach (self::query($type)->filterBy('File', $file)->select(['Id', 'File', 'Visible'])->find()->getData() as $row) {
                // The database compares without case nor accents.
                if ($file !== $row['File']) {
                    continue;
                }

                if (1 === (int) $row['Visible']) {
                    return null;
                }

                $hidden ??= ['type' => $type, 'id' => (int) $row['Id']];
            }
        }

        return $hidden;
    }

    /**
     * Removes the public copy of a file, unless a shown document of the same type is served by it.
     *
     * @return bool false when the copy could not be removed, which the log then tells
     */
    public static function withdraw(string $type, string $file): bool
    {
        $name = strtolower(basename($file));
        $published = self::publicDirectory($type).'/'.$name;

        if ('' === $name || (!is_link($published) && !is_file($published))) {
            return true;
        }

        $shown = self::query($type)->filterBy('Visible', 1)->filterBy('File', '%'.addcslashes($name, '\\%_'), Criteria::LIKE)->select(['File'])->find()->getData();

        return self::isServingOneOf($published, $type, $shown) || self::remove($published);
    }

    /**
     * Removes from the public folder of each type every copy that serves no shown document: those
     * of the hidden documents, and those left by the files replaced since.
     *
     * @return list<string> what the shop is told, one sentence for each reason a copy may remain
     */
    public static function withdrawEveryUnusedCopy(): array
    {
        $cacheDirectory = trim((string) ConfigQuery::read('document_cache_dir_from_web_root', 'cache'.DS.'documents'), '/\\');

        // Without a directory of its own, the cache shares the web root with the files of the shop.
        if ('' === $cacheDirectory || '.' === $cacheDirectory || str_contains($cacheDirectory, '..')) {
            return [\sprintf('The setting document_cache_dir_from_web_root ("%s") gives the public copies of the documents no directory of their own under the web root: none was checked, and those of hidden or replaced documents may still be public. Give it a directory such as cache/documents, then delete the copies left in the former one, once sure that the originals are not stored there.', $cacheDirectory)];
        }

        $failures = [];
        $sharedFolders = [];

        foreach (self::TYPES as $type) {
            $directory = self::publicDirectory($type);

            if (!is_dir($directory)) {
                continue;
            }

            if (self::holdsTheOriginals($directory)) {
                $sharedFolders[] = $directory;

                continue;
            }

            $entries = @scandir($directory);

            if (false === $entries) {
                $failures[] = $directory;

                continue;
            }

            $shown = [];

            foreach (self::query($type)->filterBy('Visible', 1)->select(['File'])->find()->getData() as $file) {
                $shown[strtolower(basename((string) $file))][] = (string) $file;
            }

            foreach ($entries as $entry) {
                $published = $directory.'/'.$entry;

                if (str_starts_with($entry, '.') || (!is_link($published) && !is_file($published))) {
                    continue;
                }

                if (!self::isServingOneOf($published, $type, $shown[$entry] ?? []) && !self::remove($published)) {
                    $failures[] = $published;
                }
            }
        }

        $messages = [];

        if ([] !== $failures) {
            $messages[] = \sprintf('Some public copies of hidden or replaced documents could not be removed (%s). Delete them from the document cache directory.', implode(', ', $failures));
        }

        if ([] !== $sharedFolders) {
            $messages[] = $message = self::sharedFoldersMessage($sharedFolders);
            Tlog::getInstance()->addError($message);
        }

        return $messages;
    }

    /**
     * @param list<string> $files the files the shown documents of the type store
     */
    private static function isServingOneOf(string $published, string $type, array $files): bool
    {
        foreach ($files as $file) {
            // The database compares without case nor accents.
            if (basename($published) !== strtolower(basename($file))) {
                continue;
            }

            if (is_link($published)) {
                if (basename((string) readlink($published)) === basename($file)) {
                    return true;
                }

                continue;
            }

            $storedFile = self::storageDirectory($type).DS.$file;

            // Without its stored file, a shown document has nothing but this copy.
            if (!is_file($storedFile) || (filesize($published) === filesize($storedFile) && hash_file('sha256', $published) === hash_file('sha256', $storedFile))) {
                return true;
            }
        }

        return false;
    }

    private static function remove(string $published): bool
    {
        if (self::holdsTheOriginals(\dirname($published))) {
            Tlog::getInstance()->addError(self::sharedFoldersMessage([\dirname($published)]));

            return false;
        }

        if (@unlink($published) || (!is_link($published) && !file_exists($published))) {
            return true;
        }

        Tlog::getInstance()->addError(\sprintf('The public copy %s of a document could not be removed: the web server still serves it. Check the rights on its directory, then delete it.', $published));

        return false;
    }

    /**
     * Whether a public folder is a storage folder of the documents, or is inside one: through a
     * link, a mount or the settings, what it holds is then the originals, not copies.
     */
    private static function holdsTheOriginals(string $directory): bool
    {
        clearstatcache(true);
        $storageFolders = [];

        foreach (self::TYPES as $type) {
            if (false !== $storage = @stat(self::storageDirectory($type))) {
                $storageFolders[] = [$storage['dev'], $storage['ino']];
            }
        }

        for ($folder = realpath($directory); false !== $folder; $folder = $parent) {
            $identity = @stat($folder);

            if (false !== $identity && \in_array([$identity['dev'], $identity['ino']], $storageFolders, true)) {
                return true;
            }

            if ($folder === $parent = \dirname($folder)) {
                break;
            }
        }

        return false;
    }

    /**
     * @param non-empty-list<string> $folders
     */
    private static function sharedFoldersMessage(array $folders): string
    {
        return \sprintf('The public cache of the documents and their storage share the same folder (%s): nothing was removed from it, and the hidden documents stay public there. Separate the two: remove the link between them, or change the setting documents_library_path or document_cache_dir_from_web_root.', implode(', ', $folders));
    }

    private static function publicDirectory(string $type): string
    {
        return rtrim(THELIA_WEB_DIR, '/').'/'.ConfigQuery::read('document_cache_dir_from_web_root', 'cache'.DS.'documents').'/'.$type;
    }

    private static function query(string $type): ModelCriteria
    {
        return match ($type) {
            'brand' => BrandDocumentQuery::create(),
            'category' => CategoryDocumentQuery::create(),
            'content' => ContentDocumentQuery::create(),
            'folder' => FolderDocumentQuery::create(),
            'product' => ProductDocumentQuery::create(),
            default => throw new \InvalidArgumentException(\sprintf('"%s" is not a document type of the core.', $type)),
        };
    }

    private static function storageDirectory(string $type): string
    {
        $library = ConfigQuery::read('documents_library_path');

        return (null === $library ? THELIA_LOCAL_DIR.'media'.DS.'documents' : THELIA_ROOT.$library).DS.$type;
    }
}
