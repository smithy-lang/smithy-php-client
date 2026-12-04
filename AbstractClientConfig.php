<?php

/*
 * Copyright Amazon.com, Inc. or its affiliates. All Rights Reserved.
 * SPDX-License-Identifier: Apache-2.0
 */

declare(strict_types=1);

namespace Smithy\Client;

use Smithy\Auth\AuthSchemeInterface;
use Smithy\Auth\IdentityResolverInterface;
use Smithy\Auth\IdentityResolvers;
use Smithy\Auth\IdentityResolversInterface;
use Smithy\Auth\NoAuthScheme;
use Smithy\Client\Auth\AuthSchemeResolver;
use Smithy\Client\Auth\AuthSchemeResolverInterface;
use Smithy\Client\Config\ConfigSources;
use Smithy\Client\Endpoint\{
    EndpointResolverInterface,
    StaticEndpointResolver
};
use Smithy\Client\Interceptor\InterceptorChain;
use Smithy\Client\Interceptor\InterceptorInterface;
use Smithy\Client\Plugin\{
    AutoPlugin,
    PluginCollection,
    PluginInterface,
    PluginResolver,
    PluginState
};
use Smithy\Client\Protocol\{
    ProtocolResolver,
    ProtocolResolverInterface
};
use Smithy\Client\Retry\NoRetryStrategy;
use Smithy\Client\Retry\RetryStrategyInterface;
use Smithy\Client\Retry\StandardRetryStrategy;
use Smithy\Core\Endpoint\Endpoint;
use Smithy\Core\Transport\TransportInterface;
use Smithy\Core\Shape\ServiceInterface;
use Smithy\Protocol\ClientProtocolInterface;

/**
 * Immutable configuration for a {@see ClientInterface}.
 *
 * Holds every dependency the pipeline needs to execute an operation:
 * protocol, transport, endpoint resolver, retry strategy, auth
 * schemes, and interceptors. `withXxx()` helpers return copies.
 *
 * The `context` associative bag stores extension state for
 * interceptors and generated client config subclasses.
 *
 * Each concrete subclass implements {@see copyWith()} to copy its own
 * fields. {@see ClientConfig} is the general-purpose implementation.
 */
abstract class AbstractClientConfig
{
    private readonly PluginState $pluginState;

    /** @var array<string, ConfigSources> */
    private readonly array $configSources;

    public readonly InterceptorChain $interceptorChain;

    /** @var list<AuthSchemeInterface> */
    public readonly array $supportedAuthSchemes;

    /** @var array<string, AuthSchemeInterface> */
    private readonly array $supportedAuthSchemesById;

    /** @var list<string> */
    public readonly array $authSchemePreference;

    public readonly AuthSchemeResolverInterface $authSchemeResolver;

    public readonly IdentityResolversInterface $identityResolvers;

    public readonly RetryStrategyInterface $retryStrategy;

    public readonly string $retryScope;

    public readonly TransportInterface $transport;

    public readonly ProtocolResolverInterface $protocolResolver;

    public readonly ?ClientProtocolInterface $protocol;

    public readonly ?string $protocolId;

    public readonly EndpointResolverInterface $endpointResolver;

    /** @var array<string, mixed> */
    public readonly array $context;

