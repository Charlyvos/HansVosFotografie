/* Hans Vos Fotografie - JavaScript voor header, menu, submenu's, portfolio-tabs en onthullen bij scrollen.
   De site werkt ook zonder JavaScript: dan staan alle portfolio-categorieen onder elkaar. */
(function () {
    'use strict';

    var root = document.documentElement;
    root.classList.add('js-ready');

    /* ---------- header: donker na scrollen ---------- */
    var header = document.querySelector('[data-site-header]');

    function updateHeader() {
        if (header) {
            header.classList.toggle('is-scrolled', window.scrollY > 24);
        }
    }
    updateHeader();
    window.addEventListener('scroll', updateHeader, { passive: true });

    /* ---------- mobiel menu ---------- */
    var menuToggle = document.querySelector('[data-menu-toggle]');
    var desktop = window.matchMedia('(min-width: 62.0625em)');

    function setMenu(open) {
        root.classList.toggle('menu-open', open);
        if (menuToggle) {
            menuToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        }
    }

    if (menuToggle) {
        menuToggle.addEventListener('click', function () {
            setMenu(!root.classList.contains('menu-open'));
        });
    }
    desktop.addEventListener('change', function (event) {
        if (event.matches) {
            setMenu(false);
        }
    });
    document.querySelectorAll('.primary-nav a').forEach(function (link) {
        link.addEventListener('click', function () { setMenu(false); });
    });

    /* ---------- submenu's ---------- */
    var subToggles = document.querySelectorAll('.sub-toggle');

    function closeSubs(except) {
        subToggles.forEach(function (button) {
            var item = button.closest('.has-sub');
            if (item !== except) {
                item.classList.remove('is-open');
                button.setAttribute('aria-expanded', 'false');
            }
        });
    }

    subToggles.forEach(function (button) {
        button.addEventListener('click', function (event) {
            event.stopPropagation();
            var item = button.closest('.has-sub');
            var open = !item.classList.contains('is-open');
            closeSubs(open ? item : null);
            item.classList.toggle('is-open', open);
            button.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
    });

    document.addEventListener('click', function (event) {
        if (!event.target.closest('.has-sub')) {
            closeSubs(null);
        }
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
            closeSubs(null);
            setMenu(false);
        }
    });

    /* ---------- portfolio: tabs ---------- */
    var portfolio = document.querySelector('[data-portfolio]');

    if (portfolio) {
        var tablist = portfolio.querySelector('[data-tablist]');
        var tabs = Array.prototype.slice.call(portfolio.querySelectorAll('[data-tab]'));
        var panels = Array.prototype.slice.call(portfolio.querySelectorAll('[data-panel]'));
        var slugMap = {};
        try {
            slugMap = JSON.parse(portfolio.getAttribute('data-slugs') || '{}');
        } catch (error) {
            slugMap = {};
        }
        var current = null;

        // De taalwisselaar springt naar hetzelfde tabblad in de andere taal.
        var updateLanguageLinks = function (slug) {
            var slugs = slugMap[slug];
            if (!slugs) { return; }
            document.querySelectorAll('.lang-switch a[hreflang]').forEach(function (link) {
                var target = slugs[link.getAttribute('hreflang')];
                if (target) {
                    link.setAttribute('href', link.getAttribute('href').split('#')[0] + '#' + target);
                }
            });
        };

        var activate = function (slug, options) {
            options = options || {};
            var found = tabs.some(function (tab) { return tab.getAttribute('data-tab') === slug; });
            if (!found) { slug = tabs[0].getAttribute('data-tab'); }

            tabs.forEach(function (tab) {
                var selected = tab.getAttribute('data-tab') === slug;
                tab.setAttribute('aria-selected', selected ? 'true' : 'false');
                tab.setAttribute('tabindex', selected ? '0' : '-1');
                if (selected && tablist.scrollTo) {
                    var left = tab.offsetLeft - (tablist.clientWidth - tab.offsetWidth) / 2;
                    tablist.scrollTo({ left: Math.max(0, left), behavior: current === null ? 'auto' : 'smooth' });
                }
            });
            panels.forEach(function (panel) {
                panel.hidden = panel.getAttribute('data-panel') !== slug;
            });

            if (options.updateUrl && current !== slug && window.history && history.replaceState) {
                history.replaceState(null, '', '#' + slug);
            }
            if (options.scroll) {
                var top = tablist.getBoundingClientRect().top + window.scrollY - 90;
                window.scrollTo({ top: Math.max(0, top), behavior: 'smooth' });
            }
            if (options.focus) {
                tabs.filter(function (tab) { return tab.getAttribute('data-tab') === slug; })[0].focus();
            }
            current = slug;
            updateLanguageLinks(slug);
        };

        tabs.forEach(function (tab, index) {
            tab.addEventListener('click', function (event) {
                event.preventDefault();
                activate(tab.getAttribute('data-tab'), { updateUrl: true });
            });
            tab.addEventListener('keydown', function (event) {
                var next = null;
                if (event.key === 'ArrowRight') { next = (index + 1) % tabs.length; }
                if (event.key === 'ArrowLeft') { next = (index - 1 + tabs.length) % tabs.length; }
                if (event.key === 'Home') { next = 0; }
                if (event.key === 'End') { next = tabs.length - 1; }
                if (next !== null) {
                    event.preventDefault();
                    activate(tabs[next].getAttribute('data-tab'), { updateUrl: true, focus: true });
                }
            });
        });

        // Een link naar /portfolio/#luchtfotografie (bijvoorbeeld uit het menu) kiest dat tabblad.
        window.addEventListener('hashchange', function () {
            var slug = decodeURIComponent(window.location.hash.replace('#', ''));
            if (slug) { activate(slug, { scroll: true }); }
        });

        var initial = decodeURIComponent(window.location.hash.replace('#', ''));
        activate(initial, { scroll: initial !== '' });
    }

    /* ---------- onthullen bij scrollen ---------- */
    var items = document.querySelectorAll('[data-reveal]');
    var reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    if (!('IntersectionObserver' in window) || reduceMotion) {
        items.forEach(function (item) { item.classList.add('is-visible'); });
    } else {
        var observer = new IntersectionObserver(function (entries) {
            entries.forEach(function (entry) {
                if (entry.isIntersecting) {
                    entry.target.classList.add('is-visible');
                    observer.unobserve(entry.target);
                }
            });
        }, { rootMargin: '0px 0px -8% 0px', threshold: 0.08 });
        items.forEach(function (item) { observer.observe(item); });
    }
}());
