<?php

declare(strict_types=1);

namespace Mmd\UpdateCheck;

/**
 * Classifies the current request for the plugin list.
 *
 * jQuery-pjax sends both X-PJAX and X-Requested-With, so a PJAX navigation
 * has to be told apart from a plain AJAX call.
 */
class PluginPageRequest
{
    /** @param array<string, mixed> $server Request data in the format of $_SERVER */
    public function __construct(private array $server)
    {
    }

    public function isPluginsPage(): bool
    {
        return basename($this->value('SCRIPT_NAME')) === 'plugins.php';
    }

    public function isPjax(): bool
    {
        return isset($this->server['HTTP_X_PJAX']);
    }

    public function isPlainAjax(): bool
    {
        return !$this->isPjax()
            && strtolower($this->value('HTTP_X_REQUESTED_WITH')) === 'xmlhttprequest';
    }

    private function value(string $name): string
    {
        $value = $this->server[$name] ?? '';

        return is_string($value) ? $value : '';
    }
}
