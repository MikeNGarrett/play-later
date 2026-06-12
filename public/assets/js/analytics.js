/**
 * gtag bootstrap. No inline JS (CSP): the measurement id is read from the
 * data-id attribute on this script tag, set by templates/partials/analytics.twig.
 */
(() => {
    'use strict';

    const script = document.currentScript
        || document.querySelector('script[src$="/assets/js/analytics.js"][data-id]');
    const measurementId = script?.dataset?.id ?? '';
    if (!measurementId) {
        return;
    }

    window.dataLayer = window.dataLayer || [];
    window.gtag = function gtag() {
        window.dataLayer.push(arguments);
    };
    window.gtag('js', new Date());
    window.gtag('config', measurementId);
})();
