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

namespace Gally\Category\Tests\Api\Rest;

use Doctrine\ORM\EntityManagerInterface;
use Gally\Cache\Service\CacheManagerInterface;
use Gally\Catalog\Entity\LocalizedCatalog;
use Gally\Category\Entity\Category;
use Gally\Metadata\Service\MetadataSourceFieldProviderCache;
use Gally\Search\Service\SortingOptionsProvider;
use Gally\Test\AbstractTestCase;
use Gally\Test\ExpectedResponse;
use Gally\Test\RequestGraphQlToTest;
use Gally\Test\RequestToTest;
use Gally\User\Constant\Role;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Saving a category configuration validates its default sorting, which builds the product sorting
 * options for one localized catalog. That must not delete the sortable source field labels of the
 * other localized catalogs (SourceField.labels has orphan removal), nor fail the flush.
 */
class CategoryConfigurationSortingLabelsTest extends AbstractTestCase
{
    /**
     * Reload before each test: without the fix, one scenario deletes the labels the next one needs.
     */
    protected function setUp(): void
    {
        parent::setUp();
        self::loadFixture([
            __DIR__ . '/../../fixtures/source_field_label_sortable.yaml',
            __DIR__ . '/../../fixtures/source_field.yaml',
            __DIR__ . '/../../fixtures/metadata.yaml',
            __DIR__ . '/../../fixtures/catalogs.yaml',
            __DIR__ . '/../../fixtures/categories.yaml',
            __DIR__ . '/../../fixtures/configurations.yaml',
        ]);
        // A real install has a default localized catalog: the sorting options built without one
        // use its labels. The shared catalog fixture has none.
        static::getContainer()->get('doctrine')->getConnection()
            ->executeStatement("UPDATE localized_catalog SET is_default = true WHERE code = 'b2c_en'");
    }

    /**
     * Cold cache: the source fields are the managed entities of the request's entity manager.
     */
    public function testSaveWithColdCacheKeepsLabels(): void
    {
        static::getContainer()->get(CacheManagerInterface::class)
            ->clearTags([MetadataSourceFieldProviderCache::CACHE_TAG_SOURCE_FIELDS]);

        $this->assertSaveKeepsLabels('name');
    }

    /**
     * Warm cache: the source fields come back from the cache as detached copies.
     */
    public function testSaveWithWarmCacheKeepsLabels(): void
    {
        static::getContainer()->get(CacheManagerInterface::class)
            ->clearTags([MetadataSourceFieldProviderCache::CACHE_TAG_SOURCE_FIELDS]);
        // Fills the source field cache, and the sorting options cache of b2b_en only.
        $this->getSortingOptionLabels('b2b_en');

        $this->assertSaveKeepsLabels('price__price');
    }

    /**
     * The sorting options still use the labels of the requested localized catalog.
     */
    public function testSortingOptionsAreLocalized(): void
    {
        static::getContainer()->get(CacheManagerInterface::class)
            ->clearTags([MetadataSourceFieldProviderCache::CACHE_TAG_SOURCE_FIELDS]);

        $this->assertSame('Product name', $this->getSortingOptionLabels(null)['name']);
        $this->assertSame('Nom', $this->getSortingOptionLabels('b2c_fr')['name']);
        $this->assertSame('Nom B2B', $this->getSortingOptionLabels('b2b_fr')['name']);
        $this->assertSame('B2B product name', $this->getSortingOptionLabels('b2b_en')['name']);
        $this->assertSame(7, $this->countLabelsByLocalizedCatalog()['total']);
    }

