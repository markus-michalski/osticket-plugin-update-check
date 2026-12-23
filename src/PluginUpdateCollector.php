<?php

declare(strict_types=1);

namespace Mmd\UpdateCheck;

use Closure;

/**
 * Collects update information for all installed osTicket plugins.
 *
 * Iterates installed plugins and checks for GitHub URLs in their metadata.
 * refresh() asks GitHub, collectUpdates() reads what refresh() has cached.
 */
class PluginUpdateCollector
{
    private GitHubReleaseChecker $checker;

    /** @var Closure(): float */
    private Closure $clock;

    /** @param (Closure(): float)|null $clock Current time in seconds */
    public function __construct(GitHubReleaseChecker $checker, ?Closure $clock = null)
    {
        $this->checker = $checker;
        $this->clock = $clock ?? static fn (): float => microtime(true);
    }

    /**
     * Collect update data for all installed plugins with GitHub URLs, from the cache.
     *
     * @return array<int, array{current: string, latest: string, url: string}>
     *         Keyed by plugin ID
     */
    public function collectUpdates(): array
    {
        $updates = [];

        foreach ($this->installedPlugins() as $path => $plugin) {
            // One broken plugin must not hide the updates of the others
            try {
                $updateInfo = $this->checkPlugin($plugin);
                if ($updateInfo !== null) {
                    $updates[$plugin->getId()] = $updateInfo;
                }
            } catch (\Throwable $e) {
                error_log(sprintf('[UpdateCheck] Update check failed for %s: %s', $path, $e->getMessage()));
            }
        }

        return $updates;
    }

    /**
     * Ask GitHub for all releases that are due for a check.
     *
     * @param float $deadline No request is started that could end after this time
     */
    public function refresh(float $deadline): void
    {
        foreach ($this->installedPlugins() as $path => $plugin) {
            if (($this->clock)() + CurlHttpClient::TIMEOUT > $deadline) {
                return;
            }

            try {
                $url = $this->githubUrl($plugin);
            } catch (\Throwable) {
                // Broken metadata: logged by collectUpdates(), cron runs too often for that
                continue;
            }

            if ($url === null) {
                continue;
            }

            try {
                $this->checker->getLatestRelease($url);
            } catch (\Throwable $e) {
                error_log(sprintf('[UpdateCheck] Refreshing %s failed: %s', $path, $e->getMessage()));
            }
        }
    }

    /** @return iterable<string, \Plugin> */
    private function installedPlugins(): iterable
    {
        if (!class_exists('PluginManager')) {
            return;
        }

        foreach (\PluginManager::allInstalled() as $path => $plugin) {
            if ($plugin instanceof \Plugin) {
                yield (string) $path => $plugin;
            }
        }
    }

    private function githubUrl(\Plugin $plugin): ?string
    {
        // Get plugin metadata including the URL field
        $info = \PluginManager::getInfoForPath(
            INCLUDE_DIR . $plugin->getInstallPath(),
            $plugin->isPhar()
        );

        if (!is_array($info)) {
            return null;
        }

        // The metadata comes from the plugin.php of other plugins and can hold any type
        $url = $info['url'] ?? '';

        return is_string($url) && $url !== '' && $this->checker->isGitHubUrl($url) ? $url : null;
    }

    /**
     * Check a single plugin for available updates.
     *
     * @return array{current: string, latest: string, url: string}|null
     */
    private function checkPlugin(\Plugin $plugin): ?array
    {
        $url = $this->githubUrl($plugin);
        $release = $url === null ? null : $this->checker->getCachedRelease($url);
        if ($release === null) {
            return null;
        }

        $version = $plugin->getVersion() ?: '';
        $currentVersion = is_scalar($version) ? (string) $version : '';
        $latestTag = $release['tag_name'];

        if (!$this->checker->hasUpdate($currentVersion, $latestTag)) {
            return null;
        }

        return [
            'current' => $currentVersion,
            'latest' => ltrim($latestTag, 'vV'),
            'url' => $release['html_url'],
        ];
    }
}
