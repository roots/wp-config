<?php

declare(strict_types=1);

use Roots\WPConfig\Config;
use Roots\WPConfig\Env;
use Roots\WPConfig\Exceptions\ConfigAlreadyAppliedException;
use Roots\WPConfig\Exceptions\ConstantAlreadyDefinedException;
use Roots\WPConfig\Exceptions\InvalidConfigKeyException;
use Roots\WPConfig\Exceptions\LazyValueException;
use Roots\WPConfig\Exceptions\MissingConfigException;
use Roots\WPConfig\Exceptions\ReservedHookException;
use Roots\WPConfig\Exceptions\UndefinedConfigKeyException;
use Roots\WPConfig\Exceptions\WPConfigException;

/**
 * Load the given .env contents from a temp directory.
 */
function withDotEnv(string $env = "TEST_ENV_VAR=test_value\n"): void
{
    Env::load(TestEnv::dir(['.env' => $env]));
}

beforeEach(function () {
    $this->rootDir = TestEnv::dir();
    $this->config = new Config($this->rootDir);
});

afterEach(function () {
    TestEnv::cleanup();
    Config::flushExtensions();
});

describe('make', function () {
    it('creates a config instance', function () {
        expect(Config::make($this->rootDir))->toBeInstanceOf(Config::class);
    });

    it('uses late static binding', function () {
        $child = new class($this->rootDir) extends Config {};

        expect($child::make($this->rootDir))->toBeInstanceOf($child::class);
    });
});

describe('set', function () {
    it('supports fluent interface', function () {
        $result = $this->config->set('TEST_1', 'value1')->set('TEST_2', 'value2');

        expect($result)->toBeInstanceOf(Config::class);
        expect($this->config->get('TEST_1'))->toBe('value1');
        expect($this->config->get('TEST_2'))->toBe('value2');
    });

    it('accepts an array of key/value pairs', function () {
        $this->config->set([
            'TEST_1' => 'value1',
            'TEST_2' => 'value2',
        ]);

        expect($this->config->get('TEST_1'))->toBe('value1');
        expect($this->config->get('TEST_2'))->toBe('value2');
    });

    it('overwrites existing config map entries', function () {
        $this->config->set('OVERWRITE_TEST', 'first');
        $this->config->set('OVERWRITE_TEST', 'second');

        expect($this->config->get('OVERWRITE_TEST'))->toBe('second');
    });

    it('leaves conflicts with existing constants to apply()', function () {
        define('EXISTING_CONSTANT', 'original');

        expect($this->config->set('EXISTING_CONSTANT', 'new')->get('EXISTING_CONSTANT'))->toBe('new');
    });
});

describe('key validation', function () {
    it('rejects a list where a map was intended', function () {
        $this->config->set(['SAVEQUERIES' => true, 'WP_DEBUG', true]);
    })->throws(
        InvalidConfigKeyException::class,
        "got integer key 0 ('WP_DEBUG'). Did you write ['KEY', value] instead of ['KEY' => value]?",
    );

    it('rejects names that are not valid constant names', function (string $key) {
        expect(fn () => $this->config->set($key, true))->toThrow(InvalidConfigKeyException::class);
        expect(fn () => $this->config->env($key))->toThrow(InvalidConfigKeyException::class);
    })->with(['', '1ABC', 'WITH SPACE', 'WITH-DASH', 'Foo\\BAR']);

    it('rejects env list entries that are not names', function (mixed $entry) {
        $this->config->env([$entry]);
    })->with([[['NESTED']], [123], [null]])->throws(InvalidConfigKeyException::class);

    it('accepts valid constant names', function (string $key) {
        expect($this->config->set($key, true)->has($key))->toBeTrue();
    })->with(['WP_DEBUG', '_PRIVATE', 'lower_case', 'A1']);
});

describe('batch key validation', function () {
    it('changes nothing when a later key is invalid', function (Closure $change) {
        expect(fn () => $change($this->config))->toThrow(InvalidConfigKeyException::class);
        expect($this->config->has('BATCH_VALID'))->toBeFalse();

        $this->config->apply();

        expect(defined('BATCH_VALID'))->toBeFalse();
    })->with([
        'set' => [fn (Config $config) => $config->set(['BATCH_VALID' => 1, 'IN-VALID' => 2])],
        'set list mistake' => [fn (Config $config) => $config->set(['BATCH_VALID' => 1, 'value'])],
        'setDefault' => [fn (Config $config) => $config->setDefault(['BATCH_VALID' => 1, 'IN-VALID' => 2])],
        'env' => [fn (Config $config) => $config->env(['BATCH_VALID', 'IN-VALID'])],
        'env with defaults' => [fn (Config $config) => $config->env(['BATCH_VALID' => 1, 'IN-VALID' => 2])],
        'required' => [fn (Config $config) => $config->required(['BATCH_VALID', 'IN-VALID'])],
    ]);
});

describe('exceptions', function () {
    it('all implement WPConfigException', function () {
        $classes = array_map(
            fn (string $file) => 'Roots\\WPConfig\\Exceptions\\' . basename($file, '.php'),
            glob(__DIR__ . '/../src/Exceptions/*Exception.php'),
        );
        $classes = array_filter($classes, fn (string $class) => ! interface_exists($class));

        expect($classes)->not->toBeEmpty();

        foreach ($classes as $class) {
            expect(class_implements($class))->toContain(WPConfigException::class);
        }
    });

    it('can be caught by the interface', function () {
        try {
            $this->config->get('UNDEFINED_KEY');
        } catch (WPConfigException $e) {
            expect($e)->toBeInstanceOf(UndefinedConfigKeyException::class);

            return;
        }

        $this->fail('Expected a WPConfigException.');
    });
});

describe('get', function () {
    it('throws for undefined key without default', function () {
        $this->config->get('UNDEFINED_KEY');
    })->throws(UndefinedConfigKeyException::class);

    it('returns default for undefined key when default is provided', function () {
        expect($this->config->get('MISSING', 'fallback'))->toBe('fallback');
    });

    it('returns null default for undefined key', function () {
        expect($this->config->get('MISSING', null))->toBeNull();
    });

    it('returns actual value even when default is provided', function () {
        $this->config->set('EXISTS', 'real');
        expect($this->config->get('EXISTS', 'fallback'))->toBe('real');
    });
});

describe('has', function () {
    it('checks whether a value is set, including null', function () {
        $this->config->set('HAS_NULL', null);

        expect($this->config->has('HAS_NULL'))->toBeTrue();
        expect($this->config->has('HAS_NOT'))->toBeFalse();
    });
});

