<?php
/**
 * Renders the diagnostics report and the discovery section as HTML. Every
 * value is escaped: plugin names, versions and addresses come from the site
 * and are not trusted. The one exception is the nonce field, which WordPress
 * itself builds and the admin page passes in.
 *
 * @package ScovantConnect
 */

declare(strict_types=1);

namespace Scovant\Connect\Admin;

use Scovant\Connect\Agents\AgentActions;
use Scovant\Connect\Agents\CustomerData;
use Scovant\Connect\Agents\ReadOnlyMode;
use Scovant\Connect\Content\LlmsTxt;
use Scovant\Connect\Diagnostics\CrawlFilesCheck;
use Scovant\Connect\Diagnostics\Finding;
use Scovant\Connect\Diagnostics\Host;
use Scovant\Connect\Diagnostics\McpDiscoveryCheck;
use Scovant\Connect\Discovery\McpDiscovery;
use Scovant\Connect\Link\SiteVerification;

final class ReportRenderer
{
    public const SCAN_URL = 'https://scovant.com/scan?utm_source=scovant-connect&utm_medium=wp-admin';

    /** The admin-post action every switch posts to. */
    public const SWITCH_ACTION = 'scovant_connect_mcp_discovery';

    /** Values of the form's "switch" field: which of the switches is meant. */
    public const SWITCH_DISCOVERY = 'mcp_discovery';
    public const SWITCH_LLMS      = 'llms_txt';
    public const SWITCH_AGENTS    = 'agents_read_only';
    public const SWITCH_CUSTOMER  = 'agents_no_customer_data';
    /** Not a switch: the form that stores or removes the Scovant verification code. */
    public const SWITCH_LINK      = 'site_verification';

    /** @return array<string,string> status => label */
    private static function labels(): array
    {
        return array(
            Finding::OK          => __('OK', 'scovant-connect'),
            Finding::INFO        => __('Note', 'scovant-connect'),
            Finding::ATTENTION   => __('Needs attention', 'scovant-connect'),
            Finding::NOT_CHECKED => __('Not checked', 'scovant-connect'),
        );
    }

    /**
     * The "MCP discovery file" section: what would be served, what it tells
     * the world, and the switch. A site that cannot serve the file gets the
     * reason and no switch.
     *
     * @param string $action     URL the switch form posts to.
     * @param string $nonceField Hidden nonce field, already built by WordPress.
     */
    public static function discoverySection(Host $host, string $action, string $nonceField): string
    {
        $state    = McpDiscovery::state($host);
        $blockers = McpDiscovery::blockers($host);
        $html     = '<div class="scovant-connect-discovery" data-discovery-state="' . esc_attr($state) . '">';
        $html    .= '<h2>' . esc_html(__('MCP discovery file', 'scovant-connect')) . '</h2>';

        $cannot = null;
        if (array() !== $blockers) {
            $cannot = McpDiscoveryCheck::blockerText($blockers[0]);
        } elseif ($host->hasRootFile(McpDiscoveryCheck::ROOT_FILE)) {
            $cannot = __('A file /.well-known/mcp.json already exists in the site root. The web server delivers that file, so this plugin leaves it alone.', 'scovant-connect');
        }
        if (null !== $cannot) {
            $html .= '<p>' . esc_html($cannot) . '</p>';
            // The owner's switch may still be on from before: it can always be taken back.
            if (McpDiscovery::isOn($host)) {
                $html .= '<p>' . esc_html(McpDiscoveryCheck::stillOnText()) . '</p>';
                $html .= self::switchForm($action, $nonceField, self::SWITCH_DISCOVERY, false);
            }
            return $html . '</div>';
        }

        $url = rtrim($host->homeUrl(), '/') . '/' . McpDiscovery::PATH;
        $on  = McpDiscovery::STATE_ON === $state;

        if ($on) {
            $html .= '<p>' . esc_html(__('Switched on. Open the link to confirm that your web server delivers the file: some servers handle /.well-known/ themselves and never pass the request to WordPress.', 'scovant-connect'));
            $html .= ' <a href="' . esc_url($url) . '" target="_blank" rel="noopener noreferrer">' . esc_html($url) . '</a></p>';
        } else {
            $html .= '<p>' . esc_html(__('Switched off. The MCP Adapter gives this site an MCP server, but nothing tells a client where it is. If you switch this on, the site answers at the address below with the small document shown here.', 'scovant-connect')) . '</p>';
            $html .= '<p><code>' . esc_html($url) . '</code></p>';
        }

        $html .= '<pre>' . esc_html(McpDiscovery::json($host)) . '</pre>';
        $html .= '<ul class="ul-disc">';
        $html .= '<li>' . esc_html(__('The document is public: it tells anyone that this site runs an MCP server and where.', 'scovant-connect')) . '</li>';
        $html .= '<li>' . esc_html(__('The server itself still answers only a signed-in WordPress user. The document lists no tools and opens nothing.', 'scovant-connect')) . '</li>';
        $html .= '<li>' . esc_html(__('This stores one setting in WordPress. No file is written, and switching it off removes the document at once (a visitor may see a copy for up to a minute).', 'scovant-connect')) . '</li>';
        $html .= '</ul>';

        return $html . self::switchForm($action, $nonceField, self::SWITCH_DISCOVERY, !$on) . '</div>';
    }

