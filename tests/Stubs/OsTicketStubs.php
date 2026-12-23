<?php

/**
 * Minimal stand-ins for the osTicket core classes used by the plugin.
 */

declare(strict_types=1);

if (!class_exists('Plugin', false)) {
    class Plugin
    {
        public static ?string $configError = null;

        public static string $failingConfigMethod = '';

        public function __construct(
            private int $id = 0,
            private string $installPath = '',
            private mixed $version = null
        ) {
        }

        /** @return list<object> */
        public function getActiveInstances(): array
        {
            $this->failIfConfigured(__FUNCTION__);

            return [];
        }

        public function getConfig(): ?PluginConfig
        {
            $this->failIfConfigured(__FUNCTION__);

            return null;
        }

        private function failIfConfigured(string $method): void
        {
            if (self::$failingConfigMethod === $method) {
                throw new \RuntimeException((string) self::$configError);
            }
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
    }
}

if (!class_exists('PluginManager', false)) {
    class PluginManager
    {
        /** @var array<string, mixed> */
        public static array $installed = [];

        /** @var array<string, mixed> Metadata by full path; a Throwable is thrown */
        public static array $info = [];

        /** @return array<string, mixed> */
        public static function allInstalled(): array
        {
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
