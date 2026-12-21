import type { ImageData, TeksttvPostConfig } from '../../modules/types';
import { watchDefaultImageState } from './editorContent';

export function applySidebarCardState(state: string, refreshPreview: () => void): void {
    for (const c of document.querySelectorAll('.teksttv-image-card')) {
        const selected = c instanceof HTMLElement && c.dataset.state === state;
        c.classList.toggle('is-active', selected);
        c.setAttribute('aria-pressed', String(selected));
    }
    const cards = document.querySelector('.teksttv-image-cards');
    if (cards instanceof HTMLElement) cards.dataset.active = state;

    if (state === 'none') {
        const sidNone = document.querySelector<HTMLInputElement>('#teksttv-sidebar-image-id');
        if (sidNone) sidNone.value = '0';
    } else if (state === 'default') {
        const sid = document.querySelector<HTMLInputElement>('#teksttv-sidebar-image-id');
        if (sid) sid.value = '';
    }
    refreshPreview();
}

/** Resolve an attachment to TV sidebar image data; rejects when it has no usable URL. */
export async function fetchSidebarImageData(id: string): Promise<ImageData> {
    const data = await wp.apiFetch<ImageData>({
        path: `teksttv/v1/image-data?${new URLSearchParams({ id, slot: 'text_sidebar' })}`,
    });
    if (!data.url) throw new Error('image-data request failed');
    return data;
}

/** Keep the default sidebar image in step with the featured image, categories and primary category set in the block editor; playout's own order picks it. */
export function followDefaultImage(config: TeksttvPostConfig, refreshPreview: () => void): void {
    let latestRequest = 0;
    watchDefaultImageState(async (query) => {
        const request = ++latestRequest;
        let data: ImageData | null = null;
        try {
            data = await wp.apiFetch<ImageData | null>({
                path: `teksttv/v1/default-image?post_id=${config.postId}&${query}`,
            });
        } catch (error) {
            // A replaced lookup changes nothing, so it does not warn.
            if (request === latestRequest) {
                console.warn('TekstTV: de standaardafbeelding kon niet worden opgehaald en wordt leeggemaakt.', error);
            }
        }
        // Drop this result if a newer change came in, even one back to the same state (A, B, A).
        if (request !== latestRequest) return;
        config.fallbackImage = data ?? '';
        const img = document.querySelector<HTMLImageElement>('#teksttv-sidebar-default-img');
        if (img) {
            img.src = data?.url ?? '';
            img.classList.toggle('is-hidden', !data);
        }
        document.querySelector('#teksttv-sidebar-default-placeholder')?.classList.toggle('is-hidden', !!data);
        refreshPreview();
    });
}
