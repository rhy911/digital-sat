import { ensureMathRuntime } from '../../../question-renderer.js';

const loadedStyles = new Set();
const loadingScripts = new Map();

export function loadStyle(href) {
    if (loadedStyles.has(href) || (typeof document !== 'undefined' && document.querySelector(`link[href="${href}"]`))) {
        return;
    }
    if (typeof document !== 'undefined') {
        const link = document.createElement('link');
        link.rel = 'stylesheet';
        link.href = href;
        document.head.appendChild(link);
    }
    loadedStyles.add(href);
}

export function loadScript(src) {
    if (loadingScripts.has(src)) return loadingScripts.get(src);
    if (typeof document !== 'undefined' && document.querySelector(`script[src="${src}"]`)) {
        return Promise.resolve();
    }

    const promise = new Promise((resolve, reject) => {
        if (typeof document === 'undefined') {
            resolve();
            return;
        }
        const script = document.createElement('script');
        script.src = src;
        script.onload = () => resolve();
        script.onerror = () => {
            loadingScripts.delete(src);
            reject(new Error(`Failed to load script ${src}`));
        };
        document.body.appendChild(script);
    });

    loadingScripts.set(src, promise);
    return promise;
}

export async function loadHeavyDependencies() {
    loadStyle('https://cdn.jsdelivr.net/npm/tom-select@2.3.1/dist/css/tom-select.bootstrap5.min.css');
    loadStyle('https://cdn.jsdelivr.net/npm/easymde@2.18.0/dist/easymde.min.css');
    loadStyle('https://cdn.jsdelivr.net/npm/tabulator-tables@5.5.2/dist/css/tabulator_bootstrap5.min.css');

    const tomSelectP = (typeof window !== 'undefined' && window.TomSelect)
        ? Promise.resolve()
        : loadScript('https://cdn.jsdelivr.net/npm/tom-select@2.3.1/dist/js/tom-select.complete.min.js');

    const tabulatorP = (typeof window !== 'undefined' && window.Tabulator)
        ? Promise.resolve()
        : loadScript('https://cdn.jsdelivr.net/npm/tabulator-tables@5.5.2/dist/js/tabulator.min.js');

    const easymdeP = (typeof window !== 'undefined' && window.EasyMDE)
        ? Promise.resolve()
        : loadScript('https://cdn.jsdelivr.net/npm/easymde@2.18.0/dist/easymde.min.js');

    const katexP = ensureMathRuntime();

    await Promise.all([tomSelectP, tabulatorP, katexP, easymdeP]);
}
