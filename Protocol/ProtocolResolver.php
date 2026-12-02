<?php

/*
 * Copyright Amazon.com, Inc. or its affiliates. All Rights Reserved.
 * SPDX-License-Identifier: Apache-2.0
 */

declare(strict_types=1);

namespace Smithy\Client\Protocol;

use Smithy\Core\Shape\ServiceInterface;
use Smithy\Protocol\{
    ClientProtocolInterface,
    RpcV2\RpcV2CborClientProtocol,
    RpcV2\RpcV2JsonClientProtocol
};

/**
 * Resolve modeled protocols in deterministic preference order.
 *
 * The resolver registers protocol classes and builds the chosen one for the
 * service with `new $class($service)`.
 */
final class ProtocolResolver implements ProtocolResolverInterface
{
    private static ?self $defaults = null;

    /** @var array<string, class-string<ClientProtocolInterface>> */
    private readonly array $protocols;
    /** @var list<string> */
    private readonly array $preference;

    /**
     * @param array<string, class-string<ClientProtocolInterface>> $protocols
     *     Protocol classes keyed by protocol shape ID.
     * @param list<string> $preference
     */
    public function __construct(
        array $protocols = [],
        array $preference = []
    )
    {
        $this->protocols = self::validateProtocols($protocols);
        $this->preference = self::validatePreference($preference);
    }

    /**
     * Return the shared resolver for protocols included with the runtime.
     *
     * Each client builds its own protocol instance, so clients can share this
     * resolver.
     */
    public static function defaults(): self
    {
        return self::$defaults ??= self::createDefaults();
    }

    /**
     * Create a resolver for the protocols included with the runtime.
     */
    public static function createDefaults(): self
    {
        return new self([
            RpcV2CborClientProtocol::ID => RpcV2CborClientProtocol::class,
            RpcV2JsonClientProtocol::ID => RpcV2JsonClientProtocol::class
        ]);
    }

    /**
     * Merge another resolver's registrations over this resolver.
     */
    public function merge(self $resolver): self
    {
        if ($resolver === $this) {
            return $this;
        }

        return new self(
            protocols: [
                ...$this->protocols,
                ...$resolver->protocols
            ],
            preference: [
                ...$resolver->preference,
                ...$this->preference
            ]
        );
    }

    public function resolveProtocol(
        ServiceInterface $service,
        ?string $protocolId = null,
        ?ClientProtocolInterface $protocol = null
    ): ClientProtocolInterface
    {
        if ($protocol !== null) {
            $resolvedId = $protocol->getId();
            if ($protocolId !== null && $protocolId !== $resolvedId) {
                throw new \InvalidArgumentException(
                    "Protocol implementation {$resolvedId} does not match "
                    . "configured protocol {$protocolId}."
                );
            }
            $this->assertModeled($service, $resolvedId);

            return $protocol;
        }

        if ($protocolId !== null) {
            $class = $this->protocols[$protocolId] ?? null;
            if ($class === null) {
                throw new \RuntimeException(
                    'No runtime implementation is available for protocol '
                    . "{$protocolId}."
                );
            }
            $this->assertModeled($service, $protocolId);

            return self::instantiate($service, $protocolId, $class);
        }

        $applicable = $this->getApplicableProtocols($service);
        if ($applicable !== []) {
            return self::instantiate(
                $service,
                \array_key_first($applicable),
                \reset($applicable)
            );
        }

        $traits = \array_keys($service->getSchema()->getTraitsById());
        throw new \RuntimeException(
            'No available protocol implementation matched service '
            . $service->getId()
            . '. Service traits: '
            . ($traits === [] ? '(none)' : \implode(', ', $traits))
        );
    }

    public function getProtocols(): array
    {
        return $this->protocols;
    }

    /**
     * Return configured protocol preference order.
     *
     * @return list<string>
     */
    public function getPreference(): array
    {
        return $this->preference;
    }

    public function getApplicableProtocols(ServiceInterface $service): array
    {
        $traits = $service->getSchema()->getTraitsById();
        $applicable = [];
        foreach ($this->orderedProtocolIds() as $protocolId) {
            if (\array_key_exists($protocolId, $traits)) {
                $applicable[$protocolId] = $this->protocols[$protocolId];
            }
        }

        return $applicable;
    }

    /**
     * @param class-string<ClientProtocolInterface> $class
     */
    private static function instantiate(
        ServiceInterface $service,
        string $protocolId,
        string $class
    ): ClientProtocolInterface
    {
        $protocol = new $class($service);
        if ($protocol->getId() !== $protocolId) {
            throw new \InvalidArgumentException(
                "Protocol implementation {$protocol->getId()} does not match "
                . "registered protocol {$protocolId}."
            );
        }

        return $protocol;
    }

    /**
     * Return preferred IDs followed by remaining registration order.
     *
     * @return list<string>
     */
    private function orderedProtocolIds(): array
    {
        $ordered = [];
        foreach ([...$this->preference, ...\array_keys($this->protocols)]
            as $protocolId
        ) {
            if (isset($this->protocols[$protocolId])
                && !\in_array($protocolId, $ordered, true)
            ) {
                $ordered[] = $protocolId;
            }
        }

        return $ordered;
    }

    private function assertModeled(
        ServiceInterface $service,
        string $protocolId
    ): void
    {
        if (!\array_key_exists(
            $protocolId,
            $service->getSchema()->getTraitsById()
        )) {
            throw new \RuntimeException(
                "Protocol {$protocolId} is not modeled by service "
                . $service->getId()
                . '.'
            );
        }
    }

    /**
     * @param array<mixed> $protocols
     *
     * @return array<string, class-string<ClientProtocolInterface>>
     */
    private static function validateProtocols(array $protocols): array
    {
        foreach ($protocols as $protocolId => $class) {
            if (!\is_string($protocolId)
                || $protocolId === ''
                || !\is_string($class)
                || !\is_subclass_of($class, ClientProtocolInterface::class)
            ) {
                throw new \InvalidArgumentException(
                    'Protocol mappings must contain protocol shape IDs '
                    . 'mapped to ClientProtocolInterface class names.'
                );
            }
        }

        return $protocols;
    }

    /**
     * @param array<mixed> $preference
     *
     * @return list<string>
     */
    private static function validatePreference(array $preference): array
    {
        $validated = [];
        foreach ($preference as $protocolId) {
            if (!\is_string($protocolId) || $protocolId === '') {
                throw new \InvalidArgumentException(
                    'Protocol preference entries must be protocol shape IDs.'
                );
            }
            if (!\in_array($protocolId, $validated, true)) {
                $validated[] = $protocolId;
            }
        }

        return $validated;
    }
}
