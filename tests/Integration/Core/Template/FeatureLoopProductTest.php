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

namespace Thelia\Tests\Integration\Core\Template;

use Thelia\Core\Template\Loop\LoopExecutor;
use Thelia\Model\Currency;
use Thelia\Model\FeatureTemplate;
use Thelia\Test\IntegrationTestCase;

/**
 * The feature loop of a product: its features, ranked by their position in the template.
 */
final class FeatureLoopProductTest extends IntegrationTestCase
{
    public function testTheFeaturesOfAProductAreCountedPagedAndRankedByTheTemplate(): void
    {
        $factory = $this->createFixtureFactory();
        $template = $factory->template();
        $product = $factory->product($factory->category(), $factory->taxRule(), Currency::getDefaultCurrency());
        $product->setTemplateId($template->getId())->save($this->getPropelConnection());
        $features = [];

        foreach ([2, 1] as $position) {
            $features[$position] = $factory->feature(['title' => 'Feature '.$position]);
            $factory->featureProduct($product, $factory->featureAv($features[$position]));
            $link = (new FeatureTemplate())->setTemplateId($template->getId())->setFeatureId($features[$position]->getId());
            $link->save($this->getPropelConnection());
            $link->setPosition($position)->save($this->getPropelConnection());
        }

        $executor = $this->getService(LoopExecutor::class);
        $arguments = ['product' => $product->getId()];

        self::assertSame(2, $executor->count('feature', $arguments));

        foreach ([$arguments, $arguments + ['limit' => 10, 'page' => 1]] as $asked) {
            $rows = [];

            foreach ($executor->execute('feature', $asked) as $row) {
                $rows[(int) $row->get('ID')] = (int) $row->get('POSITION');
            }

            self::assertSame([(int) $features[1]->getId() => 1, (int) $features[2]->getId() => 2], $rows);
        }
    }
}
