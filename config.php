<?php
/**
 * Plugin Update Checker - Configuration
 *
 * Admin configuration form for cache TTL and optional GitHub token.
 *
 * @package    osTicket\Plugins\UpdateCheck
 * @author     Markus Michalski
 * @license    GPL-2.0-or-later
 */

declare(strict_types=1);

if (!class_exists('PluginConfig')) {
    require_once INCLUDE_DIR . 'class.plugin.php';
}

class UpdateCheckConfig extends PluginConfig
{
    public function getOptions(): array
    {
        return [
            'cache_ttl' => new TextboxField([
                'label'   => __('Check Interval (hours)'),
                'default' => '6',
                'hint'    => __('How often osTicket cron checks GitHub for new releases, in hours (default: 6)'),
                'configuration' => ['size' => 5, 'length' => 4],
            ]),

            'github_token' => new PasswordField([
                'label'   => __('GitHub Token (optional)'),
                'hint'    => __('Token without any scopes, for higher API rate limits (60/h without, 5000/h with token)'),
                'configuration' => ['size' => 50, 'length' => 255],
                // Without it osTicket applies its password policy (6 to 128 characters)
                'validator' => 'noop',
            ]),
        ];
    }
}