    /**
     * @param TransportInterface $transport Transport for serialized protocol
     *                                     messages.
     * @param EndpointResolverInterface|null $endpointResolver Resolves the
     *        endpoint once per operation execution. Set this or `$endpoint`.
     * @param ClientProtocolInterface|class-string<ClientProtocolInterface>|null $protocol
     *     Explicit protocol override. A class name selects that protocol and
     *     builds it from the service, so the caller needs no service details.
     * @param ProtocolResolverInterface|null $protocolResolver Selects a
     *     modeled protocol when no explicit implementation is configured.
     * @param string|null $protocolId Explicit modeled protocol shape ID.
     * @param InterceptorChain $interceptors Interceptors invoked at each
     *                                      pipeline hook point.
     * @param list<AuthSchemeInterface> $supportedAuthSchemes Auth schemes
     *                                  the resolver may select from.
     * @param AuthSchemeResolverInterface|null $authSchemeResolver
     *                                         Selects a scheme per operation.
     * @param IdentityResolversInterface|null $identityResolvers Repository of
     *        identity resolvers keyed by identity type, queried by auth
     *        schemes. Defaults to an empty {@see IdentityResolvers}.
     * @param list<string> $authSchemePreference Auth scheme names in
     *        customer-preferred order.
     * @param RetryStrategyInterface|null $retryStrategy Defaults to a new
     *                                    {@see StandardRetryStrategy}; pass
     *                                    {@see NoRetryStrategy::instance()}
     *                                    to disable retries.
     * @param string $retryScope Retry scope identifier shared across
     *               executions.
     * @param array<string, mixed> $context Extension bag for
     *                      interceptor state or forward-compatible fields.
     * @param ServiceInterface|null $service Runtime service metadata.
     * @param PluginState|null $pluginState Internal plugin application state.
     * @param array<string, ConfigSources>|null $configSources Internal
     *        source map threaded through {@see copyWith()}. `protocol`,
     *        `protocolResolver`, `authSchemeResolver` and `retryStrategy`
     *        absent from the map record {@see ConfigSources::Code} when
     *        their argument is non-null and {@see ConfigSources::Default}
     *        otherwise.
     * @param string|null $endpoint Endpoint URL for every operation, wrapped
     *        in a {@see StaticEndpointResolver}. Set this or
     *        `$endpointResolver`.
     *
     * @throws \InvalidArgumentException When both or neither of
     *         `$endpointResolver` and `$endpoint` are set.
     */
    public function __construct(
        TransportInterface $transport,
        ?EndpointResolverInterface $endpointResolver = null,
        ClientProtocolInterface|string|null $protocol = null,
        ?ProtocolResolverInterface $protocolResolver = null,
        ?string $protocolId = null,
        InterceptorChain $interceptors = new InterceptorChain(),
        array $supportedAuthSchemes = [],
        ?AuthSchemeResolverInterface $authSchemeResolver = null,
        ?RetryStrategyInterface $retryStrategy = null,
        string $retryScope = '',
        array $context = [],
        array $authSchemePreference = [],
        public readonly ?ServiceInterface $service = null,
        ?PluginState $pluginState = null,
        ?array $configSources = null,
        ?IdentityResolversInterface $identityResolvers = null,
        ?string $endpoint = null
    ) {
        $this->endpointResolver = self::resolveEndpointOption(
            $endpointResolver,
            $endpoint
        );
        if ($protocolId === '') {
            throw new \InvalidArgumentException(
                'Protocol ID must be a non-empty shape ID.'
            );
        }
        if (\is_string($protocol)) {
            [$protocolResolver, $protocolId] = self::selectProtocolClass(
                $protocol,
                $protocolId,
                $protocolResolver
            );
            $protocol = null;
        }
        $this->protocol = $protocol;
        $this->protocolId = $protocolId;
        if ($protocol !== null
            && $protocolId !== null
            && $protocol->getId() !== $protocolId
        ) {
            throw new \InvalidArgumentException(
                "Protocol implementation {$protocol->getId()} does not match "
                . "configured protocol {$protocolId}."
            );
        }
        if ($protocol !== null
            && !$protocol->getMessageExchange()->isCompatibleWith(
                $transport->getMessageExchange()
            )
        ) {
            throw new \InvalidArgumentException(
                'Protocol and transport message exchanges are incompatible.'
            );
        }

        $this->transport = $transport;
        $this->protocolResolver =
            $protocolResolver ?? ProtocolResolver::defaults();
        $sources = $configSources ?? [];
        foreach ([
            'protocol' => $protocol,
            'protocolResolver' => $protocolResolver,
            'authSchemeResolver' => $authSchemeResolver,
            'retryStrategy' => $retryStrategy
        ] as $key => $value) {
            $sources[$key] ??= $value !== null
                ? ConfigSources::Code
                : ConfigSources::Default;
        }
        $this->configSources = $sources;
        $this->interceptorChain = $interceptors;

        $schemes = \array_values($supportedAuthSchemes);
        $hasNoAuth = false;
        foreach ($schemes as $s) {
            if ($s->getSchemeId() === NoAuthScheme::ID) {
                $hasNoAuth = true;
                break;
            }
        }
        if (!$hasNoAuth) {
            $schemes[] = NoAuthScheme::instance();
        }
        $this->supportedAuthSchemes = $schemes;
        $supportedAuthSchemesById = [];
        foreach ($schemes as $scheme) {
            $supportedAuthSchemesById[$scheme->getSchemeId()] = $scheme;
        }
        $this->supportedAuthSchemesById = $supportedAuthSchemesById;
        $this->authSchemePreference = self::validateAuthSchemePreference(
            $authSchemePreference
        );

        $this->authSchemeResolver = $authSchemeResolver
            ?? new AuthSchemeResolver();
        $this->identityResolvers = $identityResolvers
            ?? new IdentityResolvers();
        $this->retryStrategy = $retryStrategy ?? new StandardRetryStrategy();
        $this->retryScope = $retryScope;
        $this->context = $context;
        $this->pluginState = $pluginState ?? PluginState::defaults();
    }

