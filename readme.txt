=== DK Campaigns for Collaborator ===
Contributors: douglaskarr
Tags: dashboard, revenue, campaigns, publisher, analytics
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.2.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Collaborator.pro revenue dashboard and Campaigns list, with confirmed accept, reject, and submit actions, using your own API key.

== Description ==

DK Campaigns for Collaborator is an independent plugin by DK New Media and is not affiliated with, endorsed by, or supported by Collaborator (collaborator.pro). Collaborator is a trademark of its owner. Data comes from the Collaborator API using your own API key.

The plugin adds a **DK Campaigns for Collaborator** widget to the WordPress dashboard and a **DK Campaigns for Collaborator** admin menu with two screens:

* **Campaigns:** every deal on the Collaborator account, in a searchable, sortable list with views, filters, a per-page screen option, CSV export, and a Sync now button.
* **Settings:** your API key, connection status, account role, API quota, and sync details.

The widget charts **Posted** revenue (Collaborator status code `complete`) for Today, Week, Month, Year, or All Time, and lists new requests. Click a request or a campaign row to read its details.

= Deal actions (accept, reject, submit) =

Administrators (the `manage_options` capability) can act on a deal from a Campaigns row action or the deal details dialog:

* **Accept** a deal whose status is New.
* **Reject** a deal that is New or In work. You choose a reason from Collaborator's list, and add a note (up to 200 characters) when the reason is Other.
* **Submit** the published article for a deal that is In work or in Rework. You enter the published URL, plus the announcement URL when the deal includes an announcement, plus the article title and HTML when you write the article yourself. The plugin can prefill these from a matching WordPress post. It never publishes or edits posts.

Every action opens a confirm screen first. It shows the deal and what will happen, and nothing is sent until you tick the confirmation box and submit the form (protected by a nonce). There are no bulk actions, and nothing runs from cron. Each attempt, with its result, is recorded in a **Deal action log** on the Settings screen. The log never stores your API key or the article HTML.

Deals are stored in a custom table on your site. The plugin refreshes them hourly and runs a full resync once a week. It backs off automatically if Collaborator returns HTTP 429, using the Retry-After header. Browsing the Campaigns screen does not make API requests.

Until you save an API key:

* The widget and the Campaigns screen show a notice with a link to Settings.
* No request is sent to Collaborator.
* Hourly refresh and full resync do nothing.

= Privacy and external services =

