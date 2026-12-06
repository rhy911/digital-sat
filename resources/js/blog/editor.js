import { Editor, Extension, Node } from '@tiptap/core';
import StarterKit from '@tiptap/starter-kit';
import { TableKit } from '@tiptap/extension-table';
import Image from '@tiptap/extension-image';
import FileHandler from '@tiptap/extension-file-handler';
import { NodeSelection } from '@tiptap/pm/state';
import { closeHistory } from '@tiptap/pm/history';
import { enhanceBlogContent, openBlogDialog, renderFormula } from './reader.js';
import { findUpload, imageTypes, readResponse, validImage, youtubeId } from './content.js';

const form = document.querySelector('[data-blog-editor-form]');
if (form) {
    try { initialize(form); } catch (error) {
        const status = form.querySelector('[data-editor-status]');
        status.textContent = 'The editor could not load. Your saved article has not changed. ';
        const reload = document.createElement('button');
        reload.type = 'button';
        reload.className = 'community-back-link';
        reload.textContent = 'Reload editor';
        reload.addEventListener('click', () => window.location.reload());
        status.append(reload);
        form.querySelectorAll('[data-save-status], [data-editor-preview]').forEach((button) => { button.disabled = true; });
        form.addEventListener('submit', (event) => event.preventDefault());
        console.error('Blog editor initialization failed.', error);
    }
}

