<?php

/*
 * Copyright Amazon.com, Inc. or its affiliates. All Rights Reserved.
 * SPDX-License-Identifier: Apache-2.0
 */

declare(strict_types=1);

namespace Smithy\Client\Plugin;

use Smithy\Client\AbstractClientConfig;
use Smithy\Client\Interceptor\HostPrefixInterceptor;

/**
 * Register modeled `@endpoint` host prefix injection.
 *
 * Set the context key `DisableHostPrefixInjection` to true to send
 * requests to the resolved endpoint host unchanged. The key is internal
 * for now and can change without notice.
 */
final class HostPrefixPlugin extends AbstractPlugin
{
    private const CONFIG_DISABLE_HOST_PREFIX_INJECTION =
        'DisableHostPrefixInjection';

    /**
     * @inheritDoc
     *
     * @throws \InvalidArgumentException If the disable setting is invalid.
     */
    public function configure(AbstractClientConfig $config): AbstractClientConfig
    {
        if ($this->resolveDisableHostPrefixInjection($config)
            || $config->interceptorChain->contains(
                HostPrefixInterceptor::class
            )
        ) {
            return $config;
        }

        return $config->withInterceptor(new HostPrefixInterceptor());
    }

    private function resolveDisableHostPrefixInjection(
        AbstractClientConfig $config
    ): bool
    {
        $value = $config->context[
            self::CONFIG_DISABLE_HOST_PREFIX_INJECTION
        ] ?? null;
        if ($value === null || $value === false || $value === 'false') {
            return false;
        }

        if ($value === true || $value === 'true') {
            return true;
        }

        throw new \InvalidArgumentException(
            self::CONFIG_DISABLE_HOST_PREFIX_INJECTION
            . ' must be true or false.'
        );
    }
}