    /**
     * The "llms.txt" section: the exact file that would be served, what it
     * lists and leaves out, and the switch.
     *
     * @param string $action     URL the switch form posts to.
     * @param string $nonceField Hidden nonce field, already built by WordPress.
     */
    public static function llmsSection(Host $host, string $action, string $nonceField): string
    {
        $view     = LlmsTxt::view($host);
        $state    = $view['state'];
        $blockers = $view['blockers'];
        $html     = '<div class="scovant-connect-llms" data-llms-state="' . esc_attr($state) . '">';
        $html    .= '<h2>' . esc_html(__('llms.txt', 'scovant-connect')) . '</h2>';

        if (array() !== $blockers) {
            $html .= '<p>' . esc_html(CrawlFilesCheck::llmsBlockerText($blockers[0])) . '</p>';
            if ($view['on']) {
                $html .= '<p>' . esc_html(CrawlFilesCheck::llmsStillOnText()) . '</p>';
                $html .= self::switchForm($action, $nonceField, self::SWITCH_LLMS, false);
            }
            return $html . '</div>';
        }

        $url = rtrim($host->homeUrl(), '/') . '/' . LlmsTxt::PATH;
        $on  = LlmsTxt::STATE_ON === $state;

        if ($on) {
            $html .= '<p>' . esc_html(__('Switched on. Open the link to confirm that your web server delivers the file.', 'scovant-connect'));
            $html .= ' <a href="' . esc_url($url) . '" target="_blank" rel="noopener noreferrer">' . esc_html($url) . '</a></p>';
            $replaces = CrawlFilesCheck::llmsReplacesWooCommerceText($host);
            if ('' !== $replaces) {
                $html .= '<p><strong>' . esc_html($replaces) . '</strong></p>';
            }
        } else {
            $html .= '<p>' . esc_html(__('Switched off. An llms.txt is a short index of a site for AI models and agents. If you switch this on, the site answers at the address below with the document shown here.', 'scovant-connect')) . '</p>';
            $html .= '<p><code>' . esc_html($url) . '</code></p>';
            $other = CrawlFilesCheck::llmsOtherGeneratorText($host);
            if ('' !== $other) {
                $html .= '<p><strong>' . esc_html($other) . '</strong></p>';
            }
        }

        $html .= '<pre>' . esc_html($view['document']) . '</pre>';
        $html .= '<ul class="ul-disc">';
        /* translators: 1, 2, 3: number of links per section (the same number three times). */
        $html .= '<li>' . esc_html(sprintf(__('It lists titles and links only: up to %1$d pages, the %2$d newest posts and, with WooCommerce, the %3$d newest products.', 'scovant-connect'), LlmsTxt::LIMIT, LlmsTxt::LIMIT, LlmsTxt::LIMIT)) . '</li>';
        $html .= '<li>' . esc_html(__('Only what a visitor can already open is listed. Drafts, private, scheduled and password-protected items and products hidden from the catalog are left out. A page marked "noindex" in an SEO plugin is still listed if it is public.', 'scovant-connect')) . '</li>';
        $html .= '<li>' . esc_html(__('If a members-only, maintenance or "coming soon" plugin keeps visitors out of this site, do not switch this on. This plugin lets such plugins act first and reads your content as a signed-out visitor would, but it cannot recognise every way a site is closed.', 'scovant-connect')) . '</li>';
        $html .= '<li>' . esc_html(__('The document is built from your current content each time it is requested, so what you publish later appears in it and what you unpublish disappears.', 'scovant-connect')) . '</li>';
        $html .= '<li>' . esc_html(__('This stores one setting in WordPress. No file is written, and switching it off removes the document at once (a visitor may see a copy for up to five minutes).', 'scovant-connect')) . '</li>';
        $html .= '</ul>';

        return $html . self::switchForm($action, $nonceField, self::SWITCH_LLMS, !$on) . '</div>';
    }

