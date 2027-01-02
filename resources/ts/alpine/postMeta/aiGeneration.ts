import { dispatchInput } from '../../modules/dom';
import type { TeksttvPostConfig } from '../../modules/types';
import { stripTags } from '../../modules/utils';
import { getCurrentPostEditorState, getTeksttvEditorHtml } from './editorContent';

export function teksttvHasExistingGeneratedContent(): boolean {
    const title = (document.querySelector<HTMLInputElement>('#teksttv-title')?.value ?? '').trim();
    const body = stripTags(getTeksttvEditorHtml()).trim();
    return title.length > 0 || body.length > 0;
}

export function applyTeksttvTitle(content: string): void {
    const el = document.querySelector<HTMLInputElement>('#teksttv-title');
    if (!el) return;
    el.value = content;
    dispatchInput(el);
}

export function applyTeksttvBody(content: string): void {
    const editor = typeof tinymce !== 'undefined' ? tinymce?.get('teksttv_content') : null;
    if (editor && !editor.isHidden()) {
        editor.setContent(content);
        editor.fire('change');
        return;
    }
    const ta = document.querySelector<HTMLTextAreaElement>('#teksttv_content');
    if (!ta) return;
    ta.value = content;
    dispatchInput(ta);
}

export type AiField = 'title' | 'body' | 'both';

const loadingMessages = [
    'Even nadenken…',
    'Artikel aan het lezen…',
    'De essentie aan het vinden…',
    'Aan het samenvatten…',
    'Tekst TV klaarmaken…',
    'Tekst aan het polijsten…',
];

interface GenerateResponse {
    title?: string;
    body?: string;
    content?: string;
    warning?: string;
    checks?: string[];
}

export function getAiGenerationErrorMessage(
    error: { message?: string; data?: { status?: number } } | null | undefined,
): string {
    return typeof error?.data?.status === 'number' && error.message
        ? error.message
        : 'Er ging iets mis bij het genereren.';
}

/** Show the findings collapsed, or hide the block without any. */
function showFactCheck(checks: string[]): void {
    const el = document.querySelector<HTMLDetailsElement>('#teksttv-fact-check');
    if (!el) return;
    el.hidden = checks.length === 0;
    el.open = false;
    el.querySelector('summary')?.replaceChildren(
        `Factcheck: ${checks.length} ${checks.length === 1 ? 'punt' : 'punten'} om te controleren`,
    );
    el.querySelector('ul')?.replaceChildren(
        ...checks.map((check) => {
            const item = document.createElement('li');
            item.textContent = check;
            return item;
        }),
    );
}

export function requestAiGeneration(
    config: TeksttvPostConfig,
    btn: HTMLButtonElement,
    field: AiField,
    hasPhoto: boolean,
    onApplied?: () => void,
): void {
    const statusEl = document.querySelector('#teksttv-generate-status');
    const showError = (message: string): void => {
        if (statusEl) {
            statusEl.textContent = message;
            statusEl.classList.add('is-error');
        } else {
            console.error('TekstTV AI-generatie:', message);
        }
    };

    const editorState = getCurrentPostEditorState();
    if (!editorState) {
        showError('De actuele titel en artikeltekst konden niet worden gelezen. Genereren is gestopt.');
        return;
    }

    // Without a region field in the editor the server uses the saved terms.
    const regionTerms =
        config.regionRestBase && wp.data?.select('core/editor')?.getEditedPostAttribute(config.regionRestBase);

    const originalChildren = [...btn.childNodes];
    let msgIndex = 0;
    const loadingLabel = document.createTextNode('');

    btn.disabled = true;
    btn.setAttribute('aria-busy', 'true');
    btn.replaceChildren(loadingLabel);

    // Fit every loading message before paint; min-width also prevents flex shrink.
    let loadingWidth = 0;
    for (const message of loadingMessages) {
        loadingLabel.data = message;
        loadingWidth = Math.max(loadingWidth, btn.getBoundingClientRect().width);
    }
    if (loadingWidth > 0) btn.style.minWidth = `${Math.ceil(loadingWidth)}px`;
    loadingLabel.data = loadingMessages[0];

    const msgInterval = window.setInterval(() => {
        msgIndex = (msgIndex + 1) % loadingMessages.length;
        loadingLabel.data = loadingMessages[msgIndex];
    }, 2500);
    statusEl?.classList.remove('is-error', 'is-warning');
    if (statusEl) statusEl.textContent = 'AI-inhoud wordt gegenereerd…';
    // A new title leaves the checked text as it is.
    if (field !== 'title') showFactCheck([]);

    wp.apiFetch<GenerateResponse>({
        path: 'teksttv/v1/generate',
        method: 'POST',
        data: {
            post_id: config.postId,
            field,
            has_photo: hasPhoto,
            source_title: editorState.title,
            source_content: editorState.content,
            ...(Array.isArray(regionTerms) && { region_terms: regionTerms }),
        },
    })
        .then((data) => {
            if (field === 'both') {
                if (data.title) applyTeksttvTitle(data.title);
                if (data.body) applyTeksttvBody(data.body);
            } else if (field === 'title' && data.content) {
                applyTeksttvTitle(data.content);
            } else if (field === 'body' && data.content) {
                applyTeksttvBody(data.content);
            }

            onApplied?.();

            if (data.checks) showFactCheck(data.checks);

            if (data.warning && statusEl) {
                statusEl.textContent = data.warning;
                statusEl.classList.add('is-warning');
            } else if (statusEl) {
                statusEl.textContent = `AI-inhoud is gegenereerd.${data.checks?.length === 0 ? ' De factcheck vond geen fouten.' : ''}`;
            }
        })
        .catch((error) => showError(getAiGenerationErrorMessage(error)))
        .finally(() => {
            window.clearInterval(msgInterval);
            btn.disabled = false;
            btn.removeAttribute('aria-busy');
            btn.replaceChildren(...originalChildren);
            btn.style.removeProperty('min-width');
        });
}
