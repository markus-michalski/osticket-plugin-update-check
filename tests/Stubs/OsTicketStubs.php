<?php

/**
 * Minimal stand-ins for the osTicket core classes used by the plugin.
 */

declare(strict_types=1);

if (!class_exists('Plugin', false)) {
    class Plugin
    {
        public static ?string $configError = null;

        /** The instance config osTicket side loads before it calls bootstrap() */
        public static ?PluginConfig $config = null;

        /** @var list<PluginInstance> */
        public static array $instances = [];

        /** @var list<array<string, mixed>> Arguments of the addInstance() calls */
        public static array $addedInstances = [];

        public static ?string $addInstanceError = null;

        /** Fails without saying why */
        public static bool $addInstanceFails = false;

        /** osTicket returns the instance even when storing its settings failed */
        public static ?string $instanceUpdateError = null;

        public function __construct(
            private int $id = 0,
            private string $installPath = '',
            private mixed $version = null
        ) {
        }

        public function isMultiInstance(): bool
        {
            return true;
        }

        public function getNumInstances(): int
        {
            return count(self::$instances);
        }

        /**
         * @param array<string, mixed> $vars
         * @param array<string, string> $errors
         */
        public function addInstance(array $vars, array &$errors): PluginInstance|false
        {
            self::$addedInstances[] = $vars;

            if (self::$addInstanceError !== null) {
                $errors['err'] = self::$addInstanceError;

                return false;
            }

            if (self::$addInstanceFails) {
                return false;
            }

            if (self::$instanceUpdateError !== null) {
                $errors['err'] = self::$instanceUpdateError;
            }

            return new PluginInstance();
        }

        public function getName(): string
        {
            return '';
        }

        public function getConfig(): ?PluginConfig
        {
            if (self::$configError !== null) {
                throw new \RuntimeException(self::$configError);
            }

            return self::$config;
        }

        public function getId(): int
        {
            return $this->id;
        }

        public function getInstallPath(): string
        {
            return $this->installPath;
        }

        public function isPhar(): bool
        {
            return false;
        }

        /** Untyped in osTicket: returns the raw value from plugin.php. */
        public function getVersion(): mixed
        {
            return $this->version;
        }
    }
}

if (!class_exists('PluginConfig', false)) {
    class PluginConfig
    {
        /** @param array<string, mixed> $defaults */
        public function __construct(private ?string $namespace = null, private array $defaults = [])
        {
        }

        public function getNamespace(): ?string
        {
            return $this->namespace;
        }

        public function get(string $key, mixed $default = null): mixed
        {
            return $this->defaults[$key] ?? $default;
        }

        /** @return array<string, FormField> */
        public function getOptions(): array
        {
            return [];
        }
    }
}

if (!class_exists('PluginInstance', false)) {
    class PluginInstance
    {
    }
}

if (!class_exists('FormField', false)) {
    class FormField
    {
        /** @param array<string, mixed> $options */
        public function __construct(public array $options = [])
        {
        }
    }

    class TextboxField extends FormField
    {
    }

    class PasswordField extends TextboxField
    {
    }
}

if (!class_exists('Signal', false)) {
    class Signal
    {
        /** @var array<string, list<callable>> */
        public static array $subscribers = [];

        public static function connect(string $signal, callable $callable, mixed $object = null, mixed $check = null): void
        {
            self::$subscribers[$signal][] = $callable;
        }

        public static function send(string $signal, mixed $object, mixed &$data = null): void
        {
            foreach (self::$subscribers[$signal] ?? [] as $callable) {
                call_user_func_array($callable, [$object, &$data]);
            }
        }
    }
}

if (!function_exists('__')) {
    function __(string $msgid): string
    {
        return $msgid;
    }
}

if (!class_exists('PluginManager', false)) {
    class PluginManager
    {
        /** @var array<string, mixed> */
        public static array $installed = [];

        /** @var array<string, mixed> Metadata by full path; a Throwable is thrown */
        public static array $info = [];

        public static ?string $failure = null;

        /** @return array<string, mixed> */
        public static function allInstalled(): array
        {
            if (self::$failure !== null) {
                throw new \RuntimeException(self::$failure);
            }

            return self::$installed;
        }

        public static function getInfoForPath(string $path, bool $isPhar = false): mixed
        {
            $info = self::$info[$path] ?? false;
            if ($info instanceof \Throwable) {
                throw $info;
            }

            return $info;
        }
    }
}
