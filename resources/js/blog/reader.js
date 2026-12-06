import katex from 'katex';
import 'katex/dist/katex.min.css';

export function renderFormula(element, latex, block = false) {
    try {
        katex.render(latex, element, { displayMode: block, trust: false, throwOnError: true });
        element.dataset.mathState = 'ready';
    } catch {
        element.textContent = `${latex} — Unable to display this formula.`;
        element.dataset.mathState = 'error';
        element.setAttribute('role', 'status');
    }
}

export function openBlogDialog(dialog, returnFocus = null) {
    const previous = document.activeElement;
    dialog.addEventListener('close', () => {
        if (returnFocus) returnFocus();
        else if (previous?.isConnected) previous.focus();
    }, { once: true });
    dialog.showModal();
}

let zoomDialog;
function zoomImage(image) {
    if (!zoomDialog) {
        zoomDialog = document.createElement('dialog');
        zoomDialog.className = 'blog-dialog blog-dialog--zoom';
        zoomDialog.setAttribute('aria-label', 'Enlarged article image');
        const close = document.createElement('button');
        close.type = 'button';
        close.className = 'community-back-link';
        close.textContent = 'Close image';
        close.addEventListener('click', () => zoomDialog.close());
        zoomDialog.append(close, document.createElement('img'));
        document.body.append(zoomDialog);
    }
    const enlarged = zoomDialog.querySelector('img');
    enlarged.src = image.src;
    enlarged.alt = image.alt;
    openBlogDialog(zoomDialog);
}

export function enhanceBlogContent(root) {
    root.querySelectorAll('table').forEach((table) => { table.tabIndex = 0; table.setAttribute('aria-label', 'Article table'); });
    root.querySelectorAll('[data-blog-math]').forEach((element) => {
        renderFormula(element, element.dataset.latex || '', element.dataset.blogMath === 'block');
    });
    root.querySelectorAll('[data-blog-youtube]').forEach((element) => {
        const id = element.dataset.blogYoutube;
        if (element.dataset.enhanced || !/^[A-Za-z0-9_-]{11}$/.test(id)) return;
        element.dataset.enhanced = 'true';
        element.classList.add('blog-video');
        const play = document.createElement('button');
        play.type = 'button';
        play.className = 'blog-video-play';
        play.setAttribute('aria-label', 'Load YouTube player');
        const image = document.createElement('img');
        image.src = `https://i.ytimg.com/vi/${id}/hqdefault.jpg`;
        image.alt = '';
        image.loading = 'lazy';
        const label = document.createElement('span');
        label.textContent = 'Load YouTube player';
        play.append(image, label);
        const link = document.createElement('a');
        link.href = `https://www.youtube.com/watch?v=${id}`;
        link.target = '_blank';
        link.rel = 'noopener noreferrer';
        link.textContent = 'Watch on YouTube';
        play.addEventListener('click', () => {
            const player = document.createElement('iframe');
            player.src = `https://www.youtube-nocookie.com/embed/${id}?autoplay=0`;
            player.title = 'YouTube video player';
            player.allowFullscreen = true;
            player.referrerPolicy = 'strict-origin-when-cross-origin';
            play.replaceWith(player);
            player.focus();
        });
        element.replaceChildren(play, link);
    });
    root.querySelectorAll('figure[data-blog-image] img, img[data-blog-zoom]').forEach((image) => {
        if (image.dataset.zoomReady) return;
        image.dataset.zoomReady = 'true';
        image.tabIndex = 0;
        image.setAttribute('role', 'button');
        image.setAttribute('aria-label', `Enlarge image${image.alt ? `: ${image.alt}` : ''}`);
        image.addEventListener('click', () => zoomImage(image));
        image.addEventListener('keydown', (event) => {
            if (['Enter', ' '].includes(event.key)) { event.preventDefault(); zoomImage(image); }
        });
    });
}

document.querySelectorAll('[data-blog-reader]').forEach(enhanceBlogContent);
if (document.querySelector('[data-blog-legacy]')) import('../question-renderer.js');
