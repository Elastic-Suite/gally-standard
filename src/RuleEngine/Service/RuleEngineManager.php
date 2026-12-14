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

namespace Gally\RuleEngine\Service;

use Gally\Cache\Service\CacheManagerInterface;
use Gally\Catalog\Entity\LocalizedCatalog;
use Gally\Exception\LogicException;
use Gally\RuleEngine\Entity\RuleEngineGraphQlFilters;
use Gally\RuleEngine\Entity\RuleEngineOperators;
use Gally\RuleEngine\Service\RuleType\AttributeRule;
use Gally\RuleEngine\Service\RuleType\CombinationRule;
use Gally\RuleEngine\Service\RuleType\RuleTypeInterface;
use Gally\Search\Elasticsearch\Request\ContainerConfigurationInterface;
use Gally\Search\Elasticsearch\Request\QueryFactory;
use Gally\Search\Elasticsearch\Request\QueryInterface;
use Gally\Search\Service\GraphQl\FilterManager;
use Gally\Search\Service\SearchContext;
use Psr\Log\LoggerInterface;

class RuleEngineManager
{
    public const CACHE_TAG_RULE = 'rule_engine_rule';
    public const CACHE_KEY_PREFIX_RULE = 'rule_engine_rule';
    public const CACHE_DEFAULT_TTL = 7200;

    /**
     * @var RuleTypeInterface[]
     */
    private array $ruleTypes;

    public function __construct(
        private FilterManager $filterManager,
        private CacheManagerInterface $cacheManager,
        private LoggerInterface $logger,
        private QueryFactory $queryFactory,
        private iterable $ruleTypeClasses,
        private $cacheTtl = self::CACHE_DEFAULT_TTL,
        private iterable $contextOperatorsProviders = [],
        private ?SearchContext $searchContext = null,
    ) {
        $this->initRuleTypes();
    }

    public function initRuleTypes(): void
    {
        /** @var RuleTypeInterface $ruleTypeClass */
        foreach ($this->ruleTypeClasses as $ruleTypeClass) {
            $this->addRuleType($ruleTypeClass);
        }
    }

    public function addRuleType(RuleTypeInterface $ruleType): void
    {
        $this->ruleTypes[$ruleType->getRuleType()] = $ruleType;
    }

    /**
     * @@return RuleTypeInterface[]
     */
    public function getRuleTypes(): array
    {
        return $this->ruleTypes;
    }

    /**
     * @param string|null $context context of the rules (e.g. recommender), which can add its own operators
     */
    public function getRuleEngineOperators(?string $context = null): RuleEngineOperators
    {
        /** @var AttributeRule $attributeRuleType */
        $attributeRuleType = $this->getRuleTypes()[AttributeRule::RULE_TYPE];
        $operators = $attributeRuleType->getOperators();
        $operatorsBySourceFieldType = $attributeRuleType->getOperatorsBySourceFiledType();
        $operatorsValueType = $attributeRuleType->getValueTypeByOperators();

        if (null !== $context) {
            /** @var ContextOperatorsProviderInterface $contextOperatorsProvider */
            foreach ($this->contextOperatorsProviders as $contextOperatorsProvider) {
                if (!$contextOperatorsProvider->supports($context)) {
                    continue;
                }
                $operators = array_merge($operators, $contextOperatorsProvider->getOperators());
                foreach ($contextOperatorsProvider->getOperatorsBySourceFieldType() as $type => $typeOperators) {
                    $operatorsBySourceFieldType[$type] = array_merge($operatorsBySourceFieldType[$type] ?? [], $typeOperators);
                }
                foreach ($contextOperatorsProvider->getOperatorsValueType() as $type => $valueTypes) {
                    $operatorsValueType[$type] = array_merge($operatorsValueType[$type] ?? [], $valueTypes);
                }
            }
        }

        $ruleEngineOperators = new RuleEngineOperators();
        $ruleEngineOperators->setOperators($operators);
        $ruleEngineOperators->setOperatorsBySourceFieldType($operatorsBySourceFieldType);
        $ruleEngineOperators->setOperatorsValueType($operatorsValueType);

        return $ruleEngineOperators;
    }

