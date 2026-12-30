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

namespace Thelia\Core\Event;

use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\EventDispatcher\Event;
use Thelia\Core\Serializer\SerializerInterface;
use Thelia\Core\Translation\StoredMessage;
use Thelia\Domain\DataTransfer\Import\AbstractImport;
use Thelia\Model\Admin;

/**
 * Class ImportEvent.
 *
 * @author Jérôme Billiras <jbilliras@openstudio.fr>
 */
class ImportEvent extends Event
{
    /** @var array Errors list */
    protected array $errors = [];

    /**
     * Event constructor.
     *
     * @param AbstractImport      $import     An import
     * @param SerializerInterface $serializer A serializer interface
     * @param Admin|null          $admin      The administrator who launched it, null for the console
     */
    public function __construct(protected AbstractImport $import, protected SerializerInterface $serializer, private readonly ?Admin $admin = null)
    {
    }

    public function getAdmin(): ?Admin
    {
        return $this->admin;
    }

    /**
     * Get import.
     *
     * @return AbstractImport An import
     */
    public function getImport(): AbstractImport
    {
        return $this->import;
    }

    /**
     * Set import.
     *
     * @param AbstractImport $import An import
     *
     * @return $this Return $this, allow chaining
     */
    public function setImport(AbstractImport $import): static
    {
        $this->import = $import;

        return $this;
    }

    /**
     * Get serializer.
     *
     * @return SerializerInterface A serializer interface
     */
    public function getSerializer(): SerializerInterface
    {
        return $this->serializer;
    }

    /**
     * Set serializer.
     *
     * @param SerializerInterface $serializer A serializer interface
     *
     * @return $this Return $this, allow chaining
     */
    public function setSerializer(SerializerInterface $serializer): static
    {
        $this->serializer = $serializer;

        return $this;
    }

    /**
     * The refused rows, each reason as text in the language of the translator: to show
     * them, never to write them back with setErrors(), which would freeze a message in
     * the language of the run. A listener adds a reason with addError().
     *
     * @return array<string> Errors list
     */
    public function getErrors(): array
    {
        return array_map(
            static fn (mixed $error): string => $error instanceof TranslatableMessage ? StoredMessage::translate($error) : (string) $error,
            $this->errors,
        );
    }

    /**
     * The refused rows as the import gave them: a reason that is a message stays one,
     * to be translated when it is read.
     *
     * @return array<string|TranslatableMessage>
     */
    public function getErrorMessages(): array
    {
        return $this->errors;
    }

    /**
     * Replaces the refused rows. A listener that only adds one calls addError(); one
     * that rewrites the list starts from getErrorMessages(), not from getErrors().
     *
     * @param array<string|TranslatableMessage> $errors Errors list
     *
     * @return $this Return $this, allow chaining
     */
    public function setErrors(array $errors): static
    {
        $this->errors = $errors;

        return $this;
    }

    /**
     * Adds a reason to the refused rows; a message is translated when the result is read,
     * in the language of whoever reads it.
     */
    public function addError(string|TranslatableMessage $error): static
    {
        $this->errors[] = $error;

        return $this;
    }
}
