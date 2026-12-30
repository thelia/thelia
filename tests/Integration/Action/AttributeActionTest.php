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

namespace Thelia\Tests\Integration\Action;

use PHPUnit\Framework\Attributes\DataProvider;
use Thelia\Core\Event\Attribute\AttributeCreateEvent;
use Thelia\Core\Event\Attribute\AttributeDeleteEvent;
use Thelia\Core\Event\Attribute\AttributeUpdateEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Model\AttributeQuery;
use Thelia\Model\AttributeTemplateQuery;
use Thelia\Test\ActionIntegrationTestCase;

final class AttributeActionTest extends ActionIntegrationTestCase
{
    public function testCreatePersistsAttributeWithI18n(): void
    {
        $event = new AttributeCreateEvent();
        $event->setTitle('Color')->setLocale('en_US')->setAddToAllTemplates(0);

        $this->dispatch($event, TheliaEvents::ATTRIBUTE_CREATE);

        $attribute = $event->getAttribute();
        self::assertNotNull($attribute);
        self::assertSame('Color', $attribute->setLocale('en_US')->getTitle());
        self::assertGreaterThan(0, $attribute->getPosition());
    }

    /**
     * @return iterable<string, array{mixed, bool}>
     */
    public static function answers(): iterable
    {
        yield 'the box left unticked' => [false, false];
        yield 'nothing said' => [null, false];
        yield 'the former integer, no' => [0, false];
        yield 'the box ticked' => [true, true];
        yield 'the former integer, yes' => [1, true];
    }

    #[DataProvider('answers')]
    public function testItJoinsTheProductTemplatesOnlyWhenAsked(mixed $answer, bool $joins): void
    {
        $template = $this->factory->template();
        $event = new AttributeCreateEvent();
        $event->setTitle('Color')->setLocale('en_US')->setAddToAllTemplates($answer);

        $this->dispatch($event, TheliaEvents::ATTRIBUTE_CREATE);

        self::assertSame($joins ? 1 : 0, AttributeTemplateQuery::create()->filterByAttributeId($event->getAttribute()->getId())->filterByTemplateId($template->getId())->count());
    }

    public function testUpdateReplacesTitle(): void
    {
        $attribute = $this->factory->attribute(['title' => 'Old']);

        $event = new AttributeUpdateEvent($attribute->getId());
        $event
            ->setTitle('Updated')
            ->setLocale('en_US')
            ->setAddToAllTemplates(0)
            ->setDescription('')
            ->setChapo('')
            ->setPostscriptum('');

        $this->dispatch($event, TheliaEvents::ATTRIBUTE_UPDATE);

        $reloaded = AttributeQuery::create()->findPk($attribute->getId());
        self::assertSame('Updated', $reloaded->setLocale('en_US')->getTitle());
    }

    public function testDeleteRemovesAttribute(): void
    {
        $attribute = $this->factory->attribute();
        $attributeId = $attribute->getId();

        $this->dispatch(new AttributeDeleteEvent($attributeId), TheliaEvents::ATTRIBUTE_DELETE);

        self::assertNull(AttributeQuery::create()->findPk($attributeId));
    }
}