    /** @return array<string,string> group => what it means, in the page's words */
    private static function groupLabels(): array
    {
        return array(
            AgentActions::READS          => __('Reads data', 'scovant-connect'),
            AgentActions::READS_PERSONAL => __('Reads orders and customer data', 'scovant-connect'),
            AgentActions::CHANGES        => __('Changes data', 'scovant-connect'),
            AgentActions::DELETES        => __('Deletes or overwrites data', 'scovant-connect'),
            AgentActions::UNDECLARED     => __('Not declared (treated as changing data)', 'scovant-connect'),
        );
    }

    /**
     * The "What agents can do on this site" section: every ability the MCP
     * Adapter exposes, grouped by what its author declared, and the switch
     * for read-only mode.
     *
     * @param string $action     URL the switch form posts to.
     * @param string $nonceField Hidden nonce field, already built by WordPress.
     */
    public static function agentsSection(Host $host, string $action, string $nonceField): string
    {
        $state = AgentActions::state($host);
        $on    = ReadOnlyMode::isOn($host);
        $kept  = CustomerData::isOn($host);
        $shown = AgentActions::STATE_LIST === $state ? ($on ? 'on' : 'off') : $state;
        $html  = '<div class="scovant-connect-agents" data-agents-state="' . esc_attr($shown) . '" data-customer-data="' . ($kept ? 'kept' : 'open') . '">';
        $html .= '<h2>' . esc_html(__('What agents can do on this site', 'scovant-connect')) . '</h2>';

        if (AgentActions::STATE_NO_API === $state) {
            $html .= '<p>' . esc_html(__('This WordPress version has no abilities, so there is nothing for an agent to call and nothing to restrict.', 'scovant-connect')) . '</p>';
            if ($on) {
                $html .= '<p>' . esc_html(__('Read-only mode for agents is still switched on from before. You can switch it off.', 'scovant-connect')) . '</p>';
                $html .= self::switchForm($action, $nonceField, self::SWITCH_AGENTS, false);
            }
            if ($kept) {
                $html .= '<p>' . esc_html(__('Keeping orders and customer data from agents is still switched on from before. You can switch it off.', 'scovant-connect')) . '</p>';
                $html .= self::switchForm($action, $nonceField, self::SWITCH_CUSTOMER, false);
            }
            return $html . '</div>';
        }

        if (AgentActions::STATE_NO_ADAPTER === $state) {
            $html .= '<p>' . esc_html(__('The MCP Adapter plugin is not active and no MCP server is registered at the usual address, so there is no list to show. A server that another plugin registers elsewhere is something this page cannot see. Read-only mode applies to any copy of the adapter, from the moment one is running.', 'scovant-connect')) . '</p>';
        } else {
            $rows = AgentActions::rows($host);
            if (array() === $rows) {
                $html .= '<p>' . esc_html(__('The MCP Adapter exposes no abilities on this site.', 'scovant-connect')) . '</p>';
            } else {
                $html  .= '<p>' . esc_html(__('An agent that connects through the MCP Adapter and signs in as a WordPress user can ask for the abilities below. Each ability checks that user\'s permissions itself. The middle column repeats what the ability\'s author declares about it; this plugin does not run abilities and has not verified those declarations. The adapter\'s own three tools (discover, describe, execute) are not listed; execute is judged by the ability it is asked to run.', 'scovant-connect')) . '</p>';
                $labels = self::groupLabels();
                $html  .= '<table class="widefat striped"><thead><tr>';
                $html  .= '<th scope="col">' . esc_html(__('Ability', 'scovant-connect')) . '</th>';
                $html  .= '<th scope="col">' . esc_html(__('What its author declares', 'scovant-connect')) . '</th>';
                $html  .= '<th scope="col">' . esc_html(__('With the switches as they are now', 'scovant-connect')) . '</th>';
                $html  .= '</tr></thead><tbody>';
                foreach ($rows as $row) {
                    $reads = AgentActions::READS === $row['group'] || AgentActions::READS_PERSONAL === $row['group'];
                    $refused = ($on && !$reads) || ($kept && in_array($row['name'], CustomerData::NAMES, true));
                    $html   .= '<tr data-ability="' . esc_attr($row['name']) . '" data-group="' . esc_attr($row['group']) . '"' . ($refused ? ' data-refused="1"' : '') . '>';
                    $html .= '<th scope="row">' . esc_html($row['label']) . ' <code>' . esc_html($row['name']) . '</code></th>';
                    $html .= '<td>' . esc_html($labels[$row['group']]) . '</td>';
                    $html .= '<td>' . esc_html($refused ? __('Refused for agents', 'scovant-connect') : __('Allowed', 'scovant-connect')) . '</td>';
                    $html .= '</tr>';
                }
                $html .= '</tbody></table>';
            }
        }

        $html .= '<h3>' . esc_html(__('Read-only mode for agents', 'scovant-connect')) . '</h3>';
        $html .= '<p>' . esc_html($on
            ? __('Switched on. An agent\'s call runs only if the ability is declared read-only; every other call is refused with a message that says why.', 'scovant-connect')
            : __('Switched off. If you switch this on, an agent\'s call runs only if the ability is declared read-only; every other call is refused with a message that says why.', 'scovant-connect')) . '</p>';
        $html .= '<ul class="ul-disc">';
        $html .= '<li>' . esc_html(__('An agent\'s call is one that arrives through the MCP Adapter, or on WordPress\'s Abilities REST route signed in with an application password. Editing in the WordPress admin, the checkout and WP-CLI work as before.', 'scovant-connect')) . '</li>';
        $html .= '<li>' . esc_html(__('Other ways of signing in — WooCommerce API keys, or a plugin that adds its own sign-in — are not treated as agents.', 'scovant-connect')) . '</li>';
        $html .= '<li>' . esc_html(__('The mode restricts those two paths, not the password everywhere. A client that holds the same application password can still change data through other REST routes, such as the WooCommerce REST API and WordPress\'s own content routes. To keep an agent to reading everywhere, give it a WordPress user that can only read.', 'scovant-connect')) . '</li>';
        $html .= '<li>' . esc_html(__('Reading is not restricted by this switch: an agent can still read whatever its user may read. The next switch is for orders and customer details.', 'scovant-connect')) . '</li>';
        $html .= '<li>' . esc_html(__('The mode relies on what each ability declares. An ability that declares itself read-only but changes data is not caught; one that declares nothing, and a tool that is not an ability, are refused. MCP resources and prompts follow the same rule, so one that does not declare itself read-only is refused too.', 'scovant-connect')) . '</li>';
        $html .= '<li>' . esc_html(__('This is the one switch here that changes how another plugin\'s tool behaves: while it is on, an agent that was changing data through the adapter will get refusals instead.', 'scovant-connect')) . '</li>';
        $html .= '<li>' . esc_html(__('This stores one setting in WordPress. Switching it off takes effect at once.', 'scovant-connect')) . '</li>';
        $html .= '</ul>';

        $html .= self::switchForm($action, $nonceField, self::SWITCH_AGENTS, !$on);

        $html .= '<h3>' . esc_html(__('Keep orders and customer data from agents', 'scovant-connect')) . '</h3>';
        $html .= '<p>' . esc_html($kept
            ? __('Switched on. An agent\'s call to an ability that returns orders or customer details is refused with a message that says why.', 'scovant-connect')
            : __('Switched off. If you switch this on, an agent\'s call to an ability that returns orders or customer details is refused with a message that says why.', 'scovant-connect')) . '</p>';
        $html .= '<ul class="ul-disc">';
        /* translators: %s: comma-separated ability names. */
        $html .= '<li>' . esc_html(sprintf(__('This is a list of known names, not an inspection of what an ability returns: %s. The two order writes are on it because each returns the order it changed. Any ability not on the list that returns customer data — one another plugin adds, or one a later WooCommerce adds — is not caught.', 'scovant-connect'), implode(', ', CustomerData::NAMES))) . '</li>';
        $html .= '<li>' . esc_html(__('It works on its own or together with read-only mode: an agent can be allowed to manage products while orders stay out of its reach.', 'scovant-connect')) . '</li>';
        $html .= '<li>' . esc_html(__('The same two paths as above. Orders remain readable with the same application password through the WooCommerce REST API.', 'scovant-connect')) . '</li>';
        $html .= '<li>' . esc_html(__('This stores one setting in WordPress. Switching it off takes effect at once.', 'scovant-connect')) . '</li>';
        $html .= '</ul>';

        return $html . self::switchForm($action, $nonceField, self::SWITCH_CUSTOMER, !$kept) . '</div>';
    }

