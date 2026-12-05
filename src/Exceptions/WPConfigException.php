<?php

declare(strict_types=1);

namespace Roots\WPConfig\Exceptions;

/**
 * Implemented by every exception class in this package, so callers can catch them together.
 *
 * `bootstrapEnv()` lets phpdotenv's exceptions through, such as for a malformed `.env` file. Those implement
 * `Dotenv\Exception\ExceptionInterface`.
 */
interface WPConfigException extends \Throwable {}
