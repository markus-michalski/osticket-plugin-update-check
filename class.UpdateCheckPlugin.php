<?php
/**
 * Plugin Update Checker - Main Class
 *
 * Checks GitHub for available updates of installed plugins on osTicket cron and
 * shows update badges in the plugin list using output buffer injection.
 *
 * @package    osTicket\Plugins\UpdateCheck
 * @author     Markus Michalski
 * @license    GPL-2.0-or-later
 */

declare(strict_types=1);

if (!class_exists('Plugin')) {
    require_once INCLUDE_DIR . 'class.plugin.php';
}

if (file_exists(__DIR__ . '/config.php')) {
    require_once __DIR__ . '/config.php';
}

// Autoload src/ classes. The Composer autoloader throws on an older PHP version,
// which would break every osTicket page.
if (PHP_VERSION_ID >= 80200 && file_exists(__DIR__ . '/vendor/autoload.php')) {
    require_once __DIR__ . '/vendor/autoload.php';
}

use Mmd\UpdateCheck\AssetInjector;
use Mmd\UpdateCheck\FileCache;
use Mmd\UpdateCheck\GitHubReleaseChecker;
use Mmd\UpdateCheck\PluginListInjection;
use Mmd\UpdateCheck\PluginPageRequest;
use Mmd\UpdateCheck\PluginUpdateCollector;

class UpdateCheckPlugin extends Plugin
{
    /** @var string */
    public $config_class = 'UpdateCheckConfig';

    /** Seconds one cron run may spend on GitHub requests */
    private const REFRESH_BUDGET = 20;

    private static bool $bootstrapped = false;

    /** One instance holds the configuration, so osTicket must not offer another one. */
    function isMultiInstance(): bool
    {
        return false;
    }

    /**
     * Creates that instance on install. osTicket ignores the result, so errors are logged.
     * No native return type, osTicket declares none.
     *
     * @return bool
     */
    function enable()
    {
        $errors = [];

        if ($this->getNumInstances() === 0) {
            $vars = [
                'name' => $this->getName(),
                'isactive' => 1,
                'notes' => 'Auto-created singleton instance',
            ];

            // An instance whose settings could not be stored stays disabled
            if (!$this->addInstance($vars, $errors) || $errors) {
                error_log('[UpdateCheck] Creating the plugin instance failed: '
                    . (implode(', ', $errors) ?: 'unknown reason'));
            }
        }

        return true;
    }

    /**
     * Never throws: a failing update check must not break the osTicket page.
     */
    public function bootstrap(): void
    {
        // osTicket calls this once per instance, and older installations may hold two
        if (self::$bootstrapped) {
            return;
        }
        self::$bootstrapped = true;

        try {
            $this->registerRefresh();
            $this->registerInjection();
        } catch (\Throwable $e) {
            error_log('[UpdateCheck] Bootstrap failed: ' . $e->getMessage());
        }
    }

    /** External cron and the staff auto-cron both send the "cron" signal. */
    private function registerRefresh(): void
    {
        if (!class_exists('Signal', false)) {
            return;
        }

        // Taken now: osTicket drops the side loaded instance config after bootstrap
        try {
            $config = $this->getConfig();
        } catch (\Throwable $e) {
            $config = null;
            // Only there, so that it is not logged on every page
            if ($this->isPluginsPage()) {
                error_log('[UpdateCheck] Reading the configuration failed, using defaults: ' . $e->getMessage());
            }
        }

        Signal::connect('cron', function () use ($config): void {
            $this->refreshReleases($config);
        });
    }

    /** Never throws, and stays silent when it cannot run: cron calls it every few minutes. */
    private function refreshReleases(?\PluginConfig $config): void
    {
        try {
            if (PHP_VERSION_ID < 80200 || !class_exists(PluginUpdateCollector::class)) {
                return;
            }

            // A CLI cron may run as another user, so only a web request creates the directory
            $cache = $this->createCache();
            if (!$cache->isUsable(!(new PluginPageRequest($_SERVER))->isCommandLine(PHP_SAPI))) {
                return;
            }

            $cache->withLock(function () use ($cache, $config): void {
                $this->createCollector($cache, $config)->refresh(microtime(true) + self::REFRESH_BUDGET);
            });
        } catch (\Throwable $e) {
            error_log('[UpdateCheck] Refreshing the release data failed: ' . $e->getMessage());
        }
    }

    private function createCache(): FileCache
    {
        return new FileCache(sys_get_temp_dir() . '/osticket-update-check-' . substr(hash('sha256', __DIR__), 0, 16));
    }

    private function createCollector(FileCache $cache, ?\PluginConfig $config): PluginUpdateCollector
    {
        $cacheTtl = 6;
        $githubToken = '';

        try {
            if ($config) {
                $cacheTtl = max(1, (int) ($config->get('cache_ttl') ?: 6));
                $githubToken = trim((string) ($config->get('github_token') ?: ''));
            }
        } catch (\Throwable $e) {
            error_log('[UpdateCheck] Reading the configuration failed, using defaults: ' . $e->getMessage());
        }

        return new PluginUpdateCollector(
            new GitHubReleaseChecker($cache, $cacheTtl * 3600, $githubToken, null, $this->pluginVersion())
        );
    }

    /** plugin.php is the only place that states the version. */
    private function pluginVersion(): string
    {
        $info = is_file(__DIR__ . '/plugin.php') ? include __DIR__ . '/plugin.php' : null;
        $version = is_array($info) ? ($info['version'] ?? null) : null;

        return is_string($version) ? $version : 'dev';
    }

    private function registerInjection(): void
    {
        // Only activate on the plugins list page. Checked without any autoloaded
        // class, so that a missing vendor/ is not logged on every other page.
        if (!$this->isPluginsPage()) {
            return;
        }

        if (PHP_VERSION_ID < 80200) {
            error_log('[UpdateCheck] PHP 8.2 or later is required, no update badges are shown. Running: ' . PHP_VERSION);
            return;
        }

        $request = new PluginPageRequest($_SERVER);

        // Skip AJAX requests, except PJAX navigation
        if ($request->isPlainAjax()) {
            return;
        }

        $injection = new PluginListInjection(
            new AssetInjector(__DIR__),
            fn (): bool => $this->isAdminRequest(),
            fn (): array => $this->collectCachedUpdates(),
            $request->isPjax()
        );

        // Keep these last: an error after ob_start() would leave the buffer behind
        ob_start([$injection, 'filter']);
        register_shutdown_function([$injection, 'collect']);
    }

    /** @return array<int, array{current: string, latest: string, url: string}> */
    private function collectCachedUpdates(): array
    {
        $cache = $this->createCache();
        // Creating it here lets a CLI cron of the same user and temp directory fill it
        if (!$cache->isUsable(true)) {
            error_log('[UpdateCheck] Cache directory is unusable, no update badges are shown');
            return [];
        }

        // No configuration: reading the cache needs neither interval nor token
        return $this->createCollector($cache, null)->collectUpdates();
    }

    private function isAdminRequest(): bool
    {
        global $thisstaff;

        return $thisstaff && $thisstaff->getId() && $thisstaff->isValid() && $thisstaff->isAdmin();
    }

    private function isPluginsPage(): bool
    {
        $script = $_SERVER['SCRIPT_NAME'] ?? '';

        return is_string($script) && basename($script) === 'plugins.php';
    }
}
