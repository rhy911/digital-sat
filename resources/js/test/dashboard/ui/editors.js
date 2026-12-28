import { getPremiumToolbar, PREMIUM_EDITOR_OPTIONS } from '../utils/editor-toolbar.js';
import { renderQuestionFields, escapeHtml, normalizeQuestionMediaUrl } from '../utils/text.js';
import { showAlert, showCustomConfirm } from '../utils/custom-alert.js';
import { debounce } from '../utils/debounce.js';
import { MEDIA_UPLOAD_URL, SKILL_DOMAINS, BASE_URL } from '../core/config.js';
import { icon } from '../../../shared/icons.js';

let editPassageEditor, editStemEditor, editExplanationEditor;

export function initEditModalEditors() {
    const stemEl = document.getElementById('editQuestionStem');
    const passageEl = document.getElementById('editPassageContent');
    const explanationEl = document.getElementById('editExplanation');

    if (stemEl && !editStemEditor) {
        editStemEditor = new EasyMDE({
            element: stemEl,
            placeholder: "Enter question stem...",
            minHeight: "120px",
            toolbar: getPremiumToolbar('editStem', () => debouncedEditQuestionPreview()),
            ...PREMIUM_EDITOR_OPTIONS,
            status: false,
            autoDownloadFontAwesome: false
        });
        editStemEditor.codemirror.on('change', () => {
            debouncedEditQuestionPreview();
        });
    }

    if (passageEl && !editPassageEditor) {
        editPassageEditor = new EasyMDE({
            element: passageEl,
            placeholder: "Enter passage content...",
            minHeight: "150px",
            toolbar: getPremiumToolbar('editPassage', () => debouncedEditQuestionPreview()),
            ...PREMIUM_EDITOR_OPTIONS,
            status: false,
            autoDownloadFontAwesome: false
        });
        editPassageEditor.codemirror.on('change', () => {
            debouncedEditQuestionPreview();
        });
    }

    if (explanationEl && !editExplanationEditor) {
        editExplanationEditor = new EasyMDE({
            element: explanationEl,
            placeholder: "Enter explanation...",
            minHeight: "100px",
            toolbar: getPremiumToolbar('editExplanation', () => debouncedEditQuestionPreview()),
            ...PREMIUM_EDITOR_OPTIONS,
            status: false,
            autoDownloadFontAwesome: false
        });
        editExplanationEditor.codemirror.on('change', () => {
            debouncedEditQuestionPreview();
        });
    }

    const modalForm = document.getElementById('editQuestionForm');
    if (modalForm) {
        const qTypeSelect = document.getElementById('editQuestionType');
        if (qTypeSelect && !qTypeSelect.dataset.previewBound) {
            qTypeSelect.dataset.previewBound = 'true';
            qTypeSelect.addEventListener('change', () => {
                const mcqWrap = document.getElementById('editMcqChoicesContainer');
                const sprWrap = document.getElementById('editSprAnswersContainer');
                if (qTypeSelect.value === 'multiple_choice') {
                    mcqWrap?.classList.remove('hidden');
                    sprWrap?.classList.add('hidden');
                } else {
                    mcqWrap?.classList.add('hidden');
                    sprWrap?.classList.remove('hidden');
                }
                debouncedEditQuestionPreview();
            });
        }

        modalForm.querySelectorAll('input, select, textarea').forEach(el => {
            if (el.dataset.previewBound || el.classList.contains('easy-mde-textarea')) return;
            el.dataset.previewBound = 'true';
            const handleInput = () => debouncedEditQuestionPreview();
            el.addEventListener('input', handleInput);
            el.addEventListener('change', handleInput);
        });
    }
}

export function debouncedEditQuestionPreview() {
    debounce('editQuestionPreview', () => {
        updateEditQuestionPreview();
        refreshEditMediaList();
    }, 200);
}

// Preview rendering is a server round-trip now, so a slow response for an older
// keystroke must never overwrite a newer one.
let editPreviewRenderSequence = 0;

