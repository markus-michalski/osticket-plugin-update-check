<?php

declare(strict_types=1);

namespace Mmd\UpdateCheck;

/**
 * Tells PJAX navigation, other AJAX requests and command line runs apart.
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

    public function isPjax(): bool
    {
        return isset($this->server['HTTP_X_PJAX']);
    }

    public function isPlainAjax(): bool
    {
        return !$this->isPjax()
            && strtolower($this->value('HTTP_X_REQUESTED_WITH')) === 'xmlhttprequest';
    }

    /**
     * The rule of osTicket::is_cli(), which also covers a php-cgi binary run by cron.
     * The built-in web server ("cli-server") answers web requests.
     */
    public function isCommandLine(string $sapi): bool
    {
        return $sapi === 'cli'
            || (!isset($this->server['REQUEST_METHOD']) && !isset($this->server['HTTP_HOST']));
    }

    private function value(string $name): string
    {
        $value = $this->server[$name] ?? '';

        return is_string($value) ? $value : '';
    }
}
