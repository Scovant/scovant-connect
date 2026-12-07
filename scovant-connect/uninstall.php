<?php
/**
 * Uninstall. The plugin stores five values — whether the discovery file,
 * the llms.txt and the two agent switches are on, and a Scovant verification
 * code if one was pasted — and no tables or files. Removing the plugin
 * removes all five.
 *
 * @package ScovantConnect
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

delete_option('scovant_connect_publish_mcp_discovery');
delete_option('scovant_connect_publish_llms_txt');
delete_option('scovant_connect_agents_read_only');
delete_option('scovant_connect_site_verification');
delete_option('scovant_connect_agents_no_customer_data');