describe('all', function () {
    it('returns all values', function () {
        expect($this->config->all())->toBe([]);

        $this->config->set('ALL_A', 'a')->set('ALL_B', null);

        expect($this->config->all())->toBe(['ALL_A' => 'a', 'ALL_B' => null]);
    });
});

describe('setDefault', function () {
    it('sets a value that is not set yet', function () {
        $this->config->setDefault(['DEFAULT_A' => 'a', 'DEFAULT_B' => null]);

        expect($this->config->all())->toBe(['DEFAULT_A' => 'a', 'DEFAULT_B' => null]);
    });

    it('does not overwrite a value that is already set', function () {
        $this->config->set(['DEFAULT_SET' => 'user', 'DEFAULT_FALSE' => false, 'DEFAULT_EMPTY' => '']);
        $this->config->setDefault([
            'DEFAULT_SET' => 'default',
            'DEFAULT_FALSE' => 'default',
            'DEFAULT_EMPTY' => 'default',
        ]);

        expect($this->config->all())->toBe(['DEFAULT_SET' => 'user', 'DEFAULT_FALSE' => false, 'DEFAULT_EMPTY' => '']);
    });

    it('fills a null value', function () {
        $this->config->set('DEFAULT_NULL', null)->setDefault('DEFAULT_NULL', 'default');

        expect($this->config->get('DEFAULT_NULL'))->toBe('default');
    });

    it('fills a value env() left null because the variable is not set', function () {
        TestEnv::forget('DEFAULT_ENV_UNSET');

        $this->config
            ->env('DEFAULT_ENV_UNSET')
            ->required('DEFAULT_ENV_UNSET')
            ->addAction('before_apply', fn (Config $config) => $config->setDefault('DEFAULT_ENV_UNSET', 'package'))
            ->apply();

        expect(DEFAULT_ENV_UNSET)->toBe('package');
    });

    it('does not resolve a lazy value to decide whether to fill it', function () {
        $this->config->set('DEFAULT_LAZY', fn () => null)->setDefault('DEFAULT_LAZY', 'default');

        expect($this->config->get('DEFAULT_LAZY'))->toBeNull();
    });

    it('fills a null value with a constant defined earlier', function () {
        define('DEFAULT_NULL_PREDEFINED', 'host');

        $this->config->set('DEFAULT_NULL_PREDEFINED', null)->setDefault('DEFAULT_NULL_PREDEFINED', 'default')->apply();

        expect(DEFAULT_NULL_PREDEFINED)->toBe('host');
    });

    it('can be overridden by set() later', function () {
        $this->config->setDefault('DEFAULT_LATER', 'default')->set('DEFAULT_LATER', 'user');

        expect($this->config->get('DEFAULT_LATER'))->toBe('user');
    });

    it('keeps the value of a constant defined earlier', function () {
        define('DEFAULT_PREDEFINED', 'local');

        $this->config->setDefault('DEFAULT_PREDEFINED', 'production')->required('DEFAULT_PREDEFINED')->apply();

        expect($this->config->get('DEFAULT_PREDEFINED'))->toBe('local');
        expect(DEFAULT_PREDEFINED)->toBe('local');
    });

    it('keeps a predefined closure constant instead of calling it', function () {
        $closure = fn () => 'called';
        define('DEFAULT_PREDEFINED_CLOSURE', $closure);

        $this->config->setDefault('DEFAULT_PREDEFINED_CLOSURE', 'fallback');

        expect($this->config->all())->toBe(['DEFAULT_PREDEFINED_CLOSURE' => $closure]);

        $this->config->apply();

        expect($this->config->get('DEFAULT_PREDEFINED_CLOSURE'))->toBe($closure);
        expect(DEFAULT_PREDEFINED_CLOSURE)->toBe($closure);
    });

    it('treats a closure default as a lazy value', function () {
        $this->config->set('DEFAULT_LAZY_HOME', 'https://example.test')->setDefault(
            'DEFAULT_LAZY_URL',
            fn (Config $config) => $config->get('DEFAULT_LAZY_HOME') . '/wp',
        );

        expect($this->config->get('DEFAULT_LAZY_URL'))->toBe('https://example.test/wp');
    });

    it('rejects invalid keys', function (mixed $key) {
        $this->config->setDefault($key);
    })->with([['IN-VALID'], [['VALID' => 1, 'value']]])->throws(InvalidConfigKeyException::class);

    it('names setDefault in the list-mistake error', function () {
        $this->config->setDefault(['WP_DEBUG', true]);
    })->throws(
        InvalidConfigKeyException::class,
        "setDefault() expects an array of KEY => value pairs, got integer key 0 ('WP_DEBUG')",
    );
});

describe('getEnv', function () {
    it('reads variables that are only in the real process environment', function () {
        TestEnv::real('GETENV_REAL', 'from process');

        expect($_ENV)->not->toHaveKey('GETENV_REAL');
        expect($this->config->getEnv('GETENV_REAL'))->toBe('from process');
    });

    it('reads variables that are only in $_ENV', function () {
        TestEnv::envConst('GETENV_ENV_CONST', 'from env');

        expect(getenv('GETENV_ENV_CONST'))->toBeFalse();
        expect($this->config->getEnv('GETENV_ENV_CONST'))->toBe('from env');
    });

    it('reads variables that are only in $_SERVER', function () {
        TestEnv::server('GETENV_SERVER', 'true');

        expect($this->config->getEnv('GETENV_SERVER'))->toBeTrue();
    });

    it('reads $_SERVER, then $_ENV, then getenv()', function () {
        TestEnv::real('GETENV_ORDER', 'getenv');
        $_ENV['GETENV_ORDER'] = 'env';
        $_SERVER['GETENV_ORDER'] = 'server';

        expect($this->config->getEnv('GETENV_ORDER'))->toBe('server');

        unset($_SERVER['GETENV_ORDER']);
        expect($this->config->getEnv('GETENV_ORDER'))->toBe('env');

        unset($_ENV['GETENV_ORDER']);
        expect($this->config->getEnv('GETENV_ORDER'))->toBe('getenv');
    });

    it('reads variables loaded from .env', function () {
        withDotEnv("GETENV_DOTENV=from_file\n");

        expect($this->config->getEnv('GETENV_DOTENV'))->toBe('from_file');
    });

    it('uses the default only when the variable is not set', function () {
        TestEnv::forget('GETENV_UNSET');
        TestEnv::real('GETENV_EMPTY', '');

        expect($this->config->getEnv('GETENV_UNSET', 'default'))->toBe('default');
        expect($this->config->getEnv('GETENV_EMPTY', 'default'))->toBe('');
    });

    it('calls a closure default', function () {
        TestEnv::forget('GETENV_UNSET');

        expect($this->config->getEnv('GETENV_UNSET', fn () => 'computed'))->toBe('computed');
    });

    it('does not set a config value', function () {
        TestEnv::real('GETENV_NO_SET', 'value');
        $this->config->getEnv('GETENV_NO_SET');

        expect(fn () => $this->config->get('GETENV_NO_SET'))->toThrow(UndefinedConfigKeyException::class);
    });
});

