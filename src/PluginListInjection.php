<?php

declare(strict_types=1);

namespace Mmd\UpdateCheck;

use Closure;

/**
 * Adds update data to the plugin list for logged-in administrators only.
 *
 * osTicket bootstraps plugins before it authenticates the request, so the
 * data is collected at the end of the request and not during bootstrap.
 */
class PluginListInjection
{
    /** @var array<int, array{current: string, latest: string, url: string}> */
    private array $updates = [];

    /**
     * @param Closure(): bool $isAdmin
     * @param Closure(): array<int, array{current: string, latest: string, url: string}> $collect
     * @param bool $fragment Whether the response is a PJAX fragment
     */
    public function __construct(
        private AssetInjector $injector,
        private Closure $isAdmin,
        private Closure $collect,
        private bool $fragment = false
    ) {
    }

    public function collect(): void
    {
        try {
            if (($this->isAdmin)()) {
                $this->updates = ($this->collect)();
            }
        } catch (\Throwable $e) {
            error_log('[UpdateCheck] Update check failed: ' . $e->getMessage());
        }
    }

    /** Output buffer callback. */
    public function filter(string $buffer): string
    {
        if ($this->updates === []) {
            return $buffer;
        }

        try {
            return $this->injector->inject($buffer, $this->updates, $this->fragment);
        } catch (\Throwable $e) {
            error_log('[UpdateCheck] Asset injection failed: ' . $e->getMessage());
            return $buffer;
        }
    }
}
