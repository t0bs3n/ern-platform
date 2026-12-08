/* ERN site scripts. Comfort only: every page works without them. */
(function () {
    'use strict';

    // Mobile menu: without JavaScript the button is a link to #mobile-menu,
    // which CSS opens with :target. With JavaScript it becomes a toggle.
    var toggle = document.getElementById('mobile-menu-toggle');
    var menu = document.getElementById('mobile-menu');
    if (toggle && menu) {
        // Only with JavaScript is it a toggle button with an open or closed state.
        toggle.setAttribute('role', 'button');
        toggle.setAttribute('aria-expanded', 'false');
        var setOpen = function (open) {
            menu.classList.toggle('active', open);
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        };
        // Opened through the address (#mobile-menu): hand it over to the toggle, so it can close.
        if (window.location.hash === '#mobile-menu') {
            history.replaceState(null, '', window.location.pathname + window.location.search);
            setOpen(true);
        }
        toggle.addEventListener('click', function (event) {
            event.preventDefault();
            setOpen(!menu.classList.contains('active'));
        });
        toggle.addEventListener('keydown', function (event) {
            if (event.key === ' ') {
                event.preventDefault();
                setOpen(!menu.classList.contains('active'));
            }
        });
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && menu.classList.contains('active')) {
                setOpen(false);
                toggle.focus();
            }
        });
    }

    // Header: a thin line under it once the page is scrolled.
    var header = document.getElementById('site-header');
    if (header) {
        var onScroll = function () {
            header.classList.toggle('scrolled', window.scrollY > 8);
        };
        window.addEventListener('scroll', onScroll, { passive: true });
        onScroll();
    }

    // ERN Live: the Twitch player loads only after the visitor presses "Start the player here".
    var player = document.getElementById('live-player');
    var start = player && player.querySelector('[data-live-start]');
    if (player && start) {
        start.hidden = false;
        start.addEventListener('click', function () {
            var frame = document.createElement('iframe');
            frame.src = 'https://player.twitch.tv/?channel=' + encodeURIComponent(player.getAttribute('data-channel')) +
                '&parent=' + encodeURIComponent(window.location.hostname);
            frame.title = 'ERN Live on Twitch';
            frame.allowFullscreen = true;
            frame.style.cssText = 'position:absolute;inset:0;width:100%;height:100%;border:0';
            player.innerHTML = '';
            player.appendChild(frame);
            frame.focus();
        });
    }
    // Copy buttons (database, R2-03): hidden without JavaScript, where the text can be selected.
    var toast = document.getElementById('toast');
    var toastTimer;
    // An instruction (keep) stays until the next message; a confirmation leaves after six seconds.
    var say = function (message, keep) {
        if (!toast) { return; }
        // Shown first, then filled, so screen readers announce the message.
        toast.classList.remove('x-toast-off');
        toast.textContent = '';
        setTimeout(function () { toast.textContent = message; }, 50);
        clearTimeout(toastTimer);
        if (!keep) {
            toastTimer = setTimeout(function () { toast.classList.add('x-toast-off'); toast.textContent = ''; }, 6000);
        }
    };
    Array.prototype.forEach.call(document.querySelectorAll('[data-copy]'), function (button) {
        var source = document.getElementById(button.getAttribute('data-copy'));
        if (!source || !navigator.clipboard) { return; }
        button.hidden = false;
        button.addEventListener('click', function () {
            navigator.clipboard.writeText(source.textContent.trim()).then(
                function () { say(button.getAttribute('data-copied')); },
                function () { say(button.getAttribute('data-blocked'), true); }
            );
        });
    });
    // Browser list (R2-11): visitors without an account keep saved publications in this browser.
    // Only public citation data, only after "Save" is pressed. Nothing is sent anywhere. A member
    // with items here may move them into the account with a button; this script never submits it.
    (function () {
        var KEY = 'ern.saved.v1';
        var LIMIT = 200;
        var SLUG = /^[a-z0-9-]{1,120}$/;
        var all = function (selector) { return Array.prototype.slice.call(document.querySelectorAll(selector)); };
        var one = function (selector) { return document.querySelector(selector); };
        var saveBoxes = all('[data-browser-save]');
        var listBox = one('[data-browser-list]');
        var moveForm = one('[data-browser-move]');
        var forgetBox = one('[data-browser-forget]');
        var countHooks = all('[data-browser-count]');
        if (!saveBoxes.length && !listBox && !moveForm && !forgetBox && !countHooks.length) { return; }
        var texts = document.getElementById('browser-list-text');
        var text = function (name) { return texts ? texts.getAttribute('data-' + name) : ''; };

        // The stored object keeps other keys (R2-12 adds searches). Returns null if storage is not usable.
        var state = null;
        var load = function () {
            var raw;
            try { raw = window.localStorage.getItem(KEY); } catch (e) { return null; }
            state = {};
            try {
                var parsed = raw ? JSON.parse(raw) : {};
                if (parsed && typeof parsed === 'object' && !Array.isArray(parsed)) { state = parsed; }
            } catch (e) { state = {}; }
            var list = [];
            (Array.isArray(state.publications) ? state.publications : []).forEach(function (entry) {
                if (list.length >= LIMIT || !entry || typeof entry !== 'object') { return; }
                var ok = typeof entry.slug === 'string' && SLUG.test(entry.slug);
                ['title', 'authors', 'meta', 'reference'].forEach(function (field) {
                    if (typeof entry[field] !== 'string') { ok = false; }
                });
                if (ok) {
                    list.push({ slug: entry.slug, title: entry.title, authors: entry.authors, meta: entry.meta, reference: entry.reference });
                }
            });
            return list;
        };
        var store = function (list) {
            try {
                state.publications = list;
                if (!list.length) { delete state.publications; }
                if (Object.keys(state).length) {
                    window.localStorage.setItem(KEY, JSON.stringify(state));
                } else {
                    window.localStorage.removeItem(KEY);
                }
                return true;
            } catch (e) { return false; }
        };
        var find = function (list, slug) {
            for (var i = 0; i < list.length; i++) { if (list[i].slug === slug) { return i; } }
            return -1;
        };

        var list = load();
        if (list === null) { return; }

        var showCount = function () {
            var n = list.length;
            countHooks.forEach(function (hook) {
                var kind = hook.getAttribute('data-browser-count');
                if (kind === 'badge') { hook.textContent = n ? String(n) : ''; hook.hidden = !n; }
                if (kind === 'label') { hook.textContent = n ? 'Saved library, ' + n + (n === 1 ? ' item' : ' items') : 'Saved library'; }
                if (kind === 'menu') { hook.textContent = n ? 'Saved library (' + n + ')' : 'Saved library'; }
            });
        };

        // Save buttons on the database pages.
        if (saveBoxes.length) {
            all('[data-save-guest]').forEach(function (link) { link.hidden = true; });
            all('[data-browser-note]').forEach(function (note) { note.hidden = false; });
            var paint = function () {
                saveBoxes.forEach(function (box) {
                    var saved = find(list, box.getAttribute('data-slug')) >= 0;
                    var button = box.querySelector('button');
                    button.setAttribute('aria-pressed', saved ? 'true' : 'false');
                    button.classList.toggle('x-saved', saved);
                    if (box.getAttribute('data-variant') === 'page') {
                        button.classList.toggle('btn-primary', !saved);
                        button.classList.toggle('btn-outline', saved);
                    }
                    button.querySelector('[data-browser-label]').textContent = box.getAttribute(saved ? 'data-on' : 'data-off');
                    button.querySelector('[data-browser-vh]').textContent = (saved ? ': remove from my library' : '') +
                        (box.getAttribute('data-variant') === 'row' ? ' ' + box.getAttribute('data-title') : '');
                    box.hidden = false;
                });
            };
            saveBoxes.forEach(function (box) {
                box.querySelector('button').addEventListener('click', function () {
                    var current = load();
                    if (current === null) { say(text('blocked'), true); return; }
                    var slug = box.getAttribute('data-slug');
                    var at = find(current, slug);
                    var message;
                    if (at >= 0) {
                        current.splice(at, 1);
                        message = text('removed');
                    } else if (current.length >= LIMIT) {
                        say(text('full'), true);
                        return;
                    } else {
                        current.unshift({
                            slug: slug,
                            title: box.getAttribute('data-title'),
                            authors: box.getAttribute('data-authors'),
                            meta: box.getAttribute('data-meta'),
                            reference: box.getAttribute('data-reference')
                        });
                        message = text('saved');
                    }
                    if (!store(current)) { say(text('blocked'), true); return; }
                    list = current;
                    paint();
                    showCount();
                    say(message);
                });
            });
            paint();
        }

        // The saved page for visitors: the list from this browser, written with textContent only.
        var drawList = null;
        if (listBox) {
            var template = listBox.querySelector('template');
            var items = listBox.querySelector('[data-browser-items]');
            var heading = listBox.querySelector('h2');
            var reference = document.getElementById('saved-references');
            var copyButton = listBox.querySelector('[data-copy]');
            var empty = listBox.querySelector('[data-browser-empty]');
            var details = listBox.querySelector('[data-browser-details]');
            var base = template.getAttribute('data-href-base');
            drawList = function (focusAt) {
                items.textContent = '';
                list.forEach(function (entry) {
                    var row = template.content.cloneNode(true);
                    var link = row.querySelector('a');
                    link.setAttribute('href', base + '/' + entry.slug);
                    link.querySelector('.x-item-meta').textContent = entry.meta;
                    link.querySelector('.x-item-title').textContent = entry.title;
                    link.querySelector('.x-item-by').textContent = entry.authors;
                    var remove = row.querySelector('button');
                    remove.setAttribute('aria-label', template.getAttribute('data-aria').replace(':title', entry.title));
                    remove.addEventListener('click', function () {
                        var current = load();
                        if (current === null) { say(text('blocked'), true); return; }
                        var at = find(current, entry.slug);
                        if (at >= 0) { current.splice(at, 1); }
                        if (!store(current)) { say(text('blocked'), true); return; }
                        list = current;
                        drawList(at);
                        showCount();
                        say(text('removed'));
                    });
                    items.appendChild(row);
                });
                heading.querySelector('[data-browser-count-heading]').textContent = String(list.length);
                reference.textContent = list.map(function (entry) { return entry.reference; }).join('\n');
                empty.hidden = list.length > 0;
                details.hidden = !list.length;
                if (copyButton) { copyButton.hidden = !list.length || !navigator.clipboard; }
                if (typeof focusAt === 'number') {
                    var buttons = items.querySelectorAll('.x-rm');
                    var next = buttons[focusAt] || buttons[buttons.length - 1];
                    (next || heading).focus();
                }
            };
            all('[data-browser-noscript]').forEach(function (box) { box.hidden = true; });
            listBox.hidden = false;
            drawList();
        }

        // After a move the server names the slugs it took care of: forget exactly those.
        if (forgetBox) {
            var gone = [];
            try { gone = JSON.parse(forgetBox.getAttribute('data-browser-forget')); } catch (e) { gone = []; }
            if (Array.isArray(gone) && gone.length) {
                var remaining = list.filter(function (entry) { return gone.indexOf(entry.slug) < 0; });
                if (store(remaining)) {
                    list = remaining;
                    if (drawList) { drawList(); }
                    showCount();
                }
            }
        }

        // A member with items in this browser: the form to move them. It is never submitted here.
        if (moveForm && list.length) {
            all('input[data-browser-slug]').forEach(function (input) { input.parentNode.removeChild(input); });
            list.forEach(function (entry) {
                var input = document.createElement('input');
                input.type = 'hidden';
                input.name = 'slugs[]';
                input.value = entry.slug;
                input.setAttribute('data-browser-slug', '');
                moveForm.appendChild(input);
            });
            moveForm.querySelector('[data-browser-move-label]').textContent = list.length === 1
                ? moveForm.getAttribute('data-label-one')
                : moveForm.getAttribute('data-label').replace(':n', String(list.length));
            moveForm.hidden = false;
        }

        showCount();
    })();
})();
