<?php

declare(strict_types=1);

namespace Roots\WPConfig;

use Closure;
use Roots\WPConfig\Exceptions\ConfigAlreadyAppliedException;
use Roots\WPConfig\Exceptions\ConstantAlreadyDefinedException;
use Roots\WPConfig\Exceptions\InvalidConfigKeyException;
use Roots\WPConfig\Exceptions\LazyValueException;
use Roots\WPConfig\Exceptions\MissingConfigException;
use Roots\WPConfig\Exceptions\ReservedHookException;
use Roots\WPConfig\Exceptions\UndefinedConfigKeyException;

class Config
{
    /**
     * Hooks fired by apply(), which doAction() can't fire.
     *
     * @var list<string>
     */
    protected const array APPLY_HOOKS = ['before_apply', 'after_apply'];

    /**
     * Callbacks that run against every new Config instance.
     *
     * @var list<callable(Config): void>
     */
    protected static array $extensions = [];

    /**
     * In-memory map of config keys to values before apply().
     *
     * Values may be closures, which are resolved when read.
     *
     * @var array<string, mixed>
     */
    protected array $configMap = [];

    /**
     * Registered hook callbacks grouped by hook tag.
     *
     * @var array<string, array<int, array{callback: callable, priority: int}>>
     */
    protected array $hooks = [];

    /**
     * Keys that must be set and non-empty when apply() runs.
     *
     * @var array<string, true>
     */
    protected array $required = [];

    /**
     * Keys being resolved, to detect lazy values that depend on themselves.
     *
     * @var array<string, true>
     */
    protected array $resolving = [];

    /**
     * Lazy values resolved while apply() runs, so each closure is called once.
     *
     * @var array<string, mixed>|null
     */
    protected ?array $resolved = null;

    /**
     * Whether apply() has defined the constants.
     */
    protected bool $applied = false;

    /**
     * Whether apply() is running, to stop a hook from calling it again.
     */
    protected bool $applying = false;

    /**
     * Create a Config instance scoped to a project root directory, and run
     * the registered extensions against it.
     */
    public function __construct(
        /**
         * Absolute project root directory used for loading environment files.
         */
        protected string $rootDir,
    ) {
        foreach (self::$extensions as $extension) {
            $extension($this);
        }
    }

    /**
     * Create a Config instance with a fluent-friendly named constructor.
     */
    public static function make(string $rootDir): static
    {
        return new static($rootDir);
    }

    /**
     * Register a callback that runs against every new Config instance.
     *
     * This is how packages configure a project's Config instance, which they
     * can't otherwise reach. Call it from a Composer `autoload.files` script, so
     * it runs before the project's config creates its instance. Extensions run
     * before `bootstrapEnv()` and the project's config, so they usually add a
     * `before_apply` hook.
     *
     * @param callable(Config): void $extension
     */
    public static function extend(callable $extension): void
    {
        self::$extensions[] = $extension;
    }

    /**
     * Remove all registered extensions, for example between tests.
     */
    public static function flushExtensions(): void
    {
        self::$extensions = [];
    }

    /**
     * Load environment variables from `.env` files in the root directory.
     *
     * Files that don't exist are skipped, so environments that provide real
     * environment variables don't need a `.env` file. Values already present in
     * the environment take precedence, and later files override earlier ones.
     *
     * @param array<int, string> $files
     *
     * @throws ConfigAlreadyAppliedException
     * @throws LazyValueException
     */
    public function bootstrapEnv(array $files = ['.env', '.env.local']): static
    {
        $this->assertCanChange();

        Env::load($this->rootDir, $files);

        return $this;
    }

    /**
     * Set a configuration value.
     *
     * Calling `set()` with a key that already exists in the config map will
     * overwrite the previous value. This is intentional for use in `when()`
     * blocks where environment-specific values override defaults.
     *
     * A closure value is lazy: it's called with the Config instance when read,
     * so it can depend on values set later, including in `before_apply` hooks.
     * To use a closure itself as a constant's value, wrap it:
     * `set('KEY', fn () => $closure)`.
     *
     * Conflicts with constants that are already defined are checked by `apply()`.
     *
     * @param string|array<string, mixed> $key
     *
     * @throws ConfigAlreadyAppliedException
     * @throws InvalidConfigKeyException
     * @throws LazyValueException
     */
    public function set(string|array $key, mixed $value = null): static
    {
        $this->assertCanChange();

        if (is_array($key)) {
            return $this->setMany($key);
        }

        $this->assertKey($key);

        $this->configMap[$key] = $value;

        return $this;
    }