    /**
     * The "Link this site to Scovant" section: paste the verification code
     * from the Scovant dashboard; while one is stored, the front page carries
     * the tag Scovant looks for.
     *
     * @param string $action     URL the form posts to.
     * @param string $nonceField Hidden nonce field, already built by WordPress.
     * @param bool   $refused    True right after a code was refused as malformed.
     */
    public static function linkSection(Host $host, string $action, string $nonceField, bool $refused): string
    {
        $tag   = trim(SiteVerification::tag($host));
        $on    = '' !== $tag;
        $https = 0 === stripos($host->homeUrl(), 'https://');
        $html  = '<div class="scovant-connect-link" data-link-state="' . ($on ? 'on' : 'off') . '"' . ($refused ? ' data-link-refused="1"' : '') . ($https ? '' : ' data-link-https="0"') . '>';
        $html .= '<h2>' . esc_html(__('Link this site to Scovant', 'scovant-connect')) . '</h2>';
        if ($refused) {
            $html .= '<p><strong>' . esc_html(__('That was not saved. Paste the tag exactly as Scovant shows it, or the code alone: 16 to 64 letters, digits, hyphens or underscores.', 'scovant-connect')) . '</strong></p>';
        }

        $home = rtrim($host->homeUrl(), '/') . '/';
        if ($on) {
            $html .= '<p>' . esc_html(__('A verification code is stored. The front page of this site now carries the tag below. Open your site in Scovant and press "Check verification"; whether it was accepted is shown there, not here.', 'scovant-connect')) . '</p>';
            $html .= '<p><code>' . esc_html($home) . '</code></p>';
            $html .= '<pre>' . esc_html($tag) . '</pre>';
        } else {
            $html .= '<p>' . esc_html(__('Optional. If you use Scovant and want to show that this site is yours, Scovant shows a verification tag on the site\'s page in its dashboard ("Add to <head>"). Paste that tag here, or the code inside it, and this plugin adds it to your front page, so you do not have to edit your theme or DNS.', 'scovant-connect')) . '</p>';
            $html .= '<p><code>' . esc_html($home) . '</code></p>';
        }

        if (!$https) {
            $html .= '<p><strong>' . esc_html(__('Scovant reads the https address of a site. This site\'s address is not https, so Scovant will not find the tag until it is.', 'scovant-connect')) . '</strong></p>';
        }
        $html .= '<ul class="ul-disc">';
        $html .= '<li>' . esc_html(__('This plugin still sends nothing. Scovant reads your front page itself, the same way any visitor could.', 'scovant-connect')) . '</li>';
        $html .= '<li>' . esc_html(__('The code is not a secret: anyone can see it in the page source, and it proves nothing without the matching Scovant workspace.', 'scovant-connect')) . '</li>';
        $html .= '<li>' . esc_html(__('Only the front page carries the tag (not its numbered pages). Scovant reads the https address of your domain without "www" and follows redirects, so that address must answer with, or redirect to, your front page. If Scovant does not find the tag, clear your page cache first.', 'scovant-connect')) . '</li>';
        $html .= '<li>' . esc_html(__('The tag does not unlock Scovant\'s authorized security checks; those require a DNS record on purpose.', 'scovant-connect')) . '</li>';
        $html .= '<li>' . esc_html(__('This stores one value in WordPress. Removing the code removes the tag at once (a page cache may keep a copy for a while).', 'scovant-connect')) . '</li>';
        $html .= '</ul>';

        $html .= '<form method="post" action="' . esc_url($action) . '">';
        $html .= '<input type="hidden" name="action" value="' . esc_attr(self::SWITCH_ACTION) . '" />';
        $html .= '<input type="hidden" name="switch" value="' . esc_attr(self::SWITCH_LINK) . '" />';
        $html .= $nonceField;
        if ($on) {
            $html .= '<input type="hidden" name="code" value="" />';
            $html .= '<button type="submit" class="button">' . esc_html(__('Remove the code', 'scovant-connect')) . '</button>';
        } else {
            $html .= '<label>' . esc_html(__('Verification tag or code', 'scovant-connect')) . ' <input type="text" name="code" class="regular-text code" maxlength="200" autocomplete="off" /></label> ';
            $html .= '<button type="submit" class="button button-primary">' . esc_html(__('Save', 'scovant-connect')) . '</button>';
        }
        return $html . '</form></div>';
    }

