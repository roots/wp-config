<?php

declare(strict_types=1);

namespace Roots\WPConfig;

use Closure;
use Dotenv\Dotenv;
use Dotenv\Repository\Adapter\EnvConstAdapter;
use Dotenv\Repository\Adapter\PutenvAdapter;
use Dotenv\Repository\Adapter\ServerConstAdapter;
use Dotenv\Repository\RepositoryBuilder;
use Dotenv\Repository\RepositoryInterface;

final class Env
{
    /**
     * Repository used to read environment variables.
     */
    private static ?RepositoryInterface $repository = null;

    /**
     * Load environment variables from `.env` files in a directory.
     *
     * Files that don't exist are skipped. Values already present in the
     * environment take precedence, and later files override earlier ones.
     *
     * @internal Use `Config::bootstrapEnv()`.
     *
     * @param array<int, string> $files
     */
    public static function load(string $directory, array $files = ['.env', '.env.local']): void
    {
        // Filter first: phpdotenv suppresses the warning for a missing file with `@`,
        // but custom error handlers still receive it.
        $files = array_values(array_filter($files, fn (string $file) => is_file("{$directory}/{$file}")));

        if ($files === []) {
            return;
        }

        // $_SERVER is read but never written, so a value set by the web server
        // (nginx fastcgi_param, Apache SetEnv) wins over .env and is used by
        // .env interpolation too. With variables_order=GPCS, as in
        // php.ini-production, such a value isn't in $_ENV, and getenv() can
        // miss it (PHP-FPM's getenv() misses 3-character names on some versions,
        // php-src GH-26069).
        $repository = RepositoryBuilder::createWithNoAdapters()
            ->addReader(ServerConstAdapter::class)
            ->addAdapter(EnvConstAdapter::class)
            ->addAdapter(PutenvAdapter::class)
            ->immutable()
            ->make();

        Dotenv::create($repository, $directory, $files, false)->load();
    }

    /**
     * Read an environment variable.
     *
     * Reads `$_SERVER`, `$_ENV` and `getenv()`, like Laravel, and converts
     * values the same way as Laravel's `env()` helper:
     *
     * - `true` and `(true)` become `true`
     * - `false` and `(false)` become `false`
     * - `null` and `(null)` become `null`
     * - `empty` and `(empty)` become `''`
     * - surrounding quotes are removed
     * - anything else stays a string, so `0123` stays `'0123'`
     *
     * The default is used only when the variable isn't set. A closure default
     * is called to produce the value.
     *
     * Use it where there's no Config instance, such as in a plugin. With one,
     * use `Config::getEnv()`, which reads the same way.
     */
    public static function get(string $key, mixed $default = null): mixed
    {
        $value = self::repository()->get($key);

        if ($value === null) {
            return $default instanceof Closure ? $default() : $default;
        }

        return self::coerce($value);
    }

    /**
     * Convert a value the same way as Laravel's `env()` helper.
     */
    private static function coerce(string $value): mixed
    {
        return match (strtolower($value)) {
            'true', '(true)' => true,
            'false', '(false)' => false,
            'empty', '(empty)' => '',
            'null', '(null)' => null,
            default => preg_match('/\A([\'"])(.*)\1\z/', $value, $matches) ? $matches[2] : $value,
        };
    }

    /**
     * Get the repository used to read environment variables.
     */
    private static function repository(): RepositoryInterface
    {
        return self::$repository ??= RepositoryBuilder::createWithNoAdapters()
            ->addAdapter(ServerConstAdapter::class)
            ->addAdapter(EnvConstAdapter::class)
            ->addAdapter(PutenvAdapter::class)
            ->immutable()
            ->make();
    }
}
