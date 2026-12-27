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

use Thelia\Model\ConfigQuery;

/**
 * Single source of truth for what may be uploaded in a Thelia shop.
 *
 * Images and videos are restricted by a mime type whitelist, documents by an
 * extension blacklist. Both lists ship with a safe default and can be adjusted per shop
 * through a configuration variable, so that a legitimate file type nobody
 * anticipated does not require a core patch:
 *
 *   image_upload_allowed_mime_types    image/jpeg, image/png, image/avif
 *   video_upload_allowed_mime_types    video/mp4, video/webm, video/ogg
 *   document_upload_forbidden_extensions   php, phtml, exe, html
 *
 * An empty or missing variable means "use the default list". Loosening these
 * variables can never re-enable a server-executable extension, nor a document a
 * browser runs as a page or a script: those floors are enforced unconditionally by
 * FileProcessorService.
 *
 * @author manuel raynaud <manu@raynaud.io>
 */
class FileConfiguration
{
    public const IMAGE_MIME_TYPES_VARIABLE = 'image_upload_allowed_mime_types';

    public const DOCUMENT_EXTENSION_BLACKLIST_VARIABLE = 'document_upload_forbidden_extensions';

    public const VIDEO_MIME_TYPES_VARIABLE = 'video_upload_allowed_mime_types';

    /**
     * Mime types accepted for an image upload, in the absence of a shop configuration.
     */
    public const DEFAULT_IMAGE_MIME_TYPES = [
        'image/jpeg',
        'image/png',
        'image/gif',
        'image/webp',
        'image/svg+xml',
    ];

    /**
     * Mime types accepted for a video upload, in the absence of a shop configuration.
     *
     * Only the three formats every current browser plays natively: the shop serves
     * the uploaded file as it is, and never transcodes it.
     */
    public const DEFAULT_VIDEO_MIME_TYPES = [
        'video/mp4',
        'video/webm',
        'video/ogg',
    ];

    /**
     * Extensions refused for a document upload, in the absence of a shop configuration.
     */
    public const DEFAULT_DOCUMENT_EXTENSION_BLACKLIST = [
        'php', 'php3', 'php4', 'php5', 'php6', 'php7', 'php8',
        'phtml', 'phtm', 'pht', 'phps', 'phpt', 'phar',
        'shtml', 'shtm', 'stm',
        'asp', 'aspx', 'jsp', 'jspx',
        'cgi', 'pl', 'py', 'sh',
        'htaccess', 'htpasswd',
        'exe', 'bat', 'cmd', 'com',
        ...self::BROWSER_ACTIVE_DOCUMENT_EXTENSIONS,
    ];

    /**
     * Extensions a web server serves with a type a browser opens as a page or runs as
     * a script: HTML, XHTML and the XML types (an XHTML script element runs in any XML
     * document), the XSL stylesheets that turn XML into a page, and JavaScript. Every
     * one of them is in the stock nginx or Debian mime table under such a type.
     *
     * A document is published in the web space and served from the shop origin, so
     * these are refused for every document upload, whatever the configuration above
     * says. SVG is not listed: an uploaded SVG is stripped of its active content
     * (SvgSanitizer). Its compressed form is, the sanitizer cannot read it.
     */
    public const BROWSER_ACTIVE_DOCUMENT_EXTENSIONS = [
        'html', 'htm', 'xhtml', 'xhtm', 'xht', 'mht', 'mhtml',
        'xml', 'xsl', 'xslt', 'rdf', 'mml', 'atom', 'rss', 'xspf', 'kml', 'xul',
        'svgz',
        'js', 'mjs', 'cjs',
    ];

    /**
     * Extensions a web server may be configured to execute. They are refused on
     * every upload path, whatever the configuration above says, and whether they
     * end the file name or sit in the middle of it ("shell.php.jpg"). Only
     * extensions that never collide with a legitimate locale or type suffix are
     * listed, to avoid false positives.
     */
    public const SERVER_EXECUTABLE_EXTENSIONS = [
        'php', 'php3', 'php4', 'php5', 'php6', 'php7', 'php8',
        'phtml', 'phtm', 'pht', 'phps', 'phpt', 'phar',
        'shtml', 'shtm', 'stm',
        'htaccess', 'htpasswd',
    ];

    /**
     * Mime types content sniffing reports for a PHP script. A file holding one is never
     * stored, whatever its name: a shop that includes it, or a web server told to run
     * it, would execute it.
     */
    public const SERVER_EXECUTABLE_MIME_TYPES = [
        'text/x-php',
        'application/x-php',
        'application/x-httpd-php',
    ];

    /**
     * Extensions a mime type is allowed to carry, so that a PNG named ".jpg"
     * is rejected. A mime type absent from this table is matched on the mime
     * type alone, which lets a shop add a new one without a core change.
     */
    private const array MIME_TYPE_EXTENSIONS = [
        'image/jpeg' => ['jpg', 'jpeg'],
        'image/png' => ['png'],
        'image/gif' => ['gif'],
        'image/webp' => ['webp'],
        'image/svg+xml' => ['svg'],
        'image/avif' => ['avif'],
        'image/bmp' => ['bmp'],
        'image/tiff' => ['tif', 'tiff'],
        'image/vnd.microsoft.icon' => ['ico'],
        'image/x-icon' => ['ico'],
        'image/heic' => ['heic'],
        'video/mp4' => ['mp4', 'm4v'],
        'video/webm' => ['webm'],
        'video/ogg' => ['ogv', 'ogg'],
    ];

