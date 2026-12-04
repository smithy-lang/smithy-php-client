<?php

/*
 * Copyright Amazon.com, Inc. or its affiliates. All Rights Reserved.
 * SPDX-License-Identifier: Apache-2.0
 */

declare(strict_types=1);

namespace Smithy\Client\Config;

/**
 * Where the effective value of a client configuration setting came from.
 *
 * - {@see self::Code}: the caller set it in code.
 * - {@see self::Environment}: an environment variable set it.
 * - {@see self::ConfigFile}: a shared config file set it.
 * - {@see self::Provider}: a provider fetched it at run time, for example,
 *   region from instance metadata.
 * - {@see self::Plugin}: a plugin set it. This case is reserved. Plugin
 *   changes made through `with*()` methods record {@see self::Code}.
 * - {@see self::Default}: the SDK default applies.
 */
enum ConfigSources: string
{
    case Code = 'code';
    case Environment = 'environment';
    case ConfigFile = 'config_file';
    case Provider = 'provider';
    case Plugin = 'plugin';
    case Default = 'default';
}
