<?php
/**
 * Plugin Update Checker - Main Class
 *
 * Checks GitHub for available updates of installed plugins and shows
 * update badges in the plugin list using output buffer injection.
 *
 * @package    osTicket\Plugins\UpdateCheck
 * @author     Markus Michalski
 * @version    0.1.0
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

    function isSingleton(): bool
    {
        return true;
    }

    /**
     * No native return type, osTicket declares none.
     *
     * @return array<string, string>|null Errors, or null on success
     */
    function enable()
    {
        $errors = [];

        if ($this->isSingleton() && $this->getNumInstances() === 0) {
            $vars = [
                'name' => $this->getName(),
                'isactive' => 1,
                'notes' => 'Auto-created singleton instance',
            ];

            if (!$this->addInstance($vars, $errors)) {
                return $errors;
            }
        }

        return null;
    }

    /**
     * Never throws: a failing update check must not break the osTicket page.
     */
    public function bootstrap(): void
    {
        try {
            $this->registerInjection();
        } catch (\Throwable $e) {
            error_log('[UpdateCheck] Bootstrap failed: ' . $e->getMessage());
        }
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

        // Read config
        $cacheTtl = 6;
        $githubToken = '';

        try {
            $config = $this->getInstanceConfig();
            if ($config) {
                $cacheTtl = max(1, (int) ($config->get('cache_ttl') ?: 6));
                $githubToken = trim((string) ($config->get('github_token') ?: ''));
            }
        } catch (\Throwable $e) {
            $this->logConfigError($e);
        }

        // Build services
        $cache = new FileCache(
            sys_get_temp_dir() . '/osticket-update-check-' . substr(hash('sha256', __DIR__), 0, 16)
        );
        $checker = new GitHubReleaseChecker($cache, $cacheTtl * 3600, $githubToken);
        $collector = new PluginUpdateCollector($checker);

        $injection = new PluginListInjection(
            new AssetInjector(__DIR__),
            fn (): bool => $this->isAdminRequest(),
            fn (): array => $collector->collectUpdates(),
            $request->isPjax()
        );

        // Keep these last: an error after ob_start() would leave the buffer behind
        ob_start([$injection, 'filter']);
        register_shutdown_function([$injection, 'collect']);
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

    private function logConfigError(\Throwable $e): void
    {
        error_log('[UpdateCheck] Reading the configuration failed, using defaults: ' . $e->getMessage());
    }

    /**
     * Get config from active plugin instance (not the base config with defaults only).
     */
    private function getInstanceConfig(): ?\PluginConfig
    {
        try {
            foreach ($this->getActiveInstances() as $instance) {
                return $instance->getConfig();
            }
        } catch (\Throwable $e) {
            $this->logConfigError($e);
        }

        return $this->getConfig();
    }
}