    /**
     * Register a plugin for application when the client is constructed.
     */
    public function withPlugin(PluginInterface $plugin): static
    {
        return $this->withPlugins($plugin);
    }

    /**
     * Register plugins for application when the client is constructed.
     */
    public function withPlugins(PluginInterface ...$plugins): static
    {
        return $this->withPluginCollection(
            new PluginCollection(...$plugins)
        );
    }

    /**
     * Register a collection for application when the client is constructed.
     */
    public function withPluginCollection(
        PluginCollection $plugins
    ): static
    {
        if ($plugins->isEmpty()) {
            return $this;
        }

        $state = $this->pluginState->withPlugins($plugins);

        return $state === $this->pluginState
            ? $this
            : $this->withResolvedPluginState($state);
    }

    /**
     * Resolve and apply every registered plugin.
     *
     * @internal Called after a client attaches its service metadata.
     */
    public function resolvePlugins(): static
    {
        /** @var static */
        return (new PluginResolver())
            ->resolve(new PluginCollection(), $this->pluginState)
            ->apply($this);
    }

    /**
     * Replace the predicate used to select plugins.
     *
     * Previously applied plugins remain applied. Registered plugins that were
     * previously rejected are reconsidered.
     *
     * @param callable(PluginInterface): bool $predicate
     */
    public function withPluginPredicate(callable $predicate): static
    {
        return $this->resolveWithPluginPredicate(
            self::toClosure($predicate)
        );
    }

    /**
     * Combine a predicate with the currently configured predicate.
     *
     * @param callable(PluginInterface): bool $predicate
     */
    public function withAddedPluginPredicate(callable $predicate): static
    {
        $added = self::toClosure($predicate);
        $existing = $this->pluginState->predicate;

        return $this->resolveWithPluginPredicate(
            $existing === null
                ? $added
                : static fn(PluginInterface $plugin): bool =>
                    $existing($plugin) && $added($plugin)
        );
    }

    /**
     * Disable Composer-registered automatic plugins.
     *
     * Automatic plugins already applied to this configuration are not
     * removed.
     */
    public function withoutAutoPlugins(): static
    {
        return $this->withAddedPluginPredicate(
            static fn(PluginInterface $plugin): bool =>
                $plugin !== AutoPlugin::instance()
        );
    }

    /**
     * Return the plugin application state.
     */
    public function getPluginState(): PluginState
    {
        return $this->pluginState;
    }

    /**
     * Return a config carrying resolved plugin state.
     *
     * @internal
     */
    public function withResolvedPluginState(PluginState $state): static
    {
        if ($state === $this->pluginState) {
            return $this;
        }

        return $this->copyWith(['pluginState' => $state]);
    }

    /**
     * Create a config associated with runtime service metadata.
     */
    public function withService(ServiceInterface $service): static
    {
        if ($service === $this->service) {
            return $this;
        }

        return $this->copyWith(['service' => $service]);
    }

