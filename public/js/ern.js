/* ERN site scripts. Comfort only: every page works without them. */
(function () {
    'use strict';

    // Own time (R4-33): after each <time datetime="...Z"> on the conference pages the browser's own time, "(19:25 your time)",
    // worked out by the browser (Intl) from the moment in the attribute. Nothing is added when the visitor's clock shows the same
    // as the conference's. Nothing is stored or sent: the visitor's zone is read, used for the text and forgotten. textContent only.
    // The script-built clash notices (R4-14, R4-15) call window.ernOwnTime on their new line.
    (function () {
        var UTC = /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/;
        var zoneOf = function (node) {
            // A line built by the script is not on the page yet: the page's one conference zone is used.
            var holder = (node.closest && node.closest('[data-conference-zone]')) || document.querySelector('[data-conference-zone]');
            return holder ? holder.getAttribute('data-conference-zone') : '';
        };
        // The clock and the calendar day of a moment in a zone: { time: '19:25', day: days since 1970 }.
        var clock = function (moment, zone) {
            var parts = new Intl.DateTimeFormat('en-GB', {
                timeZone: zone, hourCycle: 'h23', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit'
            }).formatToParts(moment);
            var got = {};
            parts.forEach(function (part) { got[part.type] = part.value; });
            return { time: got.hour + ':' + got.minute, day: Date.UTC(Number(got.year), Number(got.month) - 1, Number(got.day)) / 86400000 };
        };
        var own = function (time) {
            if (time.nextElementSibling && time.nextElementSibling.hasAttribute('data-own-time')) { return false; }
            var utc = time.getAttribute('datetime') || '';
            var zone = zoneOf(time);
            if (!UTC.test(utc) || !zone) { return false; }
            try {
                var moment = new Date(utc);
                var mine = clock(moment, new Intl.DateTimeFormat().resolvedOptions().timeZone);
                var theirs = clock(moment, zone);
                if (mine.time === theirs.time && mine.day === theirs.day) { return false; }
                var shift = mine.day > theirs.day ? ' next day' : (mine.day < theirs.day ? ' previous day' : '');
                var note = document.createElement('span');
                note.setAttribute('data-own-time', '');
                // "13:25 (Raleigh time, 19:25 your time)": where the zone stands behind the time in brackets, the own time goes into them.
                var next = time.nextSibling;
                var end = next && next.nodeType === 3 ? (/^ \([^()]+\)/.exec(next.data) || [''])[0].length : 0;
                if (!end) { note.className = 'x-small x-muted'; }
                note.textContent = end ? ', ' + mine.time + shift + ' your time' : ' (' + mine.time + shift + ' your time)';
                time.parentNode.insertBefore(note, end ? next.splitText(end - 1) : next);
                return true;
            } catch (error) {
                return false;
            }
        };
        window.ernOwnTime = function (root) {
            var shown = false;
            Array.prototype.forEach.call(root.querySelectorAll('time[datetime]'), function (time) {
                if (own(time)) { shown = true; }
            });
            return shown;
        };
        var any = window.ernOwnTime(document);
        var line = document.querySelector('[data-own-time-note]');
        if (line && any) {
            line.textContent = line.textContent.replace(/\.\s*$/, '') + ', with your own time in brackets.';
        }
    })();
    // End of the own time block.

    // Events page (R6-12): the line above the list names the visitor's own zone. Without scripts it keeps its text.
    (function () {
        var line = document.querySelector('[data-events-note]');
        if (!line) { return; }
        try {
            var zone = new Intl.DateTimeFormat().resolvedOptions().timeZone || '';
            line.textContent = 'Times are local to the event, with your own time' + (zone ? ' (' + zone.replace(/_/g, ' ') + ')' : '') +
                ' in brackets. Dates without a time are deadlines that end with the day.';
        } catch (error) {
            // The text stays as the server wrote it.
        }
    })();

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
    // Filter forms of the abstracts list (R4-05): a change submits the form, so the "Show" button is not needed.
    // Without JavaScript the button stays and does the same.
    Array.prototype.forEach.call(document.querySelectorAll('form[data-live-filter]'), function (form) {
        Array.prototype.forEach.call(form.querySelectorAll('[data-live-filter-hide]'), function (button) { button.hidden = true; });
        // Not the search field: leaving it is no wish to search. After the reload the focus is back on the same choice (R1-86).
        form.addEventListener('change', function (event) {
            if (event.target.type === 'search') { return; }
            if (event.target.id) { form.action = form.action.split('#')[0] + '#' + event.target.id; }
            form.submit();
        });
    });
    var filterField = location.hash.length > 1 ? document.getElementById(location.hash.slice(1)) : null;
    if (filterField && filterField.form && filterField.form.hasAttribute('data-live-filter')) { filterField.focus(); }
    // After a change of "How often" in the saved library (R6-06) the page reloads: focus goes back to the same field.
    if (/^#emails-\d+$/.test(location.hash)) {
        var emailsField = document.getElementById(location.hash.slice(1));
        if (emailsField && emailsField.tagName === 'SELECT') { emailsField.focus(); }
    }
    // After a button that leads back to its own section, the message stands at the top of a long page, out of sight (R1-97).
    // It moves into the section. Without JavaScript it stays at the top.
    var jumpTo = location.hash.length > 1 ? document.getElementById(location.hash.slice(1)) : null;
    var jumpMessage = document.querySelector('[data-follow-jump]');
    if (jumpTo && jumpMessage) {
        if (/^(SECTION|DIV|FORM|ARTICLE|LI)$/.test(jumpTo.tagName)) { jumpTo.insertBefore(jumpMessage, jumpTo.firstChild); } else { jumpTo.parentNode.insertBefore(jumpMessage, jumpTo.nextSibling); }
        jumpTo.scrollIntoView();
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
    // Teaching unit page (R3-07): the recording loads only after "Play here". The frame is built with the
    // DOM, only for the two player addresses. A chapter or passage link jumps inside a running frame and
    // otherwise opens the video on YouTube or Twitch in a new tab.
    (function () {
        var box = document.getElementById('unit-player');
        var embed = box && box.getAttribute('data-embed');
        var YT = 'https://www.youtube-nocookie.com/embed/';
        var TW = 'https://player.twitch.tv/?';
        var allowed = function (address) {
            return typeof address === 'string' && (address.indexOf(YT) === 0 || address.indexOf(TW) === 0);
        };
        var pad = function (n) { return (n < 10 ? '0' : '') + n; };
        var clock = function (t) {
            var h = Math.floor(t / 3600), m = Math.floor((t % 3600) / 60), s = t % 60;
            return h > 0 ? h + ':' + pad(m) + ':' + pad(s) : Math.floor(t / 60) + ':' + pad(s);
        };
        var twitchTime = function (t) {
            var h = Math.floor(t / 3600), m = Math.floor((t % 3600) / 60), s = t % 60;
            return h > 0 ? h + 'h' + m + 'm' + s + 's' : (m > 0 ? m + 'm' + s + 's' : s + 's');
        };
        var addressAt = function (address, t) {
            if (address.indexOf(YT) === 0) { return address.replace(/start=\d+/, 'start=' + t); }
            return address.replace(/time=[^&]*/, 'time=' + twitchTime(t));
        };
        var frame = null;
        var play = box && box.querySelector('[data-unit-play]');
        if (box && play && allowed(embed)) {
            play.hidden = false;
            play.addEventListener('click', function () {
                frame = document.createElement('iframe');
                frame.src = embed;
                frame.title = box.getAttribute('data-title') || 'Recording';
                frame.allowFullscreen = true;
                frame.setAttribute('allow', 'fullscreen; picture-in-picture; encrypted-media');
                frame.style.cssText = 'position:absolute;inset:0;width:100%;height:100%;border:0';
                while (box.firstChild) { box.removeChild(box.firstChild); }
                box.appendChild(frame);
                frame.focus();
            });
        }
        Array.prototype.forEach.call(document.querySelectorAll('a[data-t]'), function (link) {
            link.addEventListener('click', function (event) {
                if (!frame || !frame.parentNode) { return; }
                var t = parseInt(link.getAttribute('data-t'), 10);
                var address = addressAt(embed, t);
                if (isNaN(t) || !allowed(address)) { return; }
                event.preventDefault();
                frame.src = address;
                box.scrollIntoView({ block: 'center' });
                say('The recording jumps to ' + clock(t) + '.');
            });
        });

        // Transcript: the list narrows as you type, with the same rules as the server (folded words, all must match).
        var input = document.getElementById('tr-q');
        var list = document.getElementById('tr-list');
        var count = document.getElementById('tr-count');
        var none = document.getElementById('tr-empty');
        var form = document.getElementById('tr-form');
        if (input && list && count && none) {
            var fold = function (text) { return text.toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, ''); };
            var items = Array.prototype.map.call(list.children, function (li) {
                var span = li.querySelector('span');
                return { li: li, span: span, text: span.textContent, folded: fold(span.textContent) };
            });
            var words = function () {
                return fold(input.value.trim().slice(0, 100)).split(/[^\p{L}\p{N}]+/u).filter(function (w) { return w.length > 1; }).slice(0, 10);
            };
            var show = function (item, found, long) {
                while (item.span.firstChild) { item.span.removeChild(item.span.firstChild); }
                if (long.length === 0) { item.span.appendChild(document.createTextNode(item.text)); return; }
                var pattern = new RegExp('(' + long.map(function (w) { return w.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'); }).join('|') + ')', 'i');
                item.text.split(pattern).forEach(function (part, i) {
                    if (i % 2 === 1) {
                        var mark = document.createElement('mark');
                        mark.appendChild(document.createTextNode(part));
                        item.span.appendChild(mark);
                    } else if (part !== '') {
                        item.span.appendChild(document.createTextNode(part));
                    }
                });
            };
            var filter = function () {
                var found = words();
                var long = found.filter(function (w) { return w.length >= 3; });
                var shown = 0;
                items.forEach(function (item) {
                    var ok = found.every(function (w) { return item.folded.indexOf(w) >= 0; });
                    item.li.hidden = !ok;
                    if (ok) { shown++; }
                    show(item, ok, ok ? long : []);
                });
                count.firstChild.textContent = found.length ? shown + ' of ' + items.length + ' passages' : count.getAttribute('data-all');
                none.hidden = shown > 0;
            };
            input.addEventListener('input', filter);
            if (form) { form.addEventListener('submit', function (event) { event.preventDefault(); filter(); }); }
        }
    })();
    // Browser list (R2-11): visitors without an account keep saved publications in this browser.
    // Only public citation data, only after "Save" is pressed. Nothing is sent anywhere. A member
    // with items here may move them into the account with a button; this script never submits it.
    // R2-12: the same for saved searches ("searches" in the same stored object).
    (function () {
        var KEY = 'ern.saved.v1';
        var LIMIT = 200;
        var SLUG = /^[a-z0-9-]{1,120}$/;
        var HASH = /^[0-9a-f]{64}$/;
        var SEARCH_LIMIT = 50;
        // The parameters of a saved search and the longest value of each (as the server cleans them).
        var PARAMS = { q: 200, type: 20, topic: 40, years: 20, oa: 20, author: 80, lang: 20, theme: 60, reviewed: 20 };
        var all = function (selector) { return Array.prototype.slice.call(document.querySelectorAll(selector)); };
        var one = function (selector) { return document.querySelector(selector); };
        var saveBoxes = all('[data-browser-save]');
        var listBox = one('[data-browser-list]');
        var moveForm = one('[data-browser-move]');
        var forgetBox = one('[data-browser-forget]');
        var searchButtons = all('[data-browser-search]');
        var searchBox = one('[data-browser-searches]');
        var countHooks = all('[data-browser-count]');
        if (!saveBoxes.length && !listBox && !moveForm && !forgetBox && !searchButtons.length && !searchBox && !countHooks.length) { return; }
        var texts = document.getElementById('browser-list-text');
        var text = function (name) { return texts ? texts.getAttribute('data-' + name) : ''; };

        // The stored object keeps other keys (publications and searches). Returns null if storage is not usable.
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
        // Searches: the parameters must be an object of the known keys with short text values, else the entry is dropped.
        var cleanParams = function (params) {
            if (!params || typeof params !== 'object' || Array.isArray(params)) { return null; }
            var names = Object.keys(params);
            if (!names.length) { return null; }
            var clean = {};
            for (var i = 0; i < names.length; i++) {
                var value = params[names[i]];
                if (!Object.prototype.hasOwnProperty.call(PARAMS, names[i]) || typeof value !== 'string' || Array.from(value).length > PARAMS[names[i]]) { return null; }
                clean[names[i]] = value;
            }
            return clean;
        };
        // Read after load(): the searches of the stored object, checked entry by entry.
        var loadSearches = function () {
            var out = [];
            var keys = {};
            (Array.isArray(state.searches) ? state.searches : []).forEach(function (entry) {
                if (out.length >= SEARCH_LIMIT || !entry || typeof entry !== 'object') { return; }
                var params = cleanParams(entry.params);
                if (typeof entry.key === 'string' && HASH.test(entry.key) && !keys[entry.key] && typeof entry.label === 'string' && Array.from(entry.label).length <= 600 && params) {
                    keys[entry.key] = true;
                    out.push({ key: entry.key, label: entry.label, params: params });
                }
            });
            return out;
        };
        var write = function () {
            try {
                if (Object.keys(state).length) {
                    window.localStorage.setItem(KEY, JSON.stringify(state));
                } else {
                    window.localStorage.removeItem(KEY);
                }
                return true;
            } catch (e) { return false; }
        };
        var store = function (list) {
            state.publications = list;
            if (!list.length) { delete state.publications; }
            return write();
        };
        var storeSearches = function (found) {
            state.searches = found;
            if (!found.length) { delete state.searches; }
            return write();
        };
        var findKey = function (found, key) {
            for (var i = 0; i < found.length; i++) { if (found[i].key === key) { return i; } }
            return -1;
        };
        var find = function (list, slug) {
            for (var i = 0; i < list.length; i++) { if (list[i].slug === slug) { return i; } }
            return -1;
        };

        var list = load();
        if (list === null) { return; }
        var searches = loadSearches();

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
            // The Back button can bring the page back from the browser's memory, with buttons from before a change.
            window.addEventListener('pageshow', function (event) {
                var latest = event.persisted ? load() : null;
                if (latest === null) { return; }
                list = latest;
                paint();
                showCount();
            });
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
                    remove.setAttribute('aria-label', template.getAttribute('data-aria').replace(':title', function () { return entry.title; }));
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

        // The saved page for visitors: the searches from this browser, written with textContent only.
        var drawSearches = null;
        if (searchBox) {
            var searchTemplate = searchBox.querySelector('template');
            var searchItems = searchBox.querySelector('[data-browser-search-items]');
            var searchHeading = searchBox.querySelector('h2');
            var searchEmpty = searchBox.querySelector('[data-browser-search-empty]');
            var addressOf = function (base, params) {
                var rest = new URLSearchParams(params).toString();
                return base + (rest ? '?' + rest : '');
            };
            drawSearches = function (focusAt) {
                searchItems.textContent = '';
                searches.forEach(function (entry) {
                    var row = searchTemplate.content.cloneNode(true);
                    row.querySelector('.x-item-title').textContent = entry.label;
                    row.querySelector('[data-run]').setAttribute('href', addressOf(searchTemplate.getAttribute('data-run-base'), entry.params));
                    row.querySelector('[data-feed]').setAttribute('href', addressOf(searchTemplate.getAttribute('data-feed-base'), entry.params));
                    var remove = row.querySelector('button');
                    remove.setAttribute('aria-label', searchTemplate.getAttribute('data-aria').replace(':label', function () { return entry.label; }));
                    remove.addEventListener('click', function () {
                        if (load() === null) { say(text('blocked'), true); return; }
                        var current = loadSearches();
                        var at = findKey(current, entry.key);
                        if (at >= 0) { current.splice(at, 1); }
                        if (!storeSearches(current)) { say(text('blocked'), true); return; }
                        searches = current;
                        drawSearches(at);
                        say(text('search-removed'));
                    });
                    searchItems.appendChild(row);
                });
                searchHeading.querySelector('[data-browser-search-count]').textContent = String(searches.length);
                searchEmpty.hidden = searches.length > 0;
                if (typeof focusAt === 'number') {
                    var buttons = searchItems.querySelectorAll('.x-rm');
                    var next = buttons[focusAt] || buttons[buttons.length - 1];
                    (next || searchHeading).focus();
                }
            };
            searchBox.hidden = false;
            drawSearches();
        }

        // "Save this search" on the search page: the link to sign in gives way to the button.
        if (searchButtons.length) {
            all('[data-search-guest]').forEach(function (link) { link.hidden = true; });
            searchButtons.forEach(function (button) {
                button.hidden = false;
                button.addEventListener('click', function () {
                    if (load() === null) { say(text('blocked'), true); return; }
                    var current = loadSearches();
                    var key = button.getAttribute('data-key');
                    var params = null;
                    try { params = cleanParams(JSON.parse(button.getAttribute('data-params'))); } catch (e) { params = null; }
                    if (!HASH.test(key || '') || !params) { return; }
                    if (findKey(current, key) >= 0) { say(text('search-already')); return; }
                    if (current.length >= SEARCH_LIMIT) { say(text('search-full'), true); return; }
                    current.unshift({ key: key, label: button.getAttribute('data-label') || '', params: params });
                    if (!storeSearches(current)) { say(text('blocked'), true); return; }
                    searches = current;
                    say(text('search-saved'));
                });
            });
        }

        // After a move the server names what the browser forgets. What another tab saved in the meantime was not sent and stays.
        if (forgetBox) {
            var forget = null;
            try { forget = JSON.parse(forgetBox.getAttribute('data-browser-forget')); } catch (e) { forget = null; }
            if (forget && Array.isArray(forget.slugs) && Array.isArray(forget.searches)) {
                var remaining = list.filter(function (entry) { return forget.slugs.indexOf(entry.slug) < 0; });
                if (store(remaining)) {
                    list = remaining;
                    if (drawList) { drawList(); }
                    showCount();
                }
                var staying = searches.filter(function (entry) { return forget.searches.indexOf(entry.key) < 0; });
                if (storeSearches(staying)) {
                    searches = staying;
                    if (drawSearches) { drawSearches(); }
                }
            }
        }

        // A member with items in this browser: the form to move them. It is never submitted here.
        if (moveForm && (list.length || searches.length)) {
            all('input[data-browser-slug], input[data-browser-search-key]').forEach(function (input) { input.parentNode.removeChild(input); });
            list.forEach(function (entry) {
                var input = document.createElement('input');
                input.type = 'hidden';
                input.name = 'slugs[]';
                input.value = entry.slug;
                input.setAttribute('data-browser-slug', '');
                moveForm.appendChild(input);
            });
            searches.forEach(function (entry) {
                var input = document.createElement('input');
                input.type = 'hidden';
                input.name = 'searches[' + entry.key + ']';
                input.value = new URLSearchParams(entry.params).toString();
                input.setAttribute('data-browser-search-key', '');
                moveForm.appendChild(input);
            });
            var total = list.length + searches.length;
            moveForm.querySelector('[data-browser-move-label]').textContent = total === 1
                ? moveForm.getAttribute('data-label-one')
                : moveForm.getAttribute('data-label').replace(':n', String(total));
            moveForm.hidden = false;
        }

        showCount();
    })();

    // General Assembly page (R8-09): while the assembly is open, ask every 15 seconds whether anything changed.
    // A different number shows the notice and stops. The page is never reloaded by itself. Any other answer stops it quietly.
    // The ajax header keeps the framework from storing this address as the "previous address" and gives 401 instead of a redirect.
    (function () {
        var marker = document.querySelector('[data-assembly-state]');
        var notice = document.querySelector('[data-assembly-notice]');
        if (!marker || !notice || !window.fetch) {
            return;
        }
        var url = marker.getAttribute('data-assembly-state');
        var known = marker.getAttribute('data-state');
        var timer = null;
        var stop = function () {
            if (timer !== null) {
                window.clearInterval(timer);
                timer = null;
            }
        };
        var ask = function () {
            if (document.hidden) {
                return;
            }
            fetch(url, {
                credentials: 'same-origin',
                cache: 'no-store',
                headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
            }).then(function (response) {
                if (response.status !== 200) {
                    stop();
                    return null;
                }
                return response.json();
            }).then(function (data) {
                if (data === null) {
                    return;
                }
                if (!data || typeof data.state !== 'number') {
                    stop();
                } else if (String(data.state) !== known) {
                    notice.hidden = false;
                    stop();
                }
            }).catch(stop);
        };
        timer = window.setInterval(ask, 15000);
    })();
    // End of the General Assembly page block.
    // Personal agenda (R4-14): the plus button of the program adds or removes a talk without a reload. Comfort only: without
    // scripts the form posts and the page comes back at the same day and talk. Every answer that is not a plain 200 falls back to
    // the normal form post, so the server's own answer (sign-in, 404, 429) shows. Titles are set with textContent and setAttribute only.
    (function () {
        var forms = document.querySelectorAll('form[data-agenda-form]');
        if (!forms.length || !window.fetch || !window.FormData) {
            return;
        }
        var say = function (text) {
            var status = document.querySelector('[data-agenda-status]');
            if (status) {
                status.textContent = text;
            }
        };
        var clashLine = function (pair) {
            var line = document.createElement('p');
            line.className = 'x-small';
            line.style.margin = '.25rem 0 0';
            pair.forEach(function (item, index) {
                if (index === 1) {
                    line.appendChild(document.createTextNode(' and '));
                }
                line.appendChild(document.createTextNode(item.title + ' ('));
                var time = document.createElement('time');
                time.setAttribute('datetime', item.utc);
                time.textContent = item.time;
                line.appendChild(time);
                line.appendChild(document.createTextNode((item.room ? ', ' + item.room : '') + ')'));
            });
            line.appendChild(document.createTextNode('.'));
            if (window.ernOwnTime) { window.ernOwnTime(line); }
            return line;
        };
        var showClashes = function (data) {
            var box = document.querySelector('[data-agenda-clashes]');
            if (!box) {
                return;
            }
            while (box.firstChild) {
                box.removeChild(box.firstChild);
            }
            (data.clashes || []).forEach(function (pair) {
                var card = document.createElement('div');
                card.className = 'x-card x-notice';
                var template = document.querySelector('template[data-agenda-icon]');
                if (template && template.content.firstElementChild) {
                    card.appendChild(document.importNode(template.content.firstElementChild, true));
                }
                var body = document.createElement('div');
                var heading = document.createElement('strong');
                heading.textContent = 'Two talks in your agenda overlap';
                body.appendChild(heading);
                body.appendChild(clashLine(pair));
                card.appendChild(body);
                box.appendChild(card);
            });
            if (data.more > 0) {
                var more = document.createElement('p');
                more.className = 'x-small';
                more.style.margin = '0';
                more.textContent = data.more + (data.more === 1 ? ' more pair' : ' more pairs') + ' of talks in your agenda overlap on this day.';
                box.appendChild(more);
            }
        };
        var paint = function (form, pressed) {
            var button = form.querySelector('button');
            var title = form.getAttribute('data-title') || '';
            form.setAttribute('action', form.getAttribute(pressed ? 'data-remove' : 'data-add'));
            var method = form.querySelector('input[name="_method"]');
            if (pressed && !method) {
                method = document.createElement('input');
                method.type = 'hidden';
                method.name = '_method';
                method.value = 'DELETE';
                form.appendChild(method);
            } else if (!pressed && method) {
                form.removeChild(method);
            }
            button.setAttribute('aria-pressed', pressed ? 'true' : 'false');
            button.setAttribute('aria-label', (pressed ? 'Remove from my agenda: ' : 'Add to my agenda: ') + title);
            button.setAttribute('title', pressed ? 'In my agenda' : 'Add to my agenda');
            button.querySelector('[data-ag-on]').hidden = !pressed;
            button.querySelector('[data-ag-off]').hidden = pressed;
        };
        // The page came back from the browser's history after the normal post: the buttons work again.
        window.addEventListener('pageshow', function (event) {
            if (event.persisted) {
                Array.prototype.forEach.call(forms, function (form) { form.querySelector('button').removeAttribute('aria-disabled'); });
            }
        });
        Array.prototype.forEach.call(forms, function (form) {
            form.addEventListener('submit', function (event) {
                event.preventDefault();
                var button = form.querySelector('button');
                // Not `disabled`: that would take the keyboard focus away from the button.
                if (button.getAttribute('aria-disabled') === 'true') {
                    return;
                }
                button.setAttribute('aria-disabled', 'true');
                fetch(form.action, {
                    method: 'POST',
                    body: new FormData(form),
                    credentials: 'same-origin',
                    headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
                }).then(function (response) {
                    if (response.status !== 200) {
                        throw new Error('fallback');
                    }
                    return response.json();
                }).then(function (data) {
                    paint(form, data.pressed === true);
                    document.querySelectorAll('[data-agenda-count]').forEach(function (hook) { hook.textContent = String(data.count); });
                    var line = document.querySelector('[data-agenda-line]');
                    if (line) {
                        line.hidden = !data.count;
                    }
                    say(typeof data.message === 'string' ? data.message : '');
                    showClashes(data);
                    button.removeAttribute('aria-disabled');
                }, function () {
                    // Only a failed request or a status other than 200 falls back to the normal post.
                    form.submit();
                });
            });
        });
    })();
    // End of the personal agenda block.
    // Guest agenda (R4-15): a visitor without an account keeps the talks of a conference in this browser (own key, see KEY below,
    // {"<conference slug>":[slot ids]}). Written only after a plus is pressed. Nothing is sent anywhere. A member with talks here
    // may move them into the account with the button the server renders; this script only fills in that form and shows it.
    // The ids go out only when the visitor presses "Move ..." (members) or "Add my agenda to my calendar" (R4-16, the form
    // data-agenda-ics): this script fills that form and never sends it.
    // Storage is read with checks every time, so changed storage cannot put anything but plain numbers into the page.
    (function () {
        var KEY = 'ern.agenda.v1';
        var LIMIT = 200;
        var MAX_CONFERENCES = 20;
        var MAX_RAW = 64000;
        var MAX_NOTICES = 10;
        var SLUG = /^[a-z0-9-]{1,40}$/;
        var TIME = /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/;
        var root = document.querySelector('[data-agenda-guest-root]');
        var moveForm = document.querySelector('form[data-agenda-move]');
        var forgetBox = document.querySelector('[data-agenda-forget]');
        var calendarForm = document.querySelector('form[data-agenda-ics]');
        if (!root && !moveForm && !forgetBox) {
            return;
        }

        var cleanIds = function (value) {
            var ids = [];
            if (!Array.isArray(value)) {
                return ids;
            }
            value.forEach(function (id) {
                if (ids.length < LIMIT && typeof id === 'number' && Number.isSafeInteger(id) && id > 0 && ids.indexOf(id) < 0) {
                    ids.push(id);
                }
            });
            return ids;
        };
        // The cleaned object, or null when storage cannot be used at all.
        var read = function () {
            var raw;
            try { raw = window.localStorage.getItem(KEY); } catch (e) { return null; }
            var clean = {};
            var parsed = null;
            if (typeof raw === 'string' && raw.length <= MAX_RAW) {
                try { parsed = JSON.parse(raw); } catch (e) { parsed = null; }
            }
            if (parsed && typeof parsed === 'object' && !Array.isArray(parsed)) {
                var kept = 0;
                Object.keys(parsed).forEach(function (slug) {
                    if (kept >= MAX_CONFERENCES || !SLUG.test(slug)) {
                        return;
                    }
                    kept++;
                    var ids = cleanIds(parsed[slug]);
                    if (ids.length) {
                        clean[slug] = ids;
                    }
                });
            }
            return clean;
        };
        // True when written. An empty object removes the key.
        var write = function (data) {
            try {
                if (Object.keys(data).length) {
                    window.localStorage.setItem(KEY, JSON.stringify(data));
                } else {
                    window.localStorage.removeItem(KEY);
                }
            } catch (e) { return false; }
            return true;
        };
        var show = function (selector, visible) {
            Array.prototype.forEach.call(document.querySelectorAll(selector), function (node) { node.hidden = !visible; });
        };

        // After a move the server names the ids it took care of: forget exactly those.
        if (forgetBox) {
            var forget = null;
            try { forget = JSON.parse(forgetBox.getAttribute('data-agenda-forget')); } catch (e) { forget = null; }
            if (forget && typeof forget.conference === 'string' && SLUG.test(forget.conference) && Array.isArray(forget.ids)) {
                var stored = read();
                if (stored !== null) {
                    var gone = cleanIds(forget.ids);
                    var rest = (stored[forget.conference] || []).filter(function (id) { return gone.indexOf(id) < 0; });
                    if (rest.length) { stored[forget.conference] = rest; } else { delete stored[forget.conference]; }
                    write(stored);
                }
            }
        }

        // A member with talks of this conference in the browser: the form to move them. It is shown, never sent from here.
        if (moveForm) {
            var slugOfForm = moveForm.getAttribute('data-conference') || '';
            var held = SLUG.test(slugOfForm) ? read() : null;
            var ids = held ? (held[slugOfForm] || []) : [];
            Array.prototype.forEach.call(moveForm.querySelectorAll('input[data-agenda-id]'), function (input) { input.parentNode.removeChild(input); });
            if (ids.length) {
                ids.forEach(function (id) {
                    var input = document.createElement('input');
                    input.type = 'hidden';
                    input.name = 'ids[]';
                    input.value = String(id);
                    input.setAttribute('data-agenda-id', '');
                    moveForm.appendChild(input);
                });
                moveForm.querySelector('[data-agenda-move-label]').textContent = ids.length === 1
                    ? moveForm.getAttribute('data-label-one')
                    : moveForm.getAttribute('data-label').replace(':n', String(ids.length));
                moveForm.hidden = false;
            } else {
                moveForm.hidden = true;
            }
        }

        if (!root) {
            return;
        }
        var slug = root.getAttribute('data-conference') || '';
        var onPage = {};
        (root.getAttribute('data-slots') || '').split(' ').forEach(function (part) {
            var id = Number(part);
            if (part !== '' && Number.isSafeInteger(id) && id > 0) { onPage[id] = true; }
        });
        var buttons = Array.prototype.slice.call(document.querySelectorAll('button[data-agenda-guest]'));
        var current = read();
        if (!SLUG.test(slug) || current === null) {
            // No usable storage: the plus stays a link to sign-in.
            return;
        }
        var text = function (name) { return root.getAttribute('data-text-' + name) || ''; };
        var say = function (message) {
            var status = document.querySelector('[data-agenda-status]');
            if (status) { status.textContent = message; }
        };
        var slotOf = function (button) { return Number(button.getAttribute('data-slot')); };

        var clashLine = function (pair) {
            var line = document.createElement('p');
            line.className = 'x-small';
            line.style.margin = '.25rem 0 0';
            pair.forEach(function (button, index) {
                if (index === 1) { line.appendChild(document.createTextNode(' and ')); }
                line.appendChild(document.createTextNode((button.getAttribute('data-title') || '') + ' ('));
                var time = document.createElement('time');
                time.setAttribute('datetime', button.getAttribute('data-start') || '');
                time.textContent = button.getAttribute('data-time') || '';
                line.appendChild(time);
                var room = button.getAttribute('data-room');
                line.appendChild(document.createTextNode((room ? ', ' + room : '') + ')'));
            });
            line.appendChild(document.createTextNode('.'));
            if (window.ernOwnTime) { window.ernOwnTime(line); }
            return line;
        };
        // The pairs of agenda talks on this page that overlap: each starts before the other ends; talks that only touch do not.
        var drawClashes = function (ids) {
            var box = document.querySelector('[data-agenda-clashes]');
            if (!box) { return; }
            while (box.firstChild) { box.removeChild(box.firstChild); }
            var items = buttons.filter(function (button) {
                return ids.indexOf(slotOf(button)) >= 0 && TIME.test(button.getAttribute('data-start') || '') && TIME.test(button.getAttribute('data-end') || '');
            }).map(function (button) {
                return { button: button, id: slotOf(button), start: Date.parse(button.getAttribute('data-start')), end: Date.parse(button.getAttribute('data-end')) };
            }).sort(function (a, b) { return (a.start - b.start) || (a.id - b.id); });
            var pairs = [];
            for (var i = 0; i < items.length; i++) {
                for (var j = i + 1; j < items.length; j++) {
                    if (items[i].start < items[j].end && items[j].start < items[i].end) { pairs.push([items[i].button, items[j].button]); }
                }
            }
            pairs.slice(0, MAX_NOTICES).forEach(function (pair) {
                var card = document.createElement('div');
                card.className = 'x-card x-notice';
                var template = document.querySelector('template[data-agenda-icon]');
                if (template && template.content.firstElementChild) {
                    card.appendChild(document.importNode(template.content.firstElementChild, true));
                }
                var body = document.createElement('div');
                var heading = document.createElement('strong');
                heading.textContent = text('clash');
                body.appendChild(heading);
                body.appendChild(clashLine(pair));
                card.appendChild(body);
                box.appendChild(card);
            });
            if (pairs.length > MAX_NOTICES) {
                var more = document.createElement('p');
                more.className = 'x-small';
                more.style.margin = '0';
                var left = pairs.length - MAX_NOTICES;
                more.textContent = left === 1 ? text('more-one') : text('more').replace('{n}', String(left));
                box.appendChild(more);
            }
        };
        var paint = function (button, pressed) {
            var title = button.getAttribute('data-title') || '';
            button.setAttribute('aria-pressed', pressed ? 'true' : 'false');
            button.setAttribute('aria-label', (pressed ? 'Remove from my agenda: ' : 'Add to my agenda: ') + title);
            button.setAttribute('title', pressed ? 'In my agenda' : 'Add to my agenda');
            button.querySelector('[data-ag-on]').hidden = !pressed;
            button.querySelector('[data-ag-off]').hidden = pressed;
        };
        // The calendar form: one hidden ids[] per id of this conference held in the browser, refilled before each press.
        var fillCalendar = function (ids) {
            if (!calendarForm) { return; }
            Array.prototype.forEach.call(calendarForm.querySelectorAll('input[data-agenda-ics-id]'), function (input) { input.parentNode.removeChild(input); });
            ids.forEach(function (id) {
                var input = document.createElement('input');
                input.type = 'hidden';
                input.name = 'ids[]';
                input.value = String(id);
                input.setAttribute('data-agenda-ics-id', '');
                calendarForm.appendChild(input);
            });
        };
        var redraw = function (ids) {
            fillCalendar(ids);
            var count = ids.filter(function (id) { return onPage[id] === true; }).length;
            Array.prototype.forEach.call(document.querySelectorAll('[data-agenda-guest-count]'), function (hook) { hook.textContent = String(count); });
            // The count is for the chip (talks on this page); the calendar row shows whenever the browser holds any id of this conference.
            show('[data-agenda-guest-line]', ids.length > 0);
            drawClashes(ids);
        };

        var mine = current[slug] || [];
        show('a[data-agenda-guest-link]', false);
        buttons.forEach(function (button) {
            paint(button, mine.indexOf(slotOf(button)) >= 0);
            button.hidden = false;
        });
        show('[data-agenda-guest-chip]', true);
        redraw(mine);

        // "My agenda" of a guest: only the talks that were in the agenda when the page loaded. A talk taken out stays until the next load.
        if (root.getAttribute('data-mine') === '1') {
            var rows = Array.prototype.slice.call(document.querySelectorAll('li[id^="slot-"]'));
            rows.forEach(function (row) {
                var button = row.querySelector('button[data-agenda-guest]');
                row.hidden = !(button && mine.indexOf(slotOf(button)) >= 0);
            });
            var visibleIn = function (node) {
                return Array.prototype.some.call(node.querySelectorAll('li[id^="slot-"]'), function (row) { return !row.hidden; });
            };
            Array.prototype.forEach.call(document.querySelectorAll('.x-halls > div, section.x-session > ul.x-slots'), function (node) { node.hidden = !visibleIn(node); });
            var sections = Array.prototype.slice.call(document.querySelectorAll('section.x-session'));
            sections.forEach(function (section) {
                section.hidden = !visibleIn(section);
                var halls = section.querySelector('.x-halls');
                if (halls) { halls.hidden = !visibleIn(halls); }
            });
            show('[data-agenda-guest-empty]', !sections.some(function (section) { return !section.hidden; }));
        }

        if (calendarForm) {
            calendarForm.addEventListener('submit', function (event) {
                // Read again: another tab may have changed the list. An empty or unusable list sends nothing.
                var latest = read();
                var list = latest === null ? [] : (latest[slug] || []);
                if (!list.length) {
                    event.preventDefault();
                    say(calendarForm.getAttribute('data-text-calendar-empty') || '');
                    return;
                }
                fillCalendar(list);
            });
        }

        buttons.forEach(function (button) {
            button.addEventListener('click', function () {
                // Read again: another tab may have changed the list since this page was loaded.
                var latest = read();
                if (latest === null) { say(text('blocked')); return; }
                var list = latest[slug] || [];
                var id = slotOf(button);
                var at = list.indexOf(id);
                var added = at < 0;
                if (added) {
                    if (list.length >= LIMIT) { say(text('full')); return; }
                    list.push(id);
                } else {
                    list.splice(at, 1);
                }
                if (list.length) { latest[slug] = list; } else { delete latest[slug]; }
                // Never more than MAX_CONFERENCES keys: the oldest other keys go first.
                Object.keys(latest).forEach(function (other) {
                    if (Object.keys(latest).length > MAX_CONFERENCES && other !== slug) { delete latest[other]; }
                });
                if (!write(latest)) { say(text('blocked')); return; }
                paint(button, added);
                say(added ? text('added') : text('removed'));
                redraw(list);
            });
        });
        // The Back button can bring the page back from the browser's memory, with buttons from before a change.
        window.addEventListener('pageshow', function (event) {
            var latest = event.persisted ? read() : null;
            if (latest === null) { return; }
            var list = latest[slug] || [];
            buttons.forEach(function (button) { paint(button, list.indexOf(slotOf(button)) >= 0); });
            redraw(list);
        });
    })();
    // End of the guest agenda block.
    // The live word count of the Submit tab (R5-03): the six sections and the references, each trimmed and split on runs of white
    // space, the same rule as the server's WordCount (JavaScript's trim() and \s are the set it copies). Only the text of the
    // line #sub-count is written (textContent, no markup from the page). Comfort only: the server counts again on every send.
    (function () {
        var form = document.querySelector('form[data-submit-form]');
        var line = document.getElementById('sub-count');
        if (!form || !line) { return; }
        var limit = parseInt(line.getAttribute('data-limit') || '0', 10);
        var fields = form.querySelectorAll('[data-input="subw"]');
        var count = function () {
            var sum = 0;
            Array.prototype.forEach.call(fields, function (field) {
                var text = field.value.trim();
                if (text !== '') { sum += text.split(/\s+/).length; }
            });
            return sum;
        };
        var show = function () {
            var n = count();
            var strong = document.createElement('strong');
            strong.textContent = String(n);
            line.textContent = '';
            line.appendChild(strong);
            line.appendChild(document.createTextNode(' of ' + limit + ' words' + (n > limit ? ', ' + (n - limit) + ' too many' : '')));
            line.classList.toggle('x-over', n > limit);
        };
        Array.prototype.forEach.call(fields, function (field) { field.addEventListener('input', show); });
    })();
    // End of the Submit count block.
    // After a refused form (R1-74): when the browser has focused nothing itself (autofocus), the focus goes to the first marked
    // field, the target of the link in the notice. A group of choices passes it on to its first choice.
    (function () {
        var link = document.querySelector('.x-formerr a[href^="#"]');
        if (!link || (document.activeElement && document.activeElement !== document.body) || document.querySelector('[autofocus]')) { return; }
        var target = document.getElementById(link.getAttribute('href').slice(1));
        if (!target) { return; }
        if (!target.matches('input, select, textarea, button, a[href], [tabindex]')) {
            target = target.querySelector('input:not([type="hidden"]), select, textarea') || target;
        }
        target.focus();
    })();

    // A row of tabs that is wider than the phone (R1-74): it starts at the open tab. Only the row moves, never the page.
    Array.prototype.forEach.call(document.querySelectorAll('.x-tabs'), function (row) {
        var open = row.querySelector('[aria-current="page"], [aria-selected="true"]');
        if (open && row.scrollWidth > row.clientWidth) {
            row.scrollLeft += open.getBoundingClientRect().left - row.getBoundingClientRect().left - 16;
        }
    });

    // Voting (R8-13): when the page comes back from the browser's history (the back button), no choice stays ticked, so the next
    // person on a borrowed device sees nothing. Comfort only: the server also sends the page with no-store and autocomplete off.
    // Yes, No and Abstain make requests of different length, and the length can be seen from outside although the content is encrypted.
    // The last field fills every ballot up to the same length (R1-86). Its last letters say that the whole form arrived.
    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!form.matches || !form.matches('form[data-ballot]') || !form.elements.ballot_end || !window.FormData || !window.URLSearchParams) { return; }
        var end = form.elements.ballot_end;
        end.value = 'end';
        var sent = new URLSearchParams(new FormData(form));
        if (event.submitter && event.submitter.name) { sent.append(event.submitter.name, event.submitter.value); }
        end.value = new Array(Math.max(0, 1024 - sent.toString().length) + 1).join('x') + 'end';
    });

    // Only the ballot boxes are cleared, so the page that shows a refusal with choices ticked again is cleared too.
    window.addEventListener('pageshow', function (event) {
        if (!event.persisted) {
            return;
        }
        var boxes = document.querySelectorAll('form[data-ballot] input[type="checkbox"], form[data-ballot] input[type="radio"]');
        for (var i = 0; i < boxes.length; i++) {
            boxes[i].checked = false;
        }
    });

    // A double click on a button sends a form only once (R1-81). The lock ends after three seconds, so that a download or a page
    // that stays open can be used again, and at once when the page comes back from the browser's history. The attribute is read, not
    // form.method: some forms have a field with the name "method".
    var sentAt = new WeakMap();
    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (event.defaultPrevented || (form.getAttribute('method') || '').toLowerCase() !== 'post') {
            return;
        }
        if (Date.now() - (sentAt.get(form) || 0) < 3000) {
            event.preventDefault();
            return;
        }
        sentAt.set(form, Date.now());
    });
    window.addEventListener('pageshow', function () { sentAt = new WeakMap(); });
})();