    /**
     * Set a configuration value only if it isn't set yet or is `null`, like `??=`.
     *
     * That lets a default fill a value that `env()` left `null` because the
     * variable isn't set or is `null`. To keep a default from applying, set `false` or `''`.
     *
     * If a constant with the same name was defined earlier, for example by a
     * host's prepend file or a test bootstrap, its value is kept instead.
     *
     * @param string|array<string, mixed> $key
     *
     * @throws ConfigAlreadyAppliedException
     * @throws InvalidConfigKeyException
     * @throws LazyValueException
     */
    public function setDefault(string|array $key, mixed $value = null): static
    {
        $this->assertCanChange();

        if (is_array($key)) {
            foreach ($key as $name => $item) {
                $this->assertKey($this->assertMapKey('setDefault', $name, $item));
            }

            foreach ($key as $name => $item) {
                $this->setDefault($name, $item);
            }

            return $this;
        }

        $this->assertKey($key);

        if (($this->configMap[$key] ?? null) !== null) {
            return $this;
        }

        if ($this->isConstantDefined($key)) {
            $constant = constant($key);
            // Wrap a closure constant so it's kept as-is, not called as a lazy value.
            $value = $constant instanceof Closure ? static fn () => $constant : $constant;
        }

        $this->configMap[$key] = $value;

        return $this;
    }

    /**
     * Read an environment variable without setting a configuration value.
     *
     * Use this instead of reading `$_ENV` directly, which is empty for
     * variables from the real environment when PHP's `variables_order`
     * setting excludes `E`, as php.ini-production does. Values are converted
     * the same way as Laravel's `env()` helper. See `Env::get()`.
     */
    public function getEnv(string $key, mixed $default = null): mixed
    {
        return Env::get($key, $default);
    }

    /**
     * Set a configuration value from an environment variable.
     *
     * Reads the variable with `getEnv()`. If it isn't set, the default value
     * is used as-is, so a closure default is a lazy value, as with `set()`.
     *
     * If $key is an array, each integer-keyed entry is a variable name that
     * uses $default, and each string-keyed entry maps a variable name to its
     * own default: `env(['DB_NAME', 'DB_HOST' => 'localhost'])`.
     *
     * @param string|array<array-key, mixed> $key
     *
     * @throws ConfigAlreadyAppliedException
     * @throws InvalidConfigKeyException
     * @throws LazyValueException
     */
    public function env(string|array $key, mixed $default = null): static
    {
        $this->assertCanChange();

        if (is_array($key)) {
            return $this->envMany($key, $default);
        }

        $this->assertKey($key);

        return $this->set($key, Env::get($key, fn () => $default));
    }

    /**
     * Get a configuration value, resolving a lazy value.
     *
     * @throws LazyValueException
     * @throws UndefinedConfigKeyException
     */
    public function get(string $key, mixed $default = null): mixed
    {
        if (! array_key_exists($key, $this->configMap)) {
            if (func_num_args() >= 2) {
                return $default;
            }

            throw new UndefinedConfigKeyException("'{$key}' has not been defined. Use `set('{$key}', ...)` first.");
        }

        $value = $this->configMap[$key];

        if ($this->applied || ! $value instanceof Closure) {
            return $value;
        }

        if ($this->resolved !== null && array_key_exists($key, $this->resolved)) {
            return $this->resolved[$key];
        }

        if (isset($this->resolving[$key])) {
            throw new LazyValueException(
                'Lazy config values depend on themselves: '
                . implode(' -> ', [...array_keys($this->resolving), $key])
                . '.',
            );
        }

        $this->resolving[$key] = true;

        try {
            $value = $value($this);
        } finally {
            unset($this->resolving[$key]);
        }

        if ($this->resolved !== null) {
            $this->resolved[$key] = $value;
        }

        return $value;
    }

    /**
     * Determine whether a configuration value is set, even if it's `null`.
     */
    public function has(string $key): bool
    {
        return array_key_exists($key, $this->configMap);
    }

    /**
     * Get all configuration values, with lazy values resolved.
     *
     * @return array<string, mixed>
     *
     * @throws LazyValueException
     */
    public function all(): array
    {
        $values = [];

        foreach (array_keys($this->configMap) as $key) {
            $values[$key] = $this->get($key);
        }

        return $values;
    }