    /**
     * Register `$class` and select it by its protocol ID.
     *
     * @return array{0: ProtocolResolverInterface, 1: string}
     */
    private static function selectProtocolClass(
        string $class,
        ?string $protocolId,
        ?ProtocolResolverInterface $protocolResolver
    ): array
    {
        $resolver = $protocolResolver ?? ProtocolResolver::defaults();
        $id = \is_subclass_of($class, ClientProtocolInterface::class)
            && \defined("{$class}::ID")
            ? \constant("{$class}::ID")
            : null;
        if (!\is_string($id) || !$resolver instanceof ProtocolResolver) {
            throw new \InvalidArgumentException(
                'A protocol class must implement ClientProtocolInterface, declare '
                . 'an ID constant and be used with a ProtocolResolver.'
            );
        }
        if ($protocolId !== null && $protocolId !== $id) {
            throw new \InvalidArgumentException(
                "Protocol implementation {$id} does not match configured "
                . "protocol {$protocolId}."
            );
        }

        return [$resolver->merge(new ProtocolResolver([$id => $class])), $id];
    }

    /**
     * Resolve the configured protocol from the attached service schema.
     *
     * @internal Called while constructing a client.
     */
    public function resolveProtocol(): static
    {
        if ($this->service === null) {
            throw new \LogicException(
                'Client service metadata must be configured before protocol '
                . 'resolution.'
            );
        }

        $protocol = $this->protocolResolver->resolveProtocol(
            $this->service,
            $this->protocolId,
            $this->hasExplicitProtocol() ? $this->protocol : null
        );
        if ($protocol === $this->protocol) {
            return $this;
        }

        return $this->copyWith([
            'protocol' => $protocol,
            'configSources' => ['protocol' => ConfigSources::Default]
        ]);
    }

    /**
     * Create a config with `$interceptor` appended.
     */
    public function withInterceptor(InterceptorInterface $interceptor): static
    {
        return $this->copyWith([
            'interceptors' => $this->interceptorChain->add($interceptor)
        ]);
    }

    /**
     * Create a config with `$interceptor` prepended.
     */
    public function withPrependedInterceptor(
        InterceptorInterface $interceptor
    ): static
    {
        return $this->copyWith([
            'interceptors' => $this->interceptorChain->prepend($interceptor)
        ]);
    }

    /**
     * Create a config with the interceptors replaced.
     */
    public function withInterceptors(
        InterceptorInterface ...$interceptors
    ): static
    {
        return $this->copyWith([
            'interceptors' => new InterceptorChain(...$interceptors)
        ]);
    }

    /**
     * Create a config with the retry strategy replaced.
     */
    public function withRetryStrategy(RetryStrategyInterface $strategy): static
    {
        return $this->copyWith(['retryStrategy' => $strategy]);
    }

    /**
     * Create a config with the retry scope string replaced.
     *
     * The retry scope is passed to the {@see RetryStrategyInterface} so
     * that multiple executions with the same scope share token-bucket
     * state.
     */
    public function withRetryScope(string $scope): static
    {
        return $this->copyWith(['retryScope' => $scope]);
    }

    /**
     * Create a config with the endpoint resolver replaced.
     */
    public function withEndpointResolver(
        EndpointResolverInterface $resolver
    ): static
    {
        return $this->copyWith(['endpointResolver' => $resolver]);
    }

    /**
     * Create a config with the protocol replaced.
     */
    public function withProtocol(ClientProtocolInterface $protocol): static
    {
        $config = $this->copyWith([
            'protocol' => $protocol,
            'protocolId' => $protocol->getId()
        ]);

        return $config->service === null
            ? $config
            : $config->resolveProtocol();
    }

    /**
     * Create a config that selects a registered protocol by shape ID.
     */
    public function withProtocolId(string $protocolId): static
    {
        if ($protocolId === '') {
            throw new \InvalidArgumentException(
                'Protocol ID must be a non-empty shape ID.'
            );
        }

        $config = $this->copyWith([
            'protocol' => null,
            'protocolId' => $protocolId,
            'configSources' => ['protocol' => ConfigSources::Default]
        ]);

        return $config->service === null
            ? $config
            : $config->resolveProtocol();
    }

