<?php

declare(strict_types=1);

namespace Roots\WPConfig;

use Dotenv\Dotenv;
use Dotenv\Repository\Adapter\EnvConstAdapter;
use Dotenv\Repository\Adapter\PutenvAdapter;
use Dotenv\Repository\RepositoryBuilder;

final class Env
{
    /**
     * Load environment variables from `.env` files in a directory.
     */
    public static function load(string $directory): void
    {
        $files = file_exists($directory . '/.env.local') ? ['.env', '.env.local'] : ['.env'];

        $repository = RepositoryBuilder::createWithNoAdapters()
            ->addAdapter(EnvConstAdapter::class)
            ->addAdapter(PutenvAdapter::class)
            ->immutable()
            ->make();

        Dotenv::create($repository, $directory, $files, false)->load();
    }

    /**
     * Read an environment variable.
     *
     * Reads from `$_ENV` and then falls back to `getenv()`. If the variable
     * isn't set, the default is returned as-is. Otherwise its value is coerced
     * to a native type.
     */
    public static function get(string $key, mixed $default = null): mixed
    {
        $value = $_ENV[$key] ?? getenv($key);

        if ($value === false) {
            return $default;
        }

        return is_string($value) ? self::coerce($value) : $value;
    }

    /**
     * Coerce a string value to its native type.
     */
    private static function coerce(string $value): mixed
    {
        return match (strtolower($value)) {
            'true' => true,
            'false' => false,
            'null', '' => null,
            default => match (true) {
                ctype_digit($value) => (int) $value,
                is_numeric($value) => (float) $value,
                default => $value,
            },
        };
    }
}