function initialize(form) {
    const $ = (selector) => document.querySelector(selector);
    const body = form.elements.body;
    const status = form.querySelector('[data-editor-status]');
    const errors = form.querySelector('[data-editor-errors]');
    const uploads = new Map();
    const removedUploads = new Map();
    const completedUploads = new Map();
    let resolvingUploads = false;
    let dirty = false;
    let saving = false;
    let previewing = false;
    let editor;
    let urlMode = 'link';
    let editingMath = false;
    let editingVideo = false;
    const formulaDialog = $('[data-formula-dialog]');
    const imageDialog = $('[data-image-dialog]');
    const urlDialog = $('[data-url-dialog]');
    const previewDialog = $('[data-preview-dialog]');
    const fileInput = $('[data-image-file]');
    const thumbnailInput = $('[data-thumbnail-file]');
    const thumbnailDrop = $('[data-thumbnail-drop]');
    const thumbnailUploads = $('[data-thumbnail-uploads]');
    const uploadList = $('[data-upload-list]');

    function announce(message) { status.textContent = message; }
    function showError(error) {
        errors.textContent = error instanceof TypeError ? 'Connection failed. Your article is still here. Check your connection and retry.' : error.message || 'The request failed. Your article is still here. Please retry.';
        errors.hidden = false;
        errors.focus();
        Object.entries(error.fieldErrors || {}).forEach(([name, messages]) => {
            const field = name === 'body' ? editor.view.dom : form.elements.namedItem(name);
            if (field instanceof HTMLElement) {
                field.setAttribute('aria-invalid', 'true');
                field.setAttribute('aria-describedby', 'blog-editor-errors');
                field.title = messages.join(' ');
            }
        });
    }
    errors.id = 'blog-editor-errors';
    function syncControls() {
        const blocked = saving || previewing || uploads.size > 0;
        form.querySelectorAll('[data-save-status], [data-editor-preview]').forEach((button) => { button.disabled = blocked; });
        thumbnailInput.disabled = saving;
        fileInput.disabled = saving;
        form.querySelectorAll('input:not([type="hidden"]), textarea:not([hidden]), select, [data-editor-command], [data-table-command], [data-thumbnail-choose], [data-thumbnail-remove]').forEach((control) => { control.disabled = saving; });
        if (!saving && editor) refreshToolbar();
        uploadList.hidden = uploadList.childElementCount === 0;
        thumbnailUploads.hidden = thumbnailUploads.childElementCount === 0;
        const hasCover = Boolean(form.elements.thumbnail_media_id.value);
        const uploadingCover = [...uploads.values()].some((task) => task.thumbnail);
        thumbnailDrop.setAttribute('aria-busy', String(uploadingCover));
        $('[data-thumbnail-empty]').hidden = hasCover;
        $('[data-thumbnail-title]').textContent = hasCover ? 'Your cover image' : 'Add a cover image';
        $('[data-thumbnail-choose]').querySelector('span').textContent = hasCover || uploadingCover ? 'Replace cover' : 'Choose cover';
        $('[data-thumbnail-remove]').hidden = !hasCover && !uploadingCover;
        $('[data-thumbnail-description]').hidden = !hasCover;
    }
    function selectNode(pos) {
        if (typeof pos === 'number') editor.commands.setNodeSelection(pos);
    }
    function openFormula(node = null, pos = null) {
        selectNode(pos);
        editingMath = node !== null;
        $('#blog-latex').value = node?.attrs.latex || '';
        $('#blog-math-type').value = node?.attrs.kind || 'inline';
        updateFormulaPreview();
        openBlogDialog(formulaDialog, () => editor.commands.focus());
    }
    function openImage(node, pos) {
        selectNode(pos);
        $('#blog-image-alt').value = node.attrs.alt || '';
        $('#blog-image-caption').value = node.attrs.caption || '';
        openBlogDialog(imageDialog, () => editor.commands.focus());
    }
    function openUrl(mode, node = null, pos = null) {
        selectNode(pos);
        editingVideo = node !== null;
        urlMode = mode;
        $('#url-dialog-title').textContent = mode === 'video' ? 'Insert YouTube video' : 'Insert link';
        $('#blog-url').value = mode === 'video'
            ? (node ? `https://www.youtube.com/watch?v=${node.attrs.videoId}` : '')
            : (editor.getAttributes('link').href || '');
        $('[data-link-remove]').hidden = mode === 'video';
        $('[data-url-error]').hidden = true;
        openBlogDialog(urlDialog, () => editor.commands.focus());
    }
    function editableNode(dom, label, edit) {
        dom.contentEditable = 'false';
        dom.tabIndex = 0;
        dom.setAttribute('role', 'button');
        dom.setAttribute('aria-label', label);
        dom.addEventListener('click', edit);
        dom.addEventListener('keydown', (event) => {
            if (['Enter', ' '].includes(event.key)) { event.preventDefault(); edit(); }
        });
        return { dom, stopEvent: () => true };
    }
    const mathNode = (kind) => Node.create({
        name: kind === 'block' ? 'blogBlockMath' : 'blogInlineMath',
        group: kind === 'block' ? 'block' : 'inline',
        inline: kind === 'inline', atom: true,
        addAttributes: () => ({ latex: { default: '' }, kind: { default: kind } }),
        parseHTML: () => [{ tag: `[data-blog-math="${kind}"]`, getAttrs: (element) => ({ latex: element.getAttribute('data-latex'), kind }) }],
        renderHTML: ({ node }) => [kind === 'block' ? 'div' : 'span', { 'data-blog-math': kind, 'data-latex': node.attrs.latex }, node.attrs.latex],
        addNodeView: () => ({ node, getPos }) => {
            const dom = document.createElement(kind === 'block' ? 'div' : 'span');
            dom.dataset.blogMath = kind;
            dom.dataset.latex = node.attrs.latex;
            renderFormula(dom, node.attrs.latex, kind === 'block');
            return editableNode(dom, 'Edit formula', () => openFormula(node, getPos()));
        },
    });
    const blogImage = Image.extend({
        name: 'blogImage',
        addAttributes: () => ({ mediaId: { default: '' }, src: { default: '' }, alt: { default: '' }, caption: { default: '' }, width: { default: null }, height: { default: null } }),
        parseHTML: () => [{ tag: 'figure[data-blog-image]', getAttrs: (element) => {
            const image = element.querySelector('img');
            return { mediaId: element.dataset.blogImage, src: image?.getAttribute('src') || '', alt: image?.alt || '', width: Number(image?.getAttribute('width')) || null, height: Number(image?.getAttribute('height')) || null, caption: element.querySelector('figcaption')?.textContent || '' };
        } }],
        renderHTML: ({ node }) => {
            const { mediaId, src, alt, caption, width, height } = node.attrs;
            const content = [['img', { src, alt, width, height, loading: 'lazy' }]];
            if (caption) content.push(['figcaption', {}, caption]);
            return ['figure', { 'data-blog-image': mediaId }, ...content];
        },
        addNodeView: () => ({ node, getPos }) => {
            const dom = document.createElement('figure');
            dom.dataset.blogImage = node.attrs.mediaId;
            const image = document.createElement('img');
            image.src = node.attrs.src;
            image.alt = node.attrs.alt;
            dom.append(image);
            if (node.attrs.caption) {
                const caption = document.createElement('figcaption');
                caption.textContent = node.attrs.caption;
                dom.append(caption);
            }
            return editableNode(dom, 'Edit image details', () => openImage(node, getPos()));
        },
    });
    const videoNode = Node.create({
        name: 'blogVideo', group: 'block', atom: true,
        addAttributes: () => ({ videoId: { default: '' } }),
        parseHTML: () => [{ tag: 'div[data-blog-youtube]', getAttrs: (element) => ({ videoId: element.dataset.blogYoutube }) }],
        renderHTML: ({ node }) => ['div', { 'data-blog-youtube': node.attrs.videoId }],
        addNodeView: () => ({ node, getPos }) => {
            const dom = document.createElement('div');
            dom.className = 'blog-video-editor';
            dom.dataset.blogYoutube = node.attrs.videoId;
            const image = document.createElement('img');
            image.src = `https://i.ytimg.com/vi/${node.attrs.videoId}/hqdefault.jpg`;
            image.alt = '';
            const label = document.createElement('p');
            label.textContent = 'YouTube video — select to edit';
            dom.append(image, label);
            return editableNode(dom, 'Edit YouTube video', () => openUrl('video', node, getPos()));
        },
    });
    const uploadNode = Node.create({
        name: 'blogUpload', group: 'block', atom: true,
        addAttributes: () => ({ uploadId: { default: '' }, filename: { default: '' } }),
        parseHTML: () => [],
        renderHTML: ({ node }) => ['div', { 'data-blog-upload': node.attrs.uploadId, class: 'blog-upload-node' }, `Image upload: ${node.attrs.filename}`],
    });
    const alignmentCommands = { alignLeft: 'left', alignCenter: 'center', alignRight: 'right' };
    const textAlignment = Extension.create({
        name: 'blogTextAlignment',
        addGlobalAttributes: () => [{
            types: ['paragraph', 'heading'],
            attributes: { textAlign: {
                default: 'left',
                parseHTML: (element) => ['center', 'right'].includes(element.getAttribute('data-blog-align')) ? element.getAttribute('data-blog-align') : 'left',
                renderHTML: (attributes) => ['center', 'right'].includes(attributes.textAlign) ? { 'data-blog-align': attributes.textAlign } : {},
            } },
        }],
    });

    function alignText(alignment) {
        editor.view.dispatch(closeHistory(editor.state.tr));
        editor.chain().focus().updateAttributes('paragraph', { textAlign: alignment }).updateAttributes('heading', { textAlign: alignment }).run();
        editor.view.dispatch(closeHistory(editor.state.tr));
    }

    function cleanPastedHtml(html) {
        const document = new DOMParser().parseFromString(html, 'text/html');
        document.querySelectorAll('p, h1, h2, h3, h4, h5, h6').forEach((element) => {
            const alignment = element.getAttribute('data-blog-align') || element.style.textAlign;
            if (['center', 'right'].includes(alignment)) element.setAttribute('data-blog-align', alignment);
            else element.removeAttribute('data-blog-align');
        });
        let removed = false;
        document.querySelectorAll('img').forEach((image) => {
            const figure = image.closest('figure[data-blog-image]');
            let internal = false;
            if (figure && /^[0-9A-HJKMNP-TV-Z]{26}$/.test(figure.dataset.blogImage)) {
                try {
                    const source = new URL(image.getAttribute('src'), window.location.href);
                    const route = new URL(form.dataset.uploadUrl);
                    internal = source.origin === route.origin && source.pathname === `${route.pathname}/${figure.dataset.blogImage}`;
                } catch { /* Invalid URLs are removed below. */ }
            }
            if (!internal) {
                image.remove();
                if (figure) figure.replaceWith(...figure.childNodes);
                removed = true;
            }
        });
        document.querySelectorAll('[style], [class]').forEach((element) => {
            element.removeAttribute('style'); element.removeAttribute('class');
        });
        if (removed) announce('Linked images were removed. Paste an image file or use Insert image to upload it.');
        return document.body.innerHTML;
    }

    editor = new Editor({
        element: $('[data-blog-editor]'),
        content: cleanPastedHtml(body.value),
        extensions: [
            StarterKit.configure({ heading: { levels: [2, 3, 4, 5, 6] }, link: { openOnClick: false } }),
            TableKit.configure({ table: { resizable: false } }),
            blogImage, mathNode('inline'), mathNode('block'), videoNode, uploadNode, textAlignment,
            FileHandler.configure({
                allowedMimeTypes: imageTypes,
                consumePasteEvent: true,
                onPaste: (_editor, files) => enqueue(files),
                onDrop: (_editor, files, pos) => enqueue(files, pos),
            }),
        ],
        editorProps: {
            attributes: { role: 'textbox', 'aria-multiline': 'true', 'aria-labelledby': 'blog-content-label', 'aria-describedby': 'blog-body-hint' },
            handleKeyDown(_view, event) {
                if ((event.ctrlKey || event.metaKey) && event.shiftKey && !event.altKey && ['e', 'l', 'r'].includes(event.key.toLowerCase())) {
                    event.preventDefault();
                    alignText({ e: 'center', l: 'left', r: 'right' }[event.key.toLowerCase()]);
                    return true;
                }
                if (event.key === 'Enter' && !event.shiftKey && !event.ctrlKey && !event.metaKey && !event.altKey && !event.isComposing && editor.isActive('blockquote')) {
                    const chain = editor.chain();
                    if (editor.state.selection.$from.parent.content.size) chain.splitBlock();
                    chain.lift('blockquote').setParagraph().run();
                    return true;
                }
                if ((event.ctrlKey || event.metaKey) && !event.altKey && event.key.toLowerCase() === 'k') {
                    event.preventDefault();
                    openUrl('link');
                    return true;
                }
                return false;
            },
            transformPastedHTML: cleanPastedHtml,
            handlePaste(_view, event) {
                if (event.clipboardData?.files.length) return false;
                const html = event.clipboardData?.getData('text/html');
                if (!html) return false;
                event.preventDefault();
                editor.commands.insertContent(cleanPastedHtml(html));
                return true;
            },
        },
        onUpdate: () => { dirty = true; body.value = editor.getHTML(); resolveCompletedUploads(); },
        onTransaction: () => { if (editor && !saving) refreshToolbar(); },
    });
    // Editor content is HTML; the hidden field is only the form transport.
    body.value = editor.getHTML();
    function resolveCompletedUploads() {
        if (resolvingUploads) return;
        resolvingUploads = true;
        queueMicrotask(() => {
            let transaction = editor.state.tr;
            const replacements = [];
            editor.state.doc.descendants((node, pos) => {
                if (node.type.name === 'blogUpload' && completedUploads.has(node.attrs.uploadId)) replacements.push({ node, pos });
            });
            for (const { node, pos } of replacements.reverse()) {
                const image = completedUploads.get(node.attrs.uploadId);
                transaction = transaction.replaceWith(pos, pos + node.nodeSize, editor.schema.nodes.blogImage.create({ mediaId: image.id, src: image.url, width: image.width, height: image.height }));
            }
            if (transaction.docChanged) editor.view.dispatch(transaction.setMeta('addToHistory', false));
            for (const task of [...uploads.values()]) {
                if (!task.thumbnail && !findUpload(editor.state.doc, task.id)) removeUpload(task);
            }
            for (const [id, task] of removedUploads) {
                if (!findUpload(editor.state.doc, id)) continue;
                removedUploads.delete(id);
                uploads.set(id, task);
                task.message.textContent = `${task.file.name}: Upload stopped. Retry or remove it before saving.`;
                task.retry.hidden = false;
                uploadList.append(task.row);
            }
            resolvingUploads = false;
            syncControls();
        });
    }
    function refreshToolbar() {
        form.querySelectorAll('[data-editor-command]').forEach((button) => {
            const command = button.dataset.editorCommand;
            if (['bold', 'italic', 'underline', 'bulletList', 'orderedList', 'blockquote', 'link'].includes(command)) button.setAttribute('aria-pressed', String(editor.isActive(command)));
            if (alignmentCommands[command]) button.setAttribute('aria-pressed', String(editor.isActive({ textAlign: alignmentCommands[command] })));
            if (command === 'undo') button.disabled = !editor.can().undo();
            if (command === 'redo') button.disabled = !editor.can().redo();
        });
        form.querySelectorAll('[data-table-command]').forEach((button) => {
            button.disabled = !editor.can()[button.dataset.tableCommand]();
        });
        $('[data-table-tools]').hidden = !editor.isActive('table');
        $('[data-editor-heading]').value = String(editor.getAttributes('heading').level || 0);
    }
    function formData(statusValue) {
        body.value = editor.getHTML();
        const data = new FormData(form);
        if (statusValue) data.set('status', statusValue);
        return data;
    }
    async function request(url, data, signal) {
        const headers = { Accept: 'application/json' };
        const token = document.cookie.split('; ').find((cookie) => cookie.startsWith('XSRF-TOKEN='))?.slice('XSRF-TOKEN='.length);
        if (token) {
            // Login in another tab rotates this cookie; the form token is stale.
            data.delete('_token');
            headers['X-XSRF-TOKEN'] = decodeURIComponent(token);
        }
        const response = await fetch(url, { method: 'POST', body: data, headers, credentials: 'same-origin', signal });
        return readResponse(response);
    }
    function removeUpload(task) {
        task.controller?.abort();
        uploads.delete(task.id);
        if (!task.thumbnail) removedUploads.set(task.id, task);
        task.row.remove();
        const found = findUpload(editor.state.doc, task.id);
        if (found) editor.view.dispatch(editor.state.tr.delete(found.pos, found.pos + found.node.nodeSize));
        syncControls();
    }
    async function runUpload(task) {
        task.message.textContent = `Uploading ${task.file.name}…`;
        task.retry.hidden = true;
        task.controller = new AbortController();
        try {
            if (!validImage(task.file)) throw new Error('Choose a JPEG, PNG, or WebP image up to 5 MB.');
            const data = new FormData();
            data.set('image', task.file);
            data.set('upload_token', form.elements.upload_token.value);
            data.set('_token', form.elements._token.value);
            const image = await request(form.dataset.uploadUrl, data, task.controller.signal);
            if (!uploads.has(task.id)) return;
            if (task.thumbnail) {
                form.elements.thumbnail_media_id.value = image.id;
                $('[data-thumbnail-image]').src = image.url;
                $('[data-thumbnail-preview]').hidden = false;
                dirty = true;
            } else {
                const found = findUpload(editor.state.doc, task.id);
                completedUploads.set(task.id, image);
                if (found) editor.view.dispatch(editor.state.tr.replaceWith(found.pos, found.pos + found.node.nodeSize, editor.schema.nodes.blogImage.create({ mediaId: image.id, src: image.url, width: image.width, height: image.height })).setMeta('addToHistory', false));
            }
            uploads.delete(task.id);
            task.row.remove();
            announce(task.thumbnail ? 'Cover uploaded. You can add a description below.' : 'Image uploaded. Select it to add a description or caption.');
        } catch (error) {
            if (error.name === 'AbortError') return;
            task.message.textContent = `${task.file.name}: ${error.message || 'Upload failed. Please retry.'}`;
            task.retry.hidden = false;
            announce('Image upload failed. Retry or remove it before saving.');
        } finally { syncControls(); }
    }
    function enqueue(files, pos = null, thumbnail = false) {
        if (saving) return;
        if (thumbnail) [...uploads.values()].filter((task) => task.thumbnail).forEach(removeUpload);
        if (!thumbnail) editor.view.dispatch(closeHistory(editor.state.tr));
        let at = pos ?? editor.state.selection.from;
        for (const file of files) {
            const id = crypto.randomUUID();
            const row = document.createElement('li');
            const message = document.createElement('span');
            const retry = document.createElement('button');
            retry.type = 'button'; retry.textContent = 'Retry'; retry.className = 'community-back-link';
            const remove = document.createElement('button');
            remove.type = 'button'; remove.textContent = 'Remove'; remove.className = 'community-back-link';
            const task = { id, file, thumbnail, row, message, retry };
            retry.addEventListener('click', () => runUpload(task));
            remove.addEventListener('click', () => removeUpload(task));
            row.append(message, retry, remove);
            (thumbnail ? thumbnailUploads : uploadList).append(row);
            uploads.set(id, task);
            if (!thumbnail) {
                editor.commands.insertContentAt(at, { type: 'blogUpload', attrs: { uploadId: id, filename: file.name } });
                const found = findUpload(editor.state.doc, id);
                at = found ? found.pos + found.node.nodeSize : editor.state.selection.from;
            }
            dirty = true;
            runUpload(task);
        }
        if (!thumbnail) {
            // Leave a text cursor after the uploads, so typing cannot replace
            // an atom selected by insertContentAt while its request is running.
            if (!editor.state.doc.nodeAt(at)?.isTextblock) {
                editor.view.dispatch(editor.state.tr.insert(at, editor.schema.nodes.paragraph.create()));
            }
            editor.commands.setTextSelection(at + 1);
            editor.view.dispatch(closeHistory(editor.state.tr));
        }
        syncControls();
    }
    form.querySelectorAll('[data-editor-command]').forEach((button) => {
        button.addEventListener('mousedown', (event) => event.preventDefault());
        button.addEventListener('click', () => {
            const command = button.dataset.editorCommand;
            const chain = editor.chain().focus();
            const commands = { bold: 'toggleBold', italic: 'toggleItalic', underline: 'toggleUnderline', bulletList: 'toggleBulletList', orderedList: 'toggleOrderedList', blockquote: 'toggleBlockquote', undo: 'undo', redo: 'redo' };
            if (commands[command]) chain[commands[command]]().run();
            else if (alignmentCommands[command]) alignText(alignmentCommands[command]);
            else if (command === 'table') chain.insertTable({ rows: 3, cols: 3, withHeaderRow: true }).run();
            else if (command === 'image') fileInput.click();
            else if (command === 'formula') openFormula();
            else if (command === 'video') openUrl('video');
            else if (command === 'link') openUrl('link');
        });
    });
    $('[data-editor-heading]').addEventListener('change', (event) => {
        const level = Number(event.target.value);
        if (level) editor.chain().focus().setHeading({ level }).run();
        else editor.chain().focus().setParagraph().run();
    });
    form.querySelectorAll('[data-table-command]').forEach((button) => button.addEventListener('click', () => editor.chain().focus()[button.dataset.tableCommand]().run()));
    fileInput.addEventListener('change', () => { enqueue([...fileInput.files]); fileInput.value = ''; });
    thumbnailInput.addEventListener('change', () => { enqueue([...thumbnailInput.files], null, true); thumbnailInput.value = ''; });
    $('[data-thumbnail-choose]').addEventListener('click', () => thumbnailInput.click());
    thumbnailDrop.addEventListener('dragover', (event) => {
        if (!event.dataTransfer.types.includes('Files')) return;
        event.preventDefault();
        event.dataTransfer.dropEffect = saving ? 'none' : 'copy';
        if (!saving) thumbnailDrop.classList.add('is-dragging');
    });
    thumbnailDrop.addEventListener('dragleave', (event) => {
        if (!thumbnailDrop.contains(event.relatedTarget)) thumbnailDrop.classList.remove('is-dragging');
    });
    thumbnailDrop.addEventListener('drop', (event) => {
        event.preventDefault();
        thumbnailDrop.classList.remove('is-dragging');
        const file = event.dataTransfer.files[0];
        if (file) enqueue([file], null, true);
    });
    $('[data-thumbnail-remove]').addEventListener('click', () => {
        [...uploads.values()].filter((task) => task.thumbnail).forEach(removeUpload);
        form.elements.thumbnail_media_id.value = '';
        $('[data-thumbnail-preview]').hidden = true;
        $('[data-thumbnail-image]').removeAttribute('src');
        form.elements.thumbnail_alt.value = '';
        dirty = true;
        syncControls();
    });
    function updateFormulaPreview() { renderFormula($('[data-formula-preview]'), $('#blog-latex').value, $('#blog-math-type').value === 'block'); }
    $('#blog-latex').addEventListener('input', updateFormulaPreview);
    $('#blog-math-type').addEventListener('change', updateFormulaPreview);
    function insertNode(type, attrs, replacing = false) {
        const selection = editor.state.selection;
        const from = !replacing && selection instanceof NodeSelection ? selection.to : selection.from;
        editor.chain().focus().insertContentAt({ from, to: selection.to }, { type, attrs }).run();
    }
    formulaDialog.querySelector('form').addEventListener('submit', (event) => {
        event.preventDefault();
        const kind = $('#blog-math-type').value;
        insertNode(kind === 'block' ? 'blogBlockMath' : 'blogInlineMath', { latex: $('#blog-latex').value, kind }, editingMath);
        formulaDialog.close();
    });
    imageDialog.querySelector('form').addEventListener('submit', (event) => {
        event.preventDefault();
        if (editor.state.selection instanceof NodeSelection && editor.isActive('blogImage')) editor.chain().focus().updateAttributes('blogImage', { alt: $('#blog-image-alt').value, caption: $('#blog-image-caption').value }).run();
        imageDialog.close();
    });
    $('[data-image-delete]').addEventListener('click', () => { editor.chain().focus().deleteSelection().run(); imageDialog.close(); });
    $('[data-link-remove]').addEventListener('click', () => { editor.chain().focus().extendMarkRange('link').unsetLink().run(); urlDialog.close(); });
    urlDialog.querySelector('form').addEventListener('submit', (event) => {
        event.preventDefault();
        const value = $('#blog-url').value.trim();
        if (urlMode === 'video') {
            const id = youtubeId(value);
            if (!id) { $('[data-url-error]').textContent = 'Enter a valid YouTube video link.'; $('[data-url-error]').hidden = false; return; }
            insertNode('blogVideo', { videoId: id }, editingVideo);
        } else {
            if (/^[\\\s]|[\x00-\x20\\]/.test(value) || value.startsWith('//') || !/^(https?:\/\/|mailto:|\/(?!\/)|#)/i.test(value)) {
                $('[data-url-error]').textContent = 'Use an https, http, mailto, or site-relative link.'; $('[data-url-error]').hidden = false; return;
            }
            if (editor.state.selection.empty && !editor.isActive('link')) {
                editor.chain().focus().insertContent({ type: 'text', text: value, marks: [{ type: 'link', attrs: { href: value } }] }).run();
            } else editor.chain().focus().extendMarkRange('link').setLink({ href: value }).run();
        }
        urlDialog.close();
    });
    document.querySelectorAll('[data-dialog-close]').forEach((button) => button.addEventListener('click', () => button.closest('dialog').close()));
    $('[data-editor-preview]').addEventListener('click', async () => {
        if (uploads.size || saving || previewing) return;
        const button = $('[data-editor-preview]');
        previewing = true;
        syncControls();
        button.disabled = true;
        errors.hidden = true;
        try {
            const data = formData(); data.delete('_method');
            const result = await request(form.dataset.previewUrl, data);
            $('[data-preview-title]').textContent = form.elements.title.value || 'Untitled article';
            const cover = $('[data-preview-cover]');
            cover.replaceChildren();
            if (result.thumbnail_url) {
                const image = document.createElement('img'); image.src = result.thumbnail_url; image.alt = form.elements.thumbnail_alt.value; image.dataset.blogZoom = ''; image.className = 'blog-cover'; cover.append(image);
            }
            $('[data-preview-content]').innerHTML = result.html;
            enhanceBlogContent(previewDialog);
            openBlogDialog(previewDialog);
        } catch (error) { showError(error); }
        finally { previewing = false; syncControls(); }
    });
    form.addEventListener('input', () => { dirty = true; });
    form.addEventListener('change', () => { dirty = true; });
    form.querySelector('[data-move-draft]')?.addEventListener('click', () => {
        const previous = form.elements.status.value;
        form.elements.status.value = 'draft';
        form.requestSubmit();
        form.elements.status.value = previous;
    });
    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (saving || previewing || uploads.size) return;
        const data = formData(event.submitter?.dataset.saveStatus || form.elements.status.value);
        saving = true; syncControls(); editor.setEditable(false, false);
        errors.hidden = true;
        form.querySelectorAll('[aria-invalid]').forEach((field) => field.removeAttribute('aria-invalid'));
        announce('Saving article…');
        try {
            const result = await request(form.action, data);
            dirty = false;
            window.location.assign(result.redirect);
        } catch (error) {
            showError(error);
            announce('Article not saved. Your changes are still here.');
        } finally { saving = false; editor.setEditable(true, false); syncControls(); }
    });
    window.addEventListener('beforeunload', (event) => {
        if (dirty) { event.preventDefault(); event.returnValue = ''; }
    });
    document.addEventListener('click', (event) => {
        const link = event.target.closest('a[href]');
        if (dirty && link && !link.closest('dialog') && link.target !== '_blank' && !link.getAttribute('href').startsWith('#')) {
            if (!window.confirm('Leave this page? Your unsaved article changes will be lost.')) event.preventDefault();
            else dirty = false;
        }
    });
    refreshToolbar(); syncControls(); announce('Ready. Changes are saved only when you choose Save or Publish.');
}
