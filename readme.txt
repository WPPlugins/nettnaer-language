=== NettNær Language ===
Contributors: theblackadder
Tags: translation, multilingual, language
Requires at least: 7.1
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 0.8.35
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Translate public website text through NettNær, keeping images and layout. A paid service subscription is required for new machine translations.

== Description ==
NettNær Language connects WordPress to NettNær's separately operated translation service. Installable plugin code is provided under GPLv2 or later. New machine translations require a paid NettNær subscription; there is no free character allowance. The external service performs translation processing and manages character usage. Saved translations, local manual editing and export remain available without an active subscription.

Only missing texts are submitted. Machine translations are saved as editable drafts unless an administrator separately enables automatic publication. Manual edits and existing approvals are protected. Reviewed text is substituted using the WordPress HTML API, preserving original tags, images, layout and scripts. Untranslated or changed text remains in the source language. The language switcher supports top, bottom and shortcode-only placement: [nettnaer_languages].

This release supports public pages, posts and a dynamic homepage set to show the latest posts on a single WordPress site. The homepage reuses approved article text and lets editors approve fixed headings, category names and menu labels separately. It preserves your theme and images while replacing reviewed text. English and Norwegian administration text is included. WooCommerce, translated URLs, multilingual search indexing and network-wide multisite activation are not supported in this release.

== External service ==
The service is operated by NETTNÆR STENSVOLD, trading as NettNær, organisation number 939 045 449. Account, plans and support: https://konto.xn--nettnr-tua.no/
Default secure connection address: https://konto.xn--nettnr-tua.no/nnl-service/onboarding.php

Terms: https://konto.xn--nettnr-tua.no/wp-admin/admin-post.php?action=nnl_legal_document&document=terms.html&view=1&nnlang=en
Privacy: https://konto.xn--nettnr-tua.no/wp-admin/admin-post.php?action=nnl_legal_document&document=privacy.html&view=1&nnlang=en
Data processing agreement: https://konto.xn--nettnr-tua.no/wp-admin/admin-post.php?action=nnl_legal_document&document=databehandleravtale.md&view=1&nnlang=en

The service privacy notice describes current providers, subprocessors, processing locations, central retention and support. The current service uses Microsoft Azure Translator through its Europe endpoint. Provider keys are held by NettNær and are not installed on customer websites. The plugin does not select or call translation providers directly. Provider changes must be reflected in the service documentation before use.

== Installation ==
1. Back up WordPress and export translations if upgrading an existing installation.
2. Install the plugin and open Languages.
3. Open your NettNær account, choose a subscription and obtain a connection code.
4. Read the service/privacy information, paste the code and explicitly approve connection. WordPress verifies website ownership over HTTPS and stores the resulting encrypted customer token.
5. Check the connection, choose source/target languages, and select a public page or post.
6. Read page texts, start translation, review drafts and approve them. Automatic translation and automatic publication are separate administrator choices.

OpenSSL is required for token storage. WordPress cron runs local background work and cleanup. On low-traffic sites, configure reliable WordPress cron through the host. The hosted service has its own worker. Keep source-language page scans anonymous and publicly accessible over HTTPS.

For ordinary upgrades, keep the configured service address and connection. A legacy encrypted token is locally rebound to its already configured address without an HTTP request. Thereafter a token is authenticated against its complete canonical HTTPS address. Changing the host or path requires a new connection/code or a fresh token; a blank token field cannot carry the saved key to a different URL. A disabled or mismatched connection makes no authenticated service request.

Disconnect removes the saved local token and disables automatic processing. It does not cancel billing, centrally revoke copied tokens or stop already accepted server jobs. Manage billing in your NettNær account and contact support for service-side deletion/revocation.

== Data sent and local storage ==
No service request is made until an administrator configures and authorizes the connection. Ownership activation sends the short-lived connection code, website address, random verification proof and proof URL to the configured HTTPS onboarding endpoint.

