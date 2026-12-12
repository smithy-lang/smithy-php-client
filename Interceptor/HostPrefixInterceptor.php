<?php

/*
 * Copyright Amazon.com, Inc. or its affiliates. All Rights Reserved.
 * SPDX-License-Identifier: Apache-2.0
 */

declare(strict_types=1);

namespace Smithy\Client\Interceptor;

use Smithy\Client\Endpoint\Bytecode\Evaluator;
use Smithy\Core\Shape\OperationInterface;
use Smithy\Core\Transport\TransportRequestInterface;
use Smithy\Http\Message\HttpTransportRequest;

/**
 * Prepend the `@endpoint` host prefix to the resolved endpoint host.
 *
 * The interceptor runs after endpoint resolution and before signing. It
 * replaces each `{label}` of the prefix with the value of the input member
 * of that name and adds no other character. The input is not changed, so
 * label members are still serialized to their modeled locations.
 *
 * @internal
 */
final class HostPrefixInterceptor extends AbstractInterceptor
{
    private const ENDPOINT_TRAIT = 'smithy.api#endpoint';

    /** @var array<string, string|null> */
    private array $hostPrefixByOperation = [];

    /** @inheritDoc */
    public function appliesTo(OperationInterface $operation): bool
    {
        return $this->resolveHostPrefix($operation) !== null;
    }

    /**
     * Prepend the expanded host prefix to the request host.
     *
     * @throws \InvalidArgumentException If a label value is null, empty or
     *     not a valid host label, or the prefixed host is not a valid host.
     * @throws \RuntimeException If the host prefix cannot be expanded.
     */
    public function modifyBeforeSigning(
        RequestContext $ctx
    ): TransportRequestInterface
    {
        $hostPrefix = $this->resolveHostPrefix($ctx->operation);
        if ($hostPrefix === null) {
            return $ctx->request;
        }

        $prefix = \preg_replace_callback(
            '/\{([^}]+)\}/',
            static fn(array $label): string => self::resolveLabelValue(
                $ctx,
                $label[1]
            ),
            $hostPrefix
        ) ?? throw new \RuntimeException(
            "Unable to expand host prefix '{$hostPrefix}' of operation "
            . $ctx->operation->getId()
            . ': ' . \preg_last_error_msg()
        );

        $request = HttpTransportRequest::expect($ctx->request);
        $httpRequest = $request->request;
        $uri = $httpRequest->getUri();
        $host = $prefix . $uri->getHost();
        if (!self::isValidHost($host)) {
            throw new \InvalidArgumentException(
                "Host prefix '{$hostPrefix}' of operation "
                . $ctx->operation->getId()
                . " gives the invalid host '{$host}'."
            );
        }

        return $request->withRequest(
            $httpRequest->withUri($uri->withHost($host))
        );
    }

    private function resolveHostPrefix(OperationInterface $operation): ?string
    {
        $runtimeIdentity = $operation->getRuntimeIdentity();
        if (\array_key_exists(
            $runtimeIdentity,
            $this->hostPrefixByOperation
        )) {
            return $this->hostPrefixByOperation[$runtimeIdentity];
        }

        $trait = $operation->getSchema()->getDirectTraitById(
            self::ENDPOINT_TRAIT
        );
        $hostPrefix = \is_array($trait) ? $trait['hostPrefix'] ?? null : null;

        return $this->hostPrefixByOperation[$runtimeIdentity] =
            \is_string($hostPrefix) && $hostPrefix !== ''
                ? $hostPrefix
                : null;
    }

    /**
     * Each dot-separated part of the value must be a DNS host label.
     *
     * @throws \InvalidArgumentException If the value is null or empty, or
     *     is not a valid host label.
     */
    private static function resolveLabelValue(
        RequestContext $ctx,
        string $label
    ): string
    {
        $member = $ctx->operation->getInputSchema()->getMember($label);
        $value = $member === null
            ? null
            : $ctx->input->getMemberValue($member);
        if (!\is_string($value) || $value === '') {
            throw new \InvalidArgumentException(
                "Host label '{$label}' of operation "
                . $ctx->operation->getId()
                . ' must be a non-empty string.'
            );
        }
        if (!Evaluator::isValidHostLabel($value, true)) {
            throw new \InvalidArgumentException(
                "Host label '{$label}' of operation "
                . $ctx->operation->getId()
                . ' is not a valid host label.'
            );
        }

        return $value;
    }

    /**
     * Check the RFC 3986 `reg-name` form of a host.
     */
    private static function isValidHost(string $host): bool
    {
        return \preg_match(
            '/^(?:[A-Za-z0-9\-._~!$&\'()*+,;=]|%[0-9A-Fa-f]{2})+$/D',
            $host
        ) === 1;
    }
}
