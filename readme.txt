=== ctrlweb Site Portrait ===
Contributors: ctrlwebinc
Tags: hosting, site health, system info, migration, server
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.2.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Let any compatible service you choose securely read a technical portrait of your site (versions, server, database, content) to recommend hosting.

== Description ==

Choosing the right hosting means knowing your site: WordPress and PHP versions, plugins and themes, database size, number of posts and media files, server memory and CPU, caches in place… ctrlweb Site Portrait lets **a service that you choose** (typically a hosting provider or an agency) read that information securely, without giving it an administrator account.

* **Off by default.** Nothing happens and nothing is sent until you enter the address of a service and approve the connection.
* **Any compatible service.** The plugin is not tied to any company, including its author. It implements Site Portrait, an open protocol documented in `docs/PROTOCOL.md` (included in the plugin), so anyone can build a compatible service.
* **You choose what is shared.** Seven categories (WordPress core, plugins, themes, server, database, content volumes, user counts) can be ticked or unticked at any time.
* **Read-only and minimised.** The service can never change your site. The plugin never shares passwords, keys, `wp-config.php` values, user names or email addresses, post content, server file-system paths, the database prefix or server IP addresses. The only file locations it can share are those of the optional PHP error counts, relative to the plugin or theme folder (see below).
* **Optional PHP error counts.** Off by default. Once connected, you can allow the connected service, and only that one, to also read how many PHP warnings, errors, fatal errors and deprecations the site had today and yesterday, grouped by location and by plugin or theme.
* **No password to leak.** Instead of a password, the site and the service exchange public keys. Every request is signed (HTTP Message Signatures, RFC 9421, with Ed25519) and can only be used once. Even a copy of your database does not let anyone impersonate the service.
* **Transparent.** An access log shows every request (date, IP address, categories). Optional IP allow-list, rate limiting, one-click disconnection and key rotation.
* **Multisite ready.** On a network, a super admin connects the whole network from the Network Admin.

= How it works =

1. In **Settings → Site Portrait**, enter the address given by the service (for example `https://service.example`).
2. The plugin reads the service description (`/.well-known/site-portrait`) and shows you its name, privacy policy and the data it asks for. Tick the categories you agree to share.
3. Click **Connect**: you are sent to the service to sign in and approve, then back to your dashboard.
4. The service can now request the portrait. You can change the categories or disconnect at any time.

= PHP error counts (optional) =

In **Settings → Site Portrait**, while a service is connected, the box "Also send the PHP error counts to …" is unchecked by default. When you check it:

* The site starts counting its PHP errors from that moment: warnings, errors, fatal errors and uncaught exceptions, and, separately, deprecations (PHP deprecations and WordPress deprecation notices such as "function X is deprecated"). Notices and errors silenced with `@` or excluded by `error_reporting` are not counted.
* The counts of today and yesterday (UTC) are added to the **plugins** category, so the service only receives them if that category is also ticked.
* For each group of identical errors, the service receives: the level, the error type (for example `E_WARNING` or an exception class), the file **relative to its plugin or theme folder** (or to the WordPress folder for core files), the line, the plugin or theme and its current version, a keyed hash of the message, the number of occurrences and the first and last times. It also receives the number of critical and recommended items of the last Site Health check, as WordPress stored it.
* The service never receives error messages, stack traces, server file-system paths, URLs, user data, IP addresses or SQL queries. Messages are hashed on the site with a random key that never leaves it.
* Only the connected service you checked the box for receives the counts. Unchecking the box, disconnecting or connecting another service stops the counting and deletes the counts.
* The plugin only observes errors: it never changes `error_reporting`, `display_errors` or `WP_DEBUG`, never hides an error and never writes to the PHP error log. Other error handlers keep working.

Known limits: errors that happen before this plugin is loaded (for example in must-use plugins while they load) or outside PHP (web server, PHP-FPM, time-outs) are not counted, and `debug.log` is not read. At most 200 distinct groups are kept per day (totals keep growing beyond). The plugin or theme version is the one installed when the service reads the counts. On a multisite network, errors are counted for the whole installation.

= For developers =

