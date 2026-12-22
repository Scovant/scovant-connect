# Scovant Connect for WordPress

A free WordPress plugin that shows a site owner what AI agents can do on their site through the official MCP Adapter, and lets them keep agents to reading or keep orders and customer data away from agents. It also runs local agent-readiness checks and can serve an MCP discovery file, an llms.txt and a Scovant verification tag. Everything that changes the site is off until switched on.

It adds one page, **Tools → Scovant Connect**, visible to administrators. The page reads the WordPress install and lists what it finds:

- WordPress and PHP versions, HTTPS, permalinks
- search visibility, robots.txt, sitemap, llms.txt
- active SEO plugins (two at once can output conflicting structured data)
- WooCommerce version and "Coming soon" mode
- the WordPress Abilities API and the number of registered abilities
- the MCP Adapter plugin and its REST route
- whether an MCP discovery file can be served, and whether it is switched on
- what a connected agent can do: the abilities the MCP Adapter exposes, and how many change data

## The optional discovery file

The MCP Adapter gives a site an MCP server but does not announce where it is. The page has one switch, off by default. When an administrator switches it on, the site answers at `/.well-known/mcp.json` with a small document naming the server's address; the page shows the exact document first, and one click switches it off.

- The document is public. The server itself still answers only a signed-in WordPress user, and the document lists no tools.
- It is served only while the adapter's address is registered, on an HTTPS site whose root WordPress serves, with permalinks other than Plain. A site that cannot serve it is told why and gets no switch.
- The plugin cannot confirm that the web server delivers the file, because it makes no requests. The page says "switched on" and links the address for the owner to open.

## The optional llms.txt

A second switch, also off by default. When on, the site answers at `/llms.txt` with a Markdown index built at request time: site title and tagline, then up to 20 pages, the 20 newest posts and, with WooCommerce, the 20 newest catalog-visible products. Titles and links only.

- Only published items without a password are listed; the document's own filter checks each item again, whatever the query returned.
- Answered late in the request, after plugins that close a site to visitors, and always built as a signed-out visitor would see the content.
- Not offered when the site discourages search engines, when the store is in "Coming soon" mode, or when an `llms.txt` file already exists in the site root.
- Yoast SEO, Rank Math and All in One SEO ship an llms.txt feature of their own (off by default, seen on real installs 2026-12-03). The page names an active one and asks the owner to check the address first.

## What agents can do, and the optional read-only mode

