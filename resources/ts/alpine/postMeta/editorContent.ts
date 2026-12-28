import { escAttr } from '../../modules/utils';

/** Read visible TinyMCE content, falling back to its textarea. */
function getEditorHtml(id: string): string | null {
    const editor = typeof tinymce !== 'undefined' ? tinymce?.get(id) : null;
    if (editor && !editor.isHidden()) {
        return editor.getContent();
    }
    return document.querySelector<HTMLTextAreaElement>(`#${id}`)?.value ?? null;
}

/** The TekstTV field as HTML. Plain text is encoded, as it is on save. */
export function getTeksttvEditorHtml(): string {
    const plain = document.querySelector<HTMLTextAreaElement>('.teksttv-plain-editor');
    return plain ? escAttr(plain.value) : (getEditorHtml('teksttv_content') ?? '');
}

function getStoreTitle(): string | null {
    const title = wp.data?.select('core/editor')?.getEditedPostAttribute('title');
    return typeof title === 'string' ? title : null;
}

/** Read the unsaved post title from Gutenberg, falling back to the Classic Editor field. */
export function getCurrentPostTitle(): string {
    return getStoreTitle() ?? document.querySelector<HTMLInputElement>('#title')?.value ?? '';
}

/** Call `onChange` when the Gutenberg title changes. Classic keeps using the `#title` input listener. */
export function watchPostTitle(onChange: () => void): void {
    if (!wp.data?.subscribe) return;
    let previous = getStoreTitle();
    // The store notifies on every change; only a different title is forwarded.
    wp.data.subscribe(() => {
        const current = getStoreTitle();
        if (current === null || current === previous) return;
        previous = current;
        onChange();
    });
}

/** Ask the store on every call: Gutenberg saves without reloading the page. Without the store (Classic) this is false. */
export function isNewPost(): boolean {
    return wp.data?.select('core/editor')?.isEditedPostNew() === true;
}

/** The unsaved state that picks the default sidebar image, as query arguments; null until the store has loaded the post. */
function getDefaultImageQuery(): string | null {
    const editor = wp.data?.select('core/editor');
    const featured = editor?.getEditedPostAttribute('featured_media');
    if (!editor || typeof featured !== 'number') return null;
    const categories = String(editor.getEditedPostAttribute('categories') ?? '');
    const query = new URLSearchParams({ featured: String(featured), categories });
    // Yoast reports -1 without a primary category, and nothing until its Categories panel has loaded: the saved one then counts.
    const primary = wp.data?.select('yoast-seo/editor')?.getPrimaryTaxonomyId('category');
    if (typeof primary === 'number') query.set('primary', String(Math.max(0, primary)));
    return query.toString();
}

/** Refresh the default image when its inputs change or Gutenberg saves the post. */
export function watchDefaultImageState(onChange: (query: string) => void): void {
    if (!wp.data?.subscribe) return;
    let previous = getDefaultImageQuery();
    // Without media access the server ignores unsaved IDs, so refetch even if the IDs stay the same.
    wp.hooks.addAction('editor.savePost', 'teksttv/default-image', () => {
        if (previous !== null) onChange(previous);
    });
    wp.data.subscribe(() => {
        const current = getDefaultImageQuery();
        if (current === null || current === previous) return;
        // Until the store has loaded the post it reports nothing; the first state it then reports is the saved one, which the page config already holds.
        const loaded = previous !== null;
        previous = current;
        if (loaded) onChange(current);
    });
}

/** Read unsaved source content from Gutenberg or the Classic Editor. */
export function getCurrentPostEditorState() {
    const editorStore = wp.data?.select('core/editor');
    if (editorStore) {
        const title = editorStore.getEditedPostAttribute('title');
        const content = editorStore.getEditedPostAttribute('content');
        if (typeof title === 'string' && typeof content === 'string') {
            return { title, content };
        }
    }

    const titleInput = document.querySelector<HTMLInputElement>('#title');
    const content = getEditorHtml('content');
    if (!titleInput || content === null) return null;

    return { title: titleInput.value, content };
}