The full protocol (discovery, pairing, request signatures, endpoints, errors, JSON schemas and test vectors) is in `docs/PROTOCOL.md` and `docs/schema/`. The filter `site_portrait_scope_data` lets other plugins add data to a category.

= Licenses =

The plugin code is licensed under the GPL, version 2 or later (GPL-2.0-or-later). The protocol specification and JSON schemas in `docs/` are licensed under Creative Commons Attribution 4.0 (CC-BY-4.0), so that anyone can implement a compatible service.

== External services ==

This plugin connects your site to **one external service chosen and entered by the site administrator**. No service is built in, and the plugin never contacts any server until an administrator enters a service address and asks to look it up.

What is sent, to whom and when:

* **When the administrator clicks "Look up service":** the site requests `https://<service>/.well-known/site-portrait` to display the service name, privacy policy and requested data. Only a standard HTTP request is sent (it includes your site address in the User-Agent).
* **When the administrator clicks "Connect" and approves on the service:** the administrator's browser is sent to the service's authorization page with your site address, site name, the categories ticked and a public key. The site then sends the service, server to server, the authorization code, its public key, the addresses of its Site Portrait API endpoints, the plugin version, the platform (WordPress version and, when detected, the Composer-based setup such as Bedrock) and the categories granted.
* **While connected:** the service may request the portrait. The site only answers signed requests and only returns the categories you ticked (see the Description for what each contains). On a multisite network, the list of site addresses is also available to the service.
* **Only if the administrator checked "Also send the PHP error counts":** the plugins category also contains the PHP error counts of today and yesterday, with file locations relative to each plugin or theme folder and a hash of each message (see "PHP error counts" above). Error messages, stack traces and server paths are never sent.
* **When the administrator clicks "Disconnect" or deletes the plugin:** the site notifies the service that the connection ended (site address and connection identifier).

The service's own terms of use and privacy policy apply to the data it receives. Their addresses are shown before you connect and on the settings page.

== Frequently Asked Questions ==

= Can the service change my site? =

No. The API is read-only. The only thing a service can do besides reading is end the connection.

= What if someone steals my database? =

The site only stores the service's public key, which cannot be used to send requests. The site's own private key is also stored; it only allows signing answers as your site and can be replaced from the settings page (Generate a new site key) or by disconnecting.

= Why not use an application password? =

An application password gives a service every permission of the user who created it, and it can be reused by anyone who obtains it. This plugin gives read access to the chosen categories only, with signed, single-use requests.

= My site is on localhost or uses HTTP. =

HTTPS is required. For local development only, define `SITE_PORTRAIT_DEV_MODE` as `true` with a `local` or `development` environment type and a `.test`, `.localhost` or loopback host.

= How do I build a compatible service? =

Read `docs/PROTOCOL.md`. It lists what a service must implement, with examples and test vectors.

== Changelog ==

= 1.2.0 =
* Optional PHP error counts, off by default: once allowed for the connected service, the site counts its PHP warnings, errors, fatal errors, uncaught exceptions and deprecations (WordPress deprecation notices included), and adds the counts of today and yesterday to the plugins category, with the plugin or theme concerned and the last Site Health result. Error messages, stack traces and server paths are never sent. Unchecking the option or disconnecting deletes the counts.

= 1.1.0 =
* WP Defender compatibility: its user enumeration protection no longer blocks portrait reads that include the user counts. The refusal is lifted for this plugin's signed routes only, and the setting (on by default) appears while WP Defender is active.
* Portrait schema 1.1.0: a new `platform` member gives the WordPress version and, when detected, the Composer-based setup (Bedrock, Radicle, WordPlate, WP Starter or plain Composer) and Acorn. No file path, `.env` value or network request is involved.
* The protocol specification now covers other platforms (for example Laravel) and ships its test vectors as JSON (`docs/test-vectors.json`). Existing services keep working unchanged.
* Tested up to WordPress 7.2.

= 1.0.0 =
* First version: discovery, pairing with PKCE and Ed25519 keys, signed REST API, seven data categories, access log, IP allow-list, rate limiting, key rotation, multisite network mode.
