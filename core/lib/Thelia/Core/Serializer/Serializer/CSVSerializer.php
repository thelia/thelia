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

namespace Thelia\Core\Serializer\Serializer;

use Symfony\Component\Translation\TranslatableMessage;
use Thelia\Core\Serializer\AbstractSerializer;
use Thelia\Domain\DataTransfer\Export\SpreadsheetFormulaGuard;

/**
 * Class CSVSerializer.
 *
 * A CSV file is opened in a spreadsheet, so a text cell the spreadsheet would run as a
 * formula is written as text, whatever export produced it.
 *
 * @author Jérôme Billiras <jbilliras@openstudio.fr>
 */
class CSVSerializer extends AbstractSerializer
{
    /** Both separators a spreadsheet may split a line on, whichever one the file uses. */
    private const string LIST_SEPARATORS = ',;';

    protected string $delimiter = ',';
    protected string $enclosure = '"';

    /**
     * RFC 4180 has no escape character: a quote inside a field is doubled.
     * Spreadsheet software follows that rule, and PHP itself is moving to it
     * (8.4 deprecates relying on the historical backslash default), so it is
     * passed explicitly rather than inherited.
     */
    protected string $escape = '';
    private ?array $headers = null;

    /** @var list<TranslatableMessage> the lines the last unserialize() refused, each with its reason */
    private array $rowErrors = [];

    public function getId(): string
    {
        return 'thelia.csv';
    }

    public function getName(): string
    {
        return 'CSV';
    }

    public function getExtension(): string
    {
        return 'csv';
    }

    public function getMimeType(): string
    {
        return 'text/csv';
    }

    /**
     * Set delimiter char.
     *
     * @param string $delimiter Delimiter char
     *
     * @return $this Return $this, allow chaining
     */
    public function setDelimiter(string $delimiter): self
    {
        $this->delimiter = $delimiter;

        return $this;
    }

    /**
     * Set enclosure char.
     *
     * @param string $enclosure Enclosure char
     *
     * @return $this Return $this, allow chaining
     */
    public function setEnclosure(string $enclosure): self
    {
        $this->enclosure = $enclosure;

        return $this;
    }

    public function prepareFile(\SplFileObject $fileObject): void
    {
        $this->headers = null;
    }

    public function serialize(mixed $data): string
    {
        if (null === $this->headers) {
            $this->headers = array_keys($data);
        }

        foreach ($data as &$value) {
            if (\is_array($value)) {
                $value = \gettype($value);
            }

            $value = SpreadsheetFormulaGuard::neutralize($value);
        }
        unset($value);

        return $this->row($data);
    }

    /**
     * Writes a line as fputcsv() does, which encloses a field holding the delimiter, the
     * enclosure, a space or a line break, and also encloses a field holding either list
     * separator: a spreadsheet set to the other one, as French ones are, splits a bare
     * `Rue;=1+2` into two cells and runs the second one.
     *
     * @param array<mixed> $fields
     */
    private function row(array $fields): string
    {
        $cells = [];

        foreach ($fields as $field) {
            $cell = (string) $field;

            if (false !== strpbrk($cell, $this->delimiter.$this->enclosure.self::LIST_SEPARATORS." \t\r\n")) {
                $cell = $this->enclosure.str_replace($this->enclosure, $this->enclosure.$this->enclosure, $cell).$this->enclosure;
            }

            $cells[] = $cell;
        }

        return implode($this->delimiter, $cells)."\n";
    }

    public function finalizeFile(\SplFileObject $fileObject): void
    {
        if (null !== $this->headers) {
            // Create tmp file with header
            $fd = fopen('php://temp', 'w+');
            fputcsv($fd, $this->headers, $this->delimiter, $this->enclosure, $this->escape);

            // Copy file content into tmp file
            $fileObject->rewind();
            fwrite($fd, file_get_contents($fileObject->getPathname()));

            // Overwrite file content with tmp content
            rewind($fd);
            $fileObject->rewind();
            $fileObject->fwrite(stream_get_contents($fd));
            clearstatcache(true, $fileObject->getPathname());

            fclose($fd);
        }

        // An export without any row leaves an empty file: there is no line feed to remove.
        if (0 === $fileObject->getSize()) {
            return;
        }

        // Remove last line feed
        $fileObject->ftruncate($fileObject->getSize() - 1);

        clearstatcache(true, $fileObject->getPathname());
    }

    /**
     * The lines the last unserialize() left out, each with its reason, a message
     * translated when it is read.
     *
     * @return list<TranslatableMessage>
     */
    public function getRowErrors(): array
    {
        return $this->rowErrors;
    }

    /**
     * A spreadsheet saves "CSV UTF-8" with a byte order mark and, set to a European
     * locale, with semicolons: the mark is skipped, and the separator the header line
     * uses is read when it is not the configured one. A line whose number of cells is
     * not the header's is not read: it is kept in getRowErrors().
     *
     * @return list<array>
     */
    public function unserialize(\SplFileObject $fileObject): array
    {
        $data = [];
        $this->rowErrors = [];

        $fileObject->fseek(0);
        $start = "\xEF\xBB\xBF" === $fileObject->fread(3) ? 3 : 0;
        $fileObject->fseek($start);
        $delimiter = $this->delimiterOf((string) $fileObject->fgets());
        $fileObject->fseek($start);

        $this->headers = null;
        $line = 0;

        while (false !== $row = $fileObject->fgetcsv($delimiter, $this->enclosure, $this->escape)) {
            ++$line;

            // A blank line, the one a file ends with included.
            if ([null] === $row || [] === $row) {
                continue;
            }

            if (null === $this->headers) {
                $this->headers = $row;
                continue;
            }

            if (\count($row) !== \count($this->headers)) {
                $this->rowErrors[] = new TranslatableMessage(
                    'Line %line has %count cell(s) where the header has %expected: the line was refused',
                    ['%line' => $line, '%count' => \count($row), '%expected' => \count($this->headers)],
                );
                continue;
            }

            $data[] = array_combine(
                $this->headers,
                $row,
            );
        }

        return $data;
    }

    /** The configured delimiter, or the other list separator when only that one is in the header line. */
    private function delimiterOf(string $header): string
    {
        if (str_contains($header, $this->delimiter)) {
            return $this->delimiter;
        }

        foreach (str_split(self::LIST_SEPARATORS) as $separator) {
            if (str_contains($header, $separator)) {
                return $separator;
            }
        }

        return $this->delimiter;
    }
}