describe('env', function () {
    it('loads env variables with defaults', function () {
        TestEnv::forget('BOGUS_ENV_VAR');
        TestEnv::forget('BOGUS_ENV_VAR_WITH_DEFAULT');

        withDotEnv();
        $this->config->env('TEST_ENV_VAR');
        $this->config->env('BOGUS_ENV_VAR');
        $this->config->env('BOGUS_ENV_VAR_WITH_DEFAULT', 'default_value');

        expect($this->config->get('TEST_ENV_VAR'))->toBe('test_value');
        expect($this->config->get('BOGUS_ENV_VAR'))->toBeNull();
        expect($this->config->get('BOGUS_ENV_VAR_WITH_DEFAULT'))->toBe('default_value');
    });

    it('accepts an array of env variable names', function () {
        TestEnv::forget('BOGUS_ENV_VAR');

        withDotEnv(<<<ENV
            TEST_ENV_VAR_1=value1
            TEST_ENV_VAR_2=value2
            ENV);
        $this->config->env(['TEST_ENV_VAR_1', 'TEST_ENV_VAR_2', 'BOGUS_ENV_VAR']);

        expect($this->config->get('TEST_ENV_VAR_1'))->toBe('value1');
        expect($this->config->get('TEST_ENV_VAR_2'))->toBe('value2');
        expect($this->config->get('BOGUS_ENV_VAR'))->toBeNull();
    });

    it('accepts per-key defaults in an array', function () {
        TestEnv::real('ENV_LIST_A', 'a');
        TestEnv::forget('ENV_LIST_B');
        TestEnv::forget('ENV_LIST_C');

        $this->config->env(['ENV_LIST_A' => 'default_a', 'ENV_LIST_B', 'ENV_LIST_C' => 'c'], 'shared');

        expect($this->config->all())->toBe(['ENV_LIST_A' => 'a', 'ENV_LIST_B' => 'shared', 'ENV_LIST_C' => 'c']);
    });

    it('does not treat false from getenv as a value', function () {
        TestEnv::forget('DEFINITELY_NOT_SET_ENV_VAR');

        $this->config->env('DEFINITELY_NOT_SET_ENV_VAR', 'the_default');

        expect($this->config->get('DEFINITELY_NOT_SET_ENV_VAR'))->toBe('the_default');
    });

    it('converts values like Laravel', function (string $raw, mixed $expected) {
        TestEnv::real('COERCE_TEST', $raw);

        expect(Env::get('COERCE_TEST'))->toBe($expected);
    })->with([
        ['true',                   true],
        ['(true)',                 true],
        ['TRUE',                   true],
        ['false',                  false],
        ['(false)',                false],
        ['null',                   null],
        ['(null)',                 null],
        ['empty',                  ''],
        ['(empty)',                ''],
        ['',                       ''],
        ['"quoted"',               'quoted'],
        ["'quoted'",               'quoted'],
        ['"mismatched\'',          '"mismatched\''],
        // Laravel's regex has no `s` modifier, so quotes around a multi-line value are kept.
        ["\"line one\nline two\"", "\"line one\nline two\""],
        ['hello',                  'hello'],
    ]);

    it('keeps values that look numeric as strings', function (string $raw) {
        TestEnv::real('NUMERIC_TEST', $raw);

        expect(Env::get('NUMERIC_TEST'))->toBe($raw);
    })->with(['0123', '42', '-1', '3.14', '1e3', '123e4', ' 42', '99999999999999999999']);

    it('keeps a password with a leading zero intact', function () {
        withDotEnv("DB_PASSWORD_TEST='0123'\n");

        expect($this->config->env('DB_PASSWORD_TEST')->get('DB_PASSWORD_TEST'))->toBe('0123');
    });

    it('uses the default only when the variable is not set', function () {
        TestEnv::forget('ENV_UNSET');

        withDotEnv("ENV_EMPTY=\n");

        expect($this->config->env('ENV_EMPTY', 'default')->get('ENV_EMPTY'))->toBe('');
        expect($this->config->env('ENV_UNSET', 'default')->get('ENV_UNSET'))->toBe('default');
    });

    it('does not call a closure default until the value is read', function () {
        TestEnv::forget('ENV_CLOSURE_DEFAULT');
        $calls = 0;

        $this->config->env('ENV_CLOSURE_DEFAULT', function () use (&$calls) {
            $calls++;

            return 'computed';
        });

        expect($calls)->toBe(0);
        expect($this->config->get('ENV_CLOSURE_DEFAULT'))->toBe('computed');
    });

    it('does not coerce non-env defaults', function () {
        TestEnv::forget('NOT_SET_BOOL');

        $this->config->env('NOT_SET_BOOL', false);

        expect($this->config->get('NOT_SET_BOOL'))->toBeFalse();
    });
});