    /**
     * Create a config with the protocol resolver replaced.
     */
    public function withProtocolResolver(
        ProtocolResolverInterface $resolver
    ): static
    {
        $config = $this->copyWith([
            'protocol' => $this->hasExplicitProtocol()
                ? $this->protocol
                : null,
            'protocolResolver' => $resolver
        ]);

        return $config->service === null
            ? $config
            : $config->resolveProtocol();
    }

    /**
     * Return the selected protocol.
     */
    public function getProtocol(): ClientProtocolInterface
    {
        return $this->protocol ?? throw new \LogicException(
            'Client protocol has not been resolved.'
        );
    }

    /**
     * Return registered protocol classes modeled by the configured service.
     *
     * @return array<string, class-string<ClientProtocolInterface>>
     */
    public function getApplicableProtocols(): array
    {
        if ($this->service === null) {
            throw new \LogicException(
                'Client service metadata must be configured before listing '
                . 'applicable protocols.'
            );
        }

        return $this->protocolResolver->getApplicableProtocols(
            $this->service
        );
    }

    /**
     * Return every registered protocol class, keyed by protocol shape ID.
     *
     * @return array<string, class-string<ClientProtocolInterface>>
     */
    public function getRegisteredProtocols(): array
    {
        return $this->protocolResolver->getProtocols();
    }

    /**
     * Create a config with the transport replaced.
     */
    public function withTransport(TransportInterface $transport): static
    {
        return $this->copyWith(['transport' => $transport]);
    }

    /**
     * Create a config with the auth-scheme resolver replaced.
     */
    public function withAuthSchemeResolver(
        AuthSchemeResolverInterface $resolver
    ): static
    {
        return $this->copyWith(['authSchemeResolver' => $resolver]);
    }

    /**
     * Create a config with the identity resolver repository replaced.
     */
    public function withIdentityResolvers(
        IdentityResolversInterface $resolvers
    ): static
    {
        return $this->copyWith(['identityResolvers' => $resolvers]);
    }

    /**
     * Create a config with one identity resolver registered by identity type.
     *
     * Adds to the current {@see IdentityResolvers}, replacing any resolver
     * already registered for the same identity type.
     *
     * @param class-string<\Smithy\Auth\IdentityInterface> $identityClass
     * @param IdentityResolverInterface<\Smithy\Auth\IdentityInterface> $resolver
     */
    public function withIdentityResolver(
        string $identityClass,
        IdentityResolverInterface $resolver
    ): static
    {
        $resolvers = $this->identityResolvers;
        if (!$resolvers instanceof IdentityResolvers) {
            throw new \LogicException(
                'withIdentityResolver() requires the default '
                . IdentityResolvers::class
                . ' repository; use withIdentityResolvers() instead.'
            );
        }

        return $this->copyWith([
            'identityResolvers' => $resolvers->with(
                $identityClass,
                $resolver
            )
        ]);
    }

    /**
     * Return the configured identity resolver repository.
     */
    public function getIdentityResolvers(): IdentityResolversInterface
    {
        return $this->identityResolvers;
    }

    /**
     * Create a config with the auth scheme preference replaced.
     *
     * @param list<string> $preference
     */
    public function withAuthSchemePreference(array $preference): static
    {
        return $this->copyWith([
            'authSchemePreference' => \array_values($preference)
        ]);
    }

    /**
     * Create a config with `$scheme` appended to the supported list.
     *
     * `NoAuthScheme` is always present. This method appends additional
     * schemes callers explicitly opt into.
     */
    public function withAddedAuthScheme(AuthSchemeInterface $scheme): static
    {
        return $this->withSupportedAuthSchemes([
            ...$this->supportedAuthSchemes,
            $scheme
        ]);
    }

    /**
     * Create a config with the supported auth schemes list replaced.
     *
     * `NoAuthScheme` is auto-re-added by the constructor if omitted.
     *
     * @param list<AuthSchemeInterface> $schemes
     */
    public function withSupportedAuthSchemes(array $schemes): static
    {
        return $this->copyWith([
            'supportedAuthSchemes' => \array_values($schemes)
        ]);
    }

