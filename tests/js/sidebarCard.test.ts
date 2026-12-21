import { expect, test } from 'bun:test';
import { followDefaultImage } from '../../resources/ts/alpine/postMeta/sidebarCard';
import type { ImageData, TeksttvPostConfig } from '../../resources/ts/modules/types';

function setGlobal(name: string, value: unknown): void {
    Object.defineProperty(globalThis, name, { configurable: true, value });
}

test('sends the edited state once per change and keeps the latest of A, B, A', async () => {
    let post: Record<string, unknown> = {};
    let notify = () => {};
    const urls: string[] = [];
    const lookups: Array<(data: ImageData) => void> = [];
    setGlobal('wp', {
        data: {
            select: (store: string) =>
                ({
                    'core/editor': { getEditedPostAttribute: (attribute: string) => post[attribute] },
                    'yoast-seo/editor': {
                        getPrimaryTaxonomyId: (taxonomy: string) => (taxonomy === 'category' ? post.primary : 9),
                    },
                })[store],
            subscribe: (listener: () => void) => {
                notify = listener;
            },
        },
        apiFetch: ({ path }: { path: string }) => {
            urls.push(path);
            return new Promise<ImageData>((resolve) => lookups.push(resolve));
        },
    });
    setGlobal('document', { querySelector: () => null });
    const config = { postId: 42, fallbackImage: '' } as TeksttvPostConfig;
    let refreshes = 0;
    followDefaultImage(config, () => refreshes++);

    // The saved state the store loads, a category (A), a featured image and primary category (B), A, and A unchanged.
    const a = { featured_media: 0, categories: [1, 5] };
    for (const state of [
        { featured_media: 0, categories: [1] },
        a,
        { featured_media: 7, categories: [1, 5], primary: 5 },
        a,
        a,
    ]) {
        post = state;
        notify();
    }
    // Before Yoast reports a primary category the saved one counts, so none is sent.
    expect(urls).toEqual([
        'teksttv/v1/default-image?post_id=42&featured=0&categories=1%2C5',
        'teksttv/v1/default-image?post_id=42&featured=7&categories=1%2C5&primary=5',
        'teksttv/v1/default-image?post_id=42&featured=0&categories=1%2C5',
    ]);
    lookups[2]({ url: 'https://example.test/new.jpg' } as ImageData);
    lookups[0]({ url: 'https://example.test/old.jpg' } as ImageData);
    lookups[1]({ url: 'https://example.test/b.jpg' } as ImageData);
    await Bun.sleep(0);

    expect(config.fallbackImage).toMatchObject({ url: 'https://example.test/new.jpg' });
    expect(refreshes).toBe(1);

    // Yoast reports -1 for no primary category.
    post = { ...a, primary: -1 };
    notify();
    expect(urls[3]).toEndWith('&primary=0');
});
