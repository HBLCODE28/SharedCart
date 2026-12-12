'use strict';

(function () {
    const STORAGE_KEY = 'sharedcart_language';
    const SUPPORTED = ['he', 'en', 'zh', 'hi', 'es', 'fr', 'ar', 'bn', 'pt', 'ru', 'ur'];
    const translations = window.SharedCartAboutTranslations || {};

    let currentLang = 'he';
    let modalReturnFocus = null;

    function normalizeLang(code) {
        const clean = String(code || '').trim().toLowerCase().split('-')[0];
        return SUPPORTED.includes(clean) && translations[clean] ? clean : 'he';
    }

    function detectInitialLanguage() {
        try {
            const params = new URLSearchParams(window.location.search);
            const fromQuery = params.get('lang');
            if (fromQuery) return normalizeLang(fromQuery);
        } catch (err) {}
        return 'he';
    }

    function applyLanguage(code, { persist = false } = {}) {
        currentLang = normalizeLang(code);
        const pack = translations[currentLang] || translations.en || translations.he;
        const fallback = translations.en || translations.he || {};

        document.documentElement.lang = pack.locale || currentLang;
        document.documentElement.dir = pack.dir === 'rtl' ? 'rtl' : 'ltr';
        document.title = pack.pageTitle || fallback.pageTitle || 'SharedCart';

        const metaDesc = document.querySelector('meta[name="description"]');
        if (metaDesc && (pack.metaDescription || fallback.metaDescription)) {
            metaDesc.setAttribute('content', pack.metaDescription || fallback.metaDescription);
        }

        document.querySelectorAll('[data-i18n]').forEach(el => {
            const key = el.getAttribute('data-i18n');
            const val = pack[key] || fallback[key];
            if (val !== undefined) el.textContent = val;
        });

        document.querySelectorAll('[data-i18n-aria]').forEach(el => {
            const key = el.getAttribute('data-i18n-aria');
            const val = pack[key] || fallback[key];
            if (val !== undefined) el.setAttribute('aria-label', val);
        });

        document.querySelectorAll('[data-i18n-title]').forEach(el => {
            const key = el.getAttribute('data-i18n-title');
            const val = pack[key] || fallback[key];
            if (val !== undefined) el.setAttribute('title', val);
        });

        const langLabel = document.getElementById('aboutLangLabel');
        if (langLabel && pack.name) {
            langLabel.textContent = pack.name;
        }

        if (persist) {
            try { localStorage.setItem(STORAGE_KEY, currentLang); } catch (err) {}
            try {
                const url = new URL(window.location.href);
                url.searchParams.set('lang', currentLang);
                window.history.replaceState({}, '', url.toString());
            } catch (err) {}
        }

        renderLanguageOptions();
    }

    function renderLanguageOptions() {
        const list = document.getElementById('aboutLangList');
        if (!list) return;
        list.innerHTML = '';
        SUPPORTED.forEach(code => {
            const pack = translations[code];
            if (!pack) return;
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'language-option' + (code === currentLang ? ' active' : '');
            btn.setAttribute('data-language', code);
            btn.setAttribute('aria-pressed', code === currentLang ? 'true' : 'false');
            btn.textContent = pack.name;
            btn.addEventListener('click', () => {
                applyLanguage(code, { persist: true });
                hideLanguageModal();
            });
            list.appendChild(btn);
        });
    }

    function showLanguageModal(trigger) {
        const modal = document.getElementById('aboutLangModal');
        if (!modal) return;
        modalReturnFocus = trigger || document.activeElement;
        renderLanguageOptions();
        modal.classList.remove('hidden');
        const activeBtn = modal.querySelector('.language-option.active') || modal.querySelector('.language-option');
        if (activeBtn) setTimeout(() => activeBtn.focus(), 0);
    }

    function hideLanguageModal() {
        const modal = document.getElementById('aboutLangModal');
        if (!modal || modal.classList.contains('hidden')) return;
        modal.classList.add('hidden');
        if (modalReturnFocus && document.contains(modalReturnFocus)) {
            modalReturnFocus.focus();
        }
        modalReturnFocus = null;
    }

    function initAccordion() {
        const container = document.getElementById('aboutFeaturesAccordion');
        if (!container) return;
        const items = Array.from(container.querySelectorAll('.about-acc-item'));

        function setItemOpen(item, open) {
            const trigger = item.querySelector('.about-acc-trigger');
            const panel = item.querySelector('.about-acc-panel');
            if (!trigger || !panel) return;
            item.classList.toggle('is-open', open);
            trigger.setAttribute('aria-expanded', open ? 'true' : 'false');
            panel.hidden = !open;
        }

        items.forEach(item => {
            const trigger = item.querySelector('.about-acc-trigger');
            if (!trigger) return;
            trigger.addEventListener('click', () => {
                const currentlyOpen = item.classList.contains('is-open');
                items.forEach(other => setItemOpen(other, false));
                if (!currentlyOpen) {
                    setItemOpen(item, true);
                }
            });
        });
    }

    document.addEventListener('DOMContentLoaded', () => {
        const langBtn = document.getElementById('aboutLangBtn');
        const langClose = document.getElementById('aboutLangClose');
        const langModal = document.getElementById('aboutLangModal');

        if (langBtn) langBtn.addEventListener('click', function () { showLanguageModal(this); });
        if (langClose) langClose.addEventListener('click', hideLanguageModal);
        if (langModal) {
            langModal.addEventListener('click', event => {
                if (event.target === langModal) hideLanguageModal();
            });
        }
        document.addEventListener('keydown', event => {
            if (event.key === 'Escape') hideLanguageModal();
        });

        initAccordion();
        const isStandalone = window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true;
        const androidBtns = [
            document.getElementById('aboutAndroidAppBtn'),
            document.getElementById('aboutTopAndroidAppBtn'),
        ].filter(Boolean);
        const androidHint = document.getElementById('aboutAndroidAppHint') || document.querySelector('.about-android-hint');
        androidBtns.forEach(btn => {
            // Hybrid Android distribution: swap to Google Play URL when live.
            btn.setAttribute('href', '/downloads/SharedCart.apk');
            if (isStandalone) btn.style.display = 'none';
        });
        if (androidHint && isStandalone) {
            androidHint.style.display = 'none';
        }
        applyLanguage(detectInitialLanguage(), { persist: false });
    });
})();
