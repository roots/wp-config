<?php

declare(strict_types=1);

/**
 * Tracks the env variables and temp directories a test creates, for cleanup.
 */
final class TestEnv
{
    /** @var array<int, string> */
    public static array $keys = [];

    /** @var array<int, string> */
    public static array $dirs = [];

    /**
     * Write env files to a new temp directory and return its path.
     *
     * @param array<string, string> $files
     */
    public static function dir(array $files = []): string
    {
        $dir = sys_get_temp_dir() . '/wp-config-test-' . bin2hex(random_bytes(6));
        mkdir($dir);
        self::$dirs[] = $dir;

        foreach ($files as $name => $contents) {
            file_put_contents("{$dir}/{$name}", $contents);
            preg_match_all('/^([A-Z0-9_]+)=/m', $contents, $matches);

            // The real environment wins over .env files, so clear any inherited values first.
            foreach ($matches[1] as $key) {
                self::forget($key);
                self::$keys[] = $key;
            }
        }

        return $dir;
    }

    /**
     * Set a variable in the real process environment only, the way an
     * inherited variable looks under `variables_order=GPCS`.
     *
     * Like the other setters, it first clears the variable from every source,
     * so a value inherited from the shell can't interfere.
     */
    public static function real(string $key, string $value): void
    {
        self::forget($key);
        putenv("{$key}={$value}");
        self::$keys[] = $key;
    }

    /**
     * Set a variable in `$_ENV` only.
     */
    public static function envConst(string $key, string $value): void
    {
        self::forget($key);
        $_ENV[$key] = $value;
        self::$keys[] = $key;
    }

    /**
     * Set a variable in `$_SERVER` only.
     */
    public static function server(string $key, string $value): void
    {
        self::forget($key);
        $_SERVER[$key] = $value;
        self::$keys[] = $key;
    }

    /**
     * Remove a variable from the process environment, `$_ENV` and `$_SERVER`.
     */
    public static function forget(string $key): void
    {
        putenv($key);
        unset($_ENV[$key], $_SERVER[$key]);
    }

    public static function cleanup(): void
    {
        foreach (self::$keys as $key) {
            self::forget($key);
        }

        foreach (self::$dirs as $dir) {
            foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $file) {
                unlink("{$dir}/{$file}");
            }

            rmdir($dir);
        }

        self::$keys = [];
        self::$dirs = [];
    }
}