This plugin connects to **collaborator.pro** (the Collaborator API v2 at https://collaborator.pro/api/v2/public) only after an administrator saves an API key, or when the key is defined in wp-config.php.

What is sent:

* The API key, in the `X-Api-Key` request header.
* Request parameters for read-only GET requests: page, per_page, and language on `GET /deal/list-owner`, language on `GET /me/capabilities`, and language on `GET /dictionary/deal-reject-reasons`.
* When an administrator confirms a deal action, one `POST /deal/action-owner` request with a JSON body: the deal ID and the action, plus the reject reason (and note), or the published URL, announcement URL, article title, and article HTML for a submit. It also carries an `Idempotency-Key` header (a random UUID) so a retry after a timeout cannot apply twice.

Nothing else from your WordPress site (posts, users, or comments) is sent. The plugin never creates or deletes a deal, and it never uses Collaborator's customer endpoint.

Read requests happen when an administrator tests the connection, clicks Sync now or Run a full resync, opens a reject form, or when WP-Cron runs the hourly refresh or the weekly full resync. A write is sent only when an administrator confirms one deal action; no write is ever sent from cron, in bulk, or automatically. The plugin allows at most 20 writes per minute and backs off on HTTP 429 and 503 (Retry-After).

The API key is stored in your WordPress database in an option that is not autoloaded, or in wp-config.php, and is never shown in full on a settings page or written to a log. Collaborator's API documentation says: "Copy the key from the API settings page and keep it secret - anyone who has it can act on your account."

Collaborator's terms and privacy policy apply:

* Terms of Use: https://collaborator.pro/terms-of-use
* Privacy Policy: https://collaborator.pro/privacy-policy

Built by [DK New Media](https://dknewmedia.com/?utm_source=wordpress.org&utm_medium=plugin&utm_campaign=dk-campaigns-for-collaborator&utm_content=readme-author). Visit [Martech Zone](https://martech.zone/?utm_source=wordpress.org&utm_medium=plugin&utm_campaign=dk-campaigns-for-collaborator&utm_content=readme-docs) for updates on this plugin and other marketing tools.

== Installation ==

= 1. Install the plugin =

Install and activate the plugin from **Plugins → Add New**, or upload the `dk-campaigns-for-collaborator` folder to `/wp-content/plugins/`. Then go to **DK Campaigns for Collaborator → Settings**.

= 2. Add your API key =

1. Sign in to Collaborator (https://collaborator.pro/) and open your account's API settings.
2. Copy the API key. Collaborator's documentation says: "Copy the key from the API settings page and keep it secret - anyone who has it can act on your account."
3. Paste the key on **DK Campaigns for Collaborator → Settings** and click **Save key**.
4. Click **Test connection and refresh deals**.

The dashboard widget shows deals for the current site (the host of your WordPress home URL, with and without www). The Campaigns screen shows every site on the account.

To keep the key out of the database, add this line to wp-config.php, above the "That's all, stop editing!" line:

    define( 'DKNM_COLLAB_API_KEY', 'your-api-key' );

When that constant is defined, the Settings field is locked.

== Frequently Asked Questions ==

= Is this an official Collaborator plugin? =

No. DK Campaigns for Collaborator is an independent plugin by DK New Media. It is not affiliated with, endorsed by, or supported by Collaborator. Collaborator is a trademark of its owner.

= Does the plugin change anything on my Collaborator account? =

Only when an administrator confirms it. The plugin can accept, reject, or submit a deal, one at a time, after a confirm screen. It cannot create, edit, or delete anything else; for everything else, use collaborator.pro.

= Who can accept, reject, or submit a deal? =

Only users with the `manage_options` capability (administrators). Each action is nonce-protected and recorded in the Deal action log under Settings.

= What if the connection drops while a deal action is sent? =

The plugin shows that the result is unknown and keeps the same request key on the form. Sending the same form again is safe: Collaborator treats a repeat of the same key as the same request. Use Sync now to check the deal's status.

= Why does the widget show no deals after I save a key? =

The first sync runs in the background and can take a few minutes on a large account. The widget and Settings show an "Importing…" message until it finishes. You can also click **Test connection and refresh deals** or **Run a full resync**.

= Why does the widget omit deals I can see on Campaigns? =

The widget is limited to this WordPress site's domain (the host of home_url, with and without www). Campaigns lists every site on the Collaborator account. You can filter Campaigns by site, or use the `dknm_collab_sites` filter to change which domains the widget includes.

= Can I keep the API key out of the database? =

Yes. Define `DKNM_COLLAB_API_KEY` in wp-config.php as shown under Installation. The legacy `MTZ_COLLABORATOR_API_KEY` constant is still honored if the new constant is not set.

= What happens if I uninstall the plugin? =

Uninstalling (on every site, on a multisite network) drops the deals table, removes the API key, the deal action log, and other settings, clears cron events, transients, and user meta, and also removes leftover data from the earlier MTZ Collaborator Dashboard plugin if it is still present. It does not change anything on your Collaborator account.

= I used to run MTZ Collaborator Dashboard. Will my data move over? =

Yes. On first load the plugin copies the old API key, sync state, and deals table to the new names, then removes the old copies. Existing `mtzcd_*` filters still run as deprecated aliases.

== Screenshots ==

1. Settings before an API key is saved: the key field, the secrecy note, and the independent-plugin disclaimer.
2. The Campaigns screen when no API key is saved: the notice and a link to Settings.
3. The dashboard widget when no API key is saved: the notice and a link to Settings.
4. The dashboard widget with sample data: posted revenue and new requests.
5. A deal details dialog opened from the sample-data widget.

== Changelog ==

= 1.2.1 =
* Moved settings-page CSS and JS into enqueued asset files, loaded only on the Settings screen.
* Moved the Settings screen's inline style attributes into the settings stylesheet.

= 1.2.0 =
* Ready for the WordPress.org plugin directory: removed the Plugin URI header, and the author link and the Martech Zone mention carry UTM tags.
* Tested up to WordPress 7.2.
* Every database query now goes through one prepared, audited helper (no string-built SQL), with the filter counts cached.
* Uninstall now covers multisite (every site), the Campaigns screen's hidden-column setting, and uses prepared queries.
* Adds suggested privacy policy text (Settings > Privacy > Policy Guide).
* Adds a PHPUnit test suite (mocked HTTP only) and CI on PHP 7.4 and 8.3, with every GitHub Action pinned to a commit.
* Documented every class and function; fixes for the WordPress Coding Standards.
* No change to what the plugin sends to Collaborator.

= 1.1.0 =
* New: accept, reject, and submit deals from Campaigns or the deal dialog (POST /deal/action-owner), each behind a confirm screen, a nonce, and the manage_options capability.
* New: Deal action log on the Settings screen (no API key, no article HTML).
* New: Idempotency-Key on every write, reused when you resend after a timeout; handling for HTTP 409, 422, 429, and 503 (Retry-After); a limit of 20 writes per minute.
* New: reject reasons loaded from Collaborator's dictionary; submit fields can be prefilled from a matching WordPress post.
* Uninstall also removes the action log and the new transients.

= 1.0.0 =
* First public release.
* Read-only Collaborator API v2 integration (GET /deal/list-owner and GET /me/capabilities).
* Dashboard widget for Posted revenue and new requests.
* Campaigns list table with views, filters, search, sort, CSV export, and Sync now.
* Settings for the API key (never shown in full after it is saved), connection, account, quota, and sync.
* Hourly refresh, weekly full resync, and 429 back-off.
* One-time migration from MTZ Collaborator Dashboard (`mtzcd_*`).

== Upgrade Notice ==

= 1.2.1 =
Loads the Settings screen's CSS and JavaScript the standard WordPress way. No change to features or to what is sent to Collaborator.

= 1.2.0 =
Maintenance release: cleaner database queries, a fuller uninstall, privacy policy text, and tests. No change to what is sent to Collaborator.

= 1.1.0 =
Adds confirmed accept, reject, and submit actions for administrators. Nothing is sent to Collaborator unless you confirm an action.

= 1.0.0 =
First public release. Sites that used MTZ Collaborator Dashboard will have their API key and deals migrated automatically.