    public function getRuleEngineGraphQlFilters(array $rule): RuleEngineGraphQlFilters
    {
        $ruleEngineGraphQlFilters = new RuleEngineGraphQlFilters();
        $ruleEngineGraphQlFilters->setGraphQlFilters($this->transformRuleToGraphQlFilters($rule));

        return $ruleEngineGraphQlFilters;
    }

    public function transformRuleToGraphQlFilters(array $rule): array
    {
        if (!isset($rule['type'])) {
            throw new LogicException('The rule type is not set.');
        }

        if (CombinationRule::RULE_TYPE !== $rule['type']) {
            throw new LogicException('The first rule node should be a combination.');
        }

        return $this->getRuleTypes()[CombinationRule::RULE_TYPE]->transformRuleNodeToGraphQlFilter($rule);
    }

    public function transformRuleNodeToGraphQlFilter(array $rule): array
    {
        if (!isset($rule['type'])) {
            throw new LogicException('The rule type is not set.');
        }

        if (!\in_array($rule['type'], array_keys($this->getRuleTypes()), true)) {
            throw new LogicException("The rule type '{$rule['type']}' does not exist.");
        }

        return $this->getRuleTypes()[$rule['type']]->transformRuleNodeToGraphQlFilter($rule);
    }

    public function transformRuleToGallyFilters(array $rule, ContainerConfigurationInterface $containerConfig, array $filterContext = []): ?QueryInterface
    {
        $cacheKey = $this->getRuleCacheKey($rule, $containerConfig->getLocalizedCatalog());
        $cacheTags = $this->getRuleCacheTags($containerConfig->getLocalizedCatalog());

        return $this->cacheManager->get(
            $cacheKey,
            function (&$tags, &$ttl) use ($rule, $containerConfig, $filterContext): ?QueryInterface {
                try {
                    $gallyFilters = $this->filterManager->transformToGallyFilters(
                        [$this->transformRuleToGraphQlFilters($rule)],
                        $containerConfig,
                        $filterContext
                    );
                } catch (\Exception $e) {
                    $this->logger->error(
                        'Error during the transformation of the rule to gally filters.',
                        ['exception' => $e]
                    );

                    // If an error occurs during the transformation of the rule, we return a 'QueryInterface' that returns all the products.
                    return $this->queryFactory->create(
                        QueryInterface::TYPE_BOOL,
                        ['must' => []]
                    );
                }

                return !empty($gallyFilters) ? current($gallyFilters) : null;
            },
            $cacheTags,
            $this->cacheTtl
        );
    }

    /**
     * The price group is part of the key: a price condition becomes a filter on the price of the current price group.
     */
    public function getRuleCacheKey(array $rule, LocalizedCatalog $localizedCatalog): string
    {
        return \sprintf(
            '%s_%s_%s',
            self::CACHE_KEY_PREFIX_RULE,
            $localizedCatalog->getCode(),
            md5(json_encode([$rule, $this->searchContext?->getPriceGroup()])),
        );
    }

    public function getRuleCacheTags(?LocalizedCatalog $localizedCatalog = null): array
    {
        $cacheTags = [self::CACHE_TAG_RULE];

        if ($localizedCatalog instanceof LocalizedCatalog) {
            $cacheTags[] = $this->getRuleCacheTagByLocalizedCatalog($localizedCatalog);
        }

        return $cacheTags;
    }

    public function getRuleCacheTagByLocalizedCatalog(LocalizedCatalog $localizedCatalog): string
    {
        return \sprintf(
            '%s_%s',
            self::CACHE_TAG_RULE,
            $localizedCatalog->getCode(),
        );
    }
}
