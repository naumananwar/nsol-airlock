=== NSOL Airlock – Safe AI Agents ===
Contributors: nsol
Tags: ai, mcp, ai agent, content approval, audit log
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 0.6.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Let AI agents work on your site without letting them break it. Every agent edit is staged, previewed, approved and reversible.

== Description ==

AI agents such as Claude, ChatGPT, Cursor and Elementor's Angie can now edit WordPress through MCP and the Abilities API. Usually they sign in as an administrator, and their edits go live immediately.

Airlock sits between your agents and your live site:

* **Changesets** – agent edits are staged, not saved. Nothing goes live until you approve it.
* **Review inbox** – side-by-side diffs, approve or reject each change, leave a note the agent can read and act on.
* **Preview links** – see the page with the proposed changes before approving.
* **One-click rollback** – undo a whole changeset or a single change, with conflict detection so newer human edits are never silently overwritten.
* **Agent identities** – each agent gets its own low-privilege account, credentials and policy (read only, review everything, or auto-approve new drafts; allowed post types; publish rights; change limits).
* **Server-side enforcement** – agents cannot use other plugins' write abilities to get around review. Rules run inside WordPress, so a confused or prompt-injected agent cannot talk its way past them.
* **Kill switch and rate limits** – pause every agent with one click.
* **Hash-chained audit log** – who proposed what, why, who approved it, and when.
* **WP-CLI** – `wp airlock list|show|apply|reject|rollback|agent|pause-all|verify-audit`.

= What agents can change =

* Posts, pages and other editor-based post types: title, content, excerpt, slug, status, and SEO title/description (Yoast SEO, Rank Math or SEOPress).
* Any number of agents, each with its own policy, post types and limits.

Everything above is complete and free. Nothing in this plugin is locked or time-limited.

= Extensions =

Other plugins can add change types (for example page-builder layouts or store data) through the `airlock_register` action and the `Airlock\Extensions\Handler` class. Each change type plugs into the same review queue, previews, conflict checks, rollback and audit log.

The separate NSOL Airlock Pro add-on uses this to add WooCommerce (store reports, products, coupons, orders and customer replies), Elementor layouts, navigation menus, allowlisted site settings and an agency dashboard. If Pro is removed, its pending changes stay in the review queue and are reported as "extension not active" instead of being applied.

= How agents connect =

Airlock registers its tools with the WordPress Abilities API and exposes them through the official WordPress MCP Adapter (bundled by some plugins, or installed separately). Create an agent under Airlock → Agents to get ready-made configs for Claude Desktop, Cursor, VS Code and Claude Code.

== Frequently Asked Questions ==

= Does Airlock send my content anywhere? =

No. Airlock has no external service. Your agent connects to your site; Airlock only decides what that agent may do.

= Does Airlock include an AI model? =

No. Bring any agent you like. Airlock does not resell AI tokens.

= What happens if someone edits a post after the agent proposed a change? =

Airlock detects the conflict and does not apply that change unless you choose "Apply conflicts anyway". Rollback has the same protection.

== Changelog ==

= 0.6.0 =
* Only one apply or rollback runs at a time per changeset, so a double click or two reviewers can no longer create the same post or product twice.
* Reviewing and managing are now separate permissions. Sites using the `airlock_review_capability` filter: it no longer gives access to Agents and Settings; use the new `airlock_manage_capability` filter for that. Reviewers can pause agents but not resume them.
* Extension API version 2.

= 0.5.1 =
* Renamed to NSOL Airlock (folder and text domain `nsol-airlock`). Settings, agents and history are kept; reactivate the plugin after replacing the old `airlock` folder.
* The add-on note on the Agents screen links to the NSOL Airlock Pro page.

= 0.5.0 =
* New extension API (`airlock_register`, `Airlock\Extensions\Handler`): change types, previews, review details, policy options and abilities can now be added by other plugins.
* Elementor, WooCommerce, menu and site setting changes moved to the separate Airlock Pro add-on. Existing changesets of those types keep working once the add-on is active.
* Agents screen: a short note about the add-on when Elementor or WooCommerce is in use.

= 0.4.0 =
* Navigation menus: add, rename, move and remove menu items, with previews, conflict detection and rollback.
* Site settings: allowlisted settings (site title, tagline, store notice), extendable through the airlock_option_fields filter.
* Agent policies get "menus" and "site settings" switches (off by default).

= 0.3.0 =
* WooCommerce: product and variation changes (content, prices, stock, shipping) and new draft products, with price guardrails, previews of prices and ranges, conflict detection and rollback.
* Agent policies get a WooCommerce access level (no access, content only, content plus prices and stock) and a maximum price change per proposal.

= 0.2.0 =
* Elementor: element-level editing (update widget settings, insert widgets, remove elements) with validation against Elementor controls, previews with live styles, conflict detection and rollback.
* Agent policies get an Elementor access level: no access, edit widgets, or edit/add/remove.

= 0.1.0 =
* First development release: changesets, review inbox, previews, rollback, agent identities and policies, kill switch, audit log, WP-CLI.
