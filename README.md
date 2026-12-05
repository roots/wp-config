# wp-config

[![Build Status](https://img.shields.io/github/actions/workflow/status/roots/wp-config/main.yml?branch=master&logo=github&label=CI&style=flat-square)](https://github.com/roots/wp-config/actions/workflows/main.yml)
[![Packagist Downloads](https://img.shields.io/packagist/dt/roots/wp-config?label=downloads&colorB=2b3072&colorA=525ddc&style=flat-square)](https://packagist.org/packages/roots/wp-config)
[![Follow Roots](https://img.shields.io/badge/follow%20@rootswp-1da1f2?logo=twitter&logoColor=ffffff&message=&style=flat-square)](https://twitter.com/rootswp)
[![Sponsor Roots](https://img.shields.io/badge/sponsor%20roots-525ddc?logo=github&style=flat-square&logoColor=ffffff&message=)](https://github.com/sponsors/roots)

Fluent configuration management for WordPress

```php
$config = Config::make($rootDir)->bootstrapEnv();

$config
    ->env('WP_ENV', 'production')
    ->env('WP_HOME')
    ->set('WP_DEBUG', true)
    ->when($config->get('WP_ENV') === 'development', function($config) {
        $config
            ->set('SAVEQUERIES', true)
            ->set('SCRIPT_DEBUG', true);
    })
    ->apply();
```

- Fluent API for clean, chainable configuration
- Built-in environment variable loading via `vlucas/phpdotenv`
- Conditional configuration with `when()`
- Lazy values, resolved when read or applied
- Instance-scoped hook system for extensible configuration

## Support us

Roots is an independent open source org, supported only by developers like you. Your sponsorship funds [WP Packages](https://wp-packages.org/) and the entire Roots ecosystem, and keeps them independent. Support us by purchasing [Radicle](https://roots.io/radicle/) or [sponsoring us on GitHub](https://github.com/sponsors/roots) — sponsors get access to our private Discord.

## Requirements

- PHP >= 8.3
- Composer

## Installation

```bash
composer require roots/wp-config:^2.0
```

## Usage

### Basic configuration

```php
use Roots\WPConfig\Config;

$config = Config::make($rootDir)->bootstrapEnv();

$config
    ->set('WP_DEBUG', true)
    ->set('WP_HOME', 'https://example.com')
    ->apply();
```

### Conditional configuration

```php
$config
    ->env('WP_ENV', 'production')
    ->when($config->get('WP_ENV') === 'development', function($config) {
        $config
            ->set('WP_DEBUG', true)
            ->set('SAVEQUERIES', true)
            ->set('SCRIPT_DEBUG', true);
    });
```

### Accessing values

```php
$home = $config->get('WP_HOME');

// With a default value (no exception if key is missing)
$env = $config->get('WP_ENV', 'production');

$config
    ->set('WP_SITEURL', $config->get('WP_HOME') . '/wp')
    ->apply();
```

### Environment variables

The Config class includes built-in support for loading environment variables:

```php
$config->bootstrapEnv(); // Loads .env and .env.local files

$config
    ->env('DB_NAME')
    ->env('DB_USER')
    ->env('DB_HOST', 'localhost')
    ->apply();
```

### Lazy values

A closure passed to `set()` is a lazy value. It's called with the Config instance when the value is read, including when `apply()` defines the constants, so it reflects values set later, even in `before_apply` hooks:

```php
$config
    ->env('WP_HOME')
    ->set('WP_CONTENT_URL', fn ($config) => $config->get('WP_HOME') . '/content');
```

Closures passed to `setDefault()` are lazy too, and so is a closure default for `env()`, for values that are usually derived but can be overridden from the environment:

```php
$config->env('WP_SITEURL', fn ($config) => $config->get('WP_HOME') . '/wp');
```

Before `apply()`, each read calls the closure again, since the values it depends on can still change. `apply()` calls each lazy value once, even when other lazy values read it, and `get()` returns that value afterward. A lazy value can read the config but not change it. To define a constant whose value is a closure, wrap it: `set('KEY', fn () => $closure)`.

### Hook system

The Config class includes an instance-scoped hook system for extensible configuration:

```php
// Register a hook
$config->addAction('security_setup', function($config) {
    $config->set('FORCE_SSL_ADMIN', true);
    $config->set('DISALLOW_FILE_EDIT', true);
});

// Execute the hook
$config
    ->set('WP_ENV', 'production')
    ->doAction('security_setup')
    ->apply();
```

#### `before_apply` and `after_apply` hooks

`apply()` runs `before_apply` hooks before checking and defining anything, and `after_apply` hooks once the constants are defined. Only `apply()` fires them; `doAction()` throws `ReservedHookException` for either. `after_apply` hooks can read the config but not change it, and an exception they throw propagates after the constants are defined:

```php
// Package authors can register automatic configuration
$config->addAction('before_apply', function($config) {
    // This runs automatically when apply() is called
    $config->set('AUTOMATIC_CONFIG', 'set by package');
});

// Runs once the constants are defined
$config->addAction('after_apply', function($config) {
    error_log('Applied ' . count($config->all()) . ' config values');
});

// Users just need to call apply() - no manual hook management required
$config
    ->env('WP_HOME')
    ->set('WP_SITEURL', $config->get('WP_HOME') . '/wp')
    ->apply(); // Runs before_apply hooks, defines constants, then runs after_apply hooks
```

### Packages

A package can't reach the Config instance a project creates. Instead, it registers a callback with `Config::extend()` from a Composer `autoload.files` script, and every new Config instance runs it.

Extensions run when the instance is created, before `bootstrapEnv()` loads `.env` files and before the project's config, so values from `.env` files aren't available yet. Do the work in a `before_apply` hook instead, and use `setDefault()` so the project's values win:

```php
use Roots\WPConfig\Config;

Config::extend(function (Config $config) {
    $config->addAction('before_apply', function (Config $config) {
        $config->setDefault('COOKIE_DOMAIN', $config->getEnv('COOKIE_DOMAIN', false));
    });
});
```

A package's hooks are added first, so at the same priority they run before the project's own `before_apply` hooks. To override a package default from a hook, use `set()` rather than `setDefault()`.

In tests, `Config::flushExtensions()` removes registered extensions.

## Upgrading from v1

### Step 1: Update `composer.json`
```json
{
  "require": {
    "roots/wp-config": "^2.0"
  }
}
```

### Step 2: Replace static calls

Before:

```php
Config::define('WP_DEBUG', true);
Config::define('WP_HOME', env('WP_HOME'));
Config::apply();
```

After:

```php
$config = Config::make($rootDir);
$config
    ->set('WP_DEBUG', true)
    ->env('WP_HOME')
    ->apply();
```

### Step 3: Consolidate environment files

Before:

```php
// config/environments/development.php
Config::define('WP_DEBUG', true);
Config::define('SAVEQUERIES', true);

// config/application.php
Config::define('WP_HOME', env('WP_HOME'));
Config::apply();
```

After:

```php
$config
    ->env('WP_ENV', 'production')
    ->env('WP_HOME')
    ->when($config->get('WP_ENV') === 'development', function($config) {
        $config
            ->set('WP_DEBUG', true)
            ->set('SAVEQUERIES', true);
    })
    ->apply();
```

### Step 4: Update environment loading

Before:

```php
$dotenv = Dotenv::createImmutable($rootDir);
$dotenv->load();
```

After:

```php
$config = Config::make($rootDir)->bootstrapEnv();
```

### Step 5: Update hook usage

Hooks are now instance methods instead of static methods:

Before:

```php
Config::add_action('before_apply', function($config) { ... });
```

After:

```php
$config->addAction('before_apply', function($config) { ... });
```

Packages register hooks with [`Config::extend()`](#packages).

### Removed APIs

- `Config::remove()` has been removed. Use `when()` blocks to conditionally set values instead.
- `set()` now overwrites previous values for the same key (useful in `when()` blocks for overriding defaults).
- `before_apply` and `after_apply` are fired only by `apply()`; firing them with `doAction()` throws.
- Closures passed to `set()`, or as `env()` defaults, are now lazy values instead of being defined as the constant's value.
- `apply()` can only succeed once per Config instance. Changing the config or calling `apply()` again afterward throws `ConfigAlreadyAppliedException`.

## API reference

### Config class

#### `__construct(string $rootDir)`
Creates a new Config instance with the specified root directory, and runs the registered extensions against it.

#### `make(string $rootDir): static`
Creates a new Config instance with a fluent-friendly named constructor.

#### `static extend(callable $extension): void`
Registers a callback that runs against every Config instance created afterward, in the order registered. See [Packages](#packages).

#### `static flushExtensions(): void`
Removes all registered extensions.

#### `bootstrapEnv(): static`
Loads environment variables from .env files.

#### `set(string|array $key, mixed $value = null): static`
Sets a configuration value. Accepts a key/value pair or an associative array. Overwrites existing config map entries. A closure value is a [lazy value](#lazy-values). Throws `InvalidConfigKeyException` if the key isn't a valid constant name.

#### `setDefault(string|array $key, mixed $value = null): static`
Sets a configuration value only if it isn't set yet or is `null`, like `??=`, so a later `set()` can override it. That includes a value `env()` left `null` because the variable isn't set or is `null`; to keep a default from applying, set `false` or `''`. A closure value is a [lazy value](#lazy-values). If a constant with that name was already defined, for example by a host's prepend file or a test bootstrap, its value is kept instead, so `apply()` doesn't throw:

```php
$config->setDefault('WP_ENVIRONMENT_TYPE', $config->getEnv('WP_ENVIRONMENT_TYPE', 'production'));
```

Packages should set defaults in a `before_apply` hook, which runs after the site's config, so the site's values win.

#### `env(string|array $key, mixed $default = null): static`
Sets a configuration value from an environment variable. Falls back to `$default` if the variable is not set; a closure default is a [lazy value](#lazy-values). Throws `InvalidConfigKeyException` if a name isn't a valid constant name.

Pass an array to read several variables. Use a string key to give one its own default: `env(['DB_NAME', 'DB_HOST' => 'localhost'])`.

#### `get(string $key, mixed $default = null): mixed`
Gets a configuration value. Returns `$default` if the key is not set and a default is provided. Throws `UndefinedConfigKeyException` if the key is not set and no default is provided. Resolves lazy values, and throws `LazyValueException` if they depend on themselves.

#### `has(string $key): bool`
Returns whether a configuration value is set, even if it's `null`.

#### `all(): array`
Returns all configuration values, keyed by name, with lazy values resolved.

#### `required(string|array $keys): static`
Makes `apply()` throw `MissingConfigException` if any of the keys isn't set, or is `null` or `''`, listing all of them, before anything is defined. The check runs after `before_apply` hooks, so the values can be set later. It checks config values, not constants defined elsewhere unless `setDefault()` picked them up. Don't require values that can legitimately be empty, such as a local `DB_PASSWORD`:

```php
$config
    ->env(['DB_NAME', 'DB_USER', 'DB_PASSWORD', 'WP_HOME'])
    ->required(['DB_NAME', 'DB_USER', 'WP_HOME']);
```

#### `when(mixed $condition, callable $callback, ?callable $default = null): static`
Runs `$callback` when the condition is truthy, or `$default` when it isn't. The condition can be any value, or a Closure that receives the Config instance. Callbacks receive the Config instance and the condition's value. Their return values are ignored, and `when()` always returns the Config instance:

```php
$config->when(
    $config->getEnv('REDIS_HOST'),
    fn ($config, $host) => $config->set('WP_REDIS_HOST', $host),
    fn ($config) => $config->set('WP_REDIS_DISABLED', true),
);
```

#### `apply(): void`
Applies all configuration values by defining constants. Runs `before_apply` hooks first, then resolves lazy values, and runs `after_apply` hooks after. Throws `ConstantAlreadyDefinedException` listing every constant that's already defined with a different value, and defines nothing. Constants already defined with the same value are fine. Values are compared strictly, so `1` and `true` conflict. Once `apply()` succeeds, the config can't be changed or applied again; doing so throws `ConfigAlreadyAppliedException`.

#### `addAction(string $tag, callable $callback, int $priority = 10): static`
Adds a hook callback that can be executed later with `doAction()`, or by `apply()` for `before_apply` and `after_apply`. Returns `$this` for chaining.

#### `doAction(string $tag, ...$args): static`
Executes all callbacks registered for the specified hook. Returns `$this` for chaining. Throws `ReservedHookException` for `before_apply` and `after_apply`, which only `apply()` fires.

### Exceptions

These all implement `Roots\WPConfig\Exceptions\WPConfigException`, so you can catch them together. `bootstrapEnv()` lets phpdotenv's exceptions through, such as for a malformed `.env` file. Those implement `Dotenv\Exception\ExceptionInterface`.

- `ConfigAlreadyAppliedException`: Thrown when changing the config or calling `apply()` after `apply()` succeeded, or calling `apply()` from a hook while it runs
- `ConstantAlreadyDefinedException`: Thrown by `apply()` when constants are already defined with different values
- `InvalidConfigKeyException`: Thrown when a key isn't a valid constant name, e.g. `set(['KEY', 'value'])` instead of `set(['KEY' => 'value'])`
- `LazyValueException`: Thrown when lazy values depend on themselves or try to change the config
- `MissingConfigException`: Thrown by `apply()` when a value marked with `required()` is missing or empty
- `ReservedHookException`: Thrown when `doAction()` is called with `before_apply` or `after_apply`
- `UndefinedConfigKeyException`: Thrown when accessing an undefined configuration key without a default

## Full example

A complete Bedrock-style `application.php` configuration file:

```php
<?php

use Roots\WPConfig\Config;

$rootDir = dirname(__DIR__);
$webrootDir = $rootDir . '/web';

$config = Config::make($rootDir)->bootstrapEnv()
       ->doAction('config_loaded');

$config
    /**
     * DB settings
     */
    ->env(['DB_NAME', 'DB_USER', 'DB_PASSWORD', 'DB_HOST' => 'localhost'])
    ->set([
        'DB_CHARSET' => 'utf8mb4',
        'DB_COLLATE' => '',
    ])
    ->doAction('database_configured')

    /**
     * URLs
     */
    ->env('WP_HOME')
    ->set('WP_SITEURL', $config->get('WP_HOME') . '/wp')
    ->doAction('urls_configured')

    /**
     * Environment
     */
    ->env('WP_ENV', 'production')
    ->set('WP_ENVIRONMENT_TYPE', $config->get('WP_ENV'))
    ->doAction('environment_loaded')

    /**
     * Content directory
     */
    ->set([
        'CONTENT_DIR' => '/app',
        'WP_CONTENT_DIR' => "{$webrootDir}/app",
        'WP_CONTENT_URL' => $config->get('WP_HOME') . '/app',
    ])

    /**
     * Authentication unique keys and salts
     */
    ->env([
        'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY',
        'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT',
    ])

    /**
     * Custom settings
     */
    ->set('AUTOMATIC_UPDATER_DISABLED', true)
    ->env('DISABLE_WP_CRON', false)
    ->set('DISALLOW_FILE_EDIT', true)
    ->env('DISALLOW_FILE_MODS', true)
    ->env('WP_POST_REVISIONS', true)

    /**
     * Performance settings
     */
    ->set('CONCATENATE_SCRIPTS', false)

    /**
     * Default debug settings
     */
    ->env('WP_DEBUG', false)
    ->set('WP_DEBUG_DISPLAY', false)
    ->set('WP_DEBUG_LOG', false)
    ->set('SCRIPT_DEBUG', false)

    /**
     * Development settings
     */
    ->when($config->get('WP_ENV') === 'development', function ($config) {
        $config->set([
            'SAVEQUERIES' => true,
            'WP_DEBUG' => true,
            'WP_DEBUG_DISPLAY' => true,
            'WP_DEBUG_LOG' => true,
            'WP_DISABLE_FATAL_ERROR_HANDLER' => true,
            'SCRIPT_DEBUG' => true,
            'DISALLOW_INDEXING' => true,
            'DISALLOW_FILE_MODS' => false,
        ]);
    })

    /**
     * Handle reverse proxy settings
     */
    ->when(
        isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https',
        function () { $_SERVER['HTTPS'] = 'on'; },
    )

    ->apply();

$table_prefix = $_ENV['DB_PREFIX'] ?? 'wp_';

if (! defined('ABSPATH')) {
    define('ABSPATH', "{$webrootDir}/wp/");
}

require_once ABSPATH . 'wp-settings.php';
```

## Community

Keep track of development and community news.

- Join us on Discord by [sponsoring us on GitHub](https://github.com/sponsors/roots)
- Join us on [Roots Discourse](https://discourse.roots.io/)
- Follow [@rootswp on Twitter](https://twitter.com/rootswp)
- Follow the [Roots Blog](https://roots.io/blog/)
- Subscribe to the [Roots Newsletter](https://roots.io/subscribe/)