export async function updateEditQuestionPreview() {
    const previewContainer = document.getElementById('editQuestionPreviewContent');
    if (!previewContainer) return;

    const qTypeSelect = document.getElementById('editQuestionType');
    const qType = qTypeSelect ? qTypeSelect.value : 'multiple_choice';

    const stemValue = editStemEditor ? editStemEditor.value() : (document.getElementById('editQuestionStem')?.value || '');
    const passageValue = editPassageEditor ? editPassageEditor.value() : (document.getElementById('editPassageContent')?.value || '');
    const explanationValue = editExplanationEditor ? editExplanationEditor.value() : (document.getElementById('editExplanation')?.value || '');

    // Check if reading_writing / passage container is visible
    const passageContainer = document.getElementById('editPassageContainer');
    const showPassage = passageContainer && !passageContainer.classList.contains('hidden');

    const choiceValues = {};
    if (qType === 'multiple_choice') {
        ['A', 'B', 'C', 'D'].forEach(label => {
            choiceValues[label] = document.getElementById(`editChoice${label}Content`)?.value.trim() || '';
        });
    }

    const sequence = ++editPreviewRenderSequence;
    const rendered = await renderQuestionFields({
        stem: stemValue,
        passage: showPassage ? passageValue : '',
        explanation: explanationValue,
        choice_A: choiceValues.A || '',
        choice_B: choiceValues.B || '',
        choice_C: choiceValues.C || '',
        choice_D: choiceValues.D || '',
    });

    if (sequence !== editPreviewRenderSequence) return;

    let passageHtml = '';
    if (showPassage && passageValue.trim()) {
        passageHtml = `<div class="edit-passage-preview question-content p-3 mb-3 rounded-lg border border-slate-200 bg-slate-50">${rendered.passage || ''}</div>`;
    }

    const stemHtml = rendered.stem || '';

    let questionBodyHtml = '';
    if (qType === 'multiple_choice') {
        let choicesHtml = '';
        ['A', 'B', 'C', 'D'].forEach(label => {
            const correctRadio = document.getElementById(`editChoice${label}Correct`);

            const content = choiceValues[label]
                ? (rendered[`choice_${label}`] || '')
                : `<span class="text-slate-500 italic">Option ${label} content...</span>`;
            const isCorrect = correctRadio ? correctRadio.checked : false;

            choicesHtml += `
                <div class="flex items-center gap-2 mb-2 p-2 rounded-lg border ${isCorrect ? 'is-correct-choice border-emerald-300 bg-emerald-50' : 'border-slate-300 bg-white'}" style="transition: all 0.2s;">
                    <div class="rounded-full flex items-center justify-center ${isCorrect ? 'text-emerald-900 bg-emerald-100' : 'text-slate-700 bg-slate-100'} fw-bold" style="width: 24px; height: 24px; font-size: 12px; flex-shrink: 0;">
                        ${label}
                    </div>
                    <div class="grow question-content choice-content">${content}</div>
                </div>
            `;
        });
        questionBodyHtml = `<div class="choices-preview mt-3">${choicesHtml}</div>`;
    } else {
        const sprAnswersInput = document.getElementById('editSprAnswers');
        const sprVal = sprAnswersInput ? sprAnswersInput.value.trim() : '';
        questionBodyHtml = `
            <div class="answer-input-container p-3 bg-slate-50 rounded-lg mt-3 border border-amber-200">
                <label class="d-block mb-2 fw-bold text-slate-800 small">${icon('pencil-fill', 'w-4 h-4 text-amber-750')} Student produced response</label>
                <div class="form-control bg-white font-monospace text-slate-900 text-center py-2 fs-5 border-amber-300" style="max-width: 150px; letter-spacing: 2px;">
                    ${sprVal ? escapeHtml(sprVal) : '______'}
                </div>
            </div>
        `;
    }

    let explanationHtml = '';
    if (explanationValue.trim()) {
        explanationHtml = `
            <div class="explanation-preview p-3 mt-3 bg-slate-50 rounded-lg border border-slate-200">
                <strong class="text-sm font-bold uppercase tracking-wider text-slate-500 block mb-1">Explanation</strong>
                <div class="question-content">${rendered.explanation || ''}</div>
            </div>
        `;
    }

    previewContainer.innerHTML = `
        ${passageHtml}
        <div class="edit-stem-preview question-content">
            ${stemHtml || '<span class="text-slate-500 italic">Enter question stem to view preview...</span>'}
        </div>
        ${questionBodyHtml}
        ${explanationHtml}
    `;

    // Update preview type badge
    const badge = document.getElementById('editPreviewTypeBadge');
    if (badge) {
        badge.textContent = qType === 'multiple_choice' ? 'MCQ' : 'SPR';
    }

    if (window.smartRenderMath) {
        window.smartRenderMath(previewContainer);
    }
}

