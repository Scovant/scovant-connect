=== Scovant Connect ===
Contributors: scovant
Tags: ai agents, mcp, abilities, woocommerce, permissions
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.6.3
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

See and limit what AI agents can do on your site through the MCP Adapter: read-only mode, orders kept from agents, agent-readiness checks.

== Description ==

WordPress's Abilities API and the official MCP Adapter plugin let AI agents act on a site, not just read it. A current WooCommerce already exposes abilities that create, update and delete products and change orders to an agent that signs in as a user allowed to run them. Scovant Connect shows the site owner what a connected agent can do through the MCP Adapter, and lets them keep agents to reading, or keep orders and customer data away from agents, with one switch each.

Everything happens on one page, Tools → Scovant Connect:

* What agents can do: every ability the MCP Adapter exposes, grouped by what its author declares (reads, changes, deletions; WooCommerce's order reads are marked as reading customer data), and what is refused with the switches as they are now.
* Read-only mode for agents, and a switch that keeps orders and customer data from agents. Both off until you switch them on.
* Local checks of how ready the site is for agents: WordPress and PHP versions, HTTPS, permalinks, search visibility, robots.txt, sitemap, llms.txt, conflicting SEO plugins, WooCommerce "Coming soon" mode, the Abilities API and the MCP Adapter.
* Also optional: an MCP discovery file that tells agents where the site's MCP server is, a generated llms.txt for sites that have none, and a verification tag for Scovant.

= What agents can do, and the agent switches =

With the MCP Adapter active, an agent that signs in as a WordPress user can ask for the site's abilities. A current WooCommerce registers abilities that read products and orders and abilities that create, update and delete products and change orders. The page lists every ability the adapter lets an agent ask for and what its author declares about it: reads data, changes data, or deletes or overwrites data.

Read-only mode is a switch, off by default. While it is on, an agent's call runs only if the ability is declared read-only; every other call is refused with a message that says why. An agent's call is one that arrives through the MCP Adapter, or on WordPress's Abilities REST route signed in with an application password.

A second switch, also off by default, keeps orders and customer data from agents: an agent's call to an ability known to return orders or customer details is refused. It works on its own or together with read-only mode.

* Editing in the WordPress admin, the checkout and WP-CLI work as before. A signed-in browser session is never treated as an agent.
* The switches restrict those two paths, not the password everywhere. A client that holds the same application password can still read and change data through other REST routes, such as the WooCommerce REST API. To keep an agent to reading everywhere, give it a WordPress user that can only read.
* The customer-data switch is a list of known ability names, not an inspection of what an ability returns: WooCommerce's order query and order notes, and its two order writes (adding a note, changing a status), because each returns the order it changed. An ability not on the list that returns customer data is not caught.
* Other ways of signing in — WooCommerce API keys, or a plugin that adds its own sign-in — are not treated as agents.
* Read-only mode does not restrict reading; the customer-data switch is for that.
* The mode relies on what each ability declares. An ability that declares itself read-only but changes data is not caught. An ability that declares nothing, and a tool that is not an ability, are refused. MCP resources and prompts follow the same rule.
* These are the switches that change how another plugin's tool behaves: an agent that was changing data, or reading orders, gets refusals instead.
* The plugin registers no ability of its own and never runs one.

= MCP discovery file =

The MCP Adapter plugin gives a site an MCP server but does not announce where it is. When you switch the discovery file on, your site answers at `/.well-known/mcp.json` with a small document that names the server's address. The page shows the exact document before you switch it on, and one click switches it off again.

* The document is public: it tells anyone that the site runs an MCP server and where.
* The server itself still answers only a signed-in WordPress user. The document lists no tools.
* The file is offered only while the MCP Adapter's address really exists, on an HTTPS site whose root WordPress serves, with a permalinks structure other than Plain.
* Not tested on multisite.
* The plugin cannot check that your web server delivers the file, because it makes no requests. Open the link on the page to see for yourself.

= Link to Scovant =

Optional, and only useful if you use Scovant (scovant.com). To show that a site is yours, Scovant gives you a verification code and then looks for it in a tag on your front page. Paste the tag as Scovant shows it, or the code inside it, on the plugin's page and the plugin adds the tag for you, so you do not have to edit your theme or DNS:

`<meta name="scovant-site-verification" content="your code" />`

* The plugin still sends nothing. Scovant reads your front page itself, as any visitor could.
* Only the front page carries the tag (not its numbered pages), and only while a code is stored. Removing the code removes the tag.
* Scovant reads the https address of your domain, so the site must be served over https.
* The code is not a secret, and only a well-formed code (16 to 64 letters, digits, hyphens or underscores) is ever stored or printed.
* The plugin cannot tell whether Scovant accepted the code; your Scovant dashboard shows that.

= llms.txt =

An llms.txt is a short index of a site for AI models and agents. When you switch it on, your site answers at `/llms.txt` with a Markdown document: the site title and tagline, then links to up to 20 pages, the 20 newest posts and, with WooCommerce, the 20 newest products. The page shows the exact document before you switch it on.

* Only what a visitor can already open is listed. Drafts, private, scheduled and password-protected items and products hidden from the catalog are left out. Titles and links only, no excerpts.
* The document is built from your current content each time it is requested: what you publish later appears, what you unpublish disappears.
* It is not offered on a site that asks search engines not to index it, on a store in "Coming soon" mode, or when an llms.txt file already exists in the site root.
* WooCommerce 11.4 and later serves an llms.txt of its own by default while the store is open. The page says so before you switch this one on: if you do, this one answers and WooCommerce's is no longer served; switching it off returns to WooCommerce's.
* Yoast SEO, Rank Math and All in One SEO can produce an llms.txt of their own. If one of them is active, the page names it and asks you to check `/llms.txt` first. If you switch this one on, this one answers.
* If a members-only, maintenance or "coming soon" plugin keeps visitors out of your site, do not switch this on. The plugin lets such plugins act first and reads your content as a signed-out visitor would, but it cannot recognise every way a site is closed.
* Products that your shop hides when they are out of stock are left out.
* A page marked "noindex" in an SEO plugin is still listed if it is public. Multilingual plugins are not handled: one file, in the site's default language.

What this version does not do:

* It sends nothing to Scovant or to anyone else. There is no telemetry and no account.
* It makes no HTTP requests, not even to your own site.
* It writes no file and edits no server configuration.
* It adds nothing to your pages, except the one verification tag on the front page if you paste a code.
* It stores at most five values in your database — one for each switch, and the verification code if you paste one — and only after you use them. Uninstalling the plugin removes them.
* It does not measure what an AI agent actually receives from your site. The checks are local hints.

The page carries one ordinary link to scovant.com, where you can run a scan from the outside if you choose to. Following it is your decision; the plugin does not call it.

== Installation ==

1. Upload the `scovant-connect` folder to `/wp-content/plugins/`, or install the zip from Plugins → Add New → Upload Plugin.
2. Activate the plugin.
3. Open Tools → Scovant Connect.

== Frequently Asked Questions ==

= Who can see the page? =

Administrators only (the `manage_options` capability).

= Does it need WooCommerce? =

No. The WooCommerce checks appear only when WooCommerce is active.

= Does it publish an MCP discovery file or an llms.txt? =

Each of them, only if you switch it on.

= Does it stop agents from changing my shop? =

Only if you switch read-only mode on, and only for calls made through the MCP Adapter or, with an application password, WordPress's Abilities REST route. The same application password still works on other REST routes, such as the WooCommerce REST API.

= What will a scanner see after I switch the discovery file on? =

That the site declares an MCP server which requires sign-in. A scanner without credentials cannot list its tools. A scanner may also note that the server offers no OAuth metadata; that is expected, because the MCP Adapter signs users in with WordPress Application Passwords.

= I switched it on but the address returns "not found". =

Some web servers answer `/.well-known/` addresses themselves and never pass them to WordPress. The plugin does not change server configuration; ask your host to pass that address to WordPress.

== Screenshots ==

1. What agents can do: every ability the MCP Adapter lets an agent ask for, what its author declares about it, and whether an agent's call runs with the switches as they are now. Here both agent switches are on.
2. The two agent switches, read-only mode and keeping orders and customer data from agents. Both are off until you switch them on.
3. Local checks of how ready the site is for AI agents, read from the WordPress install.

== Changelog ==

= 0.6.3 =
* WooCommerce 11.4 and later serves its own llms.txt. The page now says so, and warns that switching this plugin's llms.txt on replaces WooCommerce's.
* The llms.txt check no longer says "There is no llms.txt" when another plugin may already serve one.

= 0.6.2 =
* Tested with WordPress 7.2.
* Fixed: on WordPress 7.2 a verification tag pasted as Scovant shows it was refused.

= 0.6.1 =
* Request data is read one field at a time and sanitized where it is read.
* The description leads with what agents can do on the site.

= 0.6.0 =
* Read-only mode for agents now also covers WordPress's Abilities REST route for requests made with an application password.
* New optional switch: keep orders and customer data from agents.

= 0.5.0 =
* Optional link to Scovant: paste a verification code and the front page carries the tag Scovant looks for.

= 0.4.0 =
* A list of what connected agents can do, and an optional read-only mode for agents, off by default.

= 0.3.0 =
* Optional llms.txt at /llms.txt, generated from published content, off by default.

= 0.2.0 =
* Optional MCP discovery file at /.well-known/mcp.json, off by default.

= 0.1.0 =
* First version: the read-only diagnostics page.
