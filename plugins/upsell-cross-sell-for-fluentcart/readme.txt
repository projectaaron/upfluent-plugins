=== Upsell & Cross-Sell for FluentCart ===
Contributors: projectaaron
Tags: fluentcart, fluent cart, upsell, cross-sell, frequently bought together
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 2.0.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Upsells, cross-sells and frequently bought together bundles for FluentCart (Fluent Cart), plus volume discounts, add-ons and post-purchase offers.

== Description ==

Upsell & Cross-Sell for FluentCart turns one-item orders into bigger ones. It adds offers to [FluentCart](https://fluentcart.com/?by=272) (also written Fluent Cart) stores: frequently bought together bundles, cross-sells, product add-ons, volume discounts and post-purchase offers. Pick the products that show an offer and the products it suggests, set a discount, and the offer appears on those product pages through FluentCart's own hooks. No template editing, no page builder. Every feature is free.

= Who it is for =

* FluentCart stores that want a higher average order without custom code.
* Stores whose products sell together: books in a series, a refill with a device, a case with a phone.
* Stores that sell by quantity and want price breaks or "Buy 2, get 1 free".
* Stores moving to FluentCart from a platform where they used an upsell app, and want the same offers.

= Offer types =

* **Frequently bought together:** a checkbox bundle beside the product being viewed; one button adds the selection at a bundle discount. Stacked rows or an Amazon-style layout.
* **Cross-sell:** a "You may also like" row of products with an Add button on each.
* **Product add-on:** a "Goes well with" checklist; ticking adds to the cart, unticking removes.
* **Volume discount:** quantity tiers or Buy X get Y on one product, priced on the server.
* **Post-purchase:** an offer below the thank-you receipt with its own headline, bullets, accept and decline buttons and a countdown.

= Targeting and pricing =

* Show an offer on all products, on the products you choose, or on whole collections.
* Percentage or fixed discounts. A fixed bundle discount is shared across the bundle, so one item claimed on its own is charged its share, never made free. You choose whether the amount is given once for the whole bundle or for each complete set.
* Bundle rules: require an added product before any discount, and choose whether the product being viewed is discounted too.
* A cap on how many units are discounted, and "only if the trigger product is in the cart".
* Badges, countdowns, discount labels, quantity pickers, preselected items and "hide products already in the cart". After a countdown ends the offer stays away for the number of days you set.
* Discounts follow the cart: if the shopper removes the product that earned a discount, the other items return to their normal price.
* Products already in the cart are shown as "In your cart" instead of being added twice.

= Design =

* Three styles: Minimal, Glass, or Adopt theme, which takes its borders, corners and buttons from FluentCart and your theme.
* Width: fill the space the offer is placed in, or a fixed width aligned left, centre or right.
* Margin and padding for the whole offer, the title, badge, countdown, each product and the buttons.
* Around forty colour and type settings, all shown in a live preview with your real products while you edit.
* Sized for phones.

= Placement =

* **Product page:** automatically, below the product description or below the Add to Cart buttons.
* **Custom placement:** only where you put the offer's shortcode, `[upfluent_ups_offers id="123"]`, in a page, a product template or a widget.
* **Post-purchase:** below the receipt on the thank-you page.

= Built into FluentCart =

* The offer screens use FluentCart's own menu bar, colours and dark mode, under FluentCart → More → Upsell Offers and in the FluentHub portal.
* Prices are formatted by FluentCart in your store currency, and every charge is recalculated on the server, never taken from the browser.
* Discounted cart lines carry FluentCart's own promotion data: coupons skip them and the cart shows the original price struck through.
* Works with full-page caching.

= Analytics =

Impressions (counted when the offer is actually seen), conversions from paid orders, revenue and conversion rate, for the store and for each offer, on the offers list, over the last 7, 30, 90 or 365 days.

= What it does not do =

* It never changes an order that is already paid. Accepting a post-purchase offer starts a new checkout.
* The cart page has no automatic placement; add the offer's shortcode to your cart page.
* Subscription products are not offered.
* Product-page offers go into the cart. FluentCart's Buy Now button checks out one product on its own and does not take offer items with it; for stores that sell mostly through Buy Now, the post-purchase placement works.
* The offer price applies to the quantity added from the offer. Changing that quantity later in FluentCart's cart puts the line back at the normal price.
* Multiple currencies (FluentCart Pro) are not supported: offer prices are worked out in the store's main currency.
* It does not add checkout order bumps or upgrade paths; FluentCart has its own.

= Third-party code =

The offer editor uses [Alpine.js](https://alpinejs.dev/) 3.14.3 (MIT licence), included in the plugin as its minified release file and loaded only on the plugin's own admin screen. Its readable source code is public; see alpinejs.dev.

Links to FluentCart in this plugin carry upfluent.io's affiliate reference. Buying through them costs you nothing extra.

== Installation ==

1. Install and activate FluentCart.
2. In Plugins → Add New Plugin, search for "Upsell & Cross-Sell for FluentCart", install it and activate it. Or upload the plugin zip under Plugins → Add New Plugin → Upload Plugin.
3. Go to FluentCart → More → Upsell Offers (or Upsell under Commerce in the FluentHub portal). The Offers link on the plugin's row in the Plugins screen opens the same page.
4. Create an offer, pick the products that show it and the products it suggests, publish it, and open one of those product pages.

== Frequently Asked Questions ==

= How do I add frequently bought together bundles to FluentCart? =
Go to FluentCart → More → Upsell Offers, create an offer and choose "Frequently bought together". Pick the products it shows on and the products it suggests, set a bundle discount and publish. The bundle appears below the product details on those product pages, and its button adds every ticked product to the cart at the bundle price.

= How do I show an offer somewhere other than the product page? =
Choose Custom placement on the offer's Content tab and put its shortcode, `[upfluent_ups_offers id="123"]`, where you want it: a page, a product template, a widget or the cart page. The shortcode is shown on the offer's Placement tab and in the offers list. `[upfluent_ups_offers]` on its own, in a product template, shows the offers of the product being viewed. The shortcode's name before 2.0.0, `[fluentcart_upsell]`, keeps working.

= Will the offer match my theme? =
Choose the Adopt theme style and the offer takes its borders, corners and buttons from FluentCart and your theme. Minimal and Glass have their own look. All three take the width, margin and padding you set.

= How are discounts applied? =
The discounted price is calculated on your server when the item is added and stored on the cart line, so the shopper pays what the offer showed. Coupons do not stack on discounted lines.

= Is the post-purchase offer charged to the original order? =
No. The original order is already paid. Accepting takes the shopper straight to a new checkout with the offered items.

= Does it work with full-page caching? =
Yes. Offers that depend on the cart ("hide products already in the cart", "only if the trigger product is in the cart", "In your cart") are settled in the shopper's browser, and add-to-cart renews its security token when a cached page's has expired.

= Where is my data stored? =
Offers are stored as WordPress posts, analytics in one table in your WordPress database (one row per offer per day, no shopper data). Uninstalling removes both.

= What does it keep about shoppers? =
Nothing personal for longer than an hour, and it sets no cookies. To count an offer's impression once per visitor per hour, the visitor's IP address is turned into a salted hash, which is kept for one hour as the name of a WordPress transient. In the shopper's browser it keeps two values per offer in local storage: when a countdown ends (`fcu_cd_` and the offer ID) and when the offer was last counted as seen (`fcu_imp_` and the offer ID). Cart lines added by an offer carry the offer's ID, which stays on the order.

= Does this plugin send data anywhere? =
No. It makes no outside requests.

= Where do I get support? =
At [upfluent.io/support](https://upfluent.io/support/).

== Screenshots ==

1. A frequently bought together bundle on a FluentCart product page, with a badge, a countdown and a bundle discount.
2. The Amazon-style layout for a frequently bought together bundle.
3. Volume discount tiers on a product page: the more the shopper buys, the bigger the discount.
4. A cross-sell row of related products, each with its own Add button.
5. Product add-ons: ticking a product adds it to the cart, unticking removes it.
6. The same bundle on a phone.
7. The offer editor in FluentCart's admin, with a live preview of your real products.
8. Choose the products that show an offer and the products it suggests.
9. The Design tab: style, layout, width, margin and padding for every part of the offer.
10. All offers in one list, with impressions, conversions, conversion rate, revenue and each offer's shortcode.

== Changelog ==

= 2.0.1 =
* New "Get updates" card at the top of the plugin's screen: a link to sign up on upfluent.io for an email when a new UpFluent plugin or a big update ships. The plugin sends nothing itself; only administrators see the card.

= 2.0.0 =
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

= 1.12.0 =
* Discounts follow the cart: when the shopper removes the product that earned a bundle or "only if in cart" discount, the remaining offer items return to their normal price. Offer prices are checked again before the order is placed.
* Offers follow FluentCart's own Add To Cart and the variation picked on the product page, so prices and "In your cart" stay current.
* After a claim the offer shows what is in the cart and a View cart button, instead of an empty button.
* The cart drawer refreshes through FluentCart itself, without reloading the page in the background.
* New: show product-page offers below the Add to Cart buttons.
* New: a fixed bundle discount can be given once for the whole bundle or for each complete set. It is a share of one of each bundle product, so claiming the items one at a time, or on the thank-you page, never gives more than the offer shows.
* New: after a countdown ends the offer stays away for a number of days you choose (7 by default).
* Selecting a parent category also covers products in its sub-categories.
* Currencies without decimals, such as yen, are charged in whole units.
* Post-purchase offers go to your store's checkout page and leave out products the customer has just bought. Accepting continues to checkout; ticking an add-on shows a Continue to checkout link.
* Products sold individually are always added once.
* Editor: dark mode is readable, unsaved changes are no longer lost without a warning, products and collections can be picked with the keyboard, re-selecting a template no longer resets the design, and the screens fit narrower windows. The layout is now called "Amazon style".
* Links in the post-purchase description are saved correctly.
* Removed: the Upgrade path offer type and the Checkout placement. FluentCart has upgrade paths built in and FluentCart Pro has its own order bumps. Offers that used them are kept: upgrade offers become drafts and checkout offers show where you place their shortcode.
* Needs FluentCart 2.3.0 or newer.

= 1.11.0 =
* The Upsell Offers screens look like the rest of FluentCart's admin, with FluentCart's top menu.
* In the FluentHub portal the Upsell Offers screens have the same margins as FluentCart's own pages.
* Left and right alignment of a fixed-width offer also works on the thank-you page.
* The top bar's light and dark mode switch works on the Upsell Offers screens.
* Stats moved onto the offers list: totals at the top with a 7, 30, 90 or 365-day timeframe, and each offer's impressions, conversions, conversion rate and revenue in the list. The separate Analytics page is gone.
* Styles reduced to Minimal, Glass and Adopt theme. Offers that used Card, Bold, Contrast or Compact switch to Minimal and keep their colours.
* Product rows, cards and buttons follow FluentCart's product page: thin borders, the same rounded corners and selected state.
* Width: full width, or a fixed width aligned left, centre or right.
* Margins and paddings for the whole offer, title row, badge, countdown, each product and the buttons.
* Custom placement: the offer shows only where you add its shortcode.
* The discount name is marked as internal in the editor; customers never see it.

= 1.10.0 =
* Widgets work on phones: full product names (two lines), larger tap targets, no zoom when choosing an option.
* Messages show inside the widget instead of pop-ups; items that couldn't be added are named.
* Ticking an add-on updates the cart quietly instead of opening the cart drawer.
* Cross-sell shows two or three products at a time on wider screens and swipes on phones.
* Bundle items show their bundle price before they are ticked; "Buy all" in the compact bundle layout looks like a button.
* Volume tiers: clearer names and labels, "Buy 2, get 1 free" wording, and the price shown is exactly the price charged.
* "Hide products already in cart" and "Only if the trigger product is in the cart" now work on cached pages.
* Post-purchase offers take the shopper straight to checkout.
* The Contrast skin is readable; secondary text has stronger contrast; "Adopt theme" uses FluentCart's button colours and your theme font.
* Compact countdown; upgrade offers read "Upgrade to" with an "Add to cart" button.
* Products that can't be bought (drafts) are no longer offered.
* Offer editor: sticky preview that matches the shop's skins, Design settings in sections, placement chosen first, fixed discounts entered in your currency, messages beside Save, offers list with trigger and 30-day results.
* An item that is already in the cart is never added again by an offer: widgets show it as "In your cart", and its cart line keeps its quantity and price. Volume tiers replace the line with the quantity you pick.
* A fixed bundle discount is shared across the whole bundle, so claiming items one at a time no longer makes them free.
* Unticking an add-on only removes the line that add-on put in the cart.
* Widget buttons keep their colours on hover and focus in themes that restyle buttons; the bundle's own product box looks like the others.
* Shopper messages can be translated; the offer editor's preview follows the bundle rules; keyboard access to the offers list and the Design fields.

= 1.9.4 =
* Works with FluentCart 2.3: "Hide if already in cart", "Only if the trigger product is in the cart" and "sold individually" products read the cart correctly again.
* Shoppers see the store's actual message when an item can't be added (for example "already in your cart").
* Items added at full price stay open to store coupons; only discounted lines are locked.
* Offer items must be purchasable (active, published, in stock); subscription products can't be added from an offer.
* Fixed discounts apply only to bundles, as the widgets show.
* Offer analytics no longer count FluentCart Pro order bumps as offer sales.

= 1.9.3 =
* Prices follow the store currency set in FluentCart (widgets, buttons, analytics and the live preview).
* Post-purchase offers show below the thank-you receipt again.
* Upgrade-path offers list the variations FluentCart's upgrade paths point to.
* "Only if the trigger product is in the cart" is enforced on what is actually added.
* Add to cart keeps working on cached product pages, and a failed request shows a message.
* "Sold individually" products are recognised correctly; impression counts work behind Cloudflare.
* Saving an offer can only ever update an offer.
* Discounted lines now carry FluentCart's own promotion markers, so the cart shows the original price struck through and coupons don't stack on them.
* Removed automated recommendations (FluentCart renders its own related products); offers that used them need a trigger and products picked again.
* Display name is now Upsell + Cross-Sell for FluentCart.
* Removed the retired update checker; install new versions from the zip.

= 1.9.2 =
* Dark-mode fixes for the admin inside the FluentHub portal and the live preview.

= 1.9.0 =
* Seven design skins, the Amazon layout for bundles, the post-purchase offer surface, and the admin inside the FluentHub portal.

= 1.8.0 =
* Widgets keep the existing cart; bundle discount rules; universal product-page shortcode.

= 1.0.0 =
* First version: bundles, cross-sells, post-purchase offers, analytics.

== Upgrade Notice ==

= 2.0.0 =
New plugin folder and slug. Activate this version, then deactivate the old "fluentcart-upsell" copy; your offers and statistics carry over. If your theme has its own copies of the offer templates, replace them with copies of the 2.0.0 templates first.