describe('when', function () {
    it('executes callback when condition is true', function () {
        $this->config->when(true, function ($config) {
            $config->set('CONDITION_TRUE', true);
        });

        expect($this->config->get('CONDITION_TRUE'))->toBeTrue();
    });

    it('skips callback when condition is false', function () {
        $this->config->when(false, function ($config) {
            $config->set('CONDITION_FALSE', true);
        });

        $this->config->get('CONDITION_FALSE');
    })->throws(UndefinedConfigKeyException::class);

    it('accepts a closure condition', function () {
        $this->config->when(function ($config) {
            return true;
        }, function ($config) {
            $config->set('CONDITION_CALLBACK', true);
        });

        expect($this->config->get('CONDITION_CALLBACK'))->toBeTrue();
    });

    it('passes the condition value to the callback', function () {
        $this->config->when('yes', fn ($config, $value) => $config->set('WHEN_VALUE', $value));

        expect($this->config->get('WHEN_VALUE'))->toBe('yes');
    });

    it('treats any falsy value as false', function (mixed $condition) {
        $this->config->when($condition, fn ($config) => $config->set('WHEN_FALSY', true));

        expect($this->config->has('WHEN_FALSY'))->toBeFalse();
    })->with([[null], [''], [0], ['0'], [[]]]);

    it('runs the default callback when the condition is falsy', function () {
        $this->config->when(
            fn () => null,
            fn ($config) => $config->set('WHEN_BRANCH', 'then'),
            fn ($config, $value) => $config->set('WHEN_BRANCH', ['else', $value]),
        );

        expect($this->config->get('WHEN_BRANCH'))->toBe(['else', null]);
    });

    it('does not run the default callback when the condition is truthy', function () {
        $this->config->when(
            true,
            fn ($config) => $config->set('WHEN_BRANCH', 'then'),
            fn ($config) => $config->set('WHEN_BRANCH', 'else'),
        );

        expect($this->config->get('WHEN_BRANCH'))->toBe('then');
    });

    it('only calls a Closure condition', function (mixed $condition) {
        $this->config->when($condition, fn ($config, $value) => $config->set('WHEN_CALLABLE', $value));

        expect($this->config->get('WHEN_CALLABLE'))->toBe($condition);
    })->with([['strtoupper'], [[TestEnv::class, 'cleanup']]]);

    it('returns the same instance whatever the callbacks return', function (mixed $condition) {
        $result = $this->config->when($condition, fn () => 'then', fn () => 'else');

        expect($result)->toBe($this->config);
    })->with([[true], [false]]);

    it('passes config instance to closure condition', function () {
        $this->config->set('CHECK_KEY', 'yes');

        $this->config->when(
            fn ($config) => $config->get('CHECK_KEY') === 'yes',
            fn ($config) => $config->set('DERIVED', true),
        );

        expect($this->config->get('DERIVED'))->toBeTrue();
    });
});

describe('bootstrapEnv', function () {
    it('loads env variables from .env file', function () {
        Config::make(TestEnv::dir(['.env' => "TEST_ENV_VAR=test_value\n"]))->bootstrapEnv();

        expect(getenv('TEST_ENV_VAR'))->toBe('test_value');
        expect($_ENV['TEST_ENV_VAR'])->toBe('test_value');
    });

    it('does not require a .env file', function () {
        expect(Config::make(TestEnv::dir())->bootstrapEnv())->toBeInstanceOf(Config::class);
    });

    it('does not send missing files to error handlers', function () {
        $errors = [];
        set_error_handler(function (int $level, string $message) use (&$errors) {
            $errors[] = $message;

            return true;
        });

        try {
            Config::make(TestEnv::dir(['.env' => "NO_LOCAL=1\n"]))->bootstrapEnv();
        } finally {
            restore_error_handler();
        }

        expect($errors)->toBe([]);
    });

    it('skips a directory with an env file name', function () {
        $dir = TestEnv::dir(['.env' => "BOOT_DIR=env\n"]);
        mkdir("{$dir}/.env.local");

        $errors = [];
        set_error_handler(function (int $level, string $message) use (&$errors) {
            $errors[] = $message;

            return true;
        });

        try {
            Config::make($dir)->bootstrapEnv();
        } finally {
            restore_error_handler();
            rmdir("{$dir}/.env.local");
        }

        expect($errors)->toBe([]);
        expect(getenv('BOOT_DIR'))->toBe('env');
    });

    it('lets .env.local override .env', function () {
        Config::make(TestEnv::dir([
            '.env' => "BOOT_LOCAL=env\n",
            '.env.local' => "BOOT_LOCAL=local\n",
        ]))->bootstrapEnv();

        expect(getenv('BOOT_LOCAL'))->toBe('local');
    });

    it('loads .env.local without .env', function () {
        Config::make(TestEnv::dir(['.env.local' => "BOOT_ONLY_LOCAL=local\n"]))->bootstrapEnv();

        expect(getenv('BOOT_ONLY_LOCAL'))->toBe('local');
    });

    it('does not override the real environment', function () {
        $dir = TestEnv::dir(['.env' => "BOOT_REAL=file\n"]);
        TestEnv::real('BOOT_REAL', 'real');

        Config::make($dir)->bootstrapEnv();

        expect(getenv('BOOT_REAL'))->toBe('real');
    });

    it('does not override a variable set only in $_SERVER', function () {
        $dir = TestEnv::dir(['.env' => "BOOT_SERVER=file\n"]);
        TestEnv::server('BOOT_SERVER', 'server');

        Config::make($dir)->bootstrapEnv();

        expect(getenv('BOOT_SERVER'))->toBeFalse();
        expect($_ENV)->not->toHaveKey('BOOT_SERVER');
        expect(Env::get('BOOT_SERVER'))->toBe('server');
    });

    it('does not override a variable set only in $_ENV', function () {
        $dir = TestEnv::dir(['.env' => "BOOT_ENV_CONST=file\n"]);
        TestEnv::envConst('BOOT_ENV_CONST', 'env');

        Config::make($dir)->bootstrapEnv();

        expect($_ENV['BOOT_ENV_CONST'])->toBe('env');
        expect(getenv('BOOT_ENV_CONST'))->toBeFalse();
    });

    it('never writes to $_SERVER', function () {
        Config::make(TestEnv::dir(['.env' => "BOOT_NOT_SERVER=file\n"]))->bootstrapEnv();

        expect($_SERVER)->not->toHaveKey('BOOT_NOT_SERVER');
        expect(getenv('BOOT_NOT_SERVER'))->toBe('file');
    });

    it('interpolates a variable set only in $_SERVER', function () {
        $dir = TestEnv::dir(['.env' => "BOOT_SERVER_HOME=file\nBOOT_SERVER_URL=\"\${BOOT_SERVER_HOME}/wp\"\n"]);
        TestEnv::server('BOOT_SERVER_HOME', 'server');

        Config::make($dir)->bootstrapEnv();

        expect(getenv('BOOT_SERVER_URL'))->toBe('server/wp');
    });

    it('accepts a custom list of files', function () {
        $dir = TestEnv::dir(['.env' => "BOOT_CUSTOM=env\n", '.env.testing' => "BOOT_CUSTOM=testing\n"]);

        Config::make($dir)->bootstrapEnv(['.env', '.env.testing']);

        expect(getenv('BOOT_CUSTOM'))->toBe('testing');
    });

    it('lets Env::load() read .env.local by default', function () {
        Env::load(TestEnv::dir(['.env' => "LOAD_LOCAL=env\n", '.env.local' => "LOAD_LOCAL=local\n"]));

        expect(getenv('LOAD_LOCAL'))->toBe('local');
    });
});

