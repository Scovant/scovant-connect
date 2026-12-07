<?php
// Run by `wp eval-file`: act as the subscriber "reader" with their real session
// cookie. With one argument, print a switch nonce valid for that session; with
// two, say whether the given nonce is valid for it.
list($name, $value) = explode('=', $args[0], 2);
$_COOKIE[$name]     = urldecode($value);
wp_set_current_user(get_user_by('login', 'reader')->ID);
if (isset($args[1])) {
    echo wp_verify_nonce($args[1], 'scovant_connect_mcp_discovery') ? 'valid' : 'invalid';
} else {
    echo wp_create_nonce('scovant_connect_mcp_discovery');
}
