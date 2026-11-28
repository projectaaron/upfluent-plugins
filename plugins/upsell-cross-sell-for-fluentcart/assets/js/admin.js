/**
 * Upsell & Cross-Sell for FluentCart - Admin App (Alpine.js)
 *
 * Single-page admin interface for managing upsell offers and their stats.
 */
// Design keys that describe the ARRANGEMENT, not the styling: layout, width
// and every margin/padding box (the array-valued keys). They survive a skin
// switch and never count as "customised" against a skin's preset.
var UPFLUENT_UPS_LAYOUT_KEYS = ['layout', 'az_start_open', 'width_mode', 'width', 'align'];

function upfluentUpsIsLayoutKey(key) {
    return UPFLUENT_UPS_LAYOUT_KEYS.indexOf(key) !== -1 || Array.isArray((upfluentUpsAdmin.designDefaults || {})[key]);
}

// A design with its own copies of the margin/padding arrays, so editing one
// offer never writes into the shared defaults.
function upfluentUpsCloneDesign(design) {
    return JSON.parse(JSON.stringify(design || {}));
}

// Titles and button texts that earlier versions wrote into every new offer,
// in English. A stored one still counts as "not customised": a type switch
// clears it, and a title of another type's default is cleared on load.
var UPFLUENT_UPS_OLD_DEFAULTS = {
    title: {
        'frequently_bought_together': 'Frequently bought together',
        'cross_sell': 'You may also like',
        'product_add_on': 'Goes well with',
        'volume_discount': 'Bundle & save',
        'upgrade': 'Upgrade your plan',
        'upgrade_short': 'Upgrade to'
    },
    button_text: ['Claim Offer \u2022 {total}', 'Add to cart \u2022 {total}', 'Add to cart']
};

// Which tab holds the field of each validation message (offerErrors()), and
// the element that takes focus for it.
var UPFLUENT_UPS_ERROR_PLACES = {
    name: ['setup', 'fcu-offer-name'],
    trigger_products: ['offer', 'fcu-picker-trigger-toggle'],
    trigger_collections: ['offer', 'fcu-picker-collections-toggle'],
    volume_tiers: ['offer', 'fcu-add-tier'],
    offer_products: ['offer', 'fcu-picker-offer-toggle'],
    discount_value: ['offer', 'fcu-discount-value']
};