Measured on WooCommerce 11.3.1 with MCP Adapter 0.7.2 (2026-12-04): WooCommerce itself registers eight abilities exposed over MCP — three reads (products, orders, order notes) and five that change data (create, update and delete a product; add an order note; change an order's status). So the plugin registers no ability of its own. It shows the owner what is already open and offers a way to keep agents to reading.

- The page lists every ability the adapter lets an agent ask for (the adapter's own exposure rule; its own three tools — discover, describe, execute — are not listed), grouped by the ability's declared annotations: reads, reads of orders and customer data (a fixed list of two names), changes, deletes or overwrites, not declared. The grouping repeats the author's declaration; the plugin never runs an ability.
- A third switch, off by default: read-only mode for agents. While on, an agent's call runs only if the ability is declared read-only. Through the adapter, the plugin answers the adapter's own pre-call filters (`mcp_adapter_pre_tool_call`, `mcp_adapter_pre_prompt_get`, `mcp_adapter_pre_resource_read`) with an error unless the ability behind the call declares `readonly: true` and does not declare `destructive: true` (WordPress fills an annotation the author left out with `null`, which counts as not stated). The adapter's `execute-ability` tool is judged by the ability it is asked to run.
- Fail closed while on: an unknown ability, an ability with no or malformed annotations, and a tool that is not backed by an ability are refused.
- Nothing outside the adapter is touched. The smoke test renames a product through the adapter (refused while on), then through the WooCommerce REST API and WP-CLI (both still work).
- The same rules apply on WordPress's Abilities REST route (`/wp-json/wp-abilities/v1/abilities/<name>/run`) when the request signed in with an application password — what an agent uses. The check runs on `rest_request_before_callbacks`, after WordPress has matched the route, and recognises the run route by the handler WordPress picked, so every spelling WordPress accepts (letter case, `?rest_route=`, a trailing line break) is covered; the smoke test tries them. Other ways of signing in (WooCommerce API keys, other sign-in plugins) are not treated as agents. A signed-in browser session (cookie and nonce) is not affected. Other REST routes are not touched: the same application password still edits through the WooCommerce REST API, and the smoke test pins that so the page text cannot drift from it.
- A fourth switch, off by default: keep orders and customer data from agents. On either path, a call to `woocommerce/orders-query`, `woocommerce/order-notes-query`, `woocommerce/order-add-note` or `woocommerce/order-update-status` is refused — the two order writes because each returns the order it changed, customer details included. It is a list of known names and independent of read-only mode.
- A refused tool call comes back as a tool result with `isError`; a refused resource or prompt comes back as a JSON-RPC error. The adapter runs the target ability's permission check and input validation before the plugin's filter, so a malformed call gets the adapter's own message.
- An adapter is recognised as the `mcp-adapter` plugin or as a REST route under `/mcp/`; a server another plugin registers elsewhere is not seen by the page, though the mode still applies to it.
- Limits: the mode trusts declarations; it does not restrict reads, including orders; in the adapter's source its local STDIO transport goes through the same tool handler, so the mode should apply there too, but that was not run; it was run only against the adapter's default server over HTTP.

## The optional link to Scovant

Scovant verifies that a workspace controls a site by issuing a code and looking for `<meta name="scovant-site-verification" content="…">` on the site's front page. The page has a field for it; the owner can paste the whole tag as the Scovant dashboard shows it, the DNS value, or the bare code, and only the code is kept. While a well-formed code is stored, the plugin prints the tag in the head of the front page — not its numbered pages, and nowhere else.

- No request leaves WordPress: Scovant fetches the page itself.
- A value is stored and printed only if it is 16 to 64 characters of `A–Z a–z 0–9 _ -`. Anything else is refused, and a value in the database that does not have that shape is treated as no code.
- The plugin cannot know whether Scovant accepted the code and does not claim to.

## What it does not do

- It sends nothing to Scovant or to anyone else: no telemetry, no account, no HTTP request of any kind.
- It writes no file and edits no server configuration. It stores five values — one for each switch, and the verification code if one is pasted — and nothing else.
- It does not measure what an AI agent actually receives from the site. The checks are local hints. To see the site from the outside, run a scan with [Scovant Core](https://github.com/Scovant/scovant-core) or on scovant.com.

## Requirements

- WordPress 6.5 or later (the Abilities API check reports "not included" before the WordPress version that ships it)
- PHP 7.4 or later

Tested on real installs: WordPress 6.5.5 with PHP 8.1 (stock), WordPress 7.1.5 and 7.2 with PHP 8.3 (stock, and with WooCommerce 11.3.1 and MCP Adapter 0.7.2). The smoke test runs on WordPress 7.2 by default; `SMOKE_WP_IMAGE` picks another image. The store configuration was not run on WordPress 6.5. On PHP 7.4 only the unit tests and a syntax check were run, not a full WordPress. The discovery file (0.2.0), llms.txt (0.3.0) and read-only mode (0.4.0), the verification tag (0.5.0) and the agent switches' reach (0.6.0) were run only on WordPress 7.1.5 with PHP 8.3, and not on a multisite install.

## Layout

- `scovant-connect/` — the plugin, exactly what goes into the zip
- `tests/Unit/` — PHPUnit tests of the checks, the report, the two documents, the agent list, the read-only rule, the switches and the responder
- `tests/fixtures/mcp-discovery.golden.json`, `tests/fixtures/llms.golden.txt` — the two documents for a stock shop; Scovant's own CI feeds each to Scovant Core's parser, so the plugin cannot publish a document the scanner would call invalid
- `tests/smoke/` — a smoke test on a real WordPress in Docker
- `bin/build-zip.sh` — builds the installable zip

## Development

```bash
composer install
vendor/bin/phpunit
tests/smoke/run.sh                # stock WordPress
tests/smoke/run.sh --with-store   # plus WooCommerce and the MCP Adapter
```

`.github/workflows/tests.yml` runs all of this on every pull request and once a week. The weekly run uses the newest WordPress image and then fails if WordPress has a release newer than the readme's "Tested up to" (`tests/smoke/wp-version-check.sh`), because the directory leaves such a plugin out of search: the unit tests on the runner's PHP and on PHP 7.4, both smoke tests, and the zip build. The stock smoke test also runs WordPress.org's Plugin Check and fails on any error it reports.

```bash
bin/build-zip.sh                  # build/scovant-connect-<version>.zip, the installable plugin
```

The plugin is developed in Scovant's main repository and copied here release by release, so the history here is one commit per release. Issues and pull requests are welcome; a change accepted here is applied upstream and comes back with the next copy.

The checks and the discovery document are plain classes behind the `Host` interface (`scovant-connect/includes/Diagnostics/Host.php`), so the unit tests need no WordPress. `WordPressHost`, the admin page, the switch, the request responder, the two agent guards and the head tag are the only code that talks to WordPress, and the smoke test covers them.

## License

GPL-2.0-or-later. See `LICENSE`.
