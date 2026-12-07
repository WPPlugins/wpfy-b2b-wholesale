=== wpfy B2B Wholesale for WooCommerce ===
Contributors: wpfy
Tags: b2b, wholesale, quotes, net terms, trade pricing
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 1.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

B2B wholesale for WooCommerce with company accounts, negotiated pricing, quotes, bulk SKU ordering and net terms.

== Description ==

Retail WooCommerce assumes one customer, one price, one card payment. Trade does not work that way. A buyer belongs to a company; the company holds the negotiated prices, the credit limit and the people allowed to spend against it.

wpfy B2B Wholesale for WooCommerce adds that missing layer with eight free modules.

**Companies**
Customers belong to a company that holds billing and delivery addresses, a tax number, a credit limit and payment terms. People are attached with a company role — owner, buyer, approver or viewer — which is separate from their WordPress role and answers a different question. Colleagues join by invitation. What each role may do is configurable rather than fixed in code.

**Accounts and registration**
Trade applications land in a holding state: the applicant can sign in and browse, but cannot see trade prices or order until an administrator approves them. Registration fields are added to WooCommerce's own form rather than a separate one.

**Pricing**
Negotiated prices per customer, per company, per price tier, with volume breaks. Rules resolve most-specific-first and are cached. Prices can also be hidden entirely from visitors not entitled to see them, with a configurable message in place of the number. CSV import included.

**Quotes**
Request-for-quote from first click to placed order. Visitors gather items into a quote basket separate from the cart, add anything not in the catalogue as free text, and submit. Staff price it; the customer accepts or declines; an accepted quote becomes an order. Quotes expire on a schedule. Products can be marked quote-only, or quote-above-quantity.

**Bulk order pad**
A part-number grid for buyers who already know what they want. Type or paste SKUs with quantities, or upload a CSV.

**Net terms**
Buy now, pay later on account. Adds a payment method available only to companies with terms, checks the credit limit before allowing checkout, and records the drawdown. Generates invoice PDFs with gapless sequential numbering. Works with the block checkout.

**Rep ordering**
Lets a sales rep place an order as a customer company — the counter-staff workflow. Prices, quotes and credit become the customer's, and a standing banner says whose. It is deliberately not impersonation: the rep stays themselves, cannot manage the company's people or settings, and every order records who actually placed it.

**Catalogue documents**
Datasheets, certificates and price lists attached to a product, each with its own gate: anyone, signed-in customers, approved trade accounts, or named price tiers. The plugin stores these files separately from the media library and checks who can use each download link.

= Built to be extended =

Every module implements a common contract, and a disabled module adds no hooks at all rather than checking a flag in each callback. Every entity goes through a repository interface. There are 200 documented hooks — 72 actions and 128 filters — and every template under `templates/` can be overridden from a theme in the usual `yourtheme/ofb-core/` way.

The plugin's own styling is optional. Themes can turn it off in Settings or via the `ofbcore_enqueue_skin` filter. The structural CSS remains active.

= What this plugin does and does not do =

It has **no runtime third-party dependencies**, bundles no libraries, and loads nothing from a CDN.

The private uploads check makes an HTTP request to your own site to verify that the server denies access to a temporary test file. The request contains no customer data.

It creates **six database tables** for companies, company members, price rules, quotes, quote items and credit entries.

It **never removes your data when deactivated**. Deleting the plugin removes data only if you explicitly turned that on first.

== Installation ==

1. Install and activate WooCommerce 8.0 or later.
2. Install wpfy B2B Wholesale for WooCommerce from Plugins → Add New, or upload the folder to `/wp-content/plugins/`.
3. Activate it. The database tables and capabilities are created on activation.
4. Go to wpfy B2B Wholesale → Settings. Every module can be switched on or off there.

== Frequently Asked Questions ==

= Does this require WooCommerce? =

Yes. wpfy B2B Wholesale for WooCommerce requires WooCommerce.

= Is any of it paid, or limited? =

No. All eight modules are included and fully functional. There is no premium tier, no feature gate and no upsell.

= Will it work with my theme? =

The plugin ships structural CSS plus a small presentational layer. To let your theme handle the appearance, untick "Load wpfy B2B Wholesale’s own styles on the storefront" in Settings.

= Does it work with the block checkout? =

Yes. The net terms payment method registers with the block checkout as well as the classic one.

= Does it support High-Performance Order Storage? =

Yes. HPOS compatibility is declared and orders are read through WooCommerce's own APIs.

= What happens to my data if I uninstall? =

Deactivation keeps your data. Uninstall removes tables, options, capabilities and stored files only if you enabled "Delete all wpfy B2B Wholesale data when the plugin is deleted." Order records are kept either way.

= Where are catalogue documents and quote attachments stored? =

By default, they are stored under random filenames in the `ofb-core-documents` and `ofb-core-quotes` folders inside WordPress uploads. New uploads require the server to deny direct access to these folders with HTTP 403. On nginx and other servers that ignore `.htaccess`, ask your host to configure that rule before storing files. If you already have files in those folders, the same server rule also protects those files.

If an older installation used a filter to store files outside its site's uploads directory, move those files into dedicated, protected subfolders inside that site's uploads directory. Keep the stored filenames and update the directory filters to point to the new locations, or use the default folders above. Log directory overrides must also stay under the site's uploads directory.

== Screenshots ==

1. A company record in the admin: tax number, price tier, credit limit, days to pay and whether a purchase order is required.
2. Price rules: negotiated prices per customer, company or tier, with volume breaks.
3. A quote being priced by staff before it goes back to the customer.
4. The bulk order pad, matching pasted part numbers against the catalogue.
5. Catalogue documents on a product, each with its own access gate.
6. The customer's My Company screen on the storefront, showing their account and the colleagues attached to it.

== Changelog ==

= 1.1.0 =
* Changed: public name to wpfy B2B Wholesale for WooCommerce.
* Fixed: sales rep company switching from search results.
* Changed: private file and log directory overrides must stay inside the current site's uploads directory.
* Fixed: the optional storefront styling setting now hands styling to the theme. Module stylesheets are split into structure and skin.
* Fixed: the settings screen no longer renders a "could not be loaded" message above itself.
* Changed: the rep "acting for" banner keeps a minimum visibility treatment even with the skin switched off, because seeing that you are switched is a safety matter rather than a visual preference.

= 1.0.2 =
* Fixed: price tier checkboxes on the product Documents tab drew on top of one another.

= 1.0.1 =
* Fixed: the purchase order field on the block checkout showed its label over the value being typed.

= 1.0.0 =
* First public release. Hardening pass, generated hook reference, versioning policy.

== Upgrade Notice ==

= 1.1.0 =
Back up your site and deactivate the previous OFB Core or B2B Commerce for WooCommerce plugin. Install and activate wpfy B2B Wholesale for WooCommerce to reuse existing settings and records. See the FAQ for custom private storage.
