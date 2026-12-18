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

namespace Thelia\Model;

use Symfony\Component\Translation\TranslatableMessage;
use Thelia\Core\Translation\StoredMessage;
use Thelia\Domain\DataTransfer\Job\DataTransferJob;
use Thelia\Model\Base\ImportJob as BaseImportJob;
use Thelia\Model\Tools\DataTransferJobTrait;

class ImportJob extends BaseImportJob implements DataTransferJob
{
    use DataTransferJobTrait;

    /** What the TEXT column of the refused rows holds, with room to spare. */
    public const ROW_ERRORS_MAX_BYTES = 60000;

    /**
     * Keeps the rows the import refused, each with its reason. A reason given as a
     * message is kept as one ({@see StoredMessage}), to be read in the language of
     * whoever reads it; one given as text is kept as it is. A reason quotes the cell
     * it refused as the file gave it, which may not be UTF-8: such bytes are replaced.
     * Thousands of refused rows do not fit the column: the first ones are kept, and a
     * last line says how many more were refused.
     *
     * @param list<string|TranslatableMessage> $errors
     */
    public function setRowErrorList(array $errors): static
    {
        if ([] === $errors) {
            return $this->setRowErrors(null);
        }

        $kept = [];
        $bytes = 2;

        foreach ($errors as $index => $error) {
            $error = $error instanceof TranslatableMessage ? StoredMessage::toArray($error) : (string) $error;
            $size = \strlen(self::encode([$error]));

            // Room is left for the line telling how many more there are.
            if ($bytes + $size > self::ROW_ERRORS_MAX_BYTES - 200) {
                $kept[] = StoredMessage::toArray(new TranslatableMessage('%count more rows were refused.', ['%count' => \count($errors) - $index]));

                break;
            }

            $kept[] = $error;
            $bytes += $size;
        }

        return $this->setRowErrors(self::encode($kept));
    }

    /**
     * @param list<string|array<string, mixed>> $errors
     */
    private static function encode(array $errors): string
    {
        return json_encode($errors, \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_THROW_ON_ERROR);
    }

    /**
     * The rows the import refused, each with its reason, in the language of the reader
     * (the one of the translator unless a locale is given). A reason kept as text, as
     * every reason written before 3.5.0, reads as it is.
     *
     * @return list<string>
     */
    public function getRowErrorList(?string $locale = null): array
    {
        try {
            $errors = json_decode((string) $this->getRowErrors(), true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        if (!\is_array($errors)) {
            return [];
        }

        return array_values(array_map(static function (mixed $error) use ($locale): string {
            $message = \is_array($error) ? StoredMessage::fromArray($error) : null;

            if (null !== $message) {
                return StoredMessage::translate($message, $locale);
            }

            return \is_scalar($error) ? (string) $error : '';
        }, $errors));
    }
}