    /**
     * @return array{objectType: string, validMimeTypes: array<string, list<string>>, extBlackList: list<string>}
     */
    public static function getImageConfig(): array
    {
        return [
            'objectType' => 'image',
            'validMimeTypes' => self::buildMimeTypeMap(
                self::readList(self::IMAGE_MIME_TYPES_VARIABLE, self::DEFAULT_IMAGE_MIME_TYPES),
            ),
            'extBlackList' => [],
        ];
    }

    /**
     * @return array{objectType: string, validMimeTypes: array<string, list<string>>, extBlackList: list<string>}
     */
    public static function getDocumentConfig(): array
    {
        return [
            'objectType' => 'document',
            'validMimeTypes' => [],
            'extBlackList' => self::readList(
                self::DOCUMENT_EXTENSION_BLACKLIST_VARIABLE,
                self::DEFAULT_DOCUMENT_EXTENSION_BLACKLIST,
            ),
        ];
    }

    /**
     * @return array{objectType: string, validMimeTypes: array<string, list<string>>, extBlackList: list<string>}
     */
    public static function getVideoConfig(): array
    {
        return [
            'objectType' => 'video',
            'validMimeTypes' => self::buildMimeTypeMap(
                self::readList(self::VIDEO_MIME_TYPES_VARIABLE, self::DEFAULT_VIDEO_MIME_TYPES),
            ),
            'extBlackList' => [],
        ];
    }

    /**
     * Constraints to apply to an upload of the given object type, for callers
     * that do not carry their own policy. Unknown object types get no constraint.
     *
     * @return array{objectType: string, validMimeTypes: array<string, list<string>>, extBlackList: list<string>}
     */
    public static function getConfig(string $objectType): array
    {
        return match ($objectType) {
            'image' => self::getImageConfig(),
            'document' => self::getDocumentConfig(),
            'video' => self::getVideoConfig(),
            default => ['objectType' => $objectType, 'validMimeTypes' => [], 'extBlackList' => []],
        };
    }

    /**
     * Returns the first server-executable extension segment found in the file name
     * (terminal or not), or null when the name is safe.
     */
    public static function findExecutableExtension(string $fileName): ?string
    {
        $segments = explode('.', strtolower($fileName));
        // Drop the base name; only extension segments are relevant.
        array_shift($segments);

        foreach ($segments as $segment) {
            if (\in_array($segment, self::SERVER_EXECUTABLE_EXTENSIONS, true)) {
                return $segment;
            }
        }

        return null;
    }

    /**
     * Whether the file holds an opening tag PHP executes, wherever it sits: an image
     * that is also a script (polyglot) runs as soon as a server or an include treats
     * it as PHP. "<?php" followed by a blank is searched in every file; the short echo
     * tag "<?=" only in text, where it cannot occur by chance as it does in compressed
     * binary data. The file is read in blocks, never in full.
     */
    public static function containsPhpOpeningTag(string $path, ?string $mimeType): bool
    {
        $handle = @fopen($path, 'r');

        if (false === $handle) {
            return false;
        }

        $pattern = str_starts_with((string) $mimeType, 'text/') ? '/<\?(?:php\s|=)/i' : '/<\?php\s/i';
        // The longest tag searched is six bytes: five carried over find one split between two blocks.
        $carriedOver = '';

        try {
            while (!feof($handle)) {
                $block = fread($handle, 65536);

                if (false === $block) {
                    return false;
                }

                $buffer = $carriedOver.$block;

                if (1 === preg_match($pattern, $buffer)) {
                    return true;
                }

                $carriedOver = substr($buffer, -5);
            }
        } finally {
            fclose($handle);
        }

        // "<?php" closing the file opens PHP as well.
        return 1 === preg_match('/<\?php$/iD', $carriedOver);
    }

    /**
     * Returns the extension of the file name when a browser would open the file as a
     * page or run it as a script (BROWSER_ACTIVE_DOCUMENT_EXTENSIONS), or null.
     */
    public static function findBrowserActiveExtension(string $fileName): ?string
    {
        $extension = strtolower(pathinfo($fileName, \PATHINFO_EXTENSION));

        return \in_array($extension, self::BROWSER_ACTIVE_DOCUMENT_EXTENSIONS, true) ? $extension : null;
    }

    /**
     * The extensions a file of this mime type may carry, the usual one first, or an
     * empty list for a mime type the table does not know.
     *
     * @return list<string>
     */
    public static function extensionsForMimeType(string $mimeType): array
    {
        return self::MIME_TYPE_EXTENSIONS[$mimeType] ?? [];
    }

    /**
     * @param list<string> $default
     *
     * @return list<string>
     */
    private static function readList(string $variableName, array $default): array
    {
        $raw = ConfigQuery::read($variableName);

        if (!\is_string($raw) || '' === trim($raw)) {
            return $default;
        }

        $values = array_values(array_filter(array_map(
            static fn (string $value): string => strtolower(trim($value)),
            explode(',', $raw),
        ), static fn (string $value): bool => '' !== $value));

        return [] === $values ? $default : $values;
    }

    /**
     * @param list<string> $mimeTypes
     *
     * @return array<string, list<string>>
     */
    private static function buildMimeTypeMap(array $mimeTypes): array
    {
        $map = [];

        foreach ($mimeTypes as $mimeType) {
            $map[$mimeType] = self::MIME_TYPE_EXTENSIONS[$mimeType] ?? [];
        }

        return $map;
    }
}
