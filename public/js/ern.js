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
})();