describe('required', function () {
    it('throws listing every missing, null or empty value', function () {
        $this->config
            ->set(['REQ_SET' => 'yes', 'REQ_FALSE' => false, 'REQ_ZERO' => 0, 'REQ_EMPTY' => '', 'REQ_NULL' => null])
            ->required(['REQ_SET', 'REQ_FALSE', 'REQ_ZERO', 'REQ_EMPTY'])
            ->required('REQ_NULL')
            ->required('REQ_MISSING')
            ->apply();
    })->throws(MissingConfigException::class, 'Missing required configuration: REQ_EMPTY, REQ_NULL, REQ_MISSING.');

    it('reports a missing value before running lazy values that read it', function () {
        $calls = 0;

        $this->config->set('REQ_LAZY_URL', function (Config $config) use (&$calls) {
            $calls++;

            return rtrim($config->get('REQ_LAZY_HOME'), '/') . '/wp';
        })->required('REQ_LAZY_HOME');

        expect(fn () => $this->config->apply())
            ->toThrow(MissingConfigException::class, 'Missing required configuration: REQ_LAZY_HOME.');
        expect($calls)->toBe(0);
    });

    it('checks a required lazy value once it resolves', function () {
        $this->config
            ->set('REQ_LAZY_EMPTY', fn () => '')
            ->required('REQ_LAZY_EMPTY')
            ->apply();
    })->throws(MissingConfigException::class, 'Missing required configuration: REQ_LAZY_EMPTY.');

    it('ignores a constant defined elsewhere unless setDefault() picks it up', function () {
        define('REQ_PREDEFINED_ONLY', 'value');

        expect(fn () => $this->config->required('REQ_PREDEFINED_ONLY')->apply())
            ->toThrow(MissingConfigException::class, 'Missing required configuration: REQ_PREDEFINED_ONLY.');

        $this->config->setDefault('REQ_PREDEFINED_ONLY')->apply();

        expect($this->config->get('REQ_PREDEFINED_ONLY'))->toBe('value');
    });

    it('does not define anything when a value is missing', function () {
        expect(fn () => $this->config->set('REQ_ATOMIC', true)->required('REQ_ABSENT')->apply())
            ->toThrow(MissingConfigException::class);

        expect(defined('REQ_ATOMIC'))->toBeFalse();
    });

    it('accepts values set later or by before_apply hooks', function () {
        $this->config
            ->required(['REQ_LATER', 'REQ_FROM_HOOK'])
            ->set('REQ_LATER', 'set')
            ->addAction('before_apply', fn ($config) => $config->set('REQ_FROM_HOOK', 'set'))
            ->apply();

        expect(REQ_LATER)->toBe('set');
        expect(REQ_FROM_HOOK)->toBe('set');
    });

    it('rejects invalid keys', function () {
        $this->config->required(['VALID', 'IN-VALID']);
    })->throws(InvalidConfigKeyException::class);
});

describe('apply', function () {
    it('defines constants from config values', function () {
        $this->config->set('CONFIG_TEST_1', 'applied1')->set('CONFIG_TEST_2', 'applied2')->apply();

        expect(defined('CONFIG_TEST_1'))->toBeTrue();
        expect(defined('CONFIG_TEST_2'))->toBeTrue();
        expect(CONFIG_TEST_1)->toBe('applied1');
        expect(CONFIG_TEST_2)->toBe('applied2');
    });

    it('defines constants from array config', function () {
        $this->config->set([
            'CONFIG_ARR_1' => 'applied1',
            'CONFIG_ARR_2' => 'applied2',
        ])->apply();

        expect(defined('CONFIG_ARR_1'))->toBeTrue();
        expect(defined('CONFIG_ARR_2'))->toBeTrue();
        expect(CONFIG_ARR_1)->toBe('applied1');
        expect(CONFIG_ARR_2)->toBe('applied2');
    });

    it('lists every constant already defined with a different value and defines nothing', function () {
        define('CONFLICT_A', 'original');
        define('CONFLICT_B', 'original');
        define('CONFLICT_SAME', 'same');

        expect(
            fn () => $this->config->set([
                'CONFLICT_OK' => 'new',
                'CONFLICT_A' => 'new',
                'CONFLICT_SAME' => 'same',
                'CONFLICT_B' => 'new',
            ])->apply(),
        )
            ->toThrow(
                ConstantAlreadyDefinedException::class,
                'Constants already defined with different values: CONFLICT_A, CONFLICT_B. To keep an existing value, use `setDefault()` instead of `set()`, or `setDefault(\'KEY\', $config->getEnv(\'KEY\'))` instead of `env(\'KEY\')`.',
            );

        expect(defined('CONFLICT_OK'))->toBeFalse();
    });

    it('names both types when only the types differ', function () {
        define('CONFLICT_TYPE', 1);

        $this->config->set('CONFLICT_TYPE', true)->apply();
    })->throws(ConstantAlreadyDefinedException::class, 'CONFLICT_TYPE (defined as int, set as bool).');

    it('conflicts when set() overrides a default for a constant defined earlier', function () {
        define('CONFLICT_DEFAULT', 'host');

        $this->config->setDefault('CONFLICT_DEFAULT', 'default')->set('CONFLICT_DEFAULT', 'user')->apply();
    })->throws(ConstantAlreadyDefinedException::class, 'CONFLICT_DEFAULT.');

    it('allows a constant already defined with the same value', function () {
        define('SAME_VALUE', 'same');

        $this->config->set('SAME_VALUE', 'same')->env('SAME_VALUE', 'same')->apply();

        expect(SAME_VALUE)->toBe('same');
    });

    it('detects conflicts at apply time for constants defined after set', function () {
        $this->config->set('LATE_CONFLICT', 'from_config');

        // Simulate a constant defined between set() and apply()
        define('LATE_CONFLICT', 'from_elsewhere');

        $this->config->apply();
    })->throws(ConstantAlreadyDefinedException::class);
});