    /** Shown when the link section could not be built: a stored code must still be removable. */
    public static function linkFallback(string $action, string $nonceField): string
    {
        $html  = '<div class="scovant-connect-link" data-link-state="unknown">';
        $html .= '<h2>' . esc_html(__('Link this site to Scovant', 'scovant-connect')) . '</h2>';
        $html .= '<p>' . esc_html(__('This section could not be built on this site, so nothing is reported here. If a verification code is stored, you can remove it.', 'scovant-connect')) . '</p>';
        $html .= '<form method="post" action="' . esc_url($action) . '">';
        $html .= '<input type="hidden" name="action" value="' . esc_attr(self::SWITCH_ACTION) . '" />';
        $html .= '<input type="hidden" name="switch" value="' . esc_attr(self::SWITCH_LINK) . '" />';
        $html .= '<input type="hidden" name="code" value="" />' . $nonceField;
        $html .= '<button type="submit" class="button">' . esc_html(__('Remove the code', 'scovant-connect')) . '</button>';
        return $html . '</form></div>';
    }

    /**
     * Shown when the section above could not be built: whatever went wrong,
     * the owner must still be able to switch read-only mode off.
     */
    public static function agentsFallback(string $action, string $nonceField): string
    {
        $html  = '<div class="scovant-connect-agents" data-agents-state="unknown">';
        $html .= '<h2>' . esc_html(__('What agents can do on this site', 'scovant-connect')) . '</h2>';
        $html .= '<p>' . esc_html(__('This section could not be built on this site, so nothing is reported here. If read-only mode for agents is switched on, you can switch it off.', 'scovant-connect')) . '</p>';
        return $html . self::switchForm($action, $nonceField, self::SWITCH_AGENTS, false) . self::switchForm($action, $nonceField, self::SWITCH_CUSTOMER, false) . '</div>';
    }