    /**
     * Require configuration values to be set, and not `null` or `''`, when apply() runs.
     *
     * The check runs after `before_apply` hooks, so values can come from the
     * environment, from other config, or from hooks.
     *
     * @param string|array<int, string> $keys
     *
     * @throws ConfigAlreadyAppliedException
     * @throws InvalidConfigKeyException
     * @throws LazyValueException
     */
    public function required(string|array $keys): static
    {
        $this->assertCanChange();

        $keys = array_map($this->assertKey(...), (array) $keys);

        foreach ($keys as $key) {
            $this->required[$key] = true;
        }

        return $this;
    }

    /**
     * Run a callback when a condition is truthy, or $default when it isn't.
     *
     * The condition can be any value, or a closure that receives the Config
     * instance. Callbacks receive the Config instance and the condition's value.
     * Their return values are ignored, so the chain always continues.
     */
    public function when(mixed $condition, callable $callback, ?callable $default = null): static
    {
        $value = $condition instanceof Closure ? $condition($this) : $condition;

        if ($value) {
            $callback($this, $value);

            return $this;
        }

        if ($default !== null) {
            $default($this, $value);
        }

        return $this;
    }

    /**
     * Add an action hook.
     *
     * @throws ConfigAlreadyAppliedException when `apply()` has already run or is running the hook
     * @throws LazyValueException
     */
    public function addAction(string $tag, callable $callback, int $priority = 10): static
    {
        $this->assertNotResolving();

        if (
            $tag === 'before_apply' && ($this->applying || $this->applied)
            || $tag === 'after_apply' && $this->applied
        ) {
            throw new ConfigAlreadyAppliedException(
                "Can't add hook '{$tag}': `apply()` has already run or is running it.",
            );
        }

        $this->hooks[$tag][] = [
            'callback' => $callback,
            'priority' => $priority,
        ];

        return $this;
    }

    /**
     * Execute actions for a hook.
     *
     * @throws ReservedHookException for `before_apply` and `after_apply`
     */
    public function doAction(string $tag, mixed ...$args): static
    {
        if (in_array($tag, static::APPLY_HOOKS, true)) {
            throw new ReservedHookException("'{$tag}' is fired by `apply()` and can't be fired with `doAction()`.");
        }

        return $this->runHooks($tag, ...$args);
    }

    /**
     * Define all configuration values.
     *
     * Runs `before_apply` hooks, checks required plain values, resolves lazy
     * values, checks required lazy values and conflicts with constants that
     * are already defined, defines the constants, and then runs `after_apply`
     * hooks. Nothing is defined if a
     * check fails. Once it succeeds, the config can't be changed or applied
     * again.
     *
     * @throws LazyValueException
     * @throws ConfigAlreadyAppliedException
     * @throws ConstantAlreadyDefinedException
     * @throws MissingConfigException
     */
    public function apply(): void
    {
        $this->assertCanChange();

        if ($this->applying) {
            throw new ConfigAlreadyAppliedException('`apply()` is already running and can\'t be called from a hook.');
        }

        $this->applying = true;

        try {
            $this->runHooks('before_apply');
            // Check plain values before lazy values run, so a lazy value that
            // reads a missing key can't fail first. Lazy values count as set
            // here and are checked again once they resolve.
            $this->assertRequiredValues($this->configMap);
            $this->resolved = [];
            $values = $this->all();
            $this->assertRequiredValues($values);
            $this->assertNoConflicts($values);

            foreach ($values as $key => $value) {
                if ($this->isConstantDefined($key)) {
                    continue;
                }

                define($key, $value);
            }

            $this->configMap = $values;
            $this->applied = true;
        } finally {
            $this->applying = false;
            $this->resolved = null;
        }

        $this->runHooks('after_apply');
    }

    /**
     * Run the callbacks registered for a hook in priority order.
     */
    protected function runHooks(string $tag, mixed ...$args): static
    {
        $hooks = $this->hooks[$tag] ?? [];
        usort($hooks, fn ($a, $b) => $a['priority'] <=> $b['priority']);

        foreach ($hooks as $hook) {
            $hook['callback']($this, ...$args);
        }

        return $this;
    }

