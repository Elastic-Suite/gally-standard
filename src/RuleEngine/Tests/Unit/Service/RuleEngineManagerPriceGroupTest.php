<?php

/**
 * DISCLAIMER.
 *
 * Do not edit or add to this file if you wish to upgrade Gally to newer versions in the future.
 *
 * @author    Gally Team <elasticsuite@smile.fr>
 * @copyright 2022-present Smile
 * @license   Open Software License v. 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Gally\RuleEngine\Tests\Unit\Service;

use Gally\Catalog\Repository\LocalizedCatalogRepository;
use Gally\Metadata\Repository\MetadataRepository;
use Gally\RuleEngine\Service\RuleEngineManager;
use Gally\Search\Elasticsearch\Request\Container\Configuration\ContainerConfigurationProvider;
use Gally\Search\Service\SearchContext;
use Gally\Test\AbstractTestCase;

/**
 * A price condition becomes a filter on the price of the current price group: the rule cache depends on the price group.
 */
class RuleEngineManagerPriceGroupTest extends AbstractTestCase
{
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        static::loadFixture([
            __DIR__ . '/../../fixtures/catalogs.yaml',
            __DIR__ . '/../../fixtures/source_field.yaml',
            __DIR__ . '/../../fixtures/metadata.yaml',
        ]);
    }

    public function testPriceRuleIsCachedByPriceGroup(): void
    {
        $ruleEngineManager = static::getContainer()->get(RuleEngineManager::class);
        $searchContext = static::getContainer()->get(SearchContext::class);
        $localizedCatalog = static::getContainer()->get(LocalizedCatalogRepository::class)->findOneBy(['code' => 'b2c_fr']);
        $containerConfig = static::getContainer()->get(ContainerConfigurationProvider::class)->get(
            static::getContainer()->get(MetadataRepository::class)->findByEntity('product'),
            $localizedCatalog,
        );
        $rule = [
            'type' => 'combination',
            'operator' => 'all',
            'value' => 'true',
            'children' => [
                ['type' => 'attribute', 'field' => 'price', 'operator' => 'gte', 'attribute_type' => 'price', 'value' => 50],
            ],
        ];

        $searchContext->setPriceGroup('0');
        $group0Key = $ruleEngineManager->getRuleCacheKey($rule, $localizedCatalog);
        $group0Filters = $ruleEngineManager->transformRuleToGallyFilters($rule, $containerConfig);
        $searchContext->setPriceGroup('1');
        $group1Key = $ruleEngineManager->getRuleCacheKey($rule, $localizedCatalog);
        $group1Filters = $ruleEngineManager->transformRuleToGallyFilters($rule, $containerConfig);

        $this->assertNotEquals($group0Filters, $group1Filters, 'The filters of the price group 0 are served to the price group 1.');
        $this->assertNotEquals($group0Key, $group1Key);

        // Back to the price group 0: its cached filters are served again.
        $searchContext->setPriceGroup('0');
        $this->assertEquals($group0Filters, $ruleEngineManager->transformRuleToGallyFilters($rule, $containerConfig));
    }
}
