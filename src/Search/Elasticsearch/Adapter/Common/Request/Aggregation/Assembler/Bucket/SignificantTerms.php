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

namespace Gally\Search\Elasticsearch\Adapter\Common\Request\Aggregation\Assembler\Bucket;

use Gally\Exception\LogicException;
use Gally\Search\Elasticsearch\Adapter\Common\Request\Aggregation\AssemblerInterface;
use Gally\Search\Elasticsearch\Adapter\Common\Request\Query\Assembler as QueryAssembler;
use Gally\Search\Elasticsearch\Request\Aggregation\Bucket\SignificantTerms as SignificantTermsBucket;
use Gally\Search\Elasticsearch\Request\AggregationInterface;
use Gally\Search\Elasticsearch\Request\BucketInterface;

/**
 * Assemble an ES significant term aggregation.
 */
class SignificantTerms implements AssemblerInterface
{
    /**
     * @param ?QueryAssembler $queryAssembler query assembler, needed for a background filter
     */
    public function __construct(private ?QueryAssembler $queryAssembler = null)
    {
    }

    public function assembleAggregation(AggregationInterface $aggregation): array
    {
        if (BucketInterface::TYPE_SIGNIFICANT_TERMS !== $aggregation->getType()) {
            throw new \InvalidArgumentException("Aggregation assembler : invalid aggregation type {$aggregation->getType()}.");
        }

        /** @var SignificantTermsBucket $aggregation */
        $aggregationParams = [
            'field' => $aggregation->getField(),
            'size' => $aggregation->getSize(),
            'min_doc_count' => $aggregation->getMinDocCount(),
            $aggregation->getAlgorithm() => new \stdClass(),
        ];

        if (null !== $aggregation->getBackgroundFilter()) {
            if (null === $this->queryAssembler) {
                throw new LogicException('A query assembler is needed to assemble the background filter of a significant terms aggregation.');
            }
            $aggregationParams['background_filter'] = $this->queryAssembler->assembleQuery($aggregation->getBackgroundFilter());
        }

        return ['significant_terms' => $aggregationParams];
    }
}