Translation requests send selected public text segments, page title as context, source/target languages, request/job identifiers and the website address to NettNær. A customer token is sent in an Authorization header. Connection/usage checks send the website address, operation and relevant job reference. NettNær forwards translation text to its documented provider.

Page scanning fetches the site's public HTML anonymously without forwarding visitor login cookies. The complete HTML is parsed locally; only extracted text is sent to the translation service. Public comments, names, navigation and footer text may be included. Publication does not mean text contains no personal information. Exclude unsuitable regions using translate="no", the notranslate class or data-nnl-ignore, and establish a lawful basis for the content you process. Forms, scripts/styles, code, technical metadata and selected nontext regions are excluded. Images and whole HTML documents are not sent to the service by this plugin.

The local WordPress database stores original texts, translations, editor user IDs, edit times, source hashes, revisions, sections and background job state. Unfinished job state can contain plaintext source segments. The connection token is encrypted using a key derived from WordPress salts and bound to its service address. Administrators who possess the database and configuration can decrypt it. The plugin adds suggested text to WordPress' Privacy Policy Guide; website owners must adapt it to their own practices.

== Request cache ==
Repeated dictionary reads use PHP memory only during the current request. This cache is cleared on translation-table writes and transaction boundaries. No translation cache is written to a persistent object-cache backend. Editors, approval snapshots, worker leases and cleanup read current database state.

== Retention and controlled deletion ==
Ordinary updates and deactivation retain translations. Inactive text copies remain available for history until an administrator chooses deletion. Moving a page to trash keeps its translation data. Permanent deletion removes that page's local translations, jobs and automatic queue entry; if a worker is busy, cleanup retries through WordPress cron.

Completed/cancelled job records discard source payloads when saved and expire after seven days via daily WordPress cron. Legacy terminal jobs receive a fresh seven-day grace period when first checked. Queued/paused jobs are retained for safe follow-up so an uncertain paid request is not silently recreated.

Languages > Privacy and local data provides three explicit administrator actions, protected by permission and nonce checks, an acknowledgement and typing DELETE:
- Unused text copies only: remove inactive segments and keep active translations/connection.
- All local job data: remove job state and automatic queue, disconnect the service and disable automatic translation/publication; keep translations.
- All local translations and job data: also remove translated/source segment rows, legacy translation rows and local section/scan metadata. Language and presentation settings remain.

Deleting local data cannot be undone within the plugin. Export before deleting if needed. New translation after deletion may use paid characters again. Local deletion does not delete hosted-service/account/payment records, backups or visitors' browser storage, and does not cancel a subscription. Short-lived ownership/activation transients expire within ten minutes; messages/health caches have their own short expiry. Backups follow the website owner's retention policy. Contact NettNær about central erasure and token revocation. Full integration with WordPress' per-user personal-data export/erase tools is not included in this build.

== Optional browser memory ==
No analytics or language cookies are added. Optional most-used-language sorting stores language counts only in the visitor's localStorage after an explicit choice, off by default. It expires after 30 days from that choice and is removed on a subsequent visit. Uncheck the switcher checkbox or clear site data to delete it. Counts are not sent to NettNær. Without permission, the normal language order remains.

== Cache, SEO and limits ==
Exclude nnlang URLs from full-page/CDN caching. Headers cannot control a cache that serves before WordPress runs. Search indexing can be enabled per site for published articles with approved title and body translations. Use Include existing completed translations to apply the same rule to earlier articles. Articles with dynamic content or shortcodes can still be reviewed individually. Eligible versions get their own canonical URL, reciprocal hreflang links and entries in the WordPress core post sitemap. Translated slugs are outside this release. Inline text boundaries can split context; JavaScript-generated text is unsupported. Other-page links may return to the source language. Review translation quality for consequential content.

== Frequently Asked Questions ==

= Do I need a paid subscription? =
Yes, for new machine translations. The plugin code is GPL-licensed. Existing saved translations, local manual editing and JSON export remain available when your subscription ends. Cancelling a subscription does not delete the site's translations.

