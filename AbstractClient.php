<?php

/*
 * Copyright Amazon.com, Inc. or its affiliates. All Rights Reserved.
 * SPDX-License-Identifier: Apache-2.0
 */

declare(strict_types=1);

namespace Smithy\Client;

use Smithy\Client\Interceptor\{
    CallContext,
    InputContext
};
use Smithy\Client\Pagination\ItemPaginator;
use Smithy\Client\Pagination\Paginator;
use Smithy\Client\Plugin\{
    ModeledBehaviorPlugin,
    PluginCollection
};
use Smithy\Client\Waiter\{
    Waiter,
    WaiterConfig,
    WaiterSchemaExtension,
    WaiterSchemaExtensionProvider
};
use Smithy\Core\Serde\SerializableStructInterface;
use Smithy\Core\Shape\OperationInterface;

/**
 * Provide shared execution behavior for generated service clients.
 *
 * Holds an immutable {@see AbstractClientConfig} and a {@see ClientPipeline}.
 * Generated operation methods call {@see executeOperation()} with a static
 * operation singleton and a typed input shape. Each generated signature
 * narrows the return type to the operation's output shape.
 *
 * The AWS SDK layer subclasses this as `AbstractAwsClient` to layer
 * credential resolution and region configuration on top.
 */
abstract class AbstractClient implements ClientInterface
{
    /** Client configuration after plugin application. */
    protected readonly AbstractClientConfig $config;

    /** Constructed once per client and reused across operations. */
    private readonly ClientPipeline $pipeline;

    /**
     * Resolve and apply client plugins.
     */
    public function __construct(
        AbstractClientConfig $config,
        PluginCollection $plugins = new PluginCollection()
    )
    {
        $this->config = $config
            ->resolveProtocol()
            ->withPluginCollection($plugins)
            ->withPlugin(ModeledBehaviorPlugin::instance())
            ->resolvePlugins();
        $this->pipeline = new ClientPipeline($this->config);
    }

    /**
     * Access the client configuration.
     */
    public function getConfig(): AbstractClientConfig
    {
        return $this->config;
    }

    /**
     * Run an operation through the pipeline.
     *
     * Generated methods delegate here and narrow the return type through a
     * covariant signature. Direct callers use this method when the operation
     * is known only at runtime.
     *
     * ```php
     * public function putObject(
     *     PutObjectInput $input,
     *     ?RequestOverrideConfig $overrides = null
     * ): PutObjectOutput
     * {
     *     return $this->executeOperation(
     *         PutObjectOperation::instance(),
     *         $input,
     *         $overrides
     *     );
     * }
     * ```
     */
    public function executeOperation(
        OperationInterface $operation,
        SerializableStructInterface $input,
        ?RequestOverrideConfig $overrides = null
    ): SerializableStructInterface
    {
        $callConfig = $overrides === null || $overrides->plugins->isEmpty()
            ? $this->config
            : $overrides->plugins->apply($this->config);
        $interceptor = $callConfig->interceptorChain->forOperation($operation);
        if (!$interceptor->isEmpty()) {
            $callConfig = $interceptor->modifyBeforeCall(
                new CallContext($operation, $input, $callConfig)
            );
            $interceptor = $callConfig->interceptorChain
                ->forOperation($operation);
        }

        $pipeline = $callConfig === $this->config
            ? $this->pipeline
            : new ClientPipeline($callConfig);

        if (!$interceptor->interceptCalls()) {
            return $pipeline->execute($operation, $input, $overrides);
        }

        $ctx = new InputContext(
            $operation,
            $input,
            $callConfig,
            $this
        );

        return $interceptor->interceptCall(
            $ctx,
            fn(InputContext $ctx): SerializableStructInterface =>
                $pipeline->execute(
                    $operation,
                    $ctx->input,
                    $overrides
                )
        );
    }

    /**
     * Create a paginator bound to this client.
     *
     * @template TOutput of SerializableStructInterface
     *
     * @param class-string<TOutput> $outputClass Output class of `$operation`.
     *        Every page must be an instance of it.
     *
     * @return Paginator<TOutput>
     */
    protected function createPaginator(
        OperationInterface $operation,
        SerializableStructInterface $input,
        string $outputClass = SerializableStructInterface::class
    ): Paginator
    {
        return new Paginator($this, $operation, $input, $outputClass);
    }

    /**
     * Create a paginator that supports a total item limit, bound to this
     * client.
     *
     * @template TOutput of SerializableStructInterface
     *
     * @param class-string<TOutput> $outputClass Output class of `$operation`.
     *        Every page must be an instance of it.
     *
     * @return ItemPaginator<TOutput>
     * @throws \LogicException If the operation models no items or no page
     *                         size.
     */
    protected function createItemPaginator(
        OperationInterface $operation,
        SerializableStructInterface $input,
        string $outputClass = SerializableStructInterface::class
    ): ItemPaginator
    {
        return new ItemPaginator($this, $operation, $input, $outputClass);
    }

    /**
     * Create a waiter bound to an operation on this client.
     *
     * @throws \InvalidArgumentException When resolved delay bounds are
     *                                   invalid.
     * @throws \LogicException When the operation does not define the waiter.
     */
    protected function createWaiter(
        OperationInterface $operation,
        string $waiterName,
        ?WaiterConfig $config = null
    ): Waiter
    {
        $hasOutput = $operation->getOutputSchema()->id
            !== 'smithy.api#Unit';
        $waiters = $operation->getSchema()->getExtension(
            WaiterSchemaExtensionProvider::key($hasOutput)
        );
        if (!$waiters instanceof WaiterSchemaExtension) {
            throw new \LogicException(
                "Operation {$operation->getId()} has no modeled waiters."
            );
        }

        $definition = $waiters->get($waiterName);
        if ($definition === null) {
            throw new \LogicException(
                "Operation {$operation->getId()} does not define waiter "
                    . "{$waiterName}."
            );
        }
        if ($definition->requiresOutput
            && $operation->getOutputSchema()->id === 'smithy.api#Unit'
        ) {
            throw new \LogicException(
                "Operation {$operation->getId()} waiter {$waiterName}: "
                    . 'output matchers require an operation output.'
            );
        }

        return new Waiter(
            fn(
                SerializableStructInterface $input
            ): SerializableStructInterface => $this->executeOperation(
                $operation,
                $input,
                $config?->requestOverrides
            ),
            $definition->acceptors,
            $config->minDelay ?? $definition->minDelay,
            $config->maxDelay ?? $definition->maxDelay
        );
    }
}