export function refreshEditMediaList() {
    const mediaList = document.getElementById('editMediaList');
    if (!mediaList) return;
    mediaList.innerHTML = '';

    const fields = [
        editStemEditor ? editStemEditor.value() : (document.getElementById('editQuestionStem')?.value || ''),
        editPassageEditor ? editPassageEditor.value() : (document.getElementById('editPassageContent')?.value || ''),
        editExplanationEditor ? editExplanationEditor.value() : (document.getElementById('editExplanation')?.value || ''),
        document.getElementById('editRationaleA')?.value || '',
        document.getElementById('editRationaleB')?.value || '',
        document.getElementById('editRationaleC')?.value || '',
        document.getElementById('editRationaleD')?.value || ''
    ];

    ['A', 'B', 'C', 'D'].forEach(lbl => {
        const el = document.getElementById(`editChoice${lbl}Content`);
        if (el) fields.push(el.value);
    });

    const allText = fields.join(' ');
    const mdRegex = /!\[.*?\]\((.*?)\)/g;
    const placeholderRegex = /\[Media:([^\]]+)\]/gi;

    const foundUrls = new Set();
    const foundPlaceholders = new Set();

    let match;
    while ((match = mdRegex.exec(allText)) !== null) {
        foundUrls.add(match[1].trim());
    }
    while ((match = placeholderRegex.exec(allText)) !== null) {
        foundPlaceholders.add(match[1].trim());
    }

    if (foundUrls.size === 0 && foundPlaceholders.size === 0) {
        mediaList.innerHTML = '<div class="text-slate-500 text-sm font-semibold py-4">No media found in this question.</div>';
    } else {
        foundUrls.forEach(url => {
            const col = document.createElement('div');
            const previewUrl = normalizeQuestionMediaUrl(url);
            col.className = 'relative group border border-slate-200 rounded-lg p-2 bg-white flex items-center justify-center h-28 transition-all hover:border-brand';
            col.innerHTML = `
                <img src="${escapeHtml(previewUrl)}" class="max-h-24 rounded-lg object-contain w-full h-full" onerror="this.src='https://placehold.co/100x100?text=Error'">
                <button type="button" class="absolute -top-2 -right-2 w-6 h-6 bg-rose-600 hover:bg-rose-700 text-white rounded-full shadow-sm flex items-center justify-center text-sm font-black transition-all cursor-pointer"
                        data-action="remove-media" data-url="${escapeHtml(url)}" data-is-url="true" title="Remove from all fields" aria-label="Remove media from all fields">
                    &times;
                </button>
            `;
            mediaList.appendChild(col);
        });

        foundPlaceholders.forEach(filename => {
            const col = document.createElement('div');
            col.className = 'relative group border border-slate-200 rounded-lg p-2 bg-white flex flex-col items-center justify-center h-28 transition-all hover:border-brand';
            const predictedUrl = normalizeQuestionMediaUrl(`/storage/media/${filename}`);
            col.innerHTML = `
                <img src="${escapeHtml(predictedUrl)}" class="max-h-16 rounded-lg object-contain w-full mb-1" onerror="this.style.display='none'; this.nextElementSibling.style.display='flex'">
                <div class="flex flex-col items-center justify-center" style="display:none;">
                    ${icon('file-earmark-image', 'w-6 h-6 text-slate-500')}
                    <div class="text-[9px] text-slate-500 text-truncate px-1 max-w-[80px] font-mono" title="${escapeHtml(filename)}">${filename}</div>
                </div>
                <div class="text-[9px] text-slate-500 font-extrabold uppercase tracking-wider mt-1">Placeholder</div>
                <button type="button" class="absolute -top-2 -right-2 w-6 h-6 bg-rose-600 hover:bg-rose-700 text-white rounded-full shadow-sm flex items-center justify-center text-sm font-black transition-all cursor-pointer"
                        data-action="remove-media" data-url="${filename}" data-is-url="false" title="Remove from all fields" aria-label="Remove media from all fields">
                    &times;
                </button>
            `;
            mediaList.appendChild(col);
        });
    }
        // Re-bind remove media buttons since they are dynamic
        mediaList.querySelectorAll('[data-action="remove-media"]').forEach(btn => {
            btn.addEventListener('click', () => {
                removeMediaFromEditModal(btn.dataset.url, btn.dataset.isUrl === 'true');
            });
        });
}

export async function removeMediaFromEditModal(identifier, isUrl) {
    if (!await showCustomConfirm('Are you sure you want to remove this media from all fields?', 'warning', 'Remove Media')) return;

    const textareas = [
        'editQuestionStem', 'editPassageContent', 'editExplanation',
        'editRationaleA', 'editRationaleB', 'editRationaleC', 'editRationaleD'
    ];

    const escaped = identifier.trim().replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    const regex = isUrl ? new RegExp(`!\\[.*?\\]\\(\\s*${escaped}\\s*\\)`, 'g') : new RegExp(`\\[Media:\\s*${escaped}\\s*\\]`, 'gi');

    // Handle EasyMDE editors
    if (editStemEditor) editStemEditor.value(editStemEditor.value().replace(regex, '').trim());
    if (editPassageEditor) editPassageEditor.value(editPassageEditor.value().replace(regex, '').trim());
    if (editExplanationEditor) editExplanationEditor.value(editExplanationEditor.value().replace(regex, '').trim());

    // Handle static textareas
    textareas.forEach(id => {
        const el = document.getElementById(id);
        if (el) el.value = el.value.replace(regex, '').trim();
    });

    ['A', 'B', 'C', 'D'].forEach(lbl => {
        const el = document.getElementById(`editChoice${lbl}Content`);
        if (el) el.value = el.value.replace(regex, '').trim();
    });

    refreshEditMediaList();
    debouncedEditQuestionPreview();
}

export function getEditStemEditor() { return editStemEditor; }
export function getEditPassageEditor() { return editPassageEditor; }
export function getEditExplanationEditor() { return editExplanationEditor; }