= Will visitors see unreviewed translations? =
Machine translations are drafts by default. An authorized editor approves them. Automatic publication is a separate administrator choice. Review important information before publication.

= Does this release translate WooCommerce or make translations searchable? =
Reviewed translations of public posts can opt in to search indexing with canonical and hreflang metadata. Other query-language variants remain noindex. WooCommerce flows, translated slugs and language sitemaps are outside the supported feature set.

= How do I place the language switcher? =
Choose top of page, below content or shortcode-only. Insert [nettnaer_languages] in a shortcode block for manual placement. If a theme does not call wp_body_open, use below-content or shortcode placement. Menu flags are not included.

= Why is a translation job waiting? =
Check the saved connection, available allowance and WordPress cron. Jobs may pause when a result is uncertain; inspect the job details before creating another request. Do not delete a waiting job just to retry a paid request. Contact support if it cannot be resolved.

= How do I undo an update? =
Back up the database and plugin files before updating, and export translations. If an update fails, restore the matching database and plugin backup. A plugin-file rollback alone is not a substitute for a database backup. Ordinary deactivation keeps saved translations; controlled deletion is a separate explicit action.

= Where can I get help? =
Open https://konto.xn--nettnr-tua.no/ or contact post@nettnær.no. Include your plugin, WordPress and PHP versions and a description of the issue. Do not send connection codes, secret tokens, payment card information or full database copies.

== Changelog ==

= 0.8.35 =
* Include complete translations of articles with standard WordPress headings in automatic search indexing.

= 0.8.34 =
* Integrated canonical URLs, indexing controls and translated article entries into Yoast SEO and Rank Math sitemaps.

= 0.8.33 =
* Add automatic search indexing eligibility for complete public article translations, with a separate action to include existing articles.
* Include eligible translated article URLs in the WordPress core post sitemap.

= 0.8.32 =
* Preserve photographer credits and Creative Commons license links in The Daily North image credits. Read article text again to translate captions separately from credits.
* Existing indexing settings are retained. Reviewed variants get their own canonical and reciprocal hreflang.

= 0.8.31 =
* Preserve the selected language when redirecting an old WordPress post slug.

= 0.8.30 =
* Add per-post, per-language search indexing review with canonical and reciprocal hreflang metadata. Regenerate approval after source or translated text changes.

= 0.8.29 =
* Queue translation jobs for fixed text on the dynamic homepage, including during the automatic refresh.

= 0.8.28 =
* Show total usable characters separately from the included allowance and purchased extras.

= 0.8.27 =
* Included WordPress comment form labels, instructions and the submit caption in article translations.

= 0.8.26 =
* Prioritized recently queued content and kept background translation jobs from blocking the rest of the automatic scan queue.

= 0.8.25 =
* Added a distinct plugin prefix and an automatic upgrade for existing translation tables, settings, post metadata and queued jobs.

= 0.8.24 =
* Corrected the author website, validated service URLs before use and switched translated pages to the WordPress template output filter.

= 0.8.23 =
* Share reviewed masthead, menu and category labels across the homepage, articles and category archives. Preserve the chosen language on category links.

= 0.8.22 =
* Include masthead, edition and section descriptions in the dynamic homepage editor.

= 0.8.21 =
* Translate dynamic homepages and reuse published article card translations.
= 0.8.20 =
Prepared the first stable distribution: updated service and privacy information, endpoint-bound encrypted connections, controlled local deletion and retention, safer SQL and HTML output, English/Norwegian gettext support, strict form validation, request-only dictionary caching, and readable switcher links on dark themes.

= 0.8.10-alpha1 =
Customer onboarding, connection/usage overview, language search and optional 30-day device-only language memory.

== Upgrade Notice ==
= 0.8.20 =
Back up WordPress and export translations. Your saved connection and approved translations are retained. Changing the service address requires a fresh connection. Review automatic translation/publication settings and exclude nnlang URLs from page caching.
