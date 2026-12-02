<?php

/*
 * Copyright Amazon.com, Inc. or its affiliates. All Rights Reserved.
 * SPDX-License-Identifier: Apache-2.0
 */

declare(strict_types=1);

namespace Smithy\Client\Protocol;

use Smithy\Core\Shape\ServiceInterface;
use Smithy\Protocol\ClientProtocolInterface;

/**
 * Select a protocol implementation from runtime service metadata.
 */
interface ProtocolResolverInterface
{
    /**
     * Resolve the protocol used by a service.
     */
    public function resolveProtocol(
        ServiceInterface $service,
        ?string $protocolId = null,
        ?ClientProtocolInterface $protocol = null
    ): ClientProtocolInterface;

    /**
     * Return every registered protocol class, keyed by protocol shape ID.
     *
     * @return array<string, class-string<ClientProtocolInterface>>
     */
    public function getProtocols(): array;

    /**
     * Return registered protocol classes modeled by the service.
     *
     * @return array<string, class-string<ClientProtocolInterface>>
     */
    public function getApplicableProtocols(ServiceInterface $service): array;
}