describe('after apply', function () {
    it('can not be changed or applied again', function (Closure $change) {
        $this->config->set('APPLIED_ONCE', 'value')->apply();

        $change($this->config);
    })->with([
        'set' => [fn (Config $config) => $config->set('APPLIED_LATE', 'value')],
        'set array' => [fn (Config $config) => $config->set(['APPLIED_LATE' => 'value'])],
        'env' => [fn (Config $config) => $config->env('APPLIED_LATE')],
        'setDefault' => [fn (Config $config) => $config->setDefault('APPLIED_LATE', 'value')],
        'required' => [fn (Config $config) => $config->required('APPLIED_LATE')],
        'apply' => [fn (Config $config) => $config->apply()],
        'empty set array' => [fn (Config $config) => $config->set([])],
        'set list' => [fn (Config $config) => $config->set(['APPLIED_LATE'])],
        'empty setDefault array' => [fn (Config $config) => $config->setDefault([])],
        'empty env array' => [fn (Config $config) => $config->env([])],
        'bootstrapEnv' => [fn (Config $config) => $config->bootstrapEnv()],
        'addAction before_apply' => [fn (Config $config) => $config->addAction('before_apply', fn () => null)],
        'addAction after_apply' => [fn (Config $config) => $config->addAction('after_apply', fn () => null)],
    ])->throws(ConfigAlreadyAppliedException::class);

    it('can still add and fire custom hooks', function () {
        $ran = false;

        $this->config->apply();
        $this->config
            ->addAction('after_apply_custom', function () use (&$ran) {
                $ran = true;
            })
            ->doAction('after_apply_custom');

        expect($ran)->toBeTrue();
    });

    it('can still be read', function () {
        $this->config->set('APPLIED_READ', 'value')->apply();

        expect($this->config->get('APPLIED_READ'))->toBe('value');
        expect($this->config->has('APPLIED_READ'))->toBeTrue();
        expect($this->config->all())->toBe(['APPLIED_READ' => 'value']);
    });

    it('can still be changed by before_apply hooks', function () {
        $this->config->addAction('before_apply', fn ($config) => $config->set('APPLIED_HOOK', 'value'))->apply();

        expect(APPLIED_HOOK)->toBe('value');
    });
});

describe('hooks', function () {
    it('executes before_apply hooks automatically', function () {
        $hookExecuted = false;

        $this->config->addAction('before_apply', function ($config) use (&$hookExecuted) {
            $hookExecuted = true;
        });

        $this->config->set('HOOK_TEST', 'value')->apply();

        expect($hookExecuted)->toBeTrue();
        expect(defined('HOOK_TEST'))->toBeTrue();
    });

    it('executes hooks in priority order', function () {
        $executionOrder = [];

        $this->config->addAction(
            'before_apply',
            function ($config) use (&$executionOrder) {
                $executionOrder[] = 'second';
            },
            20,
        );

        $this->config->addAction(
            'before_apply',
            function ($config) use (&$executionOrder) {
                $executionOrder[] = 'first';
            },
            10,
        );

        $this->config->set('PRIORITY_TEST', 'value')->apply();

        expect($executionOrder)->toBe(['first', 'second']);
        expect(defined('PRIORITY_TEST'))->toBeTrue();
    });

    it('passes config instance to hook callbacks', function () {
        $receivedConfig = null;

        $this->config->addAction('before_apply', function ($config) use (&$receivedConfig) {
            $receivedConfig = $config;
        });

        $this->config->set('INSTANCE_TEST', 'value')->apply();

        expect($receivedConfig)->toBe($this->config);
    });

    it('passes doAction() arguments to callbacks after the config', function () {
        $received = null;

        $this->config->addAction('custom_args', function (...$args) use (&$received) {
            $received = $args;
        })->doAction('custom_args', 'a', 2);

        expect($received)->toBe([$this->config, 'a', 2]);
    });

    it('allows hooks to modify config', function () {
        $this->config->addAction('before_apply', function ($config) {
            $config->set('HOOK_ADDED', 'added_by_hook');
        });

        $this->config->set('ORIGINAL_CONFIG', 'original')->apply();

        expect(defined('ORIGINAL_CONFIG'))->toBeTrue();
        expect(defined('HOOK_ADDED'))->toBeTrue();
        expect(ORIGINAL_CONFIG)->toBe('original');
        expect(HOOK_ADDED)->toBe('added_by_hook');
    });

    it('does not bleed hooks between instances', function () {
        $hookRan = false;

        $this->config->addAction('custom_hook', function () use (&$hookRan) {
            $hookRan = true;
        });

        $other = new Config($this->rootDir);
        $other->doAction('custom_hook');

        expect($hookRan)->toBeFalse();
    });

    it('runs before_apply hooks again when apply() is retried after a hook throws', function () {
        $fail = true;

        $this->config->addAction('before_apply', function ($config) use (&$fail) {
            if ($fail) {
                throw new RuntimeException('hook failed');
            }

            $config->set('RETRY_HOOK', 'value');
        });

        expect(fn () => $this->config->apply())->toThrow(RuntimeException::class, 'hook failed');

        $fail = false;
        $this->config->apply();

        expect(RETRY_HOOK)->toBe('value');
    });

    it('fires before_apply again when apply() is retried after a failure', function () {
        $count = 0;

        $this->config
            ->addAction('before_apply', function () use (&$count) {
                $count++;
            })
            ->required('REAPPLY_TEST');

        expect(fn () => $this->config->apply())->toThrow(MissingConfigException::class);
        expect($count)->toBe(1);

        $this->config->set('REAPPLY_TEST', 'value')->apply();
        expect($count)->toBe(2);
        expect(REAPPLY_TEST)->toBe('value');
    });

    it('supports addAction chaining', function () {
        $order = [];

        $this->config
            ->addAction('before_apply', function () use (&$order) {
                $order[] = 'a';
            })
            ->addAction('before_apply', function () use (&$order) {
                $order[] = 'b';
            })
            ->set('CHAIN_TEST', true)
            ->apply();

        expect($order)->toBe(['a', 'b']);
        expect(defined('CHAIN_TEST'))->toBeTrue();
    });
});

