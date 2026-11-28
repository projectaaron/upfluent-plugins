/**
 * Upsell & Cross-Sell for FluentCart - Frontend JS
 *
 * Handles:
 * - FBT: "Claim Offer" button -> add selected items to cart
 * - FBT: Checkbox toggling -> recalculate displayed total
 * - Variant dropdowns -> update prices and variation IDs
 * - Cross-sell: scrolling row with prev/next arrows and "+ Add" buttons
 * - Add-on ticks, volume tiers, post-purchase accept
 * - Cart-dependent options after load (upfluent_ups_cart_state), so cached pages work
 * - FluentCart's own cart and variation events, so the widgets follow the page
 * - One status line per widget for results and errors
 * - Impression tracking via IntersectionObserver + sendBeacon
 * - Cart drawer refresh after an add (FluentCart's own, with a fallback)
 */
(function () {
    'use strict';

    var data = window.upfluentUpsData || {};
    var i18n = data.i18n || {};
    var tracked = {};
    // The visitor's cart as upfluent_ups_cart_state reported it, kept current by every
    // add and remove on this page and by FluentCart's own cart events:
    // variation IDs in the cart, which offer added each line (variation
    // ID -> offer ID) and each line's quantity (variation ID -> quantity,
    // only for lines whose quantity is known).
    var cart = { ids: [], lines: {}, qty: {} };
    // Has the server's view of the cart been applied (or found unnecessary)?
    var cartLoaded = false;
    // Counts every cart change this page learns of, so a slower, older
    // upfluent_ups_cart_state answer can never overwrite newer cart contents.
    var cartSeq = 0;
    var cartTimer = null;
    var reduceMotion = !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);

    /**
     * POST an admin-ajax action as FormData and resolve the parsed JSON.
     * Always resolves. The server's own JSON is passed through on any status
     * (its 400/404 errors carry the message the shopper should see); a network
     * failure or a non-JSON body becomes a { success: false } response with a
     * generic message, so callers have one failure path.
     *
     * A 403 means the nonce printed into the (page-cached) product page has
     * expired: fetch a fresh one from the uncached upfluent_ups_nonce action and retry once.
     */
    function postForm(action, params, retried) {
        var formData = new FormData();
        formData.append('action', action);
        formData.append('nonce', data.nonce);
        Object.keys(params || {}).forEach(function (k) { formData.append(k, params[k]); });
        return fetch(data.ajaxUrl, {
            method: 'POST',
            credentials: 'same-origin',
            body: formData
        }).then(function (res) {
            if (res.status === 403 && !retried) {
                return fetch(data.ajaxUrl + '?action=upfluent_ups_nonce', { credentials: 'same-origin', cache: 'no-store' })
                    .then(function (r) { return r.json(); })
                    .then(function (json) {
                        data.nonce = json.data.nonce;
                        return postForm(action, params, true);
                    });
            }
            return res.json();
        }).then(function (json) {
            if (json && typeof json === 'object') return json;
            throw new Error('Unexpected response');
        }).catch(function () {
            return { success: false, data: { message: i18n.unreachable } };
        });
    }

    /**
     * Initialize all offer widgets on the page.
     */
    function init() {
        var widgets = document.querySelectorAll('[data-fcu-offer]');
        if (!widgets.length) return;

        widgets.forEach(function (widget) {
            var type = widget.getAttribute('data-fcu-type');
            if (type === 'cross_sell') {
                setupCrossSell(widget);
            } else if (type === 'product_add_on') {
                setupAddOn(widget);
            } else if (type === 'volume_discount') {
                setupVolume(widget);
            } else if (type === 'post_purchase') {
                setupPostPurchase(widget);
            } else if (type === 'fbt') {
                setupFBT(widget);
            }
            setupCountdown(widget);
            // An offer that is cooling off after its countdown is not shown.
            if (!widget.hidden) observeImpression(widget);
        });

        // FluentCart's own events (FluentCartApp.js and SingleProduct.js, read
        // in 2.3.3; both are dispatched on window). Without them nothing here
        // runs and the widgets behave as they do on load.
        window.addEventListener('fluentCartNotifyCartDrawerItemChanged', onCartEvent);
        window.addEventListener('fluentCartSingleProductVariationChanged', onVariationEvent);
        followRenderedVariation(widgets);

        loadCartState();
    }

    // ─── Status line and busy state ───

    /**
     * Show a result in the widget's status line (role="status", so screen
     * readers announce it). Theme-overridden templates may lack the element.
     */
    function setStatus(widget, text, isError) {
        var el = widget.querySelector('.fcu-widget__status');
        if (!el) {
            el = document.createElement('p');
            el.className = 'fcu-widget__status';
            el.setAttribute('role', 'status');
            widget.appendChild(el);
        }
        el.textContent = text || '';
        el.classList.toggle('fcu-widget__status--error', !!isError);
        return el;
    }

    /** Result of a successful claim: say which items could not be added. */
    function claimedStatus(widget, response) {
        var errors = (response.data && response.data.errors) || [];
        if (errors.length) {
            return setStatus(widget, i18n.partial + ' ' + errors.join(' '), true);
        }
        return setStatus(widget, i18n.added, false);
    }

    function failedStatus(widget, response) {
        setStatus(widget, (response.data && response.data.message) || i18n.failed, true);
    }

    /**
     * "Added to your cart" stops being true once FluentCart's drawer takes an
     * item this widget added out of the cart: the line is cleared.
     */
    function clearStaleStatus(widget) {
        var added = widget.fcuAdded;
        if (!added || !added.length) return;
        if (added.every(function (id) { return cart.ids.indexOf(id) !== -1; })) return;
        widget.fcuAdded = null;
        var el = widget.querySelector('.fcu-widget__status');
        if (el && !el.classList.contains('fcu-widget__status--error')) el.textContent = '';
    }

    /** Add a link after the status text. Nothing without both a label and a URL. */
    function appendLink(status, url, label) {
        if (!url || !label) return;
        var link = document.createElement('a');
        link.href = url;
        link.textContent = label;
        status.appendChild(document.createTextNode(' '));
        status.appendChild(link);
    }

    function setBusy(btn, busy) {
        btn.disabled = busy;
        btn.classList.toggle('fcu-widget__btn--loading', busy);
        btn.setAttribute('aria-busy', busy ? 'true' : 'false');
    }

    function isBusy(widget) {
        return !!widget.querySelector('.fcu-widget__btn--loading, .fcu-addon-card--busy');
    }

    /**
     * An offer whose countdown ran out while an add was in flight hides once
     * the add is done (the offer ends with its countdown: owner decision).
     */
    function expireIfDue(widget) {
        if (widget.hidden || !widget.classList.contains('fcu-widget--expired') || isBusy(widget)) return;
        endOffer(widget);
    }

    /**
     * Hide an offer that has ended. When keyboard focus is inside it, a short
     * line takes the widget's place and receives the focus, so the shopper
     * hears what happened and keeps their place on the page. Without that
     * line's text (upfluentUpsData.i18n.offerEnded) the widget waits until focus has
     * left it instead.
     */
    function endOffer(widget) {
        if (!widget.contains(document.activeElement)) {
            widget.hidden = true;
            return;
        }
        if (!i18n.offerEnded) {
            if (widget.hasAttribute('data-fcu-ending')) return;
            widget.setAttribute('data-fcu-ending', '1');
            widget.addEventListener('focusout', function () {
                setTimeout(function () { expireIfDue(widget); }, 0);
            });
            return;
        }
        var note = document.createElement('p');
        note.className = 'fcu-offer-ended';
        note.tabIndex = -1;
        note.textContent = i18n.offerEnded;
        widget.parentNode.insertBefore(note, widget.nextSibling);
        widget.hidden = true;
        note.focus();
    }

    // ─── Where the cart is (drawer, cart page, checkout) ───

    function isPostPurchase(widget) {
        return widget.getAttribute('data-fcu-context') === 'post_purchase' ||
            widget.getAttribute('data-fcu-type') === 'post_purchase';
    }

    function drawerNode() {
        return document.querySelector('[data-fluent-cart-cart-drawer]');
    }

    /**
     * FluentCart renders no drawer on its checkout and receipt pages and says
     * so in fluentcart_drawer_vars.is_drawer_hidden (AssetLoader.php, 2.3.3).
     * FluentCartApp.js tests it with == "1" and then leaves the drawer's own
     * buttons unbound, so a drawer must never be put on such a page.
     */
    function drawerSwitchedOff() {
        var vars = window.fluentcart_drawer_vars;
        return !!vars && (vars.is_drawer_hidden === true || String(vars.is_drawer_hidden) === '1');
    }

    /** Open FluentCart's cart drawer. False when this page has none. */
    function openDrawer() {
        if (drawerSwitchedOff() || !drawerNode()) return false;
        var fc = window.fluentCartCart;
        if (fc && typeof fc.openModal === 'function') {
            fc.openModal();
        } else {
            openCartDrawerCSS();
        }
        return true;
    }

    /**
     * Where the shopper goes next when everything offered is in the cart:
     * checkout on the thank-you page, otherwise the cart (the drawer when the
     * page has one, else the store's cart page), else checkout. Null when
     * there is nowhere to send them.
     */
    function wayOn(widget) {
        if (isPostPurchase(widget) && data.checkoutUrl && i18n.checkout) {
            return { label: i18n.checkout, url: data.checkoutUrl, drawer: false };
        }
        var drawer = !drawerSwitchedOff() && !!drawerNode();
        if (i18n.viewCart && (drawer || data.cartUrl)) {
            return { label: i18n.viewCart, url: data.cartUrl || '', drawer: drawer };
        }
        if (data.checkoutUrl && i18n.checkout) {
            return { label: i18n.checkout, url: data.checkoutUrl, drawer: false };
        }
        return null;
    }

    /**
     * After a successful add: show the result and give the shopper a way on.
     * On the thank-you page (options.redirect) the browser leaves for
     * checkout: the order there is already paid and FluentCart shows no cart.
     * Elsewhere the drawer is refreshed and, when the page has none (drawer
     * switched off, FluentCart's checkout page), the status line links to the
     * cart and to checkout.
     *
     * Resolves false when the browser is leaving the page (the caller keeps
     * its busy state), true otherwise.
     */
    function afterAdd(widget, response, options) {
        var errors = (response.data && response.data.errors) || [];

        if (options.redirect && isPostPurchase(widget) && data.checkoutUrl) {
            if (!errors.length) {
                setStatus(widget, i18n.redirecting, false);
                window.location.href = data.checkoutUrl;
                return Promise.resolve(false);
            }
            // Some items were refused: say so, and let the shopper go on.
            appendLink(claimedStatus(widget, response), data.checkoutUrl, i18n.checkout);
            return Promise.resolve(true);
        }

        return refreshCart(options.open).then(function (hasDrawer) {
            var status = errors.length ? claimedStatus(widget, response) : setStatus(widget, options.text || i18n.added, false);
            widget.fcuAdded = options.removed ? null : ((response.data && response.data.variation_ids) || []).map(Number);
            if (!hasDrawer && !options.removed) {
                appendLink(status, data.cartUrl, i18n.viewCart);
                appendLink(status, data.checkoutUrl, i18n.checkout);
            }
            return true;
        });
    }

    // ─── Cart-dependent options (cache-safe) ───

    /**
     * Can this visitor have a cart? FluentCart finds a cart by its
     * fct_cart_hash cookie (set without HttpOnly, api/Cookie/Cookie.php) or by
     * the logged-in user (CartResource::getOrSetCartForThisDevice(), 2.3.3).
     * With neither, upfluent_ups_cart_state can only answer "empty". Without the
     * loggedIn key nothing is known about the visitor, so the answer is yes.
     */
    function mayHaveCart() {
        if (!('loggedIn' in data) || (data.loggedIn && data.loggedIn !== '0')) return true;
        try {
            return /(?:^|;\s*)fct_cart_hash=[^;]/.test(document.cookie || '');
        } catch (e) {
            return true;
        }
    }

    /** Does any widget in view show something that depends on the cart? */
    function needsCartState() {
        return !!document.querySelector('[data-fcu-offer]:not([hidden]):not([data-fcu-type="volume_discount"])');
    }

    /**
     * The widget HTML is the same for every visitor (product pages are
     * page-cached), so "In your cart" rows, "Hide products already in cart"
     * and the cart half of "Only if trigger in cart" are applied here from one
     * uncached request. The server still enforces all of it when an item is
     * added. A visitor who cannot have a cart costs no request.
     */
    function loadCartState() {
        if (!needsCartState() || !mayHaveCart()) {
            cartLoaded = true;
            return;
        }
        requestCartState();
    }

    function requestCartState() {
        var widgets = document.querySelectorAll('[data-fcu-offer]');
        var ids = [];
        widgets.forEach(function (w) {
            if (w.hasAttribute('data-fcu-hide-in-cart') || w.hasAttribute('data-fcu-gate')) {
                ids.push(w.getAttribute('data-fcu-offer'));
            }
        });

        var seq = ++cartSeq;
        postForm('upfluent_ups_cart_state', { offers: ids.join(',') }).then(function (response) {
            if (!response.success || seq !== cartSeq) return;
            var first = !cartLoaded;
            var open = (response.data.trigger_in_cart || []).map(String);
            cartLoaded = true;
            cart.ids = (response.data.variation_ids || []).map(Number);
            cart.lines = response.data.offer_lines || {};
            cart.qty = response.data.quantities || {};

            widgets.forEach(function (w) {
                // Rows are hidden once, on load: taking a row away while the
                // shopper is using the widget would move the page under them.
                if (first && w.hasAttribute('data-fcu-hide-in-cart') && cart.ids.length) {
                    hideCartItems(w, cart.ids);
                }
                // Post-purchase rows are not re-priced in the browser, so a
                // gated post-purchase discount stays hidden (it then charges
                // less than shown, never more).
                if (w.hasAttribute('data-fcu-gate') && w.getAttribute('data-fcu-type') !== 'post_purchase') {
                    w.setAttribute('data-fcu-gate', open.indexOf(w.getAttribute('data-fcu-offer')) !== -1 ? 'open' : 'closed');
                }
                markInCart(w);
            });
        });
    }

    /**
     * FluentCart changed the cart (its Add To Cart button, the drawer's
     * quantity and remove buttons, a drawer refresh). FluentCartApp.js 2.3.3
     * dispatches fluentCartNotifyCartDrawerItemChanged on window with
     * detail.response = the cart's lines (each with object_id = variation ID
     * and other_info); its getCart() dispatches it with no detail. Rows,
     * totals and the claim buttons follow at once; whether a cart-gated
     * discount still applies is the server's call, so those widgets ask again.
     */
    function onCartEvent(e) {
        if (notifying) return;
        var items = e && e.detail ? e.detail.response : null;

        if (Array.isArray(items)) {
            var ids = [];
            var lines = {};
            var qty = {};
            items.forEach(function (item) {
                var id = Number(item && item.object_id);
                if (!id) return;
                ids.push(id);
                if (Number(item.quantity) > 0) qty[id] = Number(item.quantity);
                // As CartHandler::cart_offer_lines(): a typed promotion
                // (FluentCart Pro's order bump) is not an offer line.
                var info = item.other_info || {};
                if (info.promotion_id && !info.promotion_type) lines[id] = Number(info.promotion_id);
            });
            cartSeq++;
            cart.ids = ids;
            cart.lines = lines;
            cart.qty = qty;
            document.querySelectorAll('[data-fcu-offer]').forEach(function (w) {
                markInCart(w);
                clearStaleStatus(w);
            });
            if (cartLoaded && !document.querySelector('[data-fcu-gate]')) return;
        }

        if (!needsCartState()) return;
        clearTimeout(cartTimer);
        cartTimer = setTimeout(requestCartState, 150);
    }

    /**
     * Record items this page just put in the cart, and show them everywhere.
     * `quantities` (variation ID -> quantity) is given where the add knows
     * its line's quantity; any other line's quantity becomes unknown.
     */
    function cartAdded(variationIds, offerId, quantities) {
        (variationIds || []).forEach(function (id) {
            id = Number(id);
            if (cart.ids.indexOf(id) === -1) cart.ids.push(id);
            cart.lines[id] = Number(offerId);
            if (quantities && quantities[id]) cart.qty[id] = Number(quantities[id]);
            else delete cart.qty[id];
        });
        document.querySelectorAll('[data-fcu-offer]').forEach(markInCart);
    }

    function cartRemoved(variationId) {
        variationId = Number(variationId);
        cart.ids = cart.ids.filter(function (id) { return id !== variationId; });
        delete cart.lines[variationId];
        delete cart.qty[variationId];
        document.querySelectorAll('[data-fcu-offer]').forEach(markInCart);
    }

    /**
     * A row that is in the cart and out of the offer shows a tick where its
     * checkbox was (a disabled box, ticked or not, reads as unavailable).
     * Rows without a checkbox (post-purchase) get the tick at their end.
     */
    function setDoneMark(card, cb, on) {
        var mark = card.querySelector('.fcu-product-card__done');
        if (on && !mark) {
            mark = document.createElement('span');
            mark.className = 'fcu-product-card__done';
            mark.setAttribute('aria-hidden', 'true');
            if (cb) {
                cb.parentNode.insertBefore(mark, cb.nextSibling);
            } else {
                card.appendChild(mark);
            }
        }
        if (mark) mark.hidden = !on;
        if (cb) cb.hidden = on;
    }

    /**
     * An offer add never merges into a cart line (the server skips a variation
     * that is already in the cart), so a row whose variation is in the cart
     * says "In your cart" and leaves the claim and the totals. Add-on boxes
     * show their line ticked; only a line this offer added can be unticked.
     * Volume tiers replace their line, so they are left alone.
     */
    function markInCart(widget) {
        var type = widget.getAttribute('data-fcu-type');
        var offerId = Number(widget.getAttribute('data-fcu-offer'));

        if (type === 'product_add_on') {
            widget.querySelectorAll('.fcu-addon-card').forEach(function (card) {
                if (card.classList.contains('fcu-addon-card--busy')) return;
                var cb = card.querySelector('.fcu-addon-check');
                if (!cb) return;
                var vid = Number(cb.value);
                var inCart = cart.ids.indexOf(vid) !== -1;
                var own = Number(cart.lines[vid]) === offerId;
                cb.checked = inCart;
                cb.disabled = inCart && !own;
                // A ticked row shows its line's quantity.
                var qtyInput = card.querySelector('.fcu-qty-input');
                if (qtyInput && inCart && cart.qty[vid]) qtyInput.value = cart.qty[vid];
                card.classList.toggle('fcu-product-card--in-cart', inCart && !own);
                setDoneMark(card, cb, inCart && !own);
                syncAddOn(card);
            });
            recalcDiscounts(widget);
            return;
        }

        if (type === 'fbt' || type === 'post_purchase') {
            widget.querySelectorAll('.fcu-product-card').forEach(function (card) {
                var inCart = cart.ids.indexOf(Number(card.getAttribute('data-variation-id'))) !== -1;
                var was = card.classList.contains('fcu-product-card--in-cart');
                if (inCart === was) return;
                card.classList.toggle('fcu-product-card--in-cart', inCart);
                var state = card.querySelector('[data-fcu-in-cart]');
                if (state) state.hidden = !inCart;
                var cb = card.querySelector('.fcu-product-check');
                if (cb) {
                    cb.disabled = inCart;
                    // The trigger row is always part of the bundle once it
                    // leaves the cart; other rows wait for the shopper.
                    cb.checked = !inCart && cb.classList.contains('fcu-product-check--locked');
                }
                setDoneMark(card, cb, inCart);
            });
            if (type === 'fbt') refreshBundle(widget);
            else updatePostPurchaseTotal(widget);
            return;
        }

        // Cross-sell: the row's Add button turns into the state. Only its
        // visible words change; the product name hidden after them stays, so
        // it reads "In your cart: {product}".
        widget.querySelectorAll('[data-fcu-add-single]').forEach(function (btn) {
            if (btn.classList.contains('fcu-widget__btn--loading')) return;
            var inCart = cart.ids.indexOf(Number(btn.getAttribute('data-variation-id'))) !== -1;
            var was = btn.hasAttribute('data-fcu-label');
            if (inCart === was) return;
            var label = btn.querySelector('.fcu-cs-card__add-label') || btn;
            if (inCart) {
                btn.setAttribute('data-fcu-label', label.textContent);
                label.textContent = i18n.inCart;
            } else {
                label.textContent = btn.getAttribute('data-fcu-label');
                btn.removeAttribute('data-fcu-label');
            }
            btn.disabled = inCart;
            var row = btn.closest('.fcu-slider__slide');
            if (row) row.classList.toggle('fcu-product-card--in-cart', inCart);
        });
        recalcDiscounts(widget);
    }

    /**
     * Nothing left to claim (every row is in the cart): the claim button, which
     * could only offer a zero total, gives way to one line saying so and a
     * button to the cart. It comes back when a row leaves the cart again.
     */
    function updateDoneState(widget) {
        var btn = widget.querySelector('[data-fcu-claim]');
        // Never pull the button out from under an add that is in flight.
        if (!btn || btn.classList.contains('fcu-widget__btn--loading')) return;

        var left = 0;
        var inCart = 0;
        widget.querySelectorAll('.fcu-product-card').forEach(function (card) {
            if (card.hidden) return;
            if (card.classList.contains('fcu-product-card--in-cart')) inCart++;
            else left++;
        });
        var done = inCart > 0 && left === 0;

        // Amazon layout: the buy button shares a bar with the list toggle.
        var bar = btn.closest('.fcu-az-bar') || btn;
        var box = widget.querySelector('.fcu-widget__done');
        if (!done && !box) return;

        if (!box) {
            box = document.createElement('div');
            box.className = 'fcu-widget__done';
            var text = document.createElement('p');
            text.className = 'fcu-widget__done-text';
            text.textContent = i18n.allInCart || i18n.inCart || '';
            var go = document.createElement('button');
            go.type = 'button';
            go.className = 'fcu-widget__btn fcu-widget__btn--cart';
            go.addEventListener('click', function () {
                var to = wayOn(widget);
                if (!to || (to.drawer && openDrawer())) return;
                if (to.url) window.location.href = to.url;
            });
            box.appendChild(text);
            box.appendChild(go);
            bar.parentNode.insertBefore(box, bar.nextSibling);
        }

        var to = done ? wayOn(widget) : null;
        var goBtn = box.querySelector('.fcu-widget__btn--cart');
        if (to) goBtn.textContent = to.label;
        goBtn.hidden = !to;

        bar.hidden = done;
        box.hidden = !done;
        widget.classList.toggle('fcu-widget--all-in-cart', done);
        focusDoneButton(widget, false);
    }

    /**
     * Keyboard focus that was on a control the "all in your cart" state just
     * hid moves to the button that took its place. `claimed`: the shopper has
     * just pressed the claim button, which browsers blur while it is busy
     * (disabled), so focus resting on the page body counts as theirs too.
     */
    function focusDoneButton(widget, claimed) {
        var go = widget.querySelector('.fcu-widget__btn--cart');
        var active = document.activeElement;
        if (!go || go.closest('[hidden]')) return;
        var lost = !active || active === document.body;
        if ((claimed && lost) || (!lost && widget.contains(active) && active.closest('[hidden]'))) {
            go.focus({ preventScroll: true });
        }
    }

    /**
     * Hide every offered product with any variant in the cart (never the FBT
     * trigger row); hide the widget when nothing is left to offer.
     */
    function hideCartItems(widget, inCart) {
        var cards = widget.querySelectorAll('.fcu-product-card');
        var left = 0;

        widget.querySelectorAll('[data-variation-ids]').forEach(function (row) {
            if (row.getAttribute('data-is-trigger') === '1') return;
            var hit = row.getAttribute('data-variation-ids').split(',').some(function (id) {
                return inCart.indexOf(Number(id)) !== -1;
            });
            if (!hit) {
                left++;
                return;
            }
            row.hidden = true;
            var cb = row.querySelector('.fcu-product-check');
            if (cb) cb.checked = false;

            // Amazon layout: the cover (with its "+") and the name share the
            // card's index.
            var i = Array.prototype.indexOf.call(cards, row);
            widget.querySelectorAll('[data-fcu-az-tile="' + i + '"], [data-fcu-az-name="' + i + '"]').forEach(function (el) {
                el.hidden = true;
            });
        });

        if (!left) {
            widget.hidden = true;
            return;
        }
        if (widget.getAttribute('data-fcu-type') === 'fbt') refreshBundle(widget);
        updateArrows(widget);
    }

    // ─── Countdown timer (evergreen per visitor via localStorage) ───

    /**
     * The countdown's end time is kept after it has passed: the offer then
     * stays hidden for the cool-off the merchant set (data-fcu-cooloff, in
     * days; 7 when the attribute is missing, the field's default) and only
     * after that may a new countdown start. 0 lets it start again at once.
     */
    function setupCountdown(widget) {
        var bar = widget.querySelector('[data-fcu-countdown]');
        if (!bar) return;

        var minutes = parseInt(bar.getAttribute('data-fcu-countdown') || 0, 10);
        if (!minutes) return;

        var cooloff = parseFloat(bar.getAttribute('data-fcu-cooloff'));
        if (isNaN(cooloff) || cooloff < 0) cooloff = 7;

        var key = 'fcu_cd_' + widget.getAttribute('data-fcu-offer');
        var now = Date.now();
        var end = 0;
        try {
            end = parseInt(localStorage.getItem(key) || 0, 10);
            if (end && end <= now && now < end + cooloff * 86400000) {
                widget.classList.add('fcu-widget--expired');
                widget.hidden = true;
                return;
            }
            if (!end || end <= now) {
                end = now + minutes * 60000;
                localStorage.setItem(key, String(end));
            }
        } catch (e) {
            end = now + minutes * 60000; // storage unavailable: session countdown
        }

        var els = {
            days: bar.querySelector('[data-fcu-cd-days]'),
            hrs:  bar.querySelector('[data-fcu-cd-hrs]'),
            mins: bar.querySelector('[data-fcu-cd-mins]'),
            secs: bar.querySelector('[data-fcu-cd-secs]')
        };

        function pad(n) { return n < 10 ? '0' + n : String(n); }

        var timer;
        function paint() {
            var left = Math.max(0, end - Date.now());
            var s = Math.floor(left / 1000);
            // Without a Days unit (countdowns under a day) hours carry the rest.
            var days = els.days ? Math.floor(s / 86400) : 0;
            if (els.days) els.days.textContent = pad(days);
            if (els.hrs)  els.hrs.textContent  = pad(Math.floor((s - days * 86400) / 3600));
            if (els.mins) els.mins.textContent = pad(Math.floor((s % 3600) / 60));
            if (els.secs) els.secs.textContent = pad(s % 60);
            if (left <= 0) {
                clearInterval(timer);
                bar.classList.add('fcu-countdown--expired');
                // The offer ends with its countdown (owner decision). An add
                // already in flight finishes first (expireIfDue()).
                widget.classList.add('fcu-widget--expired');
                expireIfDue(widget);
            }
        }

        paint(); // no 00:00 flash before the first tick
        timer = setInterval(paint, 1000); // the end-now calc self-corrects drift
    }

    // ─── Product add-on ("Goes well with") ───

    /**
     * Checking a box adds the item to the cart; unchecking removes it. The cart
     * drawer is refreshed quietly; the card shows the state. A tick never
     * takes the shopper to another page (a checkbox that navigates is a
     * surprise, and they may want to tick more than one): on the thank-you
     * page, and wherever there is no drawer, the status line carries the link
     * onward instead.
     */
    function setupAddOn(widget) {
        var offerId = widget.getAttribute('data-fcu-offer');

        widget.querySelectorAll('.fcu-variant-select').forEach(function (sel) {
            sel.addEventListener('change', function () {
                handleVariantChange(widget, sel);
            });
        });

        widget.querySelectorAll('.fcu-addon-check').forEach(function (cb) {
            cb.addEventListener('change', function () {
                var card = cb.closest('.fcu-addon-card');
                if (!card) return;

                var adding = cb.checked;
                var payload = addOnPayload(widget, card, cb);

                // One request per box at a time: a second tick (Space pressed
                // twice) would race the first and leave the box out of step
                // with the cart. The quantity waits too (syncAddOn()), so the
                // line is added at the quantity the field shows.
                card.classList.add('fcu-addon-card--busy');
                cb.disabled = true;
                syncAddOn(card);

                postForm(adding ? 'upfluent_ups_add_single_item' : 'upfluent_ups_remove_item', payload)
                    .then(function (response) {
                        if (!response.success) {
                            card.classList.remove('fcu-addon-card--busy');
                            cb.disabled = false;
                            cb.checked = !adding; // revert
                            syncAddOn(card);
                            failedStatus(widget, response);
                            expireIfDue(widget);
                            return;
                        }
                        if (adding) cartAdded([payload.variation_id], offerId, lineQty(payload));
                        else cartRemoved(payload.variation_id);
                        return afterAdd(widget, response, {
                            open: false,
                            text: adding ? i18n.added : i18n.removed,
                            removed: !adding
                        }).then(function () {
                            card.classList.remove('fcu-addon-card--busy');
                            cb.disabled = false;
                            syncAddOn(card);
                            expireIfDue(widget);
                        });
                    });
            });
        });

        // A new quantity re-prices the row (limit_discount_qty spreads the
        // saving over the line); on a ticked row it replaces this offer's line.
        widget.querySelectorAll('.fcu-addon-card .fcu-qty-input').forEach(function (input) {
            input.addEventListener('input', function () { recalcDiscounts(widget); });
            input.addEventListener('change', function () {
                recalcDiscounts(widget);
                var card = input.closest('.fcu-addon-card');
                var cb = card ? card.querySelector('.fcu-addon-check') : null;
                if (!cb || !cb.checked || cb.disabled || card.classList.contains('fcu-addon-card--busy')) return;
                changeAddOnQuantity(widget, card, cb);
            });
        });
    }

    /** The quantity an add-on post gives its line, as cartAdded() takes it. */
    function lineQty(payload) {
        var qty = {};
        qty[payload.variation_id] = payload.quantity;
        return qty;
    }

    /** What an add-on row posts: its variation and its quantity. */
    function addOnPayload(widget, card, cb) {
        var qtyInput = card.querySelector('.fcu-qty-input');
        return {
            offer_id: widget.getAttribute('data-fcu-offer'),
            variation_id: parseInt(cb.value, 10),
            product_id: parseInt(card.getAttribute('data-product-id') || 0, 10),
            trigger_id: parseInt(widget.getAttribute('data-fcu-trigger') || 0, 10),
            quantity: qtyInput ? Math.max(1, parseInt(qtyInput.value, 10) || 1) : 1
        };
    }

    /**
     * The quantity of a ticked add-on changed: one request replaces this
     * offer's line at the new quantity (`replace`: FluentCart swaps the line
     * without a removal, and the new quantity is checked before the old line
     * goes). Should it fail, the line stays as it was: the field goes back to
     * the line's quantity and the row says why.
     */
    function changeAddOnQuantity(widget, card, cb) {
        var offerId = widget.getAttribute('data-fcu-offer');
        var payload = addOnPayload(widget, card, cb);
        var input = card.querySelector('.fcu-qty-input');
        var before = cart.qty[payload.variation_id] || input.defaultValue;
        var done = function () {
            card.classList.remove('fcu-addon-card--busy');
            cb.disabled = false;
            syncAddOn(card);
            expireIfDue(widget);
        };

        card.classList.add('fcu-addon-card--busy');
        cb.disabled = true;
        syncAddOn(card);

        payload.replace = 1;
        postForm('upfluent_ups_add_single_item', payload).then(function (response) {
            if (!response.success) {
                input.value = before;
                done();
                recalcDiscounts(widget);
                failedStatus(widget, response);
                return;
            }
            cartAdded([payload.variation_id], offerId, lineQty(payload));
            return afterAdd(widget, response, { open: false, text: i18n.updated }).then(done);
        });
    }

    /**
     * Lock the variant selector while an add-on is in the cart: switching the
     * variant of a ticked add-on would retarget the box and leave the wrong
     * variation in the cart on untick. The quantity stays open (a change
     * replaces the line, changeAddOnQuantity()), except on a line this offer
     * did not add and while the row's request is in flight.
     */
    function syncAddOn(card) {
        var cb = card.querySelector('.fcu-addon-check');
        if (!cb) return;
        var qtyInput = card.querySelector('.fcu-qty-input');
        var sel = card.querySelector('.fcu-variant-select');
        var state = card.querySelector('[data-fcu-in-cart]');
        if (qtyInput) {
            qtyInput.disabled = card.classList.contains('fcu-product-card--in-cart') ||
                card.classList.contains('fcu-addon-card--busy');
        }
        if (sel) sel.disabled = cb.checked;
        if (state) state.hidden = !cb.checked;
    }

    // ─── Volume discount ("Bundle & save") ───

    function setupVolume(widget) {
        var offerId = widget.getAttribute('data-fcu-offer');
        var tiers = widget.querySelector('.fcu-volume-tiers');
        var btn = widget.querySelector('[data-fcu-volume-claim]');
        if (!tiers || !btn) return;

        widget.querySelectorAll('.fcu-volume-variant').forEach(function (sel) {
            sel.addEventListener('change', function () { changeVolumeVariant(widget, sel); });
        });

        widget.querySelectorAll('.fcu-volume-radio').forEach(function (radio) {
            radio.addEventListener('change', function () { updateVolumeButton(widget); });
        });

        btn.addEventListener('click', function (e) {
            e.preventDefault();
            var selected = widget.querySelector('.fcu-volume-radio:checked');
            if (!selected) return;

            var items = [{
                variation_id: parseInt(tiers.getAttribute('data-variation-id') || 0, 10),
                product_id: parseInt(tiers.getAttribute('data-product-id') || 0, 10),
                quantity: Math.max(1, parseInt(selected.value, 10) || 1)
            }];

            setBusy(btn, true);
            postForm('upfluent_ups_claim_offer', {
                offer_id: offerId,
                trigger_id: widget.getAttribute('data-fcu-trigger') || 0,
                items: JSON.stringify(items)
            })
                .then(function (response) {
                    if (!response.success) {
                        setBusy(btn, false);
                        failedStatus(widget, response);
                        expireIfDue(widget);
                        return;
                    }
                    cartAdded(response.data.variation_ids, offerId);
                    return afterAdd(widget, response, { open: true, redirect: true }).then(function (stay) {
                        if (!stay) return; // leaving for checkout: the button stays busy
                        setBusy(btn, false);
                        expireIfDue(widget);
                    });
                });
        });
    }

    /** The tiers follow the variant picked in the widget's own dropdown. */
    function changeVolumeVariant(widget, sel) {
        var tiers = widget.querySelector('.fcu-volume-tiers');
        var option = sel.options[sel.selectedIndex];
        if (!tiers || !option) return;
        tiers.setAttribute('data-variation-id', option.value);
        tiers.setAttribute('data-price', option.getAttribute('data-price') || 0);
        refreshVolumeTiers(widget);
        updateVolumeButton(widget);
    }

    /** Price of one tier the way the claim charges it (per-unit rounding). */
    function tierPrices(widget, radio) {
        var tiers = widget.querySelector('.fcu-volume-tiers');
        var price = parseInt(tiers.getAttribute('data-price') || 0, 10);
        var qty = Math.max(1, parseInt(radio.value, 10) || 1);
        var pct = parseFloat(radio.getAttribute('data-discount') || 0);
        return { original: price * qty, total: qty * unitPrice(price, pct) };
    }

    /**
     * Re-render every tier's prices and "You save" line for the currently
     * selected variant (mirrors Frontend::volume_tiers()).
     */
    function refreshVolumeTiers(widget) {
        widget.querySelectorAll('.fcu-volume-tier').forEach(function (row) {
            var radio = row.querySelector('.fcu-volume-radio');
            if (!radio) return;
            var p = tierPrices(widget, radio);
            updateCardPriceDisplay(row, p.original, p.total);

            var subEl = row.querySelector('.fcu-volume-tier__sub');
            if (subEl && p.original > p.total) {
                subEl.textContent = (i18n.youSave || '%s').replace('%s', formatPrice(p.original - p.total));
            }
        });
    }

    function updateVolumeButton(widget) {
        var textEl = widget.querySelector('.fcu-widget__btn-text');
        var selected = widget.querySelector('.fcu-volume-radio:checked');
        if (!textEl || !selected) return;

        var p = tierPrices(widget, selected);
        textEl.textContent = mergeTags(widget.getAttribute('data-fcu-btn-template') || '{total}', p.total, p.original);
    }

    /** {total} / {compared_at} filled in everywhere, like the templates' str_replace(). */
    function mergeTags(text, total, original) {
        return String(text)
            .split('{total}').join(formatPrice(total))
            .split('{compared_at}').join(original > total ? formatPrice(original) : '');
    }

    /**
     * The button text for when nothing is selected: the merge tags and the
     * separator around them dropped, so "Claim Offer • {total}" reads
     * "Claim Offer" and never "Claim Offer • $0.00". '' when the text is only
     * tags.
     */
    function withoutTags(text) {
        return String(text)
            .split('{total}').join('')
            .split('{compared_at}').join('')
            .replace(/^[\s•·|:–—-]+|[\s•·|:–—-]+$/g, '');
    }

    // ─── Post-purchase (thank-you page) ───

    /**
     * The accept button adds every listed product to the cart in one click and
     * continues to FluentCart's checkout (a new order: FluentCart has no
     * customer-facing API to append to a paid order). Cards carry
     * data-variation-id / data-product-id; the server applies the offer
     * discount and validates each item.
     */
    function setupPostPurchase(widget) {
        setupPostPurchaseTimer(widget);
        setupPostPurchaseDecline(widget);

        var btn = widget.querySelector('[data-fcu-claim]');
        if (!btn) return;

        btn.addEventListener('click', function (e) {
            e.preventDefault();

            var items = [];
            widget.querySelectorAll('.fcu-product-card').forEach(function (card) {
                var vid = parseInt(card.getAttribute('data-variation-id') || 0, 10);
                if (!vid || card.classList.contains('fcu-product-card--in-cart')) return;
                items.push({
                    variation_id: vid,
                    product_id: parseInt(card.getAttribute('data-product-id') || 0, 10),
                    quantity: 1
                });
            });
            if (!items.length) return;

            setBusy(btn, true);
            postForm('upfluent_ups_claim_offer', {
                offer_id: widget.getAttribute('data-fcu-offer'),
                trigger_id: widget.getAttribute('data-fcu-trigger') || 0,
                items: JSON.stringify(items)
            })
                .then(function (response) {
                    if (!response.success) {
                        setBusy(btn, false);
                        updatePostPurchaseTotal(widget);
                        failedStatus(widget, response);
                        expireIfDue(widget);
                        return;
                    }
                    cartAdded(response.data.variation_ids, widget.getAttribute('data-fcu-offer'));
                    return afterAdd(widget, response, { open: true, redirect: true }).then(function (stay) {
                        if (!stay) return; // leaving for checkout: the button stays busy
                        setBusy(btn, false);
                        updatePostPurchaseTotal(widget);
                        focusDoneButton(widget, true);
                        // Items the server refused stay refused: the rest is
                        // in the cart and the status line links to checkout.
                        if (((response.data && response.data.errors) || []).length) btn.disabled = true;
                        expireIfDue(widget);
                    });
                });
        });
    }

    /**
     * The accept button covers the rows not already in the cart. Each row's
     * charge is fixed (data-disc-price: post-purchase rows are all added
     * items, so the bundle rules never change it). With none left the button
     * gives way to the "all in your cart" line (updateDoneState()).
     */
    function updatePostPurchaseTotal(widget) {
        var btn = widget.querySelector('[data-fcu-claim]');
        var textEl = widget.querySelector('.fcu-widget__btn-text');
        if (!btn || btn.classList.contains('fcu-widget__btn--loading')) return;

        var total = 0;
        var original = 0;
        var left = 0;
        widget.querySelectorAll('.fcu-product-card').forEach(function (card) {
            var price = parseInt(card.getAttribute('data-price') || 0, 10);
            var disc = parseInt(card.getAttribute('data-disc-price') || 0, 10);
            updateCardPriceDisplay(card, price, inCartElsewhere(widget, card.getAttribute('data-variation-id')) ? price : disc);
            if (card.classList.contains('fcu-product-card--in-cart')) return;
            total += disc;
            original += parseInt(card.getAttribute('data-price') || 0, 10);
            left++;
        });
        if (left && textEl && widget.hasAttribute('data-fcu-btn-template')) {
            textEl.textContent = mergeTags(widget.getAttribute('data-fcu-btn-template'), total, original);
        }
        btn.disabled = !left;
        updateDoneState(widget);
    }

    /**
     * Post-purchase countdown. Starts at page view, not per-visitor like the
     * evergreen badge timer — a post-purchase offer is a single moment, so it
     * deliberately does NOT persist across reloads.
     *
     * At zero the offer either hides itself or just stops counting. Either way
     * nothing is undone: the original order was paid before this ever rendered.
     */
    function setupPostPurchaseTimer(widget) {
        var total = parseInt(widget.getAttribute('data-fcu-pp-timer') || 0, 10);
        var clock = widget.querySelector('[data-fcu-pp-clock]');
        if (!total || total < 1 || !clock) return;

        var onExpire = widget.getAttribute('data-fcu-pp-expire') === 'stay' ? 'stay' : 'hide';
        var endsAt = Date.now() + total * 1000;

        function paint() {
            var left = Math.max(0, Math.round((endsAt - Date.now()) / 1000));
            var m = Math.floor(left / 60);
            var s = left % 60;
            clock.textContent = m + ':' + (s < 10 ? '0' : '') + s;

            if (left > 0) return;
            clearInterval(tick);
            if (onExpire !== 'hide') return;

            // Never pull the offer out from under an add that's in flight —
            // the shopper already committed; expireIfDue() hides it after.
            widget.classList.add('fcu-widget--expired');
            expireIfDue(widget);
        }

        var tick = setInterval(paint, 1000);
        paint();
    }

    /** "No thanks" — dismiss the offer. The order stands either way. */
    function setupPostPurchaseDecline(widget) {
        var link = widget.querySelector('[data-fcu-pp-decline]');
        if (!link) return;
        link.addEventListener('click', function (e) {
            e.preventDefault();
            hidePostPurchase(widget);
        });
    }

    function hidePostPurchase(widget) {
        widget.hidden = true;
    }

    // ─── FBT (Frequently Bought Together) ───

    /**
     * Set up event listeners for a FBT widget.
     */
    function setupFBT(widget) {
        var offerId = widget.getAttribute('data-fcu-offer');
        var btn = widget.querySelector('[data-fcu-claim]');

        // The price each row has before the shopper switches its variant: an
        // unclaimed row counts at it in a fixed discount's basis (bundleRows()).
        widget.querySelectorAll('.fcu-product-card').forEach(function (card) {
            card.setAttribute('data-base-price', card.getAttribute('data-price') || 0);
        });

        // The trigger row can't be unticked. It isn't `disabled` (browsers
        // paint that grey whatever the accent colour), so its clicks, the
        // label's included, are cancelled here.
        widget.querySelectorAll('.fcu-product-check--locked').forEach(function (cb) {
            cb.addEventListener('click', function (e) { e.preventDefault(); });
        });

        // Checkbox change -> re-price the cards AND the total. Both are needed:
        // unchecking the last upsell can switch the whole bundle discount off,
        // which changes every card's price, not just the sum.
        widget.querySelectorAll('.fcu-product-check').forEach(function (cb) {
            cb.addEventListener('change', function () {
                refreshBundle(widget);
            });
        });

        widget.querySelectorAll('.fcu-variant-select').forEach(function (sel) {
            sel.addEventListener('change', function () {
                handleVariantChange(widget, sel);
            });
        });

        // Quantity changes the bundle basis (fixed discounts) and the total.
        widget.querySelectorAll('.fcu-qty-input').forEach(function (input) {
            input.addEventListener('change', function () { refreshBundle(widget); });
            input.addEventListener('input', function () { refreshBundle(widget); });
        });

        if (btn) {
            btn.addEventListener('click', function (e) {
                e.preventDefault();
                claimOffer(widget, offerId, btn);
            });
        }

        setupAmazonToggle(widget);

        // Correct the server's render for the bundle rules before the shopper
        // touches anything — e.g. an offer that preselects nothing starts with
        // only the trigger checked, which earns no discount.
        refreshBundle(widget);
    }

    /**
     * Amazon layout: the chevron beside the "Buy all N" bar opens the
     * checklist. A no-op in the stacked layout, which renders no toggle.
     */
    function setupAmazonToggle(widget) {
        var toggle = widget.querySelector('[data-fcu-az-toggle]');
        if (!toggle) return;

        var list = widget.querySelector('.fcu-az-list');
        if (!list) return;

        toggle.addEventListener('click', function (e) {
            e.preventDefault();
            var open = toggle.getAttribute('aria-expanded') === 'true';
            toggle.setAttribute('aria-expanded', open ? 'false' : 'true');
            list.hidden = open;

            // The accessible name has to follow the state, or the control keeps
            // announcing "Show ..." while the list is open.
            var next = open ? toggle.getAttribute('data-fcu-az-show')
                            : toggle.getAttribute('data-fcu-az-hide');
            if (next) toggle.setAttribute('aria-label', next);
        });
    }

    /**
     * Amazon layout: dim the cover and the name of any item the shopper
     * unchecked, so the strip always shows exactly what the "Buy all N" price
     * covers. Covers and names are rendered in the same order as the cards,
     * so index i lines up.
     */
    function updateAmazonStrip(widget) {
        var marks = widget.querySelectorAll('[data-fcu-az-tile], [data-fcu-az-name]');
        if (!marks.length) return;

        var cards = widget.querySelectorAll('.fcu-product-card');
        marks.forEach(function (el) {
            var i = parseInt(el.getAttribute('data-fcu-az-tile') || el.getAttribute('data-fcu-az-name'), 10);
            var card = cards[i];
            var cb = card ? card.querySelector('.fcu-product-check') : null;
            el.classList.toggle('is-off', !!cb && !cb.checked);
        });
    }

    /**
     * Amazon layout: refresh the buy bar's label, price and compared price.
     * Mirrors Frontend::price_superscript_html() for the raised cents.
     */
    function updateAmazonBar(widget, total, originalTotal, count) {
        // The wordings come translated with the label (offer-widget.php):
        // one for a single item, none, and a map of count => plural form.
        var label = widget.querySelector('[data-fcu-az-label][data-fcu-az-many]');
        if (label) {
            var one = label.getAttribute('data-fcu-az-one') || '';
            var none = label.getAttribute('data-fcu-az-none') || '';
            var raw = label.getAttribute('data-fcu-az-many') || '';
            var many = {};
            try {
                many = JSON.parse(raw || '{}') || {};
            } catch (e) {
                // A theme copy of the 1.x template prints one translated
                // "Buy all %d:" string here instead of the map.
                many = {};
                many[count] = raw.replace(/%1\$d|%d/, count);
            }

            if (count > 1) {
                if (many[count]) label.textContent = many[count];
            } else {
                label.textContent = count === 1 ? one : none;
            }
        }

        // "Select an item below" comes with no price, not a zero one.
        var priceEl = widget.querySelector('[data-fcu-az-price]');
        if (priceEl) priceEl.hidden = !count;

        var totalEl = widget.querySelector('[data-fcu-az-total]');
        if (totalEl) totalEl.innerHTML = superscriptPrice(total);

        var comparedEl = widget.querySelector('[data-fcu-az-compared]');
        if (comparedEl) {
            if (originalTotal > total) {
                (comparedEl.querySelector('[data-fcu-amount]') || comparedEl).textContent = formatPrice(originalTotal);
                comparedEl.style.display = '';
            } else {
                comparedEl.style.display = 'none';
            }
        }
    }

    /**
     * Is at least one NON-trigger item checked? Mirrors the $has_upsell_item
     * the server derives from the validated claim.
     */
    function bundleHasUpsell(widget) {
        var cards = widget.querySelectorAll('.fcu-product-card[data-is-trigger="0"]');
        for (var i = 0; i < cards.length; i++) {
            var cb = cards[i].querySelector('.fcu-product-check');
            if (cb && cb.checked) return true;
        }
        return false;
    }

    /**
     * Mirror of Offer::bundle_item_discount_pct — the discount percentage
     * this one card actually earns. Zero when the bundle requires an upsell
     * that isn't there, or when the trigger row is excluded from the discount.
     */
    function bundleValueFor(widget, card, hasUpsell, value) {
        if (!(value > 0)) return 0;
        if (widget.getAttribute('data-fcu-require-upsell') === '1' && !hasUpsell) return 0;
        if (card.getAttribute('data-is-trigger') === '1' &&
            widget.getAttribute('data-fcu-discount-trigger') === '0') return 0;
        return value;
    }

    /** Re-price every card, refresh the total, then gate the claim button. */
    function refreshBundle(widget) {
        recalcDiscounts(widget);
        updateTotal(widget);
        updateClaimState(widget);
        updateAmazonStrip(widget);
        updateDoneState(widget);
    }

    /**
     * Disable "Claim Offer" when the claim can't do anything useful: nothing
     * selected at all, or the offer requires an added product and only the
     * trigger is selected. Without this the button looks live and either
     * silently no-ops or adds the trigger at full price.
     */
    function updateClaimState(widget) {
        var btn = widget.querySelector('[data-fcu-claim]');
        if (!btn) return;

        var anyChecked = widget.querySelectorAll('.fcu-product-check:checked').length > 0;
        var needsUpsell = widget.getAttribute('data-fcu-type') === 'fbt' &&
                          widget.getAttribute('data-fcu-require-upsell') === '1';
        var blocked = !anyChecked || (needsUpsell && !bundleHasUpsell(widget));

        // Never fight the in-flight state set by the claim handler.
        if (btn.classList.contains('fcu-widget__btn--loading')) return;

        btn.disabled = blocked;

        var hint = widget.querySelector('.fcu-widget__hint');
        if (hint) hint.hidden = !(blocked && anyChecked);
    }

    /**
     * Handle variant dropdown change - update price displays and data attributes.
     */
    function handleVariantChange(widget, select) {
        var option = select.options[select.selectedIndex];
        var newPrice = parseInt(option.getAttribute('data-price') || 0, 10);
        var newVid = parseInt(option.value, 10);
        var card = select.closest('.fcu-product-card') || select.closest('.fcu-slider__slide');
        if (!card) return;

        card.setAttribute('data-variation-id', newVid);
        card.setAttribute('data-price', newPrice);

        // Update checkbox value (FBT, add-on)
        var checkbox = card.querySelector('.fcu-product-check');
        if (checkbox) {
            checkbox.value = newVid;
        }

        // Update add-single button data (cross-sell)
        var addBtn = card.querySelector('[data-fcu-add-single]');
        if (addBtn) {
            addBtn.setAttribute('data-variation-id', newVid);
        }

        if (widget.getAttribute('data-fcu-type') === 'fbt') {
            refreshBundle(widget);
        } else {
            recalcDiscounts(widget);
        }
        markInCart(widget);
    }

    // ─── Pricing (mirrors the server to the cent) ───

    /**
     * Mirror of Offer::discounted_unit_price(): the price discounted and
     * rounded per unit, then to a multiple of `step`. The step is 100 for a
     * zero-decimal currency: FluentCart stores every currency x100 and keeps
     * such amounts whole (Money::roundIfZeroDecimal(), 2.3.3).
     */
    function roundedUnitPrice(price, pct, step) {
        pct = Math.min(100, Math.max(0, pct));
        if (!(pct > 0) || price <= 0) return price;
        if (!(step > 1)) step = 1;
        return Math.max(0, Math.round(price * (1 - pct / 100) / step) * step);
    }

    /** The unit price in the store's currency (upfluentUpsData.currency.round_to). */
    function unitPrice(price, pct) {
        var step = parseInt((data.currency || {}).round_to, 10);
        return roundedUnitPrice(price, pct, step > 1 ? step : 1);
    }

    /**
     * Mirror of Offer::fixed_discount_pct() over
     * Frontend::bundle_value(): a fixed amount as the percentage each
     * discounted unit gets, its share of one unit of every row in `rows`
     * ({ price }). Capped at 100.
     */
    function fixedDiscountPct(amount, rows) {
        var value = 0;
        rows.forEach(function (row) { value += row.price; });
        if (!(amount > 0) || !(value > 0)) return 0;
        return Math.min(100, amount / value * 100);
    }

    /**
     * Mirror of Offer::fixed_discount_units(): how many units of each line
     * a fixed amount covers. 'bundle': one. 'set': the smallest quantity, when
     * every row of the bundle is claimed ({ qty, claimed }); otherwise one.
     */
    function fixedUnits(mode, rows) {
        if (mode !== 'set' || !rows.length) return 1;
        var units = 0;
        for (var i = 0; i < rows.length; i++) {
            if (!rows[i].claimed) return 1;
            var qty = Math.max(1, rows[i].qty);
            if (!units || qty < units) units = qty;
        }
        return Math.max(1, units);
    }

    /**
     * The units of a line the discount covers (0 = all), capped the way the
     * claim caps them: limit_discount_qty, and for a fixed bundle amount
     * fixedUnits().
     */
    function discountLimit(widget, rows, limitQty) {
        if (widget.getAttribute('data-fcu-discount-type') !== 'fixed' ||
            widget.getAttribute('data-fcu-type') !== 'fbt') return limitQty;
        var units = fixedUnits(widget.getAttribute('data-fcu-fixed-mode') === 'set' ? 'set' : 'bundle', rows);
        return limitQty > 0 ? Math.min(limitQty, units) : units;
    }

    /**
     * The offer's percentage. A fixed amount becomes a percentage of the whole
     * bundle (`rows`; FBT only, as the server does); single adds honour
     * percentages only. A cart-gated discount counts as none until
     * upfluent_ups_cart_state opens the gate.
     */
    function offerPct(widget, rows) {
        if (widget.getAttribute('data-fcu-gate') === 'closed') return 0;
        var type = widget.getAttribute('data-fcu-discount-type') || 'none';
        var value = parseFloat(widget.getAttribute('data-fcu-discount-value') || 0);
        if (!(value > 0)) return 0;
        if (type === 'percentage') return Math.min(100, value);
        if (type === 'fixed' && rows && widget.getAttribute('data-fcu-type') === 'fbt') {
            return fixedDiscountPct(value, rows);
        }
        return 0;
    }

    function cardQty(card) {
        var qtyInput = card.querySelector('.fcu-qty-input');
        return qtyInput ? Math.max(1, parseInt(qtyInput.value, 10) || 1) : 1;
    }

    /** Undiscounted total of the checked FBT rows (what the claim adds). */
    function checkedTotal(widget) {
        var total = 0;
        widget.querySelectorAll('.fcu-product-check:checked').forEach(function (cb) {
            var card = cb.closest('.fcu-product-card');
            if (card) total += cardQty(card) * parseInt(card.getAttribute('data-price') || 0, 10);
        });
        return total;
    }

    /**
     * The bundle a fixed discount is a share of (mirror of
     * Frontend::bundle_value()): every row once, a claimed one (ticked,
     * or `extra`) at its selected variant, any other at the price it was
     * rendered with; `qty` feeds fixedUnits().
     */
    function bundleRows(widget, extra) {
        var rows = [];
        widget.querySelectorAll('.fcu-product-card').forEach(function (card) {
            var cb = card.querySelector('.fcu-product-check');
            var claimed = card === extra || !!(cb && cb.checked);
            rows.push({
                price: parseInt(card.getAttribute(claimed ? 'data-price' : 'data-base-price') || 0, 10),
                qty: cardQty(card),
                claimed: claimed
            });
        });
        return rows;
    }

    /**
     * Recompute each card's discounted unit price and refresh its display.
     * FBT rows go through the bundle rules and show the unit price their line
     * is charged at its quantity; an unticked row shows what it would cost
     * once added to the bundle.
     */
    function recalcDiscounts(widget) {
        var isFbt = widget.getAttribute('data-fcu-type') === 'fbt';
        var hasUpsell = isFbt ? bundleHasUpsell(widget) : true;
        var limitQty = parseInt(widget.getAttribute('data-fcu-limit-qty') || 0, 10);
        var cards = widget.querySelectorAll('.fcu-product-card[data-price], .fcu-slider__slide[data-price]');

        cards.forEach(function (card) {
            var price = parseInt(card.getAttribute('data-price') || 0, 10);
            var pct;
            if (inCartElsewhere(widget, card.getAttribute('data-variation-id'))) {
                pct = 0; // the cart has it at its own price, not this offer's
            } else if (isFbt) {
                var cb = card.querySelector('.fcu-product-check');
                var checked = !!(cb && cb.checked);
                var rows = bundleRows(widget, card);
                // The unit price the line is charged at its quantity, as updateTotal() sums it.
                pct = effectivePct(bundleValueFor(widget, card, hasUpsell || !checked, offerPct(widget, rows)),
                    cardQty(card), discountLimit(widget, rows, limitQty));
            } else {
                // As CartHandler::handle_add_single_item(): limit_discount_qty
                // spreads the saving over the row's quantity.
                pct = effectivePct(offerPct(widget, null), cardQty(card), limitQty);
            }
            var disc = unitPrice(price, pct);
            card.setAttribute('data-disc-price', disc);
            updateCardPriceDisplay(card, price, disc);
        });
    }

    /** Is the variation in the cart on a line this offer didn't add? */
    function inCartElsewhere(widget, variationId) {
        variationId = Number(variationId);
        return cart.ids.indexOf(variationId) !== -1 &&
            Number(cart.lines[variationId]) !== Number(widget.getAttribute('data-fcu-offer'));
    }

    /**
     * Refresh a row's visible prices (Frontend::price_html() markup): the
     * price in sale colour with the struck original and chip when discounted,
     * the plain price otherwise.
     */
    function updateCardPriceDisplay(card, price, disc) {
        var now = card.querySelector('[data-fcu-price]');
        var was = card.querySelector('[data-fcu-price-was]');
        var wasLabel = card.querySelector('[data-fcu-price-was-label]');
        var chip = card.querySelector('.fcu-discount-label');
        var on = disc < price;

        if (now) {
            now.textContent = formatPrice(on ? disc : price);
            now.classList.toggle('fcu-price--sale', on);
        }
        if (was) {
            was.textContent = formatPrice(price);
            was.hidden = !on;
        }
        if (wasLabel) wasLabel.hidden = !on;
        if (chip) chip.hidden = !on;
    }

    /**
     * Mirror of CartHandler::effective_discount_pct — the percentage the
     * server actually charges when only `limit` of `qty` units are discounted
     * (the saving is spread across the whole merged line).
     */
    function effectivePct(pct, qty, limit) {
        pct = Math.min(100, Math.max(0, pct));
        qty = Math.max(1, qty);
        limit = Math.max(0, limit);
        if (pct <= 0 || limit === 0 || qty <= limit) return pct;
        return Math.round(pct * (limit / qty) * 10000) / 10000; // 4 dp, like PHP round()
    }

    /**
     * Recalculate and update the displayed total based on checked items,
     * priced line by line exactly as the cart charges them: the bundle gate,
     * then a reduced percentage when qty exceeds the discounted units
     * (discountLimit()), applied and rounded per unit.
     */
    function updateTotal(widget) {
        var limitQty = parseInt(widget.getAttribute('data-fcu-limit-qty') || 0, 10);
        var hasUpsell = bundleHasUpsell(widget);
        var originalTotal = checkedTotal(widget);
        var rows = bundleRows(widget);
        var basePct = offerPct(widget, rows);
        var limit = discountLimit(widget, rows, limitQty);
        var total = 0;
        var count = 0;

        widget.querySelectorAll('.fcu-product-check:checked').forEach(function (cb) {
            var card = cb.closest('.fcu-product-card');
            if (!card) return;
            var qty = cardQty(card);
            var price = parseInt(card.getAttribute('data-price') || 0, 10);
            var pct = bundleValueFor(widget, card, hasUpsell, basePct);
            total += qty * unitPrice(price, effectivePct(pct, qty, limit));
            count++;
        });

        var btnText = widget.querySelector('.fcu-widget__btn-text');
        var btnCompared = widget.querySelector('.fcu-widget__btn-compared');
        var saving = widget.querySelector('[data-fcu-saving]');

        if (btnText) {
            // Re-apply the merchant's configured button text with merge tags,
            // mirroring the server render. With nothing selected there is no
            // total to show.
            var tpl = widget.getAttribute('data-fcu-btn-template') || '{total}';
            var text = count ? mergeTags(tpl, total, originalTotal) : withoutTags(tpl);
            btnText.textContent = text || i18n.selectItem || '';
        }
        if (btnCompared) {
            if (originalTotal > total) {
                (btnCompared.querySelector('[data-fcu-amount]') || btnCompared).textContent = formatPrice(originalTotal);
                btnCompared.style.display = '';
            } else {
                btnCompared.style.display = 'none';
            }
        }
        if (saving) {
            saving.hidden = !(count && originalTotal > total);
            if (!saving.hidden) saving.textContent = (i18n.youSave || '%s').replace('%s', formatPrice(originalTotal - total));
        }

        updateAmazonBar(widget, total, originalTotal, count);
    }

    /**
     * Handle "Claim Offer" - collect checked items and POST to AJAX.
     */
    function claimOffer(widget, offerId, btn) {
        var checked = widget.querySelectorAll('.fcu-product-check:checked');
        if (checked.length === 0) {
            return;
        }

        var items = [];
        checked.forEach(function (cb) {
            var card = cb.closest('.fcu-product-card');
            items.push({
                variation_id: parseInt(cb.value, 10),
                product_id: card ? parseInt(card.getAttribute('data-product-id') || 0, 10) : 0,
                quantity: card ? cardQty(card) : 1
            });
        });

        setBusy(btn, true);
        postForm('upfluent_ups_claim_offer', {
            offer_id: offerId,
            trigger_id: widget.getAttribute('data-fcu-trigger') || 0,
            items: JSON.stringify(items)
        })
            .then(function (response) {
                if (!response.success) {
                    setBusy(btn, false);
                    updateClaimState(widget);
                    failedStatus(widget, response);
                    expireIfDue(widget);
                    return;
                }
                // The added rows turn into "In your cart" right away.
                cartAdded(response.data.variation_ids, offerId);
                return afterAdd(widget, response, { open: true, redirect: true }).then(function (stay) {
                    if (!stay) return; // leaving for checkout: the button stays busy
                    setBusy(btn, false);
                    refreshBundle(widget);
                    focusDoneButton(widget, true);
                    expireIfDue(widget);
                });
            });
    }

    // ─── Cross-sell row ───

    /**
     * Cross-sell: a native horizontal scroller (swipe, scroll-snap, keyboard
     * focus scrolls items into view); the arrows scroll by one view.
     */
    function setupCrossSell(widget) {
        var track = widget.querySelector('.fcu-slider__track');
        var prevBtn = widget.querySelector('[data-fcu-slider="prev"]');
        var nextBtn = widget.querySelector('[data-fcu-slider="next"]');

        if (track && prevBtn && nextBtn) {
            prevBtn.addEventListener('click', function () { scrollTrack(track, -1); });
            nextBtn.addEventListener('click', function () { scrollTrack(track, 1); });
            track.addEventListener('scroll', function () { updateArrows(widget); }, { passive: true });
            window.addEventListener('resize', function () { updateArrows(widget); });
            updateArrows(widget);
        }

        widget.querySelectorAll('.fcu-variant-select').forEach(function (sel) {
            sel.addEventListener('change', function () {
                handleVariantChange(widget, sel);
            });
        });

        widget.querySelectorAll('[data-fcu-add-single]').forEach(function (btn) {
            btn.addEventListener('click', function (e) {
                e.preventDefault();
                addSingleItem(widget, btn);
            });
        });
    }

    /** Is the row laid out right to left (an RTL store language)? */
    function isRtl(el) {
        return window.getComputedStyle(el).direction === 'rtl';
    }

    /**
     * Next (1) and Previous (-1) follow the reading direction: in a
     * right-to-left row the next cards are to the left.
     */
    function scrollTrack(track, direction) {
        var sign = isRtl(track) ? -1 : 1;
        track.scrollBy({ left: sign * direction * track.clientWidth, behavior: reduceMotion ? 'auto' : 'smooth' });
    }

    /** Disable an arrow at its end; hide both when every card fits. */
    function updateArrows(widget) {
        var track = widget.querySelector('.fcu-slider__track');
        var nav = widget.querySelector('.fcu-slider__nav');
        if (!track || !nav) return;

        // A couple of pixels of slack: the track's padding and scroll-snap
        // leave scrollLeft at 1-2 px at the start, and fractional widths do
        // the same at the end. In a right-to-left row scrollLeft runs from 0
        // down to minus the overflow, so the distance from the start is its
        // absolute value.
        var slack = 2;
        var max = track.scrollWidth - track.clientWidth;
        var pos = Math.abs(track.scrollLeft);
        nav.hidden = max <= slack;
        nav.querySelector('[data-fcu-slider="prev"]').disabled = pos <= slack;
        nav.querySelector('[data-fcu-slider="next"]').disabled = pos >= max - slack;
    }

    /**
     * Cross-sell: add one item. The button stays busy until the drawer shows
     * the new cart.
     */
    function addSingleItem(widget, btn) {
        var offerId     = widget.getAttribute('data-fcu-offer');
        var variationId = parseInt(btn.getAttribute('data-variation-id') || 0, 10);
        var triggerId   = parseInt(widget.getAttribute('data-fcu-trigger') || 0, 10);

        if (!variationId) return;

        setBusy(btn, true);

        // product_id is intentionally omitted: the server resolves the owning
        // product from the variation and never trusts a client product_id.
        postForm('upfluent_ups_add_single_item', {
            offer_id: offerId,
            variation_id: variationId,
            trigger_id: triggerId,
            quantity: 1
        })
            .then(function (response) {
                if (!response.success) {
                    setBusy(btn, false);
                    failedStatus(widget, response);
                    expireIfDue(widget);
                    return;
                }
                return afterAdd(widget, response, { open: true, redirect: true }).then(function (stay) {
                    if (!stay) return; // leaving for checkout: the button stays busy
                    setBusy(btn, false);
                    cartAdded([variationId], offerId);
                    expireIfDue(widget);
                });
            });
    }

    // ─── Cart Drawer ───

    var drawerSeq = 0;
    // FluentCart's drawer refreshes run one after another, so an older answer
    // can never arrive after a newer one and show a cart that is out of date.
    var drawerQueue = Promise.resolve();
    // True while this script dispatches its own cart notice (onCartEvent()
    // must not take it for a cart change made by FluentCart).
    var notifying = false;

    /**
     * Show the CURRENT cart in FluentCart's drawer after an add or a remove,
     * and open it when `open` is set. All cart changes happen in the plugin's
     * AJAX handlers BEFORE this. Resolves true when the page has a drawer to
     * show the cart in, false when it has none (the caller then links to the
     * cart instead).
     *
     * FluentCart refreshes its own drawer: window.fluentCartCart.refreshDrawer()
     * (FluentCartApp.js, read in 2.3.3) fetches the drawer, cart-page and badge
     * fragments, puts them in place, tells other tabs and dispatches the cart
     * event that onCartEvent() listens for. It rejects when the request fails
     * (a REST nonce gone stale on a long-cached page) or returns no fragments;
     * the page re-fetch below then takes over.
     *
     * Quick repeated adds: FluentCart's refreshes are queued, and of the page
     * re-fetches only the newest may swap or open the drawer.
     */
    function refreshCart(open) {
        var seq = ++drawerSeq;

        // No drawer on this page by FluentCart's own choice: only tell its
        // scripts (the checkout summary listens) that the cart changed.
        if (drawerSwitchedOff()) {
            notifyCartChanged();
            return Promise.resolve(false);
        }

        var fc = window.fluentCartCart;
        if (!fc || typeof fc.refreshDrawer !== 'function') {
            return refetchDrawer(open, seq);
        }
        var refreshed = drawerQueue.then(function () { return fc.refreshDrawer(); });
        drawerQueue = refreshed.catch(function () {});
        return refreshed.then(function () {
            if (open && seq === drawerSeq) openDrawer();
            return !!drawerNode();
        }, function () {
            return refetchDrawer(open, seq);
        });
    }

    /**
     * Workaround: where FluentCart's own drawer refresh is missing or fails,
     * the current page is fetched again and its server-rendered drawer nodes
     * are swapped in (FluentCart's fragment flow replaces the same nodes, so
     * its delegated JS keeps working). The cart_update action is no
     * substitute: it only returns fragments when it also changes the cart.
     * Can go once every supported FluentCart has
     * window.fluentCartCart.refreshDrawer() (present in 2.3.3, absent in
     * 1.7.0) and a stale REST nonce on a cached page no longer makes it fail.
     */
    function refetchDrawer(open, seq) {
        var url = new URL(window.location.href);
        url.searchParams.set('fcu_nocache', String(Date.now())); // bypass page caches

        return fetch(url.toString(), {
            method: 'GET',
            credentials: 'same-origin',
            cache: 'no-store'
        })
            .then(function (r) { return r.text(); })
            .then(function (html) {
                if (seq !== drawerSeq) return;
                var doc = new DOMParser().parseFromString(html, 'text/html');

                swapDrawerNode(doc, '[data-fluent-cart-cart-drawer-container]');
                swapDrawerNode(doc, '[data-fluent-cart-cart-drawer]');
                swapDrawerNode(doc, '[data-fluent-cart-cart-drawer-overlay]');
            })
            .catch(function () {
                // Network hiccup: whatever drawer exists is still opened below.
            })
            .then(function () {
                if (seq === drawerSeq) {
                    if (open) openDrawer();
                    notifyCartChanged();
                }
                return !!drawerNode();
            });
    }

    /**
     * Replace the live drawer node matching `selector` with the freshly
     * rendered one from the fetched document (or append it if the page
     * didn't render one initially, e.g. drawer omitted for empty carts).
     *
     * Nesting is handled by call order: once an outer container has been
     * adopted out of the fetched doc, its children no longer match there,
     * so inner selectors skip quietly instead of double-swapping.
     */
    function swapDrawerNode(doc, selector) {
        var fresh = doc.querySelector(selector);
        if (!fresh) return;

        var adopted = document.adoptNode(fresh);
        var current = document.querySelector(selector);
        if (current) {
            current.replaceWith(adopted);
        } else {
            document.body.appendChild(adopted);
        }
    }

    /** Open the drawer by its classes, where FluentCart's openModal() is missing. */
    function openCartDrawerCSS() {
        var drawer = document.querySelector('[data-fluent-cart-cart-drawer]');
        var overlay = document.querySelector('[data-fluent-cart-cart-drawer-overlay]');
        if (drawer) {
            drawer.classList.add('open');
            if (drawer.style.display === 'none') drawer.style.removeProperty('display');
        }
        if (overlay) {
            overlay.classList.add('active');
            if (overlay.style.display === 'none') overlay.style.removeProperty('display');
        }
    }

    /**
     * Tell FluentCart's own scripts (shop buttons, the checkout summary) that
     * the cart changed, the way FluentCartApp.js does, when its drawer
     * refresh did not run.
     */
    function notifyCartChanged() {
        notifying = true;
        try {
            window.dispatchEvent(new CustomEvent('fluentCartNotifyCartDrawerItemChanged'));
            document.dispatchEvent(new CustomEvent('fluentCartNotifyCartDrawerItemChanged'));
        } finally {
            notifying = false;
        }
    }

    // ─── The variation picked on the product page ───

    /**
     * FluentCart's product page announces the picked variation on window:
     * fluentCartSingleProductVariationChanged, detail { productId, variationId }
     * (SingleProduct.js selectVariation(), read in 2.3.3; both are strings).
     */
    function onVariationEvent(e) {
        var detail = (e && e.detail) || {};
        followVariation(document.querySelectorAll('[data-fcu-offer]'), detail.productId, detail.variationId);
    }

    /**
     * The variation FluentCart rendered as selected (the product's default or
     * ?selected=): its buttons carry data-fluent-cart-product-variant,
     * data-cart-id and the class "selected" inside the product's own sections
     * (ProductRenderer::renderVariationItem(), 2.3.3).
     */
    function followRenderedVariation(widgets) {
        var done = {};
        widgets.forEach(function (widget) {
            var id = parseInt(widget.getAttribute('data-fcu-trigger') || 0, 10);
            if (!id || done[id]) return;
            done[id] = true;
            var picked = document.querySelector(
                '[data-fluent-cart-product-pricing-section][data-product-id="' + id + '"] [data-fluent-cart-product-variant].selected,' +
                '[data-fluent-cart-single-product-page][data-product-id="' + id + '"] [data-fluent-cart-product-variant].selected'
            );
            if (picked) followVariation(widgets, id, picked.getAttribute('data-cart-id'));
        });
    }

    /**
     * Bundle and volume widgets of the product follow the variation picked
     * above them: the bundle's "This product" row and the volume tiers switch
     * to it, when the widget offers that variation (it lists only variations
     * that can be bought once and are in stock). Their own dropdown still
     * works; the last choice wins.
     */
    function followVariation(widgets, productId, variationId) {
        productId = Number(productId);
        variationId = String(parseInt(variationId, 10) || '');
        if (!productId || !variationId) return;

        widgets.forEach(function (widget) {
            if (Number(widget.getAttribute('data-fcu-trigger')) !== productId) return;
            var type = widget.getAttribute('data-fcu-type');
            var sel = null;
            if (type === 'volume_discount') {
                sel = widget.querySelector('.fcu-volume-variant');
            } else if (type === 'fbt') {
                sel = widget.querySelector('.fcu-product-card[data-is-trigger="1"] .fcu-variant-select');
            }
            if (!sel || sel.value === variationId) return;
            var offered = Array.prototype.some.call(sel.options, function (o) { return o.value === variationId; });
            if (!offered) return;

            sel.value = variationId;
            if (type === 'volume_discount') changeVolumeVariant(widget, sel);
            else handleVariantChange(widget, sel);
        });
    }

    // ─── Impressions ───

    var pendingImpressions = {};   // offerId -> true, buffered for one beacon
    var impressionTimer = null;

    /**
     * Track impression when widget enters viewport.
     */
    function observeImpression(widget) {
        var offerId = widget.getAttribute('data-fcu-offer');
        if (!offerId || tracked[offerId]) return;

        if (!('IntersectionObserver' in window)) {
            queueImpression(offerId);
            return;
        }

        var observer = new IntersectionObserver(function (entries) {
            entries.forEach(function (entry) {
                if (tracked[offerId]) return;
                // Count the impression when half the widget is visible, OR — for
                // widgets taller than ~2× the viewport, where the ratio can never
                // reach 0.5 — when the visible slice covers at least half the
                // viewport height. (The old flat 0.5 threshold never fired for
                // long FBT/volume lists on mobile.)
                var vh = window.innerHeight || 0;
                var seen = entry.isIntersecting && (
                    entry.intersectionRatio >= 0.5 ||
                    (entry.intersectionRect && entry.intersectionRect.height >= vh * 0.5)
                );
                if (seen) {
                    tracked[offerId] = true;
                    queueImpression(offerId);
                    observer.unobserve(entry.target);
                }
            });
        }, { threshold: [0, 0.1, 0.25, 0.5] });

        observer.observe(widget);
    }

    /**
     * Buffer an impression. A localStorage guard mirrors the server's
     * 1-per-hour-per-offer window, so repeat page views within a browsing
     * session send nothing (each beacon is a full admin-ajax bootstrap). What
     * does get through is coalesced into one beacon for all widgets on the page.
     */
    function queueImpression(offerId) {
        try {
            var k = 'fcu_imp_' + offerId;
            var last = parseInt(localStorage.getItem(k) || '0', 10);
            if (last && (Date.now() - last) < 3600000) return; // seen this hour
            localStorage.setItem(k, String(Date.now()));
        } catch (e) { /* storage unavailable: fall through and send */ }

        pendingImpressions[offerId] = true;
        if (!impressionTimer) {
            impressionTimer = setTimeout(flushImpressions, 500);
        }
    }

    function flushImpressions() {
        if (impressionTimer) { clearTimeout(impressionTimer); impressionTimer = null; }
        var ids = Object.keys(pendingImpressions);
        pendingImpressions = {};
        if (!ids.length) return;

        var payload = JSON.stringify({ offer_ids: ids });
        if (navigator.sendBeacon) {
            navigator.sendBeacon(data.ajaxUrl + '?action=upfluent_ups_impression',
                new Blob([payload], { type: 'application/json' }));
        } else {
            fetch(data.ajaxUrl + '?action=upfluent_ups_impression', {
                method: 'POST',
                keepalive: true,
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: payload
            });
        }
    }

    // Don't lose buffered impressions if the visitor leaves before the flush timer.
    window.addEventListener('pagehide', flushImpressions);
    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'hidden') flushImpressions();
    });

    // ─── Formatting ───

    /**
     * Format cents using the store's currency settings (mirrors the PHP
     * Frontend::format_price()).
     */
    function formatPrice(cents) {
        var c = data.currency || {};
        var decimals = typeof c.decimals === 'number' ? c.decimals : 2;

        var amount = (Math.abs(cents) / (c.divisor || 100)).toFixed(decimals);
        var parts = amount.split('.');
        parts[0] = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, c.thou_sep || '');
        amount = parts.length > 1 ? parts[0] + (c.dec_sep || '.') + parts[1] : parts[0];

        return (c.prefix || '') + amount + (c.suffix || '');
    }

    /**
     * Amazon's raised cents. Mirrors Frontend::price_superscript_html():
     * a digit must sit to the LEFT of the separator, so a separator inside the
     * currency symbol can never be mistaken for the decimal point, and the
     * separator stays in the text (visually hidden) for screen readers and
     * copy. Zero-decimal currencies have nothing to raise. Returns HTML — the
     * only caller writes it into an element it owns.
     */
    function superscriptPrice(cents) {
        var formatted = escapeHtml(formatPrice(cents));
        var c = data.currency || {};
        var sep = 'dec_sep' in c ? c.dec_sep : '.';
        if (!sep) return formatted;

        var escSep = sep.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        return formatted.replace(new RegExp('(\\d)' + escSep + '(\\d+)'), function (m, left, cents) {
            return left + '<span class="fcu-visually-hidden">' + escapeHtml(sep) + '</span><sup>' + cents + '</sup>';
        });
    }

    function escapeHtml(str) {
        var div = document.createElement('div');
        div.textContent = str;
        return div.innerHTML;
    }

    // Run on DOM ready
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
