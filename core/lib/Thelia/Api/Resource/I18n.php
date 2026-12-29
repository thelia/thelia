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

use Symfony\Component\Serializer\Annotation\Ignore;

class I18n
{
    #[Ignore]
    public ?int $id = null;

    /** @var list<string>|null the fields of the payload it was built from, null when built field by field */
    private ?array $receivedFields = null;

    public function __construct($data = [])
    {
        if (0 < \func_num_args() && \is_array($data)) {
            $this->receivedFields = array_map(static fn (string|int $field): string => lcfirst((string) $field), array_keys($data));
        }

        foreach ($data as $field => $value) {
            $setter = 'set'.ucfirst((string) $field);

            if (method_exists($this, $setter)) {
                $this->{$setter}($value);
            }
        }
    }

    /**
     * Whether the payload left the field out, as opposed to sending it null, and nothing gave it a
     * value since.
     */
    public function leavesOut(string $field): bool
    {
        $field = lcfirst($field);

        return null !== $this->receivedFields && !\in_array($field, $this->receivedFields, true) && !isset($this->{$field});
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setId(?int $id): self
    {
        $this->id = $id;

        return $this;
    }
}