describe('apply hooks', function () {
    it('runs after_apply hooks after defining constants', function () {
        $seen = null;

        $this->config
            ->addAction('after_apply', function ($config) use (&$seen) {
                $seen = defined('AFTER_APPLY_TEST') ? $config->get('AFTER_APPLY_TEST') : 'undefined';
            })
            ->set('AFTER_APPLY_TEST', 'value')
            ->apply();

        expect($seen)->toBe('value');
    });

    it('does not run after_apply hooks when apply() fails', function () {
        $ran = false;

        $this->config
            ->addAction('after_apply', function () use (&$ran) {
                $ran = true;
            })
            ->required('AFTER_APPLY_MISSING');

        expect(fn () => $this->config->apply())->toThrow(MissingConfigException::class);
        expect($ran)->toBeFalse();
    });

    it('keeps the config applied when an after_apply hook throws', function () {
        $this->config->addAction('after_apply', fn () => throw new RuntimeException('hook failed'))->set(
            'AFTER_APPLY_THROW',
            'value',
        );

        expect(fn () => $this->config->apply())->toThrow(RuntimeException::class, 'hook failed');
        expect(AFTER_APPLY_THROW)->toBe('value');
        expect(fn () => $this->config->apply())->toThrow(ConfigAlreadyAppliedException::class);
    });

    it('does not let after_apply hooks change the config', function () {
        $this->config->addAction('after_apply', fn ($config) => $config->set('AFTER_APPLY_SET', 'value'))->apply();
    })->throws(ConfigAlreadyAppliedException::class);

    it('does not let doAction() fire the apply hooks', function (string $tag) {
        $this->config->doAction($tag);
    })->with(['before_apply', 'after_apply'])->throws(ReservedHookException::class, 'is fired by `apply()`');

    it('does not let an apply hook add a hook that already ran', function (string $running, string $added) {
        $this->config->addAction($running, fn ($config) => $config->addAction($added, fn () => null))->apply();
    })->with([
        'before_apply in before_apply' => ['before_apply', 'before_apply'],
        'before_apply in after_apply' => ['after_apply', 'before_apply'],
        'after_apply in after_apply' => ['after_apply', 'after_apply'],
    ])->throws(ConfigAlreadyAppliedException::class, '`apply()` has already run or is running it');

    it('accepts apply hooks added after a failed apply()', function () {
        $ran = [];

        $this->config->required('RETRY_HOOK_MISSING');

        expect(fn () => $this->config->apply())->toThrow(MissingConfigException::class);

        $this->config
            ->addAction('before_apply', function ($config) use (&$ran) {
                $ran[] = 'before_apply';
                $config->set('RETRY_HOOK_MISSING', 'value');
            })
            ->addAction('after_apply', function () use (&$ran) {
                $ran[] = 'after_apply';
            })
            ->apply();

        expect($ran)->toBe(['before_apply', 'after_apply']);
    });

    it('lets a before_apply hook add an after_apply hook', function () {
        $ran = false;

        $this->config
            ->addAction('before_apply', function ($config) use (&$ran) {
                $config->addAction('after_apply', function () use (&$ran) {
                    $ran = true;
                });
            })
            ->apply();

        expect($ran)->toBeTrue();
    });

    it('does not let a before_apply hook call apply()', function () {
        $this->config->addAction('before_apply', fn ($config) => $config->apply())->apply();
    })->throws(ConfigAlreadyAppliedException::class, 'already running');
});

describe('lazy values', function () {
    it('resolves a closure with the config instance when read', function () {
        $this->config->set('LAZY_HOME', 'https://example.test')->set(
            'LAZY_SITEURL',
            fn (Config $config) => $config->get('LAZY_HOME') . '/wp',
        )->set('LAZY_HOME', 'https://example.com');

        expect($this->config->get('LAZY_SITEURL'))->toBe('https://example.com/wp');
    });

    it('resolves closures in all()', function () {
        $this->config->set(['LAZY_A' => 'a', 'LAZY_B' => fn (Config $config) => $config->get('LAZY_A') . 'b']);

        expect($this->config->all())->toBe(['LAZY_A' => 'a', 'LAZY_B' => 'ab']);
    });

    it('treats a closure env() default as a lazy value', function () {
        TestEnv::forget('LAZY_ENV_SITEURL');

        $this->config->set('LAZY_ENV_HOME', 'https://example.com')->env(
            'LAZY_ENV_SITEURL',
            fn (Config $config) => $config->get('LAZY_ENV_HOME') . '/wp',
        );

        expect($this->config->get('LAZY_ENV_SITEURL'))->toBe('https://example.com/wp');
    });

    it('prefers the environment over a closure env() default', function () {
        TestEnv::server('LAZY_ENV_SET', 'from-env');

        $this->config->env('LAZY_ENV_SET', fn () => 'from-closure');

        expect($this->config->get('LAZY_ENV_SET'))->toBe('from-env');
    });

    it('checks required values after resolving them', function () {
        $this->config
            ->set('LAZY_REQUIRED', fn () => null)
            ->required('LAZY_REQUIRED')
            ->apply();
    })->throws(MissingConfigException::class, 'LAZY_REQUIRED');

    it('checks conflicts against resolved values', function () {
        define('LAZY_CONFLICT_SAME', 'same');
        define('LAZY_CONFLICT_DIFF', 'defined');

        $this->config
            ->set('LAZY_CONFLICT_SAME', fn () => 'same')
            ->set('LAZY_CONFLICT_DIFF', fn () => 'set')
            ->apply();
    })->throws(ConstantAlreadyDefinedException::class, 'different values: LAZY_CONFLICT_DIFF. ');

    it('detects lazy values that depend on themselves', function () {
        $this->config->set('LAZY_LOOP_A', fn (Config $config) => $config->get(
            'LAZY_LOOP_B',
        ))->set('LAZY_LOOP_B', fn (Config $config) => $config->get('LAZY_LOOP_A'));

        expect(fn () => $this->config->get('LAZY_LOOP_A'))
            ->toThrow(
                LazyValueException::class,
                'Lazy config values depend on themselves: LAZY_LOOP_A -> LAZY_LOOP_B -> LAZY_LOOP_A.',
            );

        $this->config->set('LAZY_LOOP_B', 'fixed');

        expect($this->config->get('LAZY_LOOP_A'))->toBe('fixed');
    });

    it('defines a wrapped closure as the value', function () {
        $closure = fn () => 'called';

        $this->config
            ->set('LAZY_WRAPPED', fn () => $closure)
            ->addAction('after_apply', function (Config $config) use ($closure) {
                expect($config->get('LAZY_WRAPPED'))->toBe($closure);
            })
            ->apply();

        expect(LAZY_WRAPPED)->toBe($closure);
        expect($this->config->get('LAZY_WRAPPED'))->toBe($closure);
        expect($this->config->all())->toBe(['LAZY_WRAPPED' => $closure]);
    });

    it('does not call callables that are not closures', function () {
        $this->config->set('LAZY_CALLABLE', 'strtoupper');

        expect($this->config->get('LAZY_CALLABLE'))->toBe('strtoupper');
    });
});

