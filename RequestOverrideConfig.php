<?php

/*
 * Copyright Amazon.com, Inc. or its affiliates. All Rights Reserved.
 * SPDX-License-Identifier: Apache-2.0
 */

declare(strict_types=1);

namespace Smithy\Client;

use Smithy\Client\Plugin\{
    PluginCollection,
    PluginInterface
};
use Smithy\Core\Transport\{
    TransportInterface,
    TransportOptionsInterface,
    TransportRequestInterface,
    TransportRequestOverrideInterface
};
use Smithy\Http\Client\HttpRequestOverride;

/**
 * Configure per-request behavior outside modeled operation input.
 *
 * Build overrides with the typed constructor, or from `@`-prefixed operation
 * input entries with `fromArray()`. Both produce the same configuration.
 * Unset HTTP options keep the client's values. `fromArray()` also accepts a
 * complete HttpRequestOptions for `@http`, which replaces the client's
 * options whole.
 *
 * ```php
 * $overrides = new RequestOverrideConfig(
 *     http: new HttpRequestOverride(
 *         headers: ['x-trace' => 'abc'],
 *         timeout: 10.0
 *     ),
 *     maxAttempts: 3,
 *     authSchemePreference: ['sigv4a', 'sigv4']
 * );
 * ```
 */
final readonly class RequestOverrideConfig
{
    public const HTTP = HttpRequestOverride::KEY;
    public const TRANSPORT = '@transport';
    public const RETRIES = '@retries';
    public const AUTH = '@auth';
    public const PLUGINS = '@plugins';

    public ?TransportRequestOverrideInterface $transportOverrides;
    public ?int $maxAttempts;
    /** @var list<string>|null */
    public ?array $authSchemePreference;
    public PluginCollection $plugins;

    /**
     * Create typed per-request overrides. Every argument is optional.
     *
     * @param HttpRequestOverride|null $http HTTP headers and partial
     *        options applied over the client's. Cannot be combined with
     *        `$transport`.
     * @param TransportRequestOverrideInterface|null $transport
     *        Transport-specific request behavior.
     * @param int|null $maxAttempts Maximum attempts for this request,
     *        including the first attempt. Must be at least 1.
     * @param list<string>|null $authSchemePreference Non-empty list of auth
     *        scheme names in preference order. Duplicates are dropped.
     * @param PluginCollection|null $plugins Plugins applied only to this
     *        call.
     *
     * @throws \InvalidArgumentException If an argument is invalid.
     */
    public function __construct(
        ?HttpRequestOverride $http = null,
        ?TransportRequestOverrideInterface $transport = null,
        ?int $maxAttempts = null,
        ?array $authSchemePreference = null,
        ?PluginCollection $plugins = null
    ) {
        if ($http !== null && $transport !== null) {
            throw new \InvalidArgumentException(
                'http and transport cannot both be provided.'
            );
        }
        if ($maxAttempts !== null && $maxAttempts < 1) {
            throw new \InvalidArgumentException(
                'maxAttempts must be at least 1.'
            );
        }

        $this->transportOverrides = $http !== null
            ? $http
            : $transport;
        $this->maxAttempts = $maxAttempts;
        $this->authSchemePreference = $authSchemePreference !== null
            ? self::authSchemePreference(
                $authSchemePreference,
                'authSchemePreference'
            )
            : null;
        $this->plugins = $plugins ?? new PluginCollection();
    }

    /**
     * Create overrides from `@`-prefixed operation input entries.
     *
     * @param array<string, mixed> $overrides
     *
     * @throws \InvalidArgumentException If an override is invalid.
     */
    public static function fromArray(array $overrides): self
    {
        foreach ($overrides as $name => $_) {
            if ($name !== self::HTTP
                && $name !== self::TRANSPORT
                && $name !== self::RETRIES
                && $name !== self::AUTH
                && $name !== self::PLUGINS
            ) {
                throw new \InvalidArgumentException(
                    "Unknown request override '{$name}'."
                );
            }
        }

        $httpOverrides = $overrides[self::HTTP] ?? null;
        $transportOverrides = $overrides[self::TRANSPORT] ?? null;
        if ($httpOverrides !== null && $transportOverrides !== null) {
            throw new \InvalidArgumentException(
                self::HTTP . ' and ' . self::TRANSPORT
                    . ' cannot both be provided.'
            );
        }

        if ($httpOverrides !== null) {
            $transportOverrides = HttpRequestOverride::fromValue(
                $httpOverrides
            );
        } elseif ($transportOverrides !== null) {
            if (!$transportOverrides
                instanceof TransportRequestOverrideInterface
            ) {
                throw new \InvalidArgumentException(
                    self::TRANSPORT . ' must implement '
                        . TransportRequestOverrideInterface::class . '.'
                );
            }
        }

        $maxAttempts = null;
        if (isset($overrides[self::RETRIES])) {
            $retries = $overrides[self::RETRIES];
            if (!\is_int($retries) || $retries < 0) {
                throw new \InvalidArgumentException(
                    self::RETRIES
                    . ' must be a non-negative integer.'
                );
            }

            if ($retries === \PHP_INT_MAX) {
                throw new \InvalidArgumentException(
                    self::RETRIES
                    . ' is too large.'
                );
            }
            $maxAttempts = $retries + 1;
        }

        $authSchemePreference = null;
        if (isset($overrides[self::AUTH])) {
            $authSchemePreference = self::authSchemePreference(
                $overrides[self::AUTH]
            );
        }

        $plugins = self::plugins($overrides[self::PLUGINS] ?? null);

        return new self(
            transport: $transportOverrides,
            maxAttempts: $maxAttempts,
            authSchemePreference: $authSchemePreference,
            plugins: $plugins
        );
    }

    /**
     * Return overrides with a call-scoped plugin appended.
     */
    public function withPlugin(PluginInterface $plugin): self
    {
        return new self(
            transport: $this->transportOverrides,
            maxAttempts: $this->maxAttempts,
            authSchemePreference: $this->authSchemePreference,
            plugins: $this->plugins->add($plugin)
        );
    }

    /**
     * Return overrides with call-scoped plugins appended.
     */
    public function withPlugins(PluginInterface ...$plugins): self
    {
        return new self(
            transport: $this->transportOverrides,
            maxAttempts: $this->maxAttempts,
            authSchemePreference: $this->authSchemePreference,
            plugins: $this->plugins->merge(new PluginCollection(...$plugins))
        );
    }

    /**
     * Resolve request options for the configured transport.
     */
    public function resolveTransportOptions(
        TransportInterface $transport
    ): ?TransportOptionsInterface
    {
        return $this->transportOverrides?->resolveOptions($transport);
    }

    /**
     * Apply message-level overrides to a serialized request.
     */
    public function applyToRequest(
        TransportRequestInterface $request
    ): TransportRequestInterface
    {
        return $this->transportOverrides?->applyToRequest($request)
            ?? $request;
    }

    private static function plugins(mixed $value): PluginCollection
    {
        if ($value === null) {
            return new PluginCollection();
        }
        if ($value instanceof PluginCollection) {
            return $value;
        }
        if (!\is_array($value) || !\array_is_list($value)) {
            throw new \InvalidArgumentException(
                self::PLUGINS
                . ' must be a PluginCollection or list of plugins.'
            );
        }

        foreach ($value as $plugin) {
            if (!$plugin instanceof PluginInterface) {
                throw new \InvalidArgumentException(
                    self::PLUGINS
                    . ' must contain only PluginInterface instances.'
                );
            }
        }

        return new PluginCollection(...$value);
    }

    /** @return list<string> */
    private static function authSchemePreference(
        mixed $value,
        string $label = self::AUTH
    ): array
    {
        if (!\is_array($value)
            || $value === []
            || !\array_is_list($value)
        ) {
            throw new \InvalidArgumentException(
                $label
                . ' must be a non-empty list of auth scheme names.'
            );
        }

        $preference = [];
        foreach ($value as $scheme) {
            if (!\is_string($scheme) || $scheme === '') {
                throw new \InvalidArgumentException(
                    $label
                    . ' values must be non-empty strings.'
                );
            }

            if (!\in_array($scheme, $preference, true)) {
                $preference[] = $scheme;
            }
        }

        return $preference;
    }
}