    /**
     * Building the sorting options must leave the managed source fields and their labels as they
     * were: no emptied labels collection (orphan removal would delete the labels on the next
     * flush), and no label pointing at another source field object (the flush would then fail).
     */
    public function testBuildingSortingOptionsLeavesManagedSourceFieldsUntouched(): void
    {
        $container = static::getContainer();
        $container->get(CacheManagerInterface::class)
            ->clearTags([MetadataSourceFieldProviderCache::CACHE_TAG_SOURCE_FIELDS]);
        /** @var EntityManagerInterface $entityManager */
        $entityManager = $container->get('doctrine')->getManager();
        $entityManager->clear();

        // The same objects the sorting options provider gets: managed entities, cold cache.
        $sourceFields = $container->get(MetadataSourceFieldProviderCache::class)->getSortableSourceFields('product');
        // Compare plain values only: a failing assertSame() on entities makes PHPUnit export the whole
        // Doctrine object graph, which can take minutes.
        $labelIds = static fn (array $sourceFields): array => array_combine(
            array_map(static fn ($sf) => $sf->getCode(), $sourceFields),
            array_map(static fn ($sf) => array_map(static fn ($l) => $l->getId(), $sf->getLabels()->getValues()), $sourceFields)
        );
        $labelsBefore = $labelIds($sourceFields);
        $this->assertSame(7, array_sum(array_map('count', $labelsBefore)), 'The label fixture was not loaded as expected.');

        $localizedCatalog = $entityManager->getRepository(LocalizedCatalog::class)->findOneBy(['code' => 'b2c_fr']);
        $container->get(SortingOptionsProvider::class)->getAllSortingOptions('product', $localizedCatalog);

        $this->assertSame($labelsBefore, $labelIds($sourceFields), 'The labels of the managed source fields were changed.');
        foreach ($sourceFields as $sourceField) {
            foreach ($sourceField->getLabels() as $label) {
                $this->assertTrue(
                    $sourceField === $label->getSourceField(),
                    "A label of {$sourceField->getCode()} points at another source field object."
                );
            }
        }

        $unitOfWork = $entityManager->getUnitOfWork();
        $unitOfWork->computeChangeSets();
        $this->assertCount(0, $unitOfWork->getScheduledEntityDeletions(), 'A flush would delete entities.');
    }

    private function assertSaveKeepsLabels(string $defaultSorting): void
    {
        $labelsBefore = $this->countLabelsByLocalizedCatalog();
        $this->assertSame(7, $labelsBefore['total'], 'The label fixture was not loaded as expected.');

        $configuration = static::getContainer()->get('doctrine')->getManager()
            ->getRepository(Category\Configuration::class)
            ->findOneBy(['name' => 'One']);

        // Same request as the back office: the validator builds the sorting options, then the
        // configuration is flushed in the same entity manager.
        $this->validateApiCall(
            new RequestToTest(
                'PATCH',
                "category_configurations/{$configuration->getId()}",
                $this->getUser(Role::ROLE_ADMIN),
                ['defaultSorting' => $defaultSorting, 'isVirtual' => true],
                ['Content-Type' => 'application/merge-patch+json'],
            ),
            new ExpectedResponse(
                200,
                fn (ResponseInterface $response) => $this->assertSame($defaultSorting, $response->toArray()['defaultSorting'])
            )
        );

        $this->assertSame(
            $labelsBefore,
            $this->countLabelsByLocalizedCatalog(),
            'Saving a category configuration deleted source field labels.'
        );

        $this->assertSame('Nom', $this->getSortingOptionLabels('b2c_fr')['name']);
        $this->assertSame('Nom B2B', $this->getSortingOptionLabels('b2b_fr')['name']);
    }

    /**
     * Count the source_field_label rows straight from the database, per localized catalog code.
     *
     * @return array<string, int>
     */
    private function countLabelsByLocalizedCatalog(): array
    {
        /** @var EntityManagerInterface $entityManager */
        $entityManager = static::getContainer()->get('doctrine')->getManager();
        $rows = $entityManager->getConnection()->fetchAllKeyValue(
            'SELECT lc.code, COUNT(sfl.id) FROM source_field_label sfl'
            . ' JOIN localized_catalog lc ON lc.id = sfl.localized_catalog_id'
            . ' GROUP BY lc.code ORDER BY lc.code'
        );
        $counts = array_map('intval', $rows);
        $counts['total'] = array_sum($counts);

        return $counts;
    }

    /**
     * @return array<string, string> sorting option label by code
     */
    private function getSortingOptionLabels(?string $localizedCatalogCode): array
    {
        $arguments = $localizedCatalogCode ? "(localizedCatalog: \"$localizedCatalogCode\")" : '';
        $response = $this->validateApiCall(
            new RequestGraphQlToTest(
                <<<GQL
                    {
                      productSortingOptions $arguments {
                        code
                        label
                      }
                    }
                GQL,
                null
            ),
            new ExpectedResponse(200)
        );
        $responseData = $response->toArray();
        $this->assertNoGraphQlError($responseData);

        return array_column($responseData['data']['productSortingOptions'], 'label', 'code');
    }
}