describe('lazy values in apply', function () {
    it('defines resolved values, including values set in before_apply hooks', function () {
        $this->config
            ->set('LAZY_APPLIED', fn (Config $config) => $config->get('LAZY_FROM_HOOK') . '/content')
            ->addAction('before_apply', fn (Config $config) => $config->set('LAZY_FROM_HOOK', 'https://hook.test'))
            ->apply();

        expect(LAZY_APPLIED)->toBe('https://hook.test/content');
    });

    it('resolves each closure once in apply() and keeps the result', function () {
        $calls = 0;

        $this->config->set('LAZY_ONCE', function () use (&$calls) {
            return ++$calls;
        })->apply();

        expect(LAZY_ONCE)->toBe(1);
        expect($this->config->get('LAZY_ONCE'))->toBe(1);
        expect($this->config->all())->toBe(['LAZY_ONCE' => 1]);
        expect($calls)->toBe(1);
    });

    it('calls a lazy value once in apply() when other lazy values read it', function () {
        $calls = 0;

        $this->config
            ->set('LAZY_TOKEN', function () use (&$calls) {
                return 'token' . ++$calls;
            })
            ->set('LAZY_TOKEN_URL', fn (Config $config) => 'https://example.com/?t=' . $config->get('LAZY_TOKEN'))
            ->apply();

        expect($calls)->toBe(1);
        expect(LAZY_TOKEN)->toBe('token1');
        expect(LAZY_TOKEN_URL)->toBe('https://example.com/?t=token1');
    });

    it('uses changes made by later before_apply hooks after an earlier hook reads a lazy value', function () {
        $this->config
            ->set('LAZY_HOOK_HOME', 'http://old')
            ->set('LAZY_HOOK_URL', fn (Config $config) => $config->get('LAZY_HOOK_HOME') . '/app')
            ->set('LAZY_HOOK_REPLACED', fn () => 'first')
            ->addAction('before_apply', function (Config $config) {
                $config->get('LAZY_HOOK_URL');
                $config->get('LAZY_HOOK_REPLACED');
            })
            ->addAction(
                'before_apply',
                fn (Config $config) => $config->set([
                    'LAZY_HOOK_HOME' => 'http://new',
                    'LAZY_HOOK_REPLACED' => fn () => 'second',
                ]),
                20,
            )
            ->apply();

        expect(LAZY_HOOK_URL)->toBe('http://new/app');
        expect(LAZY_HOOK_REPLACED)->toBe('second');
    });

    it('keeps values lazy when apply() fails', function () {
        $calls = 0;

        $this->config
            ->set('LAZY_RETRY', function () use (&$calls) {
                return ++$calls;
            })
            ->set('LAZY_RETRY_MISSING', fn () => null)
            ->required('LAZY_RETRY_MISSING');

        expect(fn () => $this->config->apply())->toThrow(MissingConfigException::class);
        expect($this->config->get('LAZY_RETRY'))->toBe(2);

        $this->config->set('LAZY_RETRY_MISSING', 'value')->apply();

        expect(LAZY_RETRY)->toBe(3);
    });

    it('does not let a lazy value change the config', function () {
        $this->config->set('LAZY_SETTER', function (Config $config) {
            $config->set('LAZY_SET_BY_CLOSURE', 'value');

            return 'value';
        });

        expect(fn () => $this->config->apply())
            ->toThrow(LazyValueException::class, "Lazy value 'LAZY_SETTER' can't change the config.");
        expect(defined('LAZY_SETTER'))->toBeFalse();
    });

    it('does not let a lazy value call a method that changes the config', function (Closure $change) {
        $this->config->set('LAZY_CHANGER', function (Config $config) use ($change) {
            $change($config);

            return 'value';
        });

        expect(fn () => $this->config->apply())
            ->toThrow(LazyValueException::class, "Lazy value 'LAZY_CHANGER' can't change the config.");
        expect(defined('LAZY_CHANGER'))->toBeFalse();
    })->with([
        'setDefault' => [fn (Config $config) => $config->setDefault('LAZY_CHANGED', 'value')],
        'env' => [fn (Config $config) => $config->env('LAZY_CHANGED')],
        'required' => [fn (Config $config) => $config->required('LAZY_CHANGED')],
        'apply' => [fn (Config $config) => $config->apply()],
        'bootstrapEnv' => [fn (Config $config) => $config->bootstrapEnv()],
        'addAction before_apply' => [fn (Config $config) => $config->addAction('before_apply', fn () => null)],
        'addAction after_apply' => [fn (Config $config) => $config->addAction('after_apply', fn () => null)],
        'addAction custom' => [fn (Config $config) => $config->addAction('custom', fn () => null)],
    ]);
});

describe('extend', function () {
    it('runs extensions against every new instance in order', function () {
        $seen = [];

        Config::extend(function (Config $config) use (&$seen) {
            $seen[] = ['first', $config];
        });
        Config::extend(function (Config $config) use (&$seen) {
            $seen[] = ['second', $config];
        });

        $one = new Config($this->rootDir);
        $two = Config::make($this->rootDir);

        expect($seen)->toBe([['first', $one], ['second', $one], ['first', $two], ['second', $two]]);
    });

    it('does not run extensions against instances created before extend()', function () {
        Config::extend(fn (Config $config) => $config->set('EXTEND_LATE', 'value'));

        expect($this->config->has('EXTEND_LATE'))->toBeFalse();
    });

    it("lets a package's before_apply hook fill defaults after the project's config", function () {
        Config::extend(fn (
            Config $config,
        ) => $config->addAction('before_apply', fn (Config $config) => $config->setDefault([
            'EXTEND_PROJECT_WINS' => 'package',
            'EXTEND_PACKAGE_DEFAULT' => 'package',
        ])));

        Config::make($this->rootDir)->set('EXTEND_PROJECT_WINS', 'project')->apply();

        expect(EXTEND_PROJECT_WINS)->toBe('project');
        expect(EXTEND_PACKAGE_DEFAULT)->toBe('package');
    });

    it("runs a package's before_apply hook before the project's at the same priority", function () {
        $order = [];

        Config::extend(function (Config $config) use (&$order) {
            $config->addAction('before_apply', function () use (&$order) {
                $order[] = 'package';
            });
        });

        Config::make($this->rootDir)
            ->addAction('before_apply', function () use (&$order) {
                $order[] = 'project';
            })
            ->apply();

        expect($order)->toBe(['package', 'project']);
    });

    it('removes extensions with flushExtensions()', function () {
        Config::extend(fn (Config $config) => $config->set('EXTEND_FLUSHED', 'value'));
        Config::flushExtensions();

        expect(Config::make($this->rootDir)->has('EXTEND_FLUSHED'))->toBeFalse();
    });
});