    /**
     * Return the configured implementation of an auth scheme.
     */
    public function getSupportedAuthScheme(
        string $schemeId
    ): ?AuthSchemeInterface
    {
        return $this->supportedAuthSchemesById[$schemeId] ?? null;
    }

    /**
     * Create a config with a value stored in the `context` bag.
     */
    public function withContext(string $key, mixed $value): static
    {
        return $this->copyWith([
            'context' => [...$this->context, $key => $value]
        ]);
    }

    /**
     * Shallow copy the config, overriding fields named in `$overrides`.
     * Each concrete subclass copies its own fields here.
     *
     * Explicit `null` values preserve the current value.
     *
     * @param array<string, mixed> $overrides
     */
    abstract protected function copyWith(array $overrides): static;

    /**
     * Return where the effective value of `$key` came from.
     *
     * Returns null for a key that is not tracked.
     */
    public function getConfigSource(string $key): ?ConfigSources
    {
        return $this->configSources[$key] ?? null;
    }

    /**
     * Return the source of every tracked setting, keyed by setting name.
     *
     * @return array<string, ConfigSources>
     */
    public function getConfigSources(): array
    {
        return $this->configSources;
    }

    /**
     * Source map for a copy built from `$overrides`.
     *
     * Each tracked key with a non-null override records
     * {@see ConfigSources::Code}. An override named `configSources` sets
     * the listed keys to the given sources instead. Subclasses pass the
     * result to their constructor as `configSources`.
     *
     * @param array<string, mixed> $overrides
     *
     * @return array<string, ConfigSources>
     */
    protected function configSourcesFor(array $overrides): array
    {
        $sources = $this->configSources;
        foreach ($sources as $key => $source) {
            if (isset($overrides[$key])) {
                $sources[$key] = ConfigSources::Code;
            }
        }
        $given = $overrides['configSources'] ?? [];
        if (\is_array($given)) {
            foreach ($given as $key => $source) {
                if ($source instanceof ConfigSources) {
                    $sources[(string) $key] = $source;
                }
            }
        }

        return $sources;
    }

    /**
     * Whether the current protocol was supplied explicitly.
     */
    protected function hasExplicitProtocol(): bool
    {
        return $this->configSources['protocol'] === ConfigSources::Code;
    }

    private function resolveWithPluginPredicate(
        \Closure $predicate
    ): static
    {
        $state = $this->pluginState->withPredicate($predicate);

        return $this->withResolvedPluginState($state);
    }

    /**
     * Return the configured resolver, or a {@see StaticEndpointResolver}
     * for a non-empty endpoint URL.
     *
     * @throws \InvalidArgumentException When both or neither option is set.
     */
    private static function resolveEndpointOption(
        ?EndpointResolverInterface $endpointResolver,
        ?string $endpoint
    ): EndpointResolverInterface
    {
        if ($endpointResolver !== null && $endpoint !== null) {
            throw new \InvalidArgumentException(
                'Provide either an endpoint resolver or a static endpoint, '
                . 'not both.'
            );
        }
        if ($endpoint !== null && $endpoint !== '') {
            return new StaticEndpointResolver(new Endpoint($endpoint));
        }

        return $endpointResolver ?? throw new \InvalidArgumentException(
            'Client config requires an endpoint resolver or endpoint.'
        );
    }

    private static function toClosure(callable $callable): \Closure
    {
        return $callable instanceof \Closure
            ? $callable
            : \Closure::fromCallable($callable);
    }

    /**
     * @param list<string> $preference
     *
     * @return list<string>
     */
    private static function validateAuthSchemePreference(
        array $preference
    ): array
    {
        $validated = [];
        foreach ($preference as $name) {
            if (!\is_string($name) || $name === '') {
                throw new \InvalidArgumentException(
                    'Auth scheme preference names must be non-empty strings.'
                );
            }
            if (!\in_array($name, $validated, true)) {
                $validated[] = $name;
            }
        }

        return $validated;
    }
}
