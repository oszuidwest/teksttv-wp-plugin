import type { ImageData, WPMediaFrame } from '../../modules/types';
import { pickSingleImage } from '../../modules/wpMedia';
import { applySidebarCardState } from './sidebarCard';

/**
 * Pick a sidebar image, falling back to attachment data if REST fails.
 */
export function createSidebarCustomPicker(
    setCustomImageData: (data: ImageData | null) => void,
    refreshPreview: () => void,
): () => void {
    let sidebarFrame: WPMediaFrame | null = null;

    return (): void => {
        if (sidebarFrame) {
            sidebarFrame.open();
            return;
        }
        sidebarFrame = pickSingleImage(async (att) => {
            const selectedId = String(att.id);
            const url = att.sizes?.medium?.url ?? att.url;
            const idField = document.querySelector<HTMLInputElement>('#teksttv-sidebar-image-id');
            const img = document.querySelector<HTMLImageElement>('#teksttv-sidebar-image-img');
            const placeholder = document.querySelector('#teksttv-sidebar-image-placeholder');
            if (idField) idField.value = selectedId;
            if (img) {
                img.src = url;
                img.classList.remove('is-hidden');
            }
            placeholder?.classList.add('is-hidden');

            let data: ImageData | null;
            try {
                data = await wp.apiFetch<ImageData>({
                    path: `teksttv/v1/image-data?${new URLSearchParams({ id: selectedId, slot: 'text_sidebar' })}`,
                });
            } catch {
                data = null;
            }
            // A changed ID marks this response as stale.
            if (document.querySelector<HTMLInputElement>('#teksttv-sidebar-image-id')?.value !== selectedId) return;
            if (!data?.url) {
                console.warn(
                    'TekstTV: metadata voor de sidebar-afbeelding kon niet worden opgehaald; de onbewerkte bijlage-URL wordt gebruikt.',
                );
                data = { url: att.sizes?.large?.url ?? att.url };
                if (att.caption) data.caption = att.caption;
            }
            setCustomImageData(data);
            applySidebarCardState('custom', refreshPreview);
        });
    };
}
