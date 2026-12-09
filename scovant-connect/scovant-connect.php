<?php
/**
 * Plugin Name:       Scovant Connect
 * Plugin URI:        https://scovant.com/open-source
 * Description:       See and limit what AI agents can do on this site through the MCP Adapter (read-only mode, orders kept from agents), with local agent-readiness checks, an optional MCP discovery file, llms.txt and Scovant verification tag. Sends nothing anywhere; changes nothing unless you switch it on.
 * Version:           0.6.2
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

define('SCOVANT_CONNECT_VERSION', '0.6.2');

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
