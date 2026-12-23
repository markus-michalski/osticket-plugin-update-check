<?php

declare(strict_types=1);

namespace Mmd\UpdateCheck;

/**
 * Injects update badge CSS/JS into the HTML output buffer.
 *
 * Uses the same output buffer pattern as osticket-priority-icons:
 * - CSS injected before </head>
 * - JSON data + JS injected before </body>
 * - PJAX fragments have neither tag, so everything is appended to them
 * - All assets inline (osTicket blocks external plugin files via .htaccess)
 */
class AssetInjector
{
    private string $pluginDir;

    public function __construct(string $pluginDir)
    {
        $this->pluginDir = rtrim($pluginDir, '/');
    }

    /**
     * Inject update badge assets into the HTML buffer.
     *
     * @param array<int, array{current: string, latest: string, url: string}> $updateData
     * @param bool $fragment Whether the buffer may be a PJAX fragment instead of a complete document
     */
    public function inject(string $buffer, array $updateData, bool $fragment = false): string
    {
        $isDocument = stripos($buffer, '</body>') !== false;
        $isFragment = !$isDocument && $fragment && trim($buffer) !== '';

        // Only once, and only into complete documents or expected fragments
        if ((!$isDocument && !$isFragment) || strpos($buffer, 'data-plugin="update-check"') !== false) {
            return $buffer;
        }

        $css = $this->buildCss();
        $js = $this->buildJs($updateData);

        if ($isFragment) {
            return $buffer . $css . $js;
        }

        // Inject CSS before </head>
        if (stripos($buffer, '</head>') !== false) {
            $buffer = str_ireplace('</head>', $css . '</head>', $buffer);
        }

        // Inject JS before </body>
        return str_ireplace('</body>', $js . '</body>', $buffer);
    }

    private function buildCss(): string
    {
        $cssFile = $this->pluginDir . '/assets/update-badges.css';
        if (!file_exists($cssFile)) {
            return '';
        }

        $css = file_get_contents($cssFile);
        return '<style data-plugin="update-check">' . $css . '</style>' . "\n";
    }

    /** @param array<int, array{current: string, latest: string, url: string}> $updateData */
    private function buildJs(array $updateData): string
    {
        // JSON config with XSS protection
        $json = json_encode(
            $updateData,
            JSON_HEX_TAG | JSON_HEX_APOS | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
        );

        $html = '<script data-plugin="update-check">'
            . 'window.__pluginUpdates=' . $json . ';'
            . '</script>' . "\n";

        // Inline JS
        $jsFile = $this->pluginDir . '/assets/update-badges.js';
        if (file_exists($jsFile)) {
            $js = file_get_contents($jsFile);
            $html .= '<script data-plugin="update-check">' . $js . '</script>' . "\n";
        }

        return $html;
    }
}
