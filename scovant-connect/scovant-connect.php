<?php
/**
 * Plugin Name:       Scovant Connect
 * Plugin URI:        https://scovant.com/open-source
 * Description:       Local checks of how ready this WordPress site is for AI agents, with an optional MCP discovery file, an optional llms.txt, optional limits on what agents may do and an optional Scovant verification tag. Sends nothing anywhere; changes nothing unless you switch one of them on.
 * Version:           0.6.0
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Author:            Scovant
 * Author URI:        https://scovant.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       scovant-connect
 *
 * @package ScovantConnect
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

define('SCOVANT_CONNECT_VERSION', '0.6.0');

spl_autoload_register(
    static function (string $class): void {
        $prefix = 'Scovant\\Connect\\';
        if (0 !== strpos($class, $prefix)) {
            return;
        }
        $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
        if (1 !== preg_match('#^[A-Za-z0-9/]+$#', $relative)) {
            return;
        }
        $file = __DIR__ . '/includes/' . $relative . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
);

\Scovant\Connect\Discovery\Publisher::register();
\Scovant\Connect\Agents\Guard::register();
\Scovant\Connect\Agents\RestGuard::register();
\Scovant\Connect\Link\HeadTag::register();

if (is_admin()) {
    \Scovant\Connect\Admin\DiagnosticsPage::register();
    \Scovant\Connect\Admin\DiscoverySwitch::register();
}
