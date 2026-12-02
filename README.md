# UpFluent plugins

Free WordPress plugins for the Fluent suite (FluentCart, FluentCRM and friends) by [UpFluent](https://upfluent.io/).

Every plugin is free, with all its features. Each one lives in its own folder under `plugins/`, and every release has a ready-to-install zip on [Releases](../../releases). **All plugins are provided as is, without warranty, and you use them at your own risk: see [No warranty](#no-warranty).**

## Plugins

| Plugin | Version | What it does |
|---|---|---|
| [Custom Meta Fields for FluentCart](#custom-meta-fields-for-fluentcart) | 1.1.7 | Custom fields for FluentCart (Fluent Cart) products, shown anywhere with a shortcode, plus GTIN and MPN per variation and a brand for Google. |
| [Order Sync for ShipFusion and FluentCart](#order-sync-for-shipfusion-and-fluentcart) | 1.0.1 | Send paid FluentCart orders to your ShipFusion warehouse and get tracking and stock back automatically. |
| [Recent Posts SmartCodes for FluentCRM](#recent-posts-smartcodes-for-fluentcrm) | 2.0.0 | Insert your latest WordPress blog posts into FluentCRM emails, filtered by category, with one SmartCode. |
| [Shopify to FluentCart Migrator](#shopify-to-fluentcart-migrator) | 1.0.1 | Move your Shopify products into FluentCart: export the CSV, upload it, review the list, publish. Free. |
| [UpFluent 3PL Connector for ShipFusion and FluentCart](#upfluent-3pl-connector-for-shipfusion-and-fluentcart) | 1.1.0 | Send paid FluentCart orders to your ShipFusion warehouse and get tracking and stock back automatically. |
| [Upsell & Cross-Sell for FluentCart](#upsell--cross-sell-for-fluentcart) | 2.0.1 | Upsells, cross-sells and frequently bought together bundles for FluentCart (Fluent Cart), plus volume discounts, add-ons and post-purchase offers. |

### Custom Meta Fields for FluentCart

Custom Meta Fields for FluentCart adds custom product fields to FluentCart (also written Fluent Cart), the WordPress eCommerce plugin, plus GTIN, EAN, UPC, ISBN and MPN per variation and a brand per product for Google Shopping. Define a field once and it appears on every FluentCart product edit page, in a Custom Meta Fields card in the editor sidebar, saved with FluentCart's own Update button. It also adds your own questions and file uploads to the FluentCart checkout. Every feature is free.

| | |
|---|---|
| Version | 1.1.7 |
| Requires | FluentCart (active) |
| WordPress | 5.9 or later (tested up to 7.2) |
| PHP | 7.4 or later |
| License | GPLv2 or later |

- Download: [Releases](../../releases?q=custom-meta-fields-for-fluentcart&expanded=true) (zip `custom-meta-fields-for-fluentcart.zip`)
- Product page: <https://upfluent.io/fluentcart-custom-meta-fields/>
- Documentation: [plugins/custom-meta-fields-for-fluentcart/README.md](plugins/custom-meta-fields-for-fluentcart/README.md)
- Changelog and FAQ: [plugins/custom-meta-fields-for-fluentcart/readme.txt](plugins/custom-meta-fields-for-fluentcart/readme.txt)
- Source: [plugins/custom-meta-fields-for-fluentcart/](plugins/custom-meta-fields-for-fluentcart/)

What's new in 1.1.7:

* With FluentHub's unified view on, the Custom Fields screen opens inside FluentHub again, like the other FluentCart add-ons, instead of the plain WordPress admin.
* Inside FluentHub, Custom Fields is highlighted in the Commerce menu while you are on it.
* FluentCart's top menu bar (Dashboard, Orders, Products and more) now shows above the Custom Fields screen, as on FluentCart's own screens.

### Order Sync for ShipFusion and FluentCart

Order Sync for ShipFusion and FluentCart connects your FluentCart store to your ShipFusion fulfillment warehouse. Paid orders go to the warehouse on their own. When the warehouse ships, the tracking number appears on the order as a FluentCart shipment, and the customer gets FluentCart's shipment email with the tracking link. Stock levels from the warehouse are copied into your products.

| | |
|---|---|
| Version | 1.0.1 |
| Requires | FluentCart (active) |
| WordPress | 6.7 or later (tested up to 7.1) |
| PHP | 7.4 or later |
| License | GPLv2 or later |

- Download: [Releases](../../releases?q=order-sync-for-shipfusion-and-fluentcart&expanded=true) (zip `order-sync-for-shipfusion-and-fluentcart.zip`)
- Product page: <https://upfluent.io/order-sync-for-shipfusion-and-fluentcart/>
- Documentation: [plugins/order-sync-for-shipfusion-and-fluentcart/README.md](plugins/order-sync-for-shipfusion-and-fluentcart/README.md)
- Changelog and FAQ: [plugins/order-sync-for-shipfusion-and-fluentcart/readme.txt](plugins/order-sync-for-shipfusion-and-fluentcart/readme.txt)
- Source: [plugins/order-sync-for-shipfusion-and-fluentcart/](plugins/order-sync-for-shipfusion-and-fluentcart/)

What's new in 1.0.1:

* New "Get updates" card at the top of the plugin's screen: a link to sign up on upfluent.io for an email when a new UpFluent plugin or a big update ships. The plugin sends nothing itself; only administrators see the card.
* The readme now states that the plugin is independent of ShipFusion and FluentCart.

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
| Version | 1.0.1 |
| Requires | FluentCart (active) |
| WordPress | 5.9 or later (tested up to 7.1) |
| PHP | 7.4 or later |
| License | GPLv2 or later |

- Download: [Releases](../../releases?q=shopify-to-fluentcart-migrator&expanded=true) (zip `shopify-to-fluentcart-migrator.zip`)
- Documentation: [plugins/shopify-to-fluentcart-migrator/README.md](plugins/shopify-to-fluentcart-migrator/README.md)
- Changelog and FAQ: [plugins/shopify-to-fluentcart-migrator/readme.txt](plugins/shopify-to-fluentcart-migrator/readme.txt)
- Source: [plugins/shopify-to-fluentcart-migrator/](plugins/shopify-to-fluentcart-migrator/)

What's new in 1.0.1:

* New "Get updates" card at the top of the plugin's screen: a link to sign up on upfluent.io for an email when a new UpFluent plugin or a big update ships. The plugin sends nothing itself; only administrators see the card.
* Passes the WordPress.org Plugin Check with no errors (safer file handling during imports).
* Clearer wording in the links to other UpFluent plugins.

### UpFluent 3PL Connector for ShipFusion and FluentCart

UpFluent 3PL Connector for ShipFusion and FluentCart connects your FluentCart store to your ShipFusion fulfillment warehouse. Paid orders go to the warehouse on their own. When the warehouse ships, the tracking number appears on the order as a FluentCart shipment, and the customer gets FluentCart's shipment email with the tracking link. Stock levels from the warehouse are copied into your products.

| | |
|---|---|
| Version | 1.1.0 |
| Requires | FluentCart (active) |
| WordPress | 6.7 or later (tested up to 7.1) |
| PHP | 7.4 or later |
| License | GPLv2 or later |

- Download: [Releases](../../releases?q=upfluent-3pl-connector-for-shipfusion-and-fluentcart&expanded=true) (zip `upfluent-3pl-connector-for-shipfusion-and-fluentcart.zip`)
- Product page: <https://upfluent.io/order-sync-for-shipfusion-and-fluentcart/>
- Documentation: [plugins/upfluent-3pl-connector-for-shipfusion-and-fluentcart/README.md](plugins/upfluent-3pl-connector-for-shipfusion-and-fluentcart/README.md)
- Changelog and FAQ: [plugins/upfluent-3pl-connector-for-shipfusion-and-fluentcart/readme.txt](plugins/upfluent-3pl-connector-for-shipfusion-and-fluentcart/readme.txt)
- Source: [plugins/upfluent-3pl-connector-for-shipfusion-and-fluentcart/](plugins/upfluent-3pl-connector-for-shipfusion-and-fluentcart/)

What's new in 1.1.0:

* Bundles made in FluentCart go to ShipFusion as the items inside them, so nothing needs setting up in ShipFusion; a bundle whose SKU ShipFusion has as a product (a kit) still goes as that SKU.
* Only the products ShipFusion stocks are sent: a "ShipFusion" shipping class is created and kept matching your ShipFusion inventory. Other products are never sent, tracked or stock-synced; a bundle's stocked parts still go.
* A "How it works" guide on the ShipFusion screen.
* With FluentCart Pro's Advanced Inventory on, stock changes from ShipFusion are written to its stock adjustment history.
* Works with the free FluentCart; FluentCart Pro is not needed.
* The ShipFusion screen has FluentCart's top bar and look, follows FluentCart's light and dark mode, and is listed under FluentCart's Plugin Addons.
* New name: UpFluent 3PL Connector for ShipFusion and FluentCart (was Order Sync for ShipFusion and FluentCart). If you had the old copy, deactivate it, activate this one, and remove the old folder without using Delete, which would remove your settings.
* The "Get updates" card was removed.

### Upsell & Cross-Sell for FluentCart

Upsell & Cross-Sell for FluentCart turns one-item orders into bigger ones. It adds offers to [FluentCart](https://fluentcart.com/?by=272) (also written Fluent Cart) stores: frequently bought together bundles, cross-sells, product add-ons, volume discounts and post-purchase offers. Pick the products that show an offer and the products it suggests, set a discount, and the offer appears on those product pages through FluentCart's own hooks. No template editing, no page builder. Every feature is free.

| | |
|---|---|
| Version | 2.0.1 |
| Requires | FluentCart (active) |
| WordPress | 6.5 or later (tested up to 7.1) |
| PHP | 7.4 or later |
| License | GPLv2 or later |

- Download: [Releases](../../releases?q=upsell-cross-sell-for-fluentcart&expanded=true) (zip `upsell-cross-sell-for-fluentcart.zip`)
- Changelog and FAQ: [plugins/upsell-cross-sell-for-fluentcart/readme.txt](plugins/upsell-cross-sell-for-fluentcart/readme.txt)
- Source: [plugins/upsell-cross-sell-for-fluentcart/](plugins/upsell-cross-sell-for-fluentcart/)

What's new in 2.0.1:

* New "Get updates" card at the top of the plugin's screen: a link to sign up on upfluent.io for an email when a new UpFluent plugin or a big update ships. The plugin sends nothing itself; only administrators see the card.

## Installing

1. Download the plugin's zip from [Releases](../../releases).
2. In WordPress, go to **Plugins → Add New → Upload Plugin**, choose the zip and click **Install Now**, then **Activate**.
3. Make sure the Fluent plugin it works with is installed and active.

Back up your site first, and try new plugins and updates on a staging site before your live store.

## Support and contributing

Report bugs and request features in [Issues](../../issues). Pull requests are welcome: this repository is updated automatically from each release, so accepted changes ship in the plugin's next version. More help: [upfluent.io](https://upfluent.io/).

## No warranty

These plugins are free software, provided "as is", without warranty of any kind, express or implied, including but not limited to the warranties of merchantability, fitness for a particular purpose and non-infringement. **You install and use them at your own risk.** In no event shall UpFluent or the authors be liable for any claim, damages, data loss or other liability, whether in an action of contract, tort or otherwise, arising from, out of or in connection with the plugins or their use. Each plugin is licensed under the GNU General Public License, version 2 or later; see its `readme.txt` and license for the full terms.