    /** The one-button form; $which names the switch, $turnOn the direction. */
    private static function switchForm(string $action, string $nonceField, string $which, bool $turnOn): string
    {
        $html  = '<form method="post" action="' . esc_url($action) . '">';
        $html .= '<input type="hidden" name="action" value="' . esc_attr(self::SWITCH_ACTION) . '" />';
        $html .= '<input type="hidden" name="switch" value="' . esc_attr($which) . '" />';
        $html .= '<input type="hidden" name="publish" value="' . ($turnOn ? '1' : '0') . '" />';
        $html .= $nonceField;
        $html .= '<button type="submit" class="button' . ($turnOn ? ' button-primary' : '') . '">';
        $html .= esc_html($turnOn ? __('Switch on', 'scovant-connect') : __('Switch off', 'scovant-connect'));
        $html .= '</button></form>';
        return $html;
    }

    /**
     * @param Finding[] $findings
     * @param string    $discoverySection HTML from discoverySection() and llmsSection(), or empty.
     */
    public static function render(array $findings, string $discoverySection = ''): string
    {
        $labels = self::labels();

        $html  = '<div class="wrap scovant-connect">';
        $html .= '<h1>' . esc_html(__('Scovant Connect', 'scovant-connect')) . '</h1>';
        $html .= '<p>' . esc_html(__('These checks are read from this WordPress install. They are local hints: they do not show what an AI agent actually receives from your site. This plugin sends nothing to Scovant or anywhere else. It changes nothing on your site unless you use a switch below; each switch stores one setting and writes no file. Two switches publish a small document; two more make the site refuse some agent calls. The last section can add one verification tag to your front page.', 'scovant-connect')) . '</p>';
        $html .= '<table class="widefat striped"><thead><tr>';
        $html .= '<th scope="col">' . esc_html(__('Check', 'scovant-connect')) . '</th>';
        $html .= '<th scope="col">' . esc_html(__('Status', 'scovant-connect')) . '</th>';
        $html .= '<th scope="col">' . esc_html(__('What we found', 'scovant-connect')) . '</th>';
        $html .= '</tr></thead><tbody>';

        foreach ($findings as $finding) {
            $status = isset($labels[$finding->status]) ? $finding->status : Finding::NOT_CHECKED;
            $html  .= '<tr data-finding="' . esc_attr($finding->id) . '" data-status="' . esc_attr($status) . '">';
            $html  .= '<th scope="row">' . esc_html($finding->title) . '</th>';
            $html  .= '<td>' . esc_html($labels[$status]) . '</td>';
            $html  .= '<td>' . esc_html($finding->detail) . '</td>';
            $html  .= '</tr>';
        }

        $html .= '</tbody></table>';
        $html .= $discoverySection;
        $html .= '<p>' . esc_html(__('To see what an agent receives from the outside, you can run a free scan on scovant.com. The link opens scovant.com in a new tab; this plugin sends nothing by itself.', 'scovant-connect'));
        $html .= ' <a href="' . esc_url(self::SCAN_URL) . '" target="_blank" rel="noopener noreferrer">' . esc_html(__('Open scovant.com', 'scovant-connect')) . '</a></p>';
        $html .= '</div>';

        return $html;
    }
}
