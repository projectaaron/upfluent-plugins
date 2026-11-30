# UpFluent plugins

Free WordPress plugins for the Fluent suite (FluentCart, FluentCRM and friends) by [UpFluent](https://upfluent.io/).

Every plugin is free, with all its features. Each one lives in its own folder under `plugins/`, and every release has a ready-to-install zip on [Releases](../../releases). **All plugins are provided as is, without warranty, and you use them at your own risk: see [No warranty](#no-warranty).**

## Plugins

| Plugin | Version | What it does |
|---|---|---|
| [Custom Meta Fields for FluentCart](#custom-meta-fields-for-fluentcart) | 1.1.4 | Custom fields for FluentCart (Fluent Cart) products, shown anywhere with a shortcode, plus GTIN and MPN per variation and a brand for Google. |
| [Order Sync for ShipFusion and FluentCart](#order-sync-for-shipfusion-and-fluentcart) | 1.0.0 | Send paid FluentCart orders to your ShipFusion warehouse and get tracking and stock back automatically. |
| [Recent Posts SmartCodes for FluentCRM](#recent-posts-smartcodes-for-fluentcrm) | 2.0.0 | Insert your latest WordPress blog posts into FluentCRM emails, filtered by category, with one SmartCode. |
| [Shopify to FluentCart Migrator](#shopify-to-fluentcart-migrator) | 1.0.0 | Move your Shopify products into FluentCart: export the CSV, upload it, review the list, publish. Free. |
| [Upsell & Cross-Sell for FluentCart](#upsell--cross-sell-for-fluentcart) | 2.0.0 | Upsells, cross-sells and frequently bought together bundles for FluentCart (Fluent Cart), plus volume discounts, add-ons and post-purchase offers. |

### Custom Meta Fields for FluentCart

Custom Meta Fields for FluentCart adds custom product fields to FluentCart (also written Fluent Cart), the WordPress eCommerce plugin, plus GTIN, EAN, UPC, ISBN and MPN per variation and a brand per product for Google Shopping. Define a field once and it appears on every FluentCart product edit page, in a Custom Meta Fields card in the editor sidebar, saved with FluentCart's own Update button. It also adds your own questions and file uploads to the FluentCart checkout. Every feature is free.

| | |
|---|---|
| Version | 1.1.4 |
| Requires | FluentCart (active) |
| WordPress | 5.9 or later (tested up to 7.2) |
| PHP | 7.4 or later |
| License | GPLv2 or later |

- Download: [Releases](../../releases?q=custom-meta-fields-for-fluentcart&expanded=true) (zip `custom-meta-fields-for-fluentcart.zip`)
- Product page: <https://upfluent.io/fluentcart-custom-meta-fields/>
- Documentation: [plugins/custom-meta-fields-for-fluentcart/README.md](plugins/custom-meta-fields-for-fluentcart/README.md)
- Changelog and FAQ: [plugins/custom-meta-fields-for-fluentcart/readme.txt](plugins/custom-meta-fields-for-fluentcart/readme.txt)
- Source: [plugins/custom-meta-fields-for-fluentcart/](plugins/custom-meta-fields-for-fluentcart/)

What's new in 1.1.4:

* New "Get updates" card at the top of the plugin's screen: a link to sign up on upfluent.io for an email when a new UpFluent plugin or a big update ships. The plugin sends nothing itself; only administrators see the card.

### Order Sync for ShipFusion and FluentCart

Order Sync for ShipFusion and FluentCart connects your FluentCart store to your ShipFusion fulfillment warehouse. Paid orders go to the warehouse on their own. When the warehouse ships, the tracking number appears on the order as a FluentCart shipment, and the customer gets FluentCart's shipment email with the tracking link. Stock levels from the warehouse are copied into your products.

| | |
|---|---|
| Version | 1.0.0 |
| Requires | FluentCart (active) |
| WordPress | 6.7 or later (tested up to 7.1) |
| PHP | 7.4 or later |
| License | GPLv2 or later |

- Download: [Releases](../../releases?q=order-sync-for-shipfusion-and-fluentcart&expanded=true) (zip `order-sync-for-shipfusion-and-fluentcart.zip`)
- Product page: <https://upfluent.io/order-sync-for-shipfusion-and-fluentcart/>
- Documentation: [plugins/order-sync-for-shipfusion-and-fluentcart/README.md](plugins/order-sync-for-shipfusion-and-fluentcart/README.md)
- Changelog and FAQ: [plugins/order-sync-for-shipfusion-and-fluentcart/readme.txt](plugins/order-sync-for-shipfusion-and-fluentcart/readme.txt)
- Source: [plugins/order-sync-for-shipfusion-and-fluentcart/](plugins/order-sync-for-shipfusion-and-fluentcart/)

What's new in 1.0.0:

* First release on WordPress.org. Replaces the private "FluentCart ShipFusion" plugin.
* Tracking is recorded as FluentCart shipments, so customers see it in FluentCart's shipment email and their account.
* Refunded items are no longer shipped, address changes reach the warehouse, and test-mode orders are never sent.
* A new ShipFusion screen shows what needs your attention, with Retry and email alerts.

### Recent Posts SmartCodes for FluentCRM

Adds a **Recent Posts** group to the FluentCRM SmartCode dropdown. Drop your latest posts, or the full text of the newest post in a category, into any campaign, sequence, recurring campaign or automation email.

| | |
|---|---|
| Version | 2.0.0 |
| Requires | FluentCRM (active) |
| WordPress | 5.0 or later (tested up to 7.1) |
| PHP | 7.4 or later |
| License | GPLv2 or later |

- Download: [Releases](../../releases?q=recent-posts-smartcodes-for-fluentcrm&expanded=true) (zip `recent-posts-smartcodes-for-fluentcrm.zip`)
- Product page: <https://upfluent.io/fluentcrm-recent-posts/>
- Documentation: [plugins/recent-posts-smartcodes-for-fluentcrm/README.md](plugins/recent-posts-smartcodes-for-fluentcrm/README.md)
- Changelog and FAQ: [plugins/recent-posts-smartcodes-for-fluentcrm/readme.txt](plugins/recent-posts-smartcodes-for-fluentcrm/readme.txt)
- Source: [plugins/recent-posts-smartcodes-for-fluentcrm/](plugins/recent-posts-smartcodes-for-fluentcrm/)

What's new in 2.0.0:

* Generic `upfluent_` rewrite. Category suffix on every SmartCode, button options, `latest_url`, `latest_slug`, `[upfluent_button]`, filters for every output.

### Shopify to FluentCart Migrator

Shopify to FluentCart Migrator brings your Shopify catalog into FluentCart in three steps, with a review screen in between so nothing lands in your store until you say so.

| | |
|---|---|
| Version | 1.0.0 |
| Requires | FluentCart (active) |
| WordPress | 5.9 or later (tested up to 7.1) |
| PHP | 7.4 or later |
| License | GPLv2 or later |

- Download: [Releases](../../releases?q=shopify-to-fluentcart-migrator&expanded=true) (zip `shopify-to-fluentcart-migrator.zip`)
- Documentation: [plugins/shopify-to-fluentcart-migrator/README.md](plugins/shopify-to-fluentcart-migrator/README.md)
- Changelog and FAQ: [plugins/shopify-to-fluentcart-migrator/readme.txt](plugins/shopify-to-fluentcart-migrator/readme.txt)
- Source: [plugins/shopify-to-fluentcart-migrator/](plugins/shopify-to-fluentcart-migrator/)

What's new in 1.0.0:

* First release. Tested with FluentCart 1.6.6 and 1.7.0 on WordPress 7.1.

### Upsell & Cross-Sell for FluentCart

Upsell & Cross-Sell for FluentCart turns one-item orders into bigger ones. It adds offers to [FluentCart](https://fluentcart.com/?by=272) (also written Fluent Cart) stores: frequently bought together bundles, cross-sells, product add-ons, volume discounts and post-purchase offers. Pick the products that show an offer and the products it suggests, set a discount, and the offer appears on those product pages through FluentCart's own hooks. No template editing, no page builder. Every feature is free.

| | |
|---|---|
| Version | 2.0.0 |
| Requires | FluentCart (active) |
| WordPress | 6.5 or later (tested up to 7.1) |
| PHP | 7.4 or later |
| License | GPLv2 or later |

- Download: [Releases](../../releases?q=upsell-cross-sell-for-fluentcart&expanded=true) (zip `upsell-cross-sell-for-fluentcart.zip`)
- Changelog and FAQ: [plugins/upsell-cross-sell-for-fluentcart/readme.txt](plugins/upsell-cross-sell-for-fluentcart/readme.txt)
- Source: [plugins/upsell-cross-sell-for-fluentcart/](plugins/upsell-cross-sell-for-fluentcart/)

What's new in 2.0.0:

* New name for the plugin folder and slug: `upsell-cross-sell-for-fluentcart` (it was `fluentcart-upsell`), ready for WordPress.org. Offers, settings and statistics stay as they are.
* Switching from the old copy: install and activate this version, then deactivate the old "fluentcart-upsell" copy (this version waits, with a notice, until you do). Delete the old copy from the Plugins screen only after this one is active; while the new folder is installed, the old copy's uninstall keeps your offers and statistics.
* Needs WordPress 6.5 or newer. FluentCart is listed as a required plugin.
* The shortcode is now `[upfluent_ups_offers]`. `[fluentcart_upsell]` keeps working, and a page with either shortcode no longer shows the raw tag when FluentCart is switched off.
* The "FluentCart is missing" notice is shown to administrators only and can be translated.
* Default offer titles and button texts follow the site language: a title or button text left blank shows the default in the shopper's language. Texts already saved stay as they are.
* An Offers link on the plugin's row in the Plugins screen.
* The once-per-hour impression count keys on a salted hash of the visitor's IP address.
* Developers: the template filter is now `upfluent_ups_widget_template`; `fcu_widget_template` still runs after it.
* If your theme loads its own copies of the offer templates, replace them with copies of the 2.0.0 templates: copies made from older templates stop the page from loading.

## Installing

1. Download the plugin's zip from [Releases](../../releases).
2. In WordPress, go to **Plugins → Add New → Upload Plugin**, choose the zip and click **Install Now**, then **Activate**.
3. Make sure the Fluent plugin it works with is installed and active.

Back up your site first, and try new plugins and updates on a staging site before your live store.

## Support and contributing

Report bugs and request features in [Issues](../../issues). Pull requests are welcome: this repository is updated automatically from each release, so accepted changes ship in the plugin's next version. More help: [upfluent.io](https://upfluent.io/).

## No warranty

These plugins are free software, provided "as is", without warranty of any kind, express or implied, including but not limited to the warranties of merchantability, fitness for a particular purpose and non-infringement. **You install and use them at your own risk.** In no event shall UpFluent or the authors be liable for any claim, damages, data loss or other liability, whether in an action of contract, tort or otherwise, arising from, out of or in connection with the plugins or their use. Each plugin is licensed under the GNU General Public License, version 2 or later; see its `readme.txt` and license for the full terms.
