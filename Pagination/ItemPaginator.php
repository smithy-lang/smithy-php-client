<?php

/*
 * Copyright Amazon.com, Inc. or its affiliates. All Rights Reserved.
 * SPDX-License-Identifier: Apache-2.0
 */

declare(strict_types=1);

namespace Smithy\Client\Pagination;

use Smithy\Client\ClientInterface;
use Smithy\Core\Serde\SerializableStructInterface;
use Smithy\Core\Shape\OperationInterface;

/**
 * Iterate over response pages of an operation that models both items and
 * a page size, with a limit on the total number of items.
 *
 * @template TOutput of SerializableStructInterface
 * @extends Paginator<TOutput>
 */
final class ItemPaginator extends Paginator
{
    /**
     * Bind an operation and its original input to a client.
     *
     * @param class-string<TOutput> $outputClass Output class of `$operation`.
     *        Every page must be an instance of it.
     *
     * @throws \LogicException If pagination metadata is incomplete, references
     *                         an invalid output path, or models no items or
     *                         no page size.
     */
    public function __construct(
        ClientInterface $client,
        OperationInterface $operation,
        SerializableStructInterface $input,
        string $outputClass = SerializableStructInterface::class
    ) {
        parent::__construct($client, $operation, $input, $outputClass);
        $this->requireItemsAndPageSize();
    }

    /**
     * Create a copy limited to a total number of modeled items.
     *
     * @throws \InvalidArgumentException If `$maxItems` is not positive.
     */
    public function withMaxItems(int $maxItems): static
    {
        if ($maxItems < 1) {
            throw new \InvalidArgumentException(
                'Paginator max items must be greater than zero.'
            );
        }

        $copy = clone $this;
        $copy->maxItems = $maxItems;

        return $copy;
    }
}