function upfluentUpsApp() {
    return {
        // State
        view: 'list',       // 'list' | 'edit'
        tab: 'setup',       // 'setup' | 'offer' | 'text' | 'design'
        loading: false,
        loadError: false,   // the list request failed (not the same as no offers)
        saving: false,
        notification: '',
        notificationType: 'success',
        notificationTimer: null,

        // Translated interface text (Admin::enqueue_assets()).
        strings: upfluentUpsAdmin.strings || {},

        // The status a save was last refused for; while set, the fields that
        // stopped it show their message (fieldError()). null: none shown.
        checkedStatus: null,

        // product_id -> why the storefront leaves it out (Admin::product_flag()).
        productFlags: {},

        // Offers data
        offers: [],
        globalStats: { impressions: 0, conversions: 0, conversion_rate: 0, revenue: 0 },
        statsDays: '30',    // timeframe of the list's stats (Admin::STATS_DAYS)
        offersSeq: 0,       // newest list request; older responses are dropped
        currentOffer: {},

        // The offer as it was loaded or last saved (JSON), to tell whether the
        // form has unsaved edits. null while an offer is being put in place.
        savedSnapshot: null,

        // Product picker state (dropdown: search on top + scrollable list).
        // `which` is 'trigger' | 'offer' | 'collections' | null (the open picker).
        picker: { which: null, search: '', results: [], loading: false },

        // product_id -> { title, price, image } so trigger chips and the
        // preview's trigger row show the real product (seeded from the
        // server's trigger_snapshots, then from picker results)
        productInfo: {},

        // term_id -> name cache for collection chips
        collectionNames: {},

        /**
         * Initialize - load offers list and watch for offer-type switches.
         */
        init: function () {
            var self = this;

            this.loadOffers();

            // When the offer type changes, a title or button text that is
            // still a default is cleared, so the new type's own default (the
            // field's placeholder) applies. Typed text stays. Only the
            // merchant's own switch counts: an offer being put in place
            // (savedSnapshot null, markClean()) keeps its stored text.
            this.$watch('currentOffer.offer_type', function (newType, oldType) {
                if (!newType || newType === oldType || self.savedSnapshot === null) return;
                ['title', 'button_text'].forEach(function (field) {
                    if (self.isKnownDefault(field, self.currentOffer[field])) self.currentOffer[field] = '';
                });
            });

            // Leaving the page (reload, the browser's Back, FluentCart's top
            // bar) with unsaved edits asks first.
            window.addEventListener('beforeunload', function (event) {
                if (!self.isDirty()) return;
                event.preventDefault();
                event.returnValue = '';
            });
        },

        // Unsaved edits

        /** The editable offer as a string, for comparing against the saved one. */
        offerSnapshot: function () {
            return JSON.stringify(this.currentOffer);
        },

        /**
         * Take the offer now in the editor as the saved state. Waits a tick:
         * Alpine runs the offer-type watcher first, which sees savedSnapshot
         * null and leaves the loaded offer's text alone.
         */
        markClean: function () {
            var self = this;
            self.savedSnapshot = null;
            self.$nextTick(function () {
                self.savedSnapshot = self.offerSnapshot();
            });
        },

        /** Does the editor hold edits that have not been saved? */
        isDirty: function () {
            return this.view === 'edit' && this.savedSnapshot !== null
                && this.offerSnapshot() !== this.savedSnapshot;
        },

        /** Back to the list; asks first when edits would be lost. */
        backToList: function () {
            if (this.isDirty() && !window.confirm(upfluentUpsAdmin.strings.confirmDiscard)) return;
            this.closePicker();
            this.view = 'list';
            this.loadOffers();
        },

        /**
         * The shopper text a blank copy field stands for, for this offer's
         * type, translated (Offer::default_copy() via upfluentUpsAdmin.defaultCopy).
         */
        defaultCopy: function (field, type) {
            var byType = (upfluentUpsAdmin.defaultCopy || {})[field] || {};
            return byType[type || this.currentOffer.offer_type] || '';
        },

        /**
         * Is this text a default rather than the merchant's own: an English
         * default earlier versions stored, or the translated default of any
         * offer type?
         */
        isKnownDefault: function (field, text) {
            text = String(text || '').trim();
            if (!text) return false;
            var old = UPFLUENT_UPS_OLD_DEFAULTS[field] || [];
            var known = (Array.isArray(old) ? old : Object.values(old))
                .concat(Object.values((upfluentUpsAdmin.defaultCopy || {})[field] || {}));
            return known.indexOf(text) !== -1;
        },

        /** The editor heading: the offer's name, or "New Offer". */
        offerHeading: function () {
            return (this.currentOffer.id && this.currentOffer.name) || this.strings.newOffer;
        },

        /** "Published" or "Draft". */
        statusLabel: function (status) {
            return status === 'publish' ? this.strings.statusPublished : this.strings.statusDraft;
        },

        /** Move to a tab from its Continue button, with focus on the tab. */
        goToTab: function (key) {
            this.tab = key;
            this.$nextTick(function () {
                var button = document.getElementById('fcu-tab-' + key);
                if (button) button.focus();
            });
        },

        /** Arrow keys, Home and End move between the tabs (roving tabindex). */
        tabKey: function (event) {
            var tabs = Array.prototype.slice.call(event.currentTarget.querySelectorAll('[role="tab"]'));
            var at = tabs.indexOf(document.activeElement);
            if (at === -1) return;
            var to = { ArrowRight: at + 1, ArrowLeft: at - 1, Home: 0, End: tabs.length - 1 }[event.key];
            if (to === undefined) return;
            event.preventDefault();
            var next = tabs[(to + tabs.length) % tabs.length];
            this.tab = next.getAttribute('data-tab');
            next.focus();
        },

        /**
         * Apply a design skin: copy its preset values into the editable fields
         * so the merchant sees exactly what they picked and can then tweak any
         * of it. The skin slug is stored too, which is what drives the
         * structural CSS class and the server-side fallback.
         */
        applyTemplate: function (slug) {
            var current = this.currentOffer.design || {};

            // The selected template is already applied: picking it again must
            // not touch the design (resetDesign() is the explicit way).
            if (current.template === slug) return;

            // Switching skins replaces every Design value, so hand-tuned work
            // would vanish without a word. Only ask when there is actually
            // something to lose.
            if (current.template && this.templateIsCustomised()
                && !window.confirm(upfluentUpsAdmin.strings.confirmTemplate)) {
                return;
            }
            this.setTemplateDesign(slug);
        },

        /** Put the selected template's own values back, after asking. */
        resetDesign: function () {
            var slug = (this.currentOffer.design || {}).template;
            if (!slug || !this.templateIsCustomised()) return;
            if (!window.confirm(upfluentUpsAdmin.strings.confirmResetDesign)) return;
            this.setTemplateDesign(slug);
            this.notify(upfluentUpsAdmin.strings.designReset, 'success');
        },

        /** Replace the design with a template's values, keeping the arrangement. */
        setTemplateDesign: function (slug) {
            var current = this.currentOffer.design || {};
            var presets = (upfluentUpsAdmin.templatePresets || {})[slug] || {};
            var base = upfluentUpsAdmin.designDefaults || {};

            // Layout is a separate axis from the skin — carry the merchant's
            // arrangement across a skin switch instead of resetting it.
            var kept = { template: slug };
            Object.keys(current).forEach(function (k) {
                if (upfluentUpsIsLayoutKey(k)) kept[k] = current[k];
            });

            // Start from the defaults so switching skins clears the previous
            // skin's values instead of leaving a hybrid of both.
            this.currentOffer.design = upfluentUpsCloneDesign(Object.assign({}, base, presets, kept));
        },

        /**
         * Has this offer's design drifted from its own template's values?
         * Compared as strings — meta round-trips numbers as strings.
         */
        templateIsCustomised: function () {
            var d = this.currentOffer.design || {};
            var expected = Object.assign(
                {},
                upfluentUpsAdmin.designDefaults || {},
                (upfluentUpsAdmin.templatePresets || {})[d.template] || {}
            );
            for (var k in expected) {
                if (!Object.prototype.hasOwnProperty.call(expected, k)) continue;
                if (k === 'template' || upfluentUpsIsLayoutKey(k)) continue;
                if (String(d[k]) !== String(expected[k])) return true;
            }
            return false;
        },

        /** One-line intent for the selected skin, shown under the picker. */
        templateHint: function () {
            var hints = upfluentUpsAdmin.templateHints || {};
            return hints[(this.currentOffer.design || {}).template] || '';
        },

        /** Adopt theme emits no colours or type, so those settings are hidden. */
        templateIsTheme: function () {
            return ((this.currentOffer.design || {}).template) === 'theme';
        },

        /** The offer's arrangement, defaulting the way the server does. */
        designLayout: function () {
            return ((this.currentOffer.design || {}).layout) || 'stacked';
        },

        /** One-line intent for the selected layout, shown under the picker. */
        /** Margin/padding rows shown for the parts this offer actually has. */
        spacingApplies: function (el) {
            var o = this.currentOffer;
            if (el === 'badge') return !!o.badge_text;
            if (el === 'timer') return !!(o.countdown_enabled || (this.isPostPurchaseWidget() && o.pp_timer_enabled));
            return true;
        },

        layoutHint: function () {
            return (upfluentUpsAdmin.layoutHints || {})[this.designLayout()] || '';
        },

        /**
         * Load all offers.
         */
        loadOffers: function () {
            var self = this;
            var seq = ++self.offersSeq;
            self.loading = true;
            self.loadError = false;

            self.ajax('upfluent_ups_get_offers', { days: self.statsDays }).then(function (data) {
                // A slower earlier request (another timeframe) must not
                // overwrite the numbers of the one now selected.
                if (seq !== self.offersSeq) return;
                self.offers = data.offers || [];
                self.globalStats = data.global_stats || self.globalStats;
                self.loading = false;
            }).catch(function () {
                // Never strand the UI on the loading gate (all views are
                // x-if="... && !loading"); the ajax helper already surfaced the
                // error, and the list says it could not load rather than
                // looking like a store without offers.
                if (seq !== self.offersSeq) return;
                self.loadError = true;
                self.loading = false;
            });
        },

        /** "Last 30 days" for the chosen timeframe. */
        statsPeriod: function () {
            return this.strings.pastDays.replace('%d', this.statsDays);
        },

        /**
         * Create a new offer, of the given type when one is picked from the
         * first-run cards, and switch to edit view. Its shopper text starts
         * blank: the type's translated defaults apply until the merchant
         * types their own.
         */
        createOffer: function (type) {
            this.currentOffer = this.normalizeOffer({
                id: 0,
                name: this.strings.newOffer,
                status: 'draft',
                offer_type: type || 'frequently_bought_together'
            });
            this.tab = 'setup';
            this.view = 'edit';
            this.checkedStatus = null;
            this.markClean();
        },

        /**
         * Fill any missing fields with defaults so the editor never binds
         * against undefined (covers offers saved by older plugin versions).
         */
        normalizeOffer: function (offer) {
            var defaults = {
                offer_type: 'frequently_bought_together',
                trigger_mode: 'all_products',
                trigger_products: [],
                trigger_collections: [],
                offer_products: [],
                discount_type: 'none',
                discount_value: 0,
                fixed_discount_mode: 'bundle',
                discount_label: '',
                discount_name: '',
                limit_discount_qty: 0,
                apply_discount: 'always',
                volume_mode: 'quantity_breaks',
                volume_tiers: [],
                volume_buy_qty: 2,
                volume_get_qty: 1,
                title: '',
                badge_text: '',
                button_text: '',
                countdown_enabled: false,
                countdown_minutes: 120,
                countdown_cooloff_days: 7,
                show_quantity_picker: false,
                hide_if_in_cart: false,
                preselect_items: true,
                discount_trigger_item: true,
                require_upsell_item: true,
                pp_headline: '',
                pp_subheadline: '',
                pp_description: '',
                pp_bullets: [],
                pp_accept_text: '',
                pp_decline_text: '',
                pp_timer_enabled: false,
                pp_timer_seconds: 300,
                pp_expire_action: 'hide',
                placement: 'product_page',
                product_position: 'after_content',
                priority: 10,
                design: {}
            };
            var out = Object.assign({}, defaults, offer || {});

            // Offers the 1.12.0 upgrade retired: keep the reason for the note,
            // and edit them with values the editor still offers. An Upgrade
            // path offer is edited as a cross-sell; the Checkout placement
            // became Custom.
            out.notice = this.offerNotice(out);
            if (out.offer_type === 'upgrade') out.offer_type = 'cross_sell';
            if (out.placement === 'checkout') out.placement = 'custom';

            if (out.fixed_discount_mode !== 'set') out.fixed_discount_mode = 'bundle';
            if (out.product_position !== 'after_buy') out.product_position = 'after_content';
            var cooloff = parseInt(out.countdown_cooloff_days, 10);
            out.countdown_cooloff_days = isNaN(cooloff) ? 7 : Math.min(365, Math.max(0, cooloff));
            out.design = upfluentUpsCloneDesign(Object.assign({}, (upfluentUpsAdmin.designDefaults || {}), out.design || {}));

            // Benefit bullets are stored as an array but edited as one-per-line
            // text; keep the textarea mirror in sync on every load.
            out.pp_bullets = Array.isArray(out.pp_bullets) ? out.pp_bullets : [];
            out.pp_bullets_text = out.pp_bullets.join('\n');

            // Self-heal offers saved before per-type titles existed: a title
            // that is a DIFFERENT type's default is cleared, so this type's
            // default applies (as Frontend::effective_title() renders it). The
            // type's own stored default stays as stored.
            var title = String(out.title || '').trim();
            if (this.isKnownDefault('title', title)
                && title !== UPFLUENT_UPS_OLD_DEFAULTS.title[out.offer_type]
                && title !== this.defaultCopy('title', out.offer_type)) {
                out.title = '';
            }

            // A fixed discount is stored in cents but edited in the store
            // currency (5.00, not 500); saveOffer() converts it back.
            if (out.discount_type === 'fixed') {
                out.discount_value = this.centsToAmount(out.discount_value);
            }

            this.rememberNames(out);
            return out;
        },

        /**
         * Keep the names the server sent with an offer (trigger products and
         * collections) so chips and the preview never fall back to an ID.
         */
        rememberNames: function (offer) {
            var self = this;
            var snaps = offer.trigger_snapshots || {};
            Object.keys(snaps).forEach(function (id) {
                self.productInfo[id] = snaps[id];
            });
            var cols = offer.collection_names || {};
            Object.keys(cols).forEach(function (id) {
                self.collectionNames[id] = cols[id];
            });
            var flags = offer.product_flags || {};
            Object.keys(flags).forEach(function (id) {
                self.productFlags[id] = flags[id];
            });
        },

        /** Why the storefront leaves this product out ("Out of stock: not shown"), or ''. */
        flagLabel: function (productId) {
            return (upfluentUpsAdmin.flagLabels || {})[this.productFlags[productId]] || '';
        },

        /**
         * The same for a trigger product. The storefront only leaves offered
         * products out: a bundle just loses the trigger row. A volume offer
         * sells the trigger itself, so there the flag means no widget.
         */
        triggerFlagLabel: function (productId) {
            return this.currentOffer.offer_type === 'volume_discount' ? this.flagLabel(productId) : '';
        },

        /**
         * Load and edit an existing offer.
         */
        editOffer: function (offerId) {
            var self = this;
            self.loading = true;

            // upfluent_ups_get_offer, not the list row: only it carries the filled-in
            // product snapshots and trigger names the editor shows.
            self.ajax('upfluent_ups_get_offer', { offer_id: offerId }).then(function (data) {
                self.currentOffer = self.normalizeOffer(data);
                self.tab = 'setup';
                self.view = 'edit';
                self.loading = false;
                self.checkedStatus = null;
                self.markClean();
            }).catch(function () {
                // A failed load (e.g. an offer deleted in another tab → 404)
                // must not leave the page stuck on the loading gate.
                self.loading = false;
            });
        },

        /**
         * Why the offer cannot be saved with this status, by field, in the
         * order the editor shows them. Mirrors Admin::offer_errors(): a name
         * always; to publish, something to show as well.
         */
        offerErrors: function (status) {
            var o = this.currentOffer;
            var messages = upfluentUpsAdmin.validation || {};
            var errors = {};
            var add = function (field) { errors[field] = messages[field] || ''; };

            if (!String(o.name || '').trim()) add('name');
            if (status !== 'publish') return errors;

            if (o.trigger_mode === 'specific_products' && !(o.trigger_products || []).length) add('trigger_products');
            if (o.trigger_mode === 'specific_collections' && !(o.trigger_collections || []).length) add('trigger_collections');
            if (o.offer_type === 'volume_discount') {
                if (o.volume_mode === 'quantity_breaks' && !(o.volume_tiers || []).length) add('volume_tiers');
            } else {
                if (!(o.offer_products || []).length) add('offer_products');
                if (['percentage', 'fixed'].indexOf(o.discount_type) !== -1 && !(parseFloat(o.discount_value) > 0)) add('discount_value');
            }
            return errors;
        },

        /**
         * The message under a field, once a save was refused: worked out
         * from the form as it stands, so it goes as soon as the field is fixed.
         */
        fieldError: function (field) {
            if (this.checkedStatus === null) return '';
            return this.offerErrors(this.checkedStatus)[field] || '';
        },

        /**
         * Save the form (create or update). With a status ('publish' or
         * 'draft') the same save also publishes or unpublishes, so a button
         * never acts on the stored copy behind the form's back. Nothing is
         * sent while a field the status needs is missing: the tab that holds
         * the first one opens, the field takes focus and its message shows.
         */
        saveOffer: function (status) {
            var self = this;
            if (self.saving) return;

            var target = status === 'publish' || status === 'draft' ? status : self.currentOffer.status;
            var errors = self.offerErrors(target);
            var first = Object.keys(errors)[0];
            if (first) {
                self.checkedStatus = target;
                var place = UPFLUENT_UPS_ERROR_PLACES[first] || ['setup', ''];
                self.tab = place[0];
                self.notify(errors[first], 'error');
                self.$nextTick(function () {
                    var field = document.getElementById(place[1]);
                    if (field) field.focus();
                });
                return;
            }
            self.checkedStatus = null;
            self.saving = true;

            var payload = Object.assign({}, self.currentOffer);
            if (status === 'publish' || status === 'draft') payload.status = status;
            payload.offer_id = payload.id || 0;
            payload.trigger_products = JSON.stringify(payload.trigger_products || []);
            payload.trigger_collections = JSON.stringify(payload.trigger_collections || []);
            payload.offer_products = JSON.stringify(payload.offer_products || []);
            payload.volume_tiers = JSON.stringify(payload.volume_tiers || []);
            payload.design = JSON.stringify(payload.design || {});
            payload.hide_if_in_cart = payload.hide_if_in_cart ? '1' : '0';
            payload.preselect_items = payload.preselect_items ? '1' : '0';
            payload.countdown_enabled = payload.countdown_enabled ? '1' : '0';
            payload.show_quantity_picker = payload.show_quantity_picker ? '1' : '0';
            payload.discount_trigger_item = payload.discount_trigger_item ? '1' : '0';
            payload.require_upsell_item = payload.require_upsell_item ? '1' : '0';
            payload.pp_timer_enabled = payload.pp_timer_enabled ? '1' : '0';
            payload.pp_bullets = payload.pp_bullets_text || '';
            delete payload.pp_bullets_text;
            if (payload.discount_type === 'fixed') {
                payload.discount_value = self.amountToCents(payload.discount_value);
            }
            // Editor-only data the server sent along; not offer fields.
            delete payload.trigger_snapshots;
            delete payload.collection_names;
            delete payload.product_flags;
            delete payload.notice;

            var wasPublished = self.currentOffer.status === 'publish';
            self.ajax('upfluent_ups_save_offer', payload).then(function (data) {
                self.currentOffer = self.normalizeOffer(data);
                self.markClean();
                self.saving = false;
                var message = self.strings.saved;
                if (status === 'publish') message = self.strings.published;
                if (status === 'draft') message = wasPublished ? self.strings.unpublished : self.strings.savedDraft;
                self.notify(message, 'success');
            }).catch(function () {
                self.saving = false;
            });
        },

        /**
         * Delete an offer.
         */
        deleteOffer: function (offerId) {
            if (!confirm(upfluentUpsAdmin.strings.confirmDelete)) {
                return;
            }
            var self = this;
            self.ajax('upfluent_ups_delete_offer', { offer_id: offerId }).then(function () {
                self.view = 'list';
                self.notify(upfluentUpsAdmin.strings.deleted, 'success');
                self.loadOffers();
            }).catch(function () {
                // ajax() has already shown the error.
            });
        },

        /**
         * Duplicate the saved offer and open the copy. Unsaved edits are not
         * part of the copy, so they are confirmed away first.
         */
        duplicateOffer: function (offerId) {
            var self = this;
            if (self.isDirty() && !window.confirm(upfluentUpsAdmin.strings.confirmDuplicate)) return;
            self.ajax('upfluent_ups_duplicate_offer', { offer_id: offerId }).then(function (data) {
                self.currentOffer = self.normalizeOffer(data);
                self.checkedStatus = null;
                self.markClean();
                self.notify(upfluentUpsAdmin.strings.duplicated, 'success');
            }).catch(function () {
                // ajax() has already shown the error.
            });
        },

        /**
         * Open (or toggle closed) a product picker dropdown.
         * Loads the product list immediately — an empty search is "browse
         * mode" on the server and returns the first 50 products.
         */
        openPicker: function (which) {
            if (this.picker.which === which) {
                this.closePicker();
                return;
            }
            this.picker.which = which;
            this.picker.search = '';
            this.picker.results = [];
            this.pickerFetch();

            this.$nextTick(function () {
                var search = document.getElementById('fcu-picker-' + which + '-search');
                if (search) search.focus();
            });
        },

        /**
         * Close the open picker. With `returnFocus` (Escape) focus goes back
         * to the button that opened it.
         */
        closePicker: function (returnFocus) {
            var which = this.picker.which;
            this.picker.which = null;
            if (returnFocus && which) {
                var toggle = document.getElementById('fcu-picker-' + which + '-toggle');
                if (toggle) toggle.focus();
            }
        },

        /** Close when keyboard focus moves out of the picker (Tab). */
        pickerFocusOut: function (event, root) {
            var to = event.relatedTarget;
            if (to && root && !root.contains(to)) this.closePicker();
        },

        /** The toggle's text: how many are selected, or the prompt. */
        pickerSummary: function (which) {
            var o = this.currentOffer;
            var list = which === 'trigger' ? o.trigger_products
                : which === 'collections' ? o.trigger_collections
                : o.offer_products;
            var count = (list || []).length;
            if (count) return upfluentUpsAdmin.strings.selectedCount.replace('%d', count);
            return which === 'collections' ? upfluentUpsAdmin.strings.selectCollections : upfluentUpsAdmin.strings.selectProducts;
        },

        /** The option buttons of the open picker, in order. */
        pickerOptions: function () {
            var list = document.getElementById('fcu-picker-' + this.picker.which + '-list');
            return list ? Array.prototype.slice.call(list.querySelectorAll('[role="option"]')) : [];
        },

        /** Move keyboard focus to an option (clamped to the list). */
        pickerFocusOption: function (index) {
            var options = this.pickerOptions();
            if (!options.length) return;
            options[Math.min(options.length - 1, Math.max(0, index))].focus();
        },

        /**
         * Keys inside the option list: arrows, Home and End move between the
         * options (Arrow Up on the first goes back to the search field), and a
         * typed character continues the search. Enter and Space tick the
         * focused option through the button's own click.
         */
        pickerListKey: function (event) {
            var options = this.pickerOptions();
            var at = options.indexOf(document.activeElement);
            var search = document.getElementById('fcu-picker-' + this.picker.which + '-search');

            if (event.key === 'ArrowDown') {
                event.preventDefault();
                this.pickerFocusOption(at + 1);
            } else if (event.key === 'ArrowUp') {
                event.preventDefault();
                if (at <= 0 && search) search.focus(); else this.pickerFocusOption(at - 1);
            } else if (event.key === 'Home') {
                event.preventDefault();
                this.pickerFocusOption(0);
            } else if (event.key === 'End') {
                event.preventDefault();
                this.pickerFocusOption(options.length - 1);
            } else if (search && event.key.length === 1 && event.key !== ' '
                && !event.ctrlKey && !event.metaKey && !event.altKey) {
                search.focus();
            }
        },

        /**
         * Remove a selected product or collection (the × on its chip or row)
         * and keep keyboard focus on the picker it belongs to.
         */
        removePicked: function (which, index) {
            var o = this.currentOffer;
            var list = which === 'trigger' ? o.trigger_products
                : which === 'collections' ? o.trigger_collections
                : o.offer_products;
            list.splice(index, 1);
            this.$nextTick(function () {
                var toggle = document.getElementById('fcu-picker-' + which + '-toggle');
                if (toggle) toggle.focus();
            });
        },

        /** Accessible name of a remove button: "Remove {name}". */
        removeLabel: function (name) {
            return upfluentUpsAdmin.strings.removeItem.replace('%s', name);
        },

        /**
         * Fetch products for the open picker (debounced from the search input).
         */
        pickerFetch: function () {
            var self = this;
            self.picker.loading = true;

            if (self.picker.which === 'collections') {
                // Collections load once and filter client-side
                self.ajax('upfluent_ups_get_collections', {}).then(function (data) {
                    self.picker.results = (Array.isArray(data) ? data : []).map(function (c) {
                        self.collectionNames[c.id] = c.name;
                        return { id: c.id, title: c.name, taxonomy: c.taxonomy, price: 0, image: '' };
                    });
                    self.picker.loading = false;
                }).catch(function () {
                    self.picker.results = [];
                    self.picker.loading = false;
                });
                return;
            }

            self.ajax('upfluent_ups_search_products', { search: self.picker.search }).then(function (data) {
                self.picker.results = Array.isArray(data) ? data : [];
                self.picker.results.forEach(function (p) {
                    if (p && p.id) {
                        self.productInfo[p.id] = { title: p.title, price: p.price || 0, image: p.image || '' };
                        if (p.flag !== undefined) self.productFlags[p.id] = p.flag;
                    }
                });
                self.picker.loading = false;
            }).catch(function () {
                self.picker.results = [];
                self.picker.loading = false;
            });
        },

        /**
         * Results to render: server results additionally filtered client-side
         * by the current search text, so the list narrows instantly while the
         * (debounced) server search runs — and still filters even if the
         * server-side search ever misbehaves.
         */
        pickerVisible: function () {
            var q = (this.picker.search || '').toLowerCase().trim();
            if (!q) return this.picker.results;
            return this.picker.results.filter(function (p) {
                return (p.title || '').toLowerCase().indexOf(q) !== -1;
            });
        },

        /**
         * Is this product already selected in the open picker's list?
         */
        isPicked: function (product) {
            var pid = Number(product && product.id);
            if (!pid) return false;
            if (this.picker.which === 'trigger') {
                return (this.currentOffer.trigger_products || []).map(Number).indexOf(pid) !== -1;
            }
            if (this.picker.which === 'collections') {
                return (this.currentOffer.trigger_collections || []).map(Number).indexOf(pid) !== -1;
            }
            return (this.currentOffer.offer_products || []).some(function (item) {
                return Number(item.product_id) === pid;
            });
        },

        /**
         * Toggle a product in the open picker: click to add, click again to
         * remove. Panel stays open for multi-select.
         */
        pickProduct: function (product) {
            var pid = Number(product && product.id);
            if (!pid) return;

            if (this.picker.which === 'trigger') {
                var ids = this.currentOffer.trigger_products.map(Number);
                var at = ids.indexOf(pid);
                if (at === -1) {
                    this.currentOffer.trigger_products.push(pid);
                } else {
                    this.currentOffer.trigger_products.splice(at, 1);
                }
                return;
            }

            if (this.picker.which === 'collections') {
                var cids = this.currentOffer.trigger_collections.map(Number);
                var cat = cids.indexOf(pid);
                if (cat === -1) {
                    this.currentOffer.trigger_collections.push(pid);
                } else {
                    this.currentOffer.trigger_collections.splice(cat, 1);
                }
                return;
            }

            var idx = this.currentOffer.offer_products.findIndex(function (item) {
                return Number(item.product_id) === pid;
            });
            if (idx === -1) {
                this.currentOffer.offer_products.push({
                    product_id: pid,
                    variation_id: product.variation_id || 0,
                    label: product.title,
                    price: product.price || 0,
                    image: product.image || ''
                });
            } else {
                this.currentOffer.offer_products.splice(idx, 1);
            }
        },

        /**
         * Display label for a collection chip.
         */
        collectionLabel: function (cid) {
            return this.collectionNames[cid] || ('#' + cid);
        },

        /**
         * Add an empty volume tier row (next sensible quantity).
         */
        addTier: function () {
            var tiers = this.currentOffer.volume_tiers;
            var nextQty = tiers.length ? (Number(tiers[tiers.length - 1].qty) || 1) + 1 : 2;
            tiers.push({ qty: nextQty, discount: 10, label: '', popular: tiers.length === 0 });
        },

        /** Remove a tier row; focus moves to "Add tier" (the row is gone). */
        removeTier: function (index) {
            this.currentOffer.volume_tiers.splice(index, 1);
            this.$nextTick(function () {
                var add = document.getElementById('fcu-add-tier');
                if (add) add.focus();
            });
        },

        /** Accessible name of a tier field: "Quantity, tier 2" and so on. */
        tierFieldLabel: function (key, index) {
            return (this.strings[key] || '').replace('%d', index + 1);
        },

        /**
         * Display label for a trigger-product chip (name when known, #ID otherwise).
         */
        productLabel: function (pid) {
            return (this.productInfo[pid] || {}).title || ('#' + pid);
        },

        /**
         * Copy shortcode to clipboard.
         */
        copyShortcode: function (offerId) {
            var text = '[upfluent_ups_offers id="' + offerId + '"]';
            if (navigator.clipboard) {
                navigator.clipboard.writeText(text);
                this.notify(upfluentUpsAdmin.strings.copied, 'success');
            }
        },

        /**
         * Format offer type for display.
         */
        formatOfferType: function (type) {
            return (upfluentUpsAdmin.offerTypeLabels || {})[type] || type;
        },

        /**
         * Format placement for display.
         */
        formatPlacement: function (placement) {
            return (upfluentUpsAdmin.placementLabels || {})[placement] || placement;
        },

        /**
         * Why the 1.12.0 upgrade retired an offer: the server's `notice`, or
         * the stored value itself where the offer has not been migrated.
         */
        offerNotice: function (offer) {
            offer = offer || {};
            var known = upfluentUpsAdmin.retiredNotices || {};
            if (offer.notice && known[offer.notice]) return offer.notice;
            if (offer.offer_type === 'upgrade') return 'upgrade_removed';
            if (offer.placement === 'checkout') return 'checkout_removed';
            return '';
        },

        /** The short mark for a retired offer ("Type removed"). */
        noticeLabel: function (offer) {
            return ((upfluentUpsAdmin.retiredNotices || {})[this.offerNotice(offer)] || {}).label || '';
        },

        /** The full note for a retired offer. */
        noticeText: function (offer) {
            return ((upfluentUpsAdmin.retiredNotices || {})[this.offerNotice(offer)] || {}).text || '';
        },

        /**
         * Show a notification. Success clears itself after a few seconds;
         * an error stays until the merchant dismisses it.
         */
        notify: function (msg, type) {
            var self = this;
            clearTimeout(self.notificationTimer);
            self.notification = msg;
            self.notificationType = type || 'success';
            if (self.notificationType !== 'error') {
                self.notificationTimer = setTimeout(function () { self.notification = ''; }, 4000);
            }
        },

        /** Post-purchase headline/bullets/buttons apply to FBT offers only. */
        isPostPurchaseWidget: function () {
            return this.currentOffer.placement === 'post_purchase'
                && this.currentOffer.offer_type === 'frequently_bought_together';
        },

        // Store currency: amounts the merchant types vs the cents we store

        currencyDivisor: function () {
            return Number((upfluentUpsAdmin.currency || {}).divisor) || 100;
        },

        centsToAmount: function (cents) {
            var c = upfluentUpsAdmin.currency || {};
            var decimals = typeof c.decimals === 'number' ? c.decimals : 2;
            return parseFloat((Math.max(0, Number(cents) || 0) / this.currencyDivisor()).toFixed(decimals));
        },

        /**
         * What stored amounts are a multiple of: 1, or 100 for a currency
         * with no minor unit (currency.round_to; FluentCart stores a yen
         * price times 100 too).
         */
        currencyRoundTo: function () {
            return Number((upfluentUpsAdmin.currency || {}).round_to) || 1;
        },

        amountToCents: function (amount) {
            var unit = this.currencyRoundTo();
            return Math.max(0, Math.round((parseFloat(amount) || 0) * this.currencyDivisor() / unit) * unit);
        },

        /** Smallest step a currency amount input accepts (0.01, or 1 for JPY). */
        currencyStep: function () {
            return String(this.currencyRoundTo() / this.currencyDivisor());
        },

        /** The currency symbol shown beside a fixed amount. */
        currencyUnit: function () {
            var c = upfluentUpsAdmin.currency || {};
            return ((c.prefix || '') + (c.suffix || '')).trim();
        },

        // Live preview. It renders the storefront templates' markup with
        // frontend.css, so these helpers only supply data and the root's
        // classes and variables (mirrors of Frontend).

        // Store currency format, as the frontend renders it (upfluentUpsAdmin.currency).
        formatCents: function (cents) {
            var c = upfluentUpsAdmin.currency || {};
            var decimals = typeof c.decimals === 'number' ? c.decimals : 2;

            var amount = (Math.abs(cents || 0) / (c.divisor || 100)).toFixed(decimals);
            var parts = amount.split('.');
            parts[0] = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, c.thou_sep || '');
            amount = parts.length > 1 ? parts[0] + (c.dec_sep || '.') + parts[1] : parts[0];

            return (c.prefix || '') + amount + (c.suffix || '');
        },

        /**
         * Which storefront template the offer renders with (mirrors the
         * template choice in Frontend::render_offer_widget()): the
         * post-purchase template is used for FBT offers on the thank-you page.
         */
        previewKind: function () {
            var map = {
                'cross_sell': 'cross_sell',
                'product_add_on': 'add_on',
                'volume_discount': 'volume'
            };
            if (map[this.currentOffer.offer_type]) return map[this.currentOffer.offer_type];
            return this.isPostPurchaseWidget() ? 'post_purchase' : 'fbt';
        },

        previewIsPostPurchase: function () {
            return this.previewKind() === 'post_purchase';
        },

        /** Is this offer arranged the Amazon way? (FBT on a product page only.) */
        previewIsAmazon: function () {
            return this.previewKind() === 'fbt' && this.designLayout() === 'amazon';
        },

        /**
         * The widget root's classes, as the templates print them: type,
         * Frontend::design_template_class() and, for FBT,
         * design_layout_class().
         */
        previewRootClass: function () {
            var types = {
                fbt: 'fcu-widget--frequently_bought_together',
                cross_sell: 'fcu-widget--cross_sell',
                add_on: 'fcu-widget--product_add_on',
                volume: 'fcu-widget--volume_discount',
                post_purchase: 'fcu-widget--post-purchase'
            };
            var kind = this.previewKind();
            var skin = (this.currentOffer.design || {}).template;
            if (!Object.prototype.hasOwnProperty.call(upfluentUpsAdmin.templatePresets || {}, skin)) skin = 'minimal';

            var classes = [types[kind], 'fcu-widget--skin-' + skin];
            if (kind === 'fbt') classes.push('fcu-widget--layout-' + this.designLayout());
            return classes.join(' ');
        },

        /**
         * The root's inline style: the offer's design as --fcu-* custom
         * properties. Mirrors Frontend::design_style_attr(): size and
         * spacing always, colours and type except on Adopt theme.
         */
        previewVars: function () {
            var d = this.currentOffer.design || {};
            var layout = this.previewLayoutVars(d);
            if (d.template === 'theme') return layout;

            var px = function (v) { return (Number(v) || 0) + 'px'; };
            var vars = {
                '--fcu-bg': d.bg_type === 'gradient'
                    ? 'linear-gradient(180deg, ' + d.bg_gradient_start + ', ' + d.bg_gradient_end + ')'
                    : d.bg_color,
                '--fcu-radius': px(d.corner_radius),
                '--fcu-border': px(d.border_size) + ' solid ' + d.border_color,
                '--fcu-border-color': d.border_color,
                '--fcu-title-size': px(d.title_size),
                '--fcu-title-color': d.title_color,
                '--fcu-ptitle-size': px(d.product_title_size),
                '--fcu-ptitle-color': d.product_title_color,
                '--fcu-variant-size': px(d.variant_size),
                '--fcu-variant-color': d.variant_color,
                '--fcu-price-size': px(d.price_size),
                '--fcu-price-color': d.price_color,
                '--fcu-sale-size': px(d.sale_price_size),
                '--fcu-sale-color': d.sale_price_color,
                '--fcu-btn-bg': d.button_color,
                '--fcu-btn-size': px(d.button_text_size),
                '--fcu-btn-color': d.button_text_color,
                '--fcu-btn-radius': px(d.button_radius),
                '--fcu-badge-bg': d.badge_bg,
                '--fcu-badge-size': px(d.badge_text_size),
                '--fcu-badge-color': d.badge_text_color,
                '--fcu-badge-border': px(d.badge_border_size) + ' solid ' + d.badge_border_color,
                '--fcu-badge-radius': px(d.badge_radius),
                '--fcu-label-bg': d.label_bg,
                '--fcu-label-size': px(d.label_text_size),
                '--fcu-label-color': d.label_text_color,
                '--fcu-label-border': px(d.label_border_size) + ' solid ' + d.label_border_color,
                '--fcu-label-radius': px(d.label_radius),
                // --fcu-check-color / --fcu-checkbox-border are emitted by the
                // server but read by no CSS, so the preview leaves them out.
                '--fcu-checkbox-color': d.checkbox_color
            };
            return layout + Object.keys(vars).map(function (name) {
                return name + ':' + String(vars[name] === undefined ? '' : vars[name]).replace(/[;"}]/g, '');
            }).join(';');
        },

        /** Mirrors Frontend::layout_style_vars(). */
        previewLayoutVars: function (d) {
            var vars = {};
            var sides = ['t', 'r', 'b', 'l'];
            (upfluentUpsAdmin.spacingElements || []).forEach(function (el) {
                [['margin', 'm'], ['padding', 'p']].forEach(function (pair) {
                    var box = d[el + '_' + pair[0]] || [];
                    sides.forEach(function (side, i) {
                        var v = box[i];
                        if (v !== '' && v !== undefined && v !== null && /^\d+$/.test(String(v).trim())) {
                            vars['--fcu-' + el + '-' + pair[1] + side] = Math.min(200, parseInt(v, 10)) + 'px';
                        }
                    });
                });
            });
            if (d.width_mode === 'fixed') {
                vars['--fcu-max-width'] = Math.min(2000, Math.max(200, parseInt(d.width, 10) || 600)) + 'px';
                var margins = {
                    left: { r: 'auto', l: '0' },
                    center: { r: 'auto', l: 'auto' },
                    right: { r: '0', l: 'auto' }
                }[d.align] || { r: 'auto', l: 'auto' };
                Object.keys(margins).forEach(function (side) {
                    if (!vars['--fcu-wrap-m' + side]) vars['--fcu-wrap-m' + side] = margins[side];
                });
            }
            return Object.keys(vars).map(function (name) { return name + ':' + vars[name] + ';'; }).join('');
        },

        /** Title as Frontend::effective_title() resolves it. */
        previewTitle: function () {
            return this.currentOffer.title || this.defaultCopy('title');
        },

        /**
         * Post-purchase headline, as post-purchase-widget.php resolves it:
         * its own text, else the offer title, else the default.
         */
        previewHeadline: function () {
            var o = this.currentOffer;
            return o.pp_headline || o.title || this.defaultCopy('pp_headline') || this.strings.completeOrder;
        },

        /** Post-purchase sub-headline and decline link; '' hides them. */
        previewSubheadline: function () {
            return String(this.currentOffer.pp_subheadline || '').trim();
        },

        previewDecline: function () {
            return String(this.currentOffer.pp_decline_text || '').trim();
        },

        /**
         * Picked offer products the storefront shows (a flagged one is left
         * out there: Frontend::get_product_data()), or sample rows until
         * something is picked.
         */
        previewProducts: function () {
            var flags = this.productFlags;
            var items = this.currentOffer.offer_products || [];
            if (items.length) {
                return items.filter(function (item) { return !flags[item.product_id]; }).map(function (item) {
                    return {
                        label: item.label || ('#' + item.product_id),
                        price: Number(item.price) || 0,
                        image: item.image || ''
                    };
                });
            }
            return [
                { label: this.strings.sampleProduct.replace('%d', 1), price: 3000, image: '' },
                { label: this.strings.sampleProduct.replace('%d', 2), price: 6000, image: '' }
            ];
        },

        previewUsesSamples: function () {
            var kind = this.previewKind();
            if (kind === 'volume') {
                var trigger = this.previewTrigger();
                return !trigger || !!trigger.sample;
            }
            return !(this.currentOffer.offer_products || []).length;
        },

        /**
         * The product being viewed. The storefront prepends it to an FBT
         * bundle and sells volume tiers of it; with specific trigger products
         * the first one it shows stands in, otherwise the first offer
         * product's price. null when every chosen trigger is flagged: the
         * storefront loads no trigger row then (bundle_products()).
         */
        previewTrigger: function () {
            var info = this.productInfo;
            var ids = this.currentOffer.trigger_mode === 'specific_products' ? (this.currentOffer.trigger_products || []) : [];
            var flagged = false;
            for (var i = 0; i < ids.length; i++) {
                var p = info[ids[i]];
                if (!p) continue;
                if (this.productFlags[ids[i]]) {
                    flagged = true;
                    continue;
                }
                return { label: p.title, price: Number(p.price) || 0, image: p.image || '', is_trigger: true };
            }
            if (flagged) return null;
            var first = this.previewProducts()[0];
            return { label: this.strings.productViewed, price: first ? first.price : 3000, image: '', is_trigger: true, sample: true };
        },

        /**
         * The rows the widget lists (and prices its discount over), as
         * Frontend::bundle_products(): no row at all without an offer product.
         */
        previewItems: function () {
            var items = this.previewProducts();
            if (this.previewKind() !== 'fbt' || !items.length) return items;
            var trigger = this.previewTrigger();
            return trigger ? [trigger].concat(items) : items;
        },

        /** A fixed discount as stored cents (the field holds a currency amount). */
        discountCents: function () {
            return this.amountToCents(this.currentOffer.discount_value);
        },

        /**
         * Should the editor ask how a fixed amount treats quantities? Only
         * when shoppers can pick quantities.
         */
        showsFixedMode: function () {
            return this.currentOffer.offer_type === 'frequently_bought_together'
                && this.currentOffer.discount_type === 'fixed'
                && !!this.currentOffer.show_quantity_picker;
        },

        /**
         * A fixed bundle discount as the percentage every discounted unit
         * gets: the amount over one unit of every row (Offer::
         * fixed_discount_pct() over Frontend::bundle_value(), as the claim
         * handler and frontend.js compute it).
         */
        fixedPct: function () {
            var value = this.previewItems().reduce(function (sum, item) { return sum + item.price; }, 0);
            if (value <= 0) return 0;
            return Math.min(100, this.discountCents() / value * 100);
        },

        /**
         * What a shopper who buys `qty` of every product in the bundle saves
         * in total, priced as the cart charges it: the percentage on one unit
         * of each line ('bundle') or on `qty` units ('set';
         * Offer::fixed_discount_units()), within limit_discount_qty.
         */
        fixedSaving: function (qty) {
            var self = this;
            var pct = this.fixedPct();
            var units = this.currentOffer.fixed_discount_mode === 'set' ? qty : 1;
            var limit = Math.max(0, parseInt(this.currentOffer.limit_discount_qty, 10) || 0);
            if (limit > 0) units = Math.min(units, limit);
            var linePct = units >= qty ? pct : Math.round(pct * (units / qty) * 10000) / 10000;
            return this.previewItems().reduce(function (sum, item) {
                if (item.is_trigger && !self.currentOffer.discount_trigger_item) return sum;
                return sum + (item.price - self.discountedUnitPrice(item.price, linePct)) * qty;
            }, 0);
        },

        /** The line under the two choices: what three of each comes to. */
        fixedModeExample: function () {
            if (!this.showsFixedMode() || this.discountCents() <= 0) return '';
            return upfluentUpsAdmin.strings.fixedExample
                .replace('%1$d', 3)
                .replace('%2$s', this.formatCents(this.fixedSaving(3)));
        },

        /**
         * The discount percentage the widget prices with
         * (Frontend::calculate_offer_pricing()): a fixed amount becomes its
         * share of one unit of every row. Single-add widgets only honour
         * percentages.
         */
        previewPct: function () {
            var kind = this.previewKind();
            var type = this.currentOffer.discount_type;
            var value = parseFloat(this.currentOffer.discount_value) || 0;
            if (kind === 'volume' || value <= 0) return 0;
            if (['cross_sell', 'add_on'].indexOf(kind) !== -1 && type !== 'percentage') return 0;
            if (type === 'percentage') return Math.min(100, value);
            if (type === 'fixed') return this.fixedPct();
            return 0;
        },

        /**
         * Offer::discounted_unit_price(): discounted and rounded per unit,
         * to a whole currency unit where the currency has no minor unit
         * (currency.round_to is 100 there, otherwise 1).
         */
        discountedUnitPrice: function (price, pct) {
            pct = Math.min(100, Math.max(0, pct || 0));
            if (pct <= 0 || price <= 0) return price;
            var unit = this.currencyRoundTo();
            return Math.max(0, Math.round(price * (1 - pct / 100) / unit) * unit);
        },

        /**
         * The percentage one row earns under the FBT bundle rules, as the
         * storefront prices it (bundleValueFor() in frontend.js,
         * Offer::bundle_item_discount_pct()): nothing when an added product
         * is required and none is ticked (an unticked row shows what it costs
         * once added), nothing on the trigger row when it is excluded.
         */
        previewItemPct: function (item) {
            var pct = this.previewPct();
            if (this.previewKind() !== 'fbt' || pct <= 0) return pct;
            var self = this;
            var hasUpsell = this.previewItems().some(function (i) { return !i.is_trigger && self.previewItemChecked(i); });
            if (this.currentOffer.require_upsell_item && !hasUpsell && this.previewItemChecked(item)) return 0;
            if (item.is_trigger && !this.currentOffer.discount_trigger_item) return 0;
            return pct;
        },

        previewItemPrice: function (item, discounted) {
            return discounted ? this.discountedUnitPrice(item.price, this.previewItemPct(item)) : item.price;
        },

        /** The rows the button buys: the ticked ones on a bundle, all of them elsewhere. */
        previewBoughtItems: function () {
            var self = this;
            var items = this.previewItems();
            return this.previewKind() === 'fbt' ? items.filter(function (i) { return self.previewItemChecked(i); }) : items;
        },

        /** What the bought rows cost without the offer ({compared_at}). */
        previewComparedTotal: function () {
            return this.previewBoughtItems().reduce(function (sum, item) { return sum + item.price; }, 0);
        },

        previewItemDiscounted: function (item) {
            return this.previewItemPrice(item, true) < item.price;
        },

        /** The bought rows at the offer price (sum of discounted unit prices). */
        previewDiscountedTotal: function () {
            var self = this;
            return this.previewBoughtItems().reduce(function (sum, item) {
                return sum + self.previewItemPrice(item, true);
            }, 0);
        },

        previewDiscountTotal: function () {
            return this.previewComparedTotal() - this.previewDiscountedTotal();
        },

        /** FBT rows start ticked (unless preselect is off); add-ons never do. */
        previewItemChecked: function (item) {
            if (item.is_trigger) return true;
            return this.previewKind() === 'fbt' && this.currentOffer.preselect_items !== false;
        },

        previewDiscountChip: function () {
            var label = (this.currentOffer.discount_label || '').trim();
            if (!label || this.currentOffer.discount_type === 'none' || !(parseFloat(this.currentOffer.discount_value) > 0)) {
                return '';
            }
            var amount = this.currentOffer.discount_type === 'percentage'
                ? (parseFloat(this.currentOffer.discount_value) + '%')
                : this.formatCents(this.discountCents());
            return label.replace('{discount}', amount);
        },

        /** Post-purchase "Save …" chip (post-purchase-widget.php). */
        previewSaveText: function () {
            return this.currentOffer.discount_type === 'percentage'
                ? this.strings.savePct.replace('%s', parseFloat(this.currentOffer.discount_value)).replace('%%', '%')
                : this.strings.saveAmount.replace('%s', this.formatCents(this.previewDiscountTotal()));
        },

        /** Benefit bullets as sanitize_bullets() keeps them: trimmed, max 6. */
        previewBullets: function () {
            return String(this.currentOffer.pp_bullets_text || '').split(/\r\n|\r|\n/)
                .map(function (line) { return line.trim(); })
                .filter(Boolean)
                .slice(0, 6);
        },

        /** The post-purchase countdown at its starting value, as m:ss. */
        previewTimerClock: function () {
            var s = Math.max(0, Number(this.currentOffer.pp_timer_seconds) || 0);
            return Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0');
        },

        /**
         * Fill the storefront countdown markup (printed by the server, with or
         * without the days unit) with the configured length, as frontend.js
         * shows it on first view.
         */
        previewCountdown: function (el) {
            var total = Math.max(1, Number(this.currentOffer.countdown_minutes) || 120) * 60;
            var units = {
                days: Math.floor(total / 86400),
                hrs: Math.floor((total % 86400) / 3600),
                mins: Math.floor((total % 3600) / 60),
                secs: 0
            };
            Object.keys(units).forEach(function (unit) {
                el.querySelectorAll('[data-fcu-cd-' + unit + ']').forEach(function (node) {
                    node.textContent = String(units[unit]).padStart(2, '0');
                });
            });
        },

        /**
         * Volume tiers of the product being viewed, as
         * Frontend::volume_tiers() builds them: quantity name, the
         * merchant's label (dropped when it repeats "Most popular"), and totals
         * at the tier discount after limit_discount_qty, rounded per unit.
         */
        previewTiers: function () {
            var self = this;
            var o = this.currentOffer;
            var trigger = this.previewTrigger();
            var price = !trigger || trigger.sample ? 3000 : trigger.price;
            var str = this.strings;
            var single = { qty: 1, name: str.single, label: '', sub: str.standardPrice, popular: false, chip: false };
            var rows = [];

            if (o.volume_mode === 'buy_x_get_y') {
                var buy = Math.max(1, parseInt(o.volume_buy_qty, 10) || 0);
                var get = Math.max(1, parseInt(o.volume_get_qty, 10) || 0);
                rows.push(single);
                rows.push({ qty: buy + get, name: str.buyXGetY.replace('%1$d', buy).replace('%2$d', get), label: '', sub: '', popular: true, chip: false });
            } else {
                var tiers = (o.volume_tiers || []).filter(function (t) { return t && typeof t === 'object'; });
                if (!tiers.some(function (t) { return parseInt(t.qty, 10) === 1; })) rows.push(single);
                tiers.forEach(function (t) {
                    var qty = Math.max(1, parseInt(t.qty, 10) || 1);
                    var label = String(t.label || '').trim();
                    if (t.popular && label.toLowerCase() === String(str.mostPopular).toLowerCase()) label = '';
                    rows.push({ qty: qty, name: self.countLabel(str.itemsByQty, qty), label: label, sub: '', popular: !!t.popular, chip: true });
                });
            }

            var limit = Math.max(0, parseInt(o.limit_discount_qty, 10) || 0);
            return rows.map(function (row) {
                var pct = self.volumePct(row.qty);
                // CartHandler::effective_discount_pct(): the limit spreads over the line
                var charge = (pct > 0 && limit > 0 && row.qty > limit) ? pct * (limit / row.qty) : pct;
                var original = price * row.qty;
                var total = self.discountedUnitPrice(price, charge) * row.qty;
                var pctText = String(Math.round(pct * 100) / 100);
                return Object.assign({}, row, {
                    pct: pct,
                    chipText: str.pctOff.replace('%s', pctText + '%'),
                    original: original,
                    total: total,
                    save: original - total,
                    sub: row.sub || ((original - total) > 0 ? str.youSave.replace('%s', self.formatCents(original - total)) : '')
                });
            });
        },

        /**
         * A count label in the plural form of its count (Admin::count_labels():
         * one template per count up to the fields' maximum, the last one past it).
         */
        countLabel: function (byCount, n) {
            byCount = byCount || {};
            var keys = Object.keys(byCount);
            var tpl = byCount[n] || byCount[keys[keys.length - 1]] || '%d';
            return String(tpl).replace('%d', n);
        },

        /** Offer::volume_discount_pct(): best tier at or below qty, or Buy X get Y. */
        volumePct: function (qty) {
            var o = this.currentOffer;
            if (o.volume_mode === 'buy_x_get_y') {
                var buy = Math.max(1, parseInt(o.volume_buy_qty, 10) || 0);
                var get = Math.max(0, parseInt(o.volume_get_qty, 10) || 0);
                if (get < 1) return 0;
                var free = Math.floor(qty / (buy + get)) * get;
                return free < 1 ? 0 : Math.round(free / qty * 100 * 10000) / 10000;
            }
            var bestQty = 0;
            var best = 0;
            (o.volume_tiers || []).forEach(function (t) {
                var tq = parseInt(t && t.qty, 10) || 0;
                if (tq >= 1 && qty >= tq && tq > bestQty) {
                    bestQty = tq;
                    best = Math.min(100, Math.max(0, parseFloat(t.discount) || 0));
                }
            });
            return best;
        },

        /** {total} / {compared_at} filled in, as the templates do. */
        previewMergeTags: function (text, total, original) {
            return String(text)
                .split('{total}').join(this.formatCents(total))
                .split('{compared_at}').join(total < original ? this.formatCents(original) : '');
        },

        previewButtonText: function () {
            return this.previewMergeTags(this.currentOffer.button_text || this.defaultCopy('button_text'),
                this.previewDiscountedTotal(), this.previewComparedTotal());
        },

        /** Volume button: priced from the first (selected) tier. */
        previewVolumeButtonText: function () {
            var first = this.previewTiers()[0] || { total: 0, original: 0 };
            return this.previewMergeTags(this.currentOffer.button_text || this.defaultCopy('button_text'), first.total, first.original);
        },

        /** Post-purchase accept button: its own text, else the button text, else the default. */
        previewAcceptText: function () {
            return this.previewMergeTags(
                this.currentOffer.pp_accept_text || this.currentOffer.button_text || this.defaultCopy('pp_accept_text'),
                this.previewDiscountedTotal(), this.previewComparedTotal());
        },

        /** "Buy all 3:" counts the rows that render ticked, as the template does. */
        previewAzLabel: function () {
            var self = this;
            var n = this.previewItems().filter(function (item) { return self.previewItemChecked(item); }).length;
            if (n > 1) return this.countLabel(this.strings.buyAllByCount, n);
            return n === 1 ? this.strings.buyOne : this.strings.selectBelow;
        },

        /**
         * The buy bar's price with raised cents. Mirrors
         * Frontend::price_superscript_html(): a digit must sit to the LEFT
         * of the separator so a separator inside the currency symbol is never
         * mistaken for the decimal point. Returns escaped HTML.
         */
        previewAzPrice: function () {
            var div = document.createElement('div');
            div.textContent = this.formatCents(this.previewDiscountedTotal());

            // Zero-decimal currencies have no separator and nothing to raise.
            var sep = (upfluentUpsAdmin.currency || {}).dec_sep || '';
            if (!sep) return div.innerHTML;
            var escSep = sep.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
            var sepHtml = document.createElement('div');
            sepHtml.textContent = sep;
            return div.innerHTML.replace(new RegExp('(\\d)' + escSep + '(\\d+)'),
                '$1<span class="fcu-visually-hidden">' + sepHtml.innerHTML + '</span><sup>$2</sup>');
        },

        /**
         * Generic AJAX helper.
         */
        ajax: function (action, params) {
            var self = this;
            var formData = new FormData();
            formData.append('action', action);
            formData.append('nonce', upfluentUpsAdmin.nonce);

            Object.keys(params).forEach(function (key) {
                formData.append(key, params[key]);
            });

            return fetch(upfluentUpsAdmin.ajaxUrl, {
                method: 'POST',
                credentials: 'same-origin',
                body: formData
            })
            .then(function (res) { return res.json(); })
            .then(function (response) {
                if (response.success) {
                    return response.data;
                }
                // Business error: surface the server's message and mark it so
                // the network catch below doesn't overwrite it with a generic one.
                var err = new Error(typeof response.data === 'string' ? response.data : self.strings.errorGeneric);
                err.fcuHandled = true;
                self.notify(err.message, 'error');
                throw err;
            })
            .catch(function (err) {
                if (!err || !err.fcuHandled) {
                    self.notify(self.strings.requestFailed, 'error');
                }
                throw err;
            });
        }
    };
}

/**
 * FluentHub sidebar: mark our entry active and open the section holding it.
 *
 * Workaround: FluentHub marks the current app from the page slug and ours is a
 * deliberately hidden entry, so nothing looks selected; this walks the DOM the
 * portal rendered (no documented API). Can go when FluentHub derives the active
 * state from parent_slug. Checked against FluentHub 2026-09.
 *
 * The portal's own script only opens a product section on click, and it marks
 * the "current" app from the page slug — which for us is deliberately a hidden
 * entry, so nothing would look selected while our page is open. This walks the
 * sidebar the portal already rendered and lights up the link that points here.
 *
 * Entirely cosmetic and entirely defensive: every lookup is guarded, so if
 * FluentHub changes its markup this quietly does nothing rather than breaking
 * the page.
 */
(function () {
    function syncFluentHubSidebar() {
        // Scope to the sidebar specifically. The shell renders .fui-mobile-nav
        // BEFORE #fui-sidebar, so querying the whole .fluent_uui root matches a
        // mobile-nav item first — and those are display:none on desktop, which
        // left the real sidebar link untouched and its section collapsed.
        var sidebar = document.getElementById('fui-sidebar');
        if (!sidebar) {
            return; // not inside the portal — nothing to sync
        }

        var links = sidebar.querySelectorAll('a[href*="page=upfluent-ups"]');
        if (!links.length) {
            return;
        }

        var chosen = links[0];
        chosen.classList.add('active');

        // Open the collapsible item and the product section around it, matching
        // what a click on that link would have done.
        var item = chosen.closest('.fui-item--has-sub');
        if (item) {
            item.classList.add('is-open');
        }

        var section = chosen.closest('.fui-product-section');
        if (section) {
            section.classList.add('is-open');
            var header = section.querySelector('.fui-product-header');
            if (header) {
                header.setAttribute('aria-expanded', 'true');
            }
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', syncFluentHubSidebar);
    } else {
        syncFluentHubSidebar();
    }
})();