    /**
     * Ensure every required value is set and not `null` or `''`.
     *
     * @param array<string, mixed> $values
     *
     * @throws MissingConfigException
     */
    protected function assertRequiredValues(array $values): void
    {
        $missing = array_filter(array_keys($this->required), fn (string $key) => in_array(
            $values[$key] ?? null,
            [null, ''],
            true,
        ));

        if ($missing !== []) {
            throw new MissingConfigException('Missing required configuration: ' . implode(', ', $missing) . '.');
        }
    }

    /**
     * Ensure no value conflicts with a constant that's already defined.
     *
     * @param array<string, mixed> $values
     *
     * @throws ConstantAlreadyDefinedException
     */
    protected function assertNoConflicts(array $values): void
    {
        $conflicts = array_filter(
            array_keys($values),
            fn (string $key) => $this->isConstantDefined($key) && constant($key) !== $values[$key],
        );

        if ($conflicts !== []) {
            throw new ConstantAlreadyDefinedException(
                'Constants already defined with different values: '
                . implode(', ', array_map(fn (string $key) => $this->describeConflict($key, $values[$key]), $conflicts))
                . '. To keep an existing value, use `setDefault()` instead of `set()`,'
                . ' or `setDefault(\'KEY\', $config->getEnv(\'KEY\'))` instead of `env(\'KEY\')`.',
            );
        }
    }

    /**
     * Set many configuration values from an associative array.
     *
     * @param array<array-key, mixed> $configMap
     */
    protected function setMany(array $configMap): static
    {
        foreach ($configMap as $key => $value) {
            $this->assertKey($this->assertMapKey('set', $key, $value));
        }

        foreach ($configMap as $key => $value) {
            $this->set($key, $value);
        }

        return $this;
    }

    /**
     * Ensure an array passed to set() or setDefault() is a KEY => value map.
     *
     * @throws InvalidConfigKeyException
     */
    protected function assertMapKey(string $method, int|string $key, mixed $value): string
    {
        if (is_string($key)) {
            return $key;
        }

        throw new InvalidConfigKeyException(
            "{$method}() expects an array of KEY => value pairs, got integer key {$key} ("
            . (is_scalar($value) ? var_export($value, true) : get_debug_type($value))
            . "). Did you write ['KEY', value] instead of ['KEY' => value]?",
        );
    }

    /**
     * Set many configuration values from environment variables.
     *
     * @param array<array-key, mixed> $keys
     */
    protected function envMany(array $keys, mixed $default): static
    {
        foreach ($keys as $name => $value) {
            $this->assertKey(is_int($name) ? $value : $name);
        }

        foreach ($keys as $name => $value) {
            is_int($name) ? $this->env($value, $default) : $this->env($name, $value);
        }

        return $this;
    }

    /**
     * Ensure a key is a valid constant name, so it can be used in code once defined.
     *
     * @throws InvalidConfigKeyException
     */
    protected function assertKey(mixed $key): string
    {
        if (is_string($key) && preg_match('/\A[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*\z/', $key)) {
            return $key;
        }

        $given = is_scalar($key) ? var_export($key, true) : get_debug_type($key);

        throw new InvalidConfigKeyException("Config keys must be valid constant names, got {$given}.");
    }

    /**
     * Ensure the config can be changed: apply() hasn't defined the constants
     * yet, and no lazy value is being resolved.
     *
     * @throws ConfigAlreadyAppliedException
     * @throws LazyValueException
     */
    protected function assertCanChange(): void
    {
        if ($this->applied) {
            throw new ConfigAlreadyAppliedException(
                'Config has already been applied, so it can\'t be changed or applied again.',
            );
        }

        $this->assertNotResolving();
    }

    /**
     * Ensure no lazy value is being resolved, since lazy values can read the
     * config but not change it.
     *
     * @throws LazyValueException
     */
    protected function assertNotResolving(): void
    {
        if ($this->resolving !== []) {
            throw new LazyValueException(
                "Lazy value '" . array_key_last($this->resolving) . "' can't change the config.",
            );
        }
    }

    /**
     * Name a conflicting constant, with both types when they differ.
     *
     * Values are left out, since they may be secrets.
     */
    protected function describeConflict(string $key, mixed $value): string
    {
        $defined = get_debug_type(constant($key));
        $configured = get_debug_type($value);

        return $defined === $configured ? $key : "{$key} (defined as {$defined}, set as {$configured})";
    }

    /**
     * Determine whether the constant has already been defined.
     */
    protected function isConstantDefined(string $key): bool
    {
        return defined($key);
    }
}
