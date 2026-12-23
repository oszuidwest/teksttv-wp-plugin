<?php

namespace TekstTV;

use TekstTV\Blocks\Common\RecentPostsQuery;

/**
 * Prepares per-post content for playout and RSS, and reads TekstTV post meta the same way for the admin screens.
 * Callers handle post type, status, password, and query selection; messages only skip the age limit and custom title.
 */
final class ArticleContent
{
    /** @var array<int, true> Absent posts are not cached by core; reset on each prime_images(). */
    private static array $missing_images = [];

    /**
     * Primes image sources in batches; callers prime post meta and category relationships.
     *
     * @param array<mixed> $posts
     */
    public static function prime_images(array $posts): void
    {
        self::$missing_images = [];
        $image_ids = [];
        $term_ids = [];
        foreach ($posts as $post) {
            if (!$post instanceof \WP_Post || get_post_meta($post->ID, '_teksttv_active', true) !== '1') {
                continue;
            }
            $image_ids[] = Helpers::has_feature('sidebar_image') ? get_post_meta($post->ID, '_teksttv_sidebar_image', true) : 0;
            array_push($image_ids, self::thumbnail_id($post->ID), ...self::extra_image_ids($post->ID));
            array_push($term_ids, ...self::category_ids($post->ID));
        }

        $term_ids = array_values(array_unique(array_filter($term_ids)));
        if ($term_ids !== []) {
            // Join core's lazy queue so one query loads these and other queued terms.
            wp_lazyload_term_meta($term_ids);
            foreach ($term_ids as $term_id) {
                $image_ids[] = get_term_meta($term_id, CategoryMeta::META_KEY, true);
            }
        }
        $image_ids = array_values(array_unique(array_filter(array_map(self::attachment_id(...), $image_ids))));
        if ($image_ids !== []) {
            _prime_post_caches($image_ids, false, true);
            // Cache additions may be suspended; only suppress IDs confirmed absent in the database.
            $uncached = _get_non_cached_ids($image_ids, 'posts');
            if ($uncached !== [] && !self::image_filters_active()) {
                // Match get_post(): any post type or status can resolve an image ID.
                global $wpdb;
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- integer IDs; absent rows have nothing to cache.
                $existing = $wpdb->get_col('SELECT ID FROM ' . $wpdb->posts . ' WHERE ID IN (' . implode(',', array_map('intval', $uncached)) . ')');
                self::$missing_images = array_fill_keys(array_diff($uncached, array_map('intval', $existing)), true);
            }
        }
    }

    /**
     * Prepares eligible, non-empty articles, retaining title entities for playout.
     *
     * @return array{title: string, pages: list<string>, sidebar_image: array<string, string>|null, images: list<array<string, string>>}|null
     */
    public static function prepare(\WP_Post $post): ?array
    {
        if (get_post_meta($post->ID, '_teksttv_active', true) !== '1') {
            return null;
        }

        $is_message = $post->post_type === Messages::POST_TYPE;

        // Share an absolute expiry with RSS so a repeated DST hour cannot revive a post.
        // Messages are not news: only their schedule ends them.
        $expires = $is_message ? null : RecentPostsQuery::expires_at($post);
        if ($expires !== null && $expires <= current_datetime()->getTimestamp()) {
            return null;
        }

        if (Helpers::has_feature('scheduling')) {
            $schedule = self::schedule_meta($post->ID);
            if ($schedule === null || !Helpers::is_block_scheduled($schedule)) {
                return null;
            }
        }

        $content = self::string_meta($post->ID, '_teksttv_content');
        $override = !$is_message && Helpers::has_feature('custom_title') ? self::string_meta($post->ID, '_teksttv_title') : '';
        if ($content === null || $override === null) {
            return null;
        }

        $pages = self::split_pages($content);
        $images = [];
        foreach (self::extra_image_ids($post->ID) as $attachment_id) {
            $image = self::image_data($attachment_id, 'image_slide');
            // A URL filter can intentionally suppress an image.
            if (!empty($image['url'])) {
                $images[] = $image;
            }
        }

        if ($pages === [] && $images === []) {
            return null;
        }

        $sidebar = $pages !== [] ? self::get_sidebar_image_data($post->ID) : null;
        return [
            'title' => $override ?: get_the_title($post),
            'pages' => $pages,
            'sidebar_image' => !empty($sidebar['url']) ? $sidebar : null,
            'images' => $images,
        ];
    }

    /** @return list<mixed> Saved order. */
    private static function extra_image_ids(int $post_id): array
    {
        $ids = Helpers::has_feature('extra_images') ? get_post_meta($post_id, '_teksttv_images', true) : [];
        return is_array($ids) ? array_values($ids) : [];
    }

    /** Null for non-string meta such as a corrupt array or object. */
    public static function string_meta(int $post_id, string $key): ?string
    {
        $value = get_post_meta($post_id, $key, true);
        return is_string($value) ? $value : null;
    }

    /**
     * Stored scheduling meta, or null when malformed meta keeps the post off air.
     * The permissive block scheduling helpers would accept it.
     *
     * @return array{date_start: string, date_end: string, days: mixed}|null
     */
    public static function schedule_meta(int $post_id): ?array
    {
        $start = self::string_meta($post_id, '_teksttv_date_start');
        $end = self::string_meta($post_id, '_teksttv_date_end');
        $days = get_post_meta($post_id, '_teksttv_days', true);
        if (
            !self::valid_date($start) || !self::valid_date($end)
            || (is_array($days) ? array_filter($days, 'is_scalar') !== $days : $days !== '')
            || (is_array($days) && array_diff(array_map('strval', $days), ['1', '2', '3', '4', '5', '6', '7']) !== [])
        ) {
            return null;
        }
        return ['date_start' => $start, 'date_end' => $end, 'days' => $days];
    }

    /**
     * Accepts empty or valid Y-m-d dates.
     *
     * @phpstan-assert-if-true string $date
     */
    private static function valid_date(?string $date): bool
    {
        return $date !== null && Helpers::sanitize_date_input($date) === $date;
    }

    /**
     * Splits content into non-empty pages.
     *
     * @return list<string>
     */
    public static function split_pages(string $content): array
    {
        $parts = Helpers::has_feature('page_separator') ? preg_split('/<p[^>]*>\s*-{3,}\s*<\/p>|(?:^|\R)[ \t]*-{3,}[ \t]*(?=\R|$)/i', $content) : [$content];
        return array_values(array_filter(array_map('trim', $parts ?: []), fn($page) => $page !== ''));
    }

    /**
     * Override ('0' suppresses), primary category, categories, featured image.
     * An empty filtered URL stops the fallback; callers must check `url`.
     *
     * @return array<string, string>|null
     */
    public static function get_sidebar_image_data(int $post_id): ?array
    {
        if (Helpers::has_feature('sidebar_image')) {
            $override_id = self::sidebar_override($post_id);
            if ($override_id === null) {
                return null;
            }
            $data = self::image_data($override_id, 'text_sidebar');
            if ($data) {
                return $data;
            }
        }

        return self::default_sidebar_image_data($post_id);
    }

    /**
     * The sidebar image without an override: primary category, categories, featured image.
     * An empty filtered URL stops the fallback; callers must check `url`.
     * The editor's unsaved IDs replace the saved ones when given.
     *
     * @param list<int>|null $categories
     * @return array<string, string>|null
     */
    public static function default_sidebar_image_data(int $post_id, ?int $featured = null, ?array $categories = null, ?int $primary = null): ?array
    {
        foreach (self::category_ids($post_id, $categories, $primary) as $term_id) {
            $data = self::image_data(get_term_meta($term_id, CategoryMeta::META_KEY, true), 'text_sidebar');
            if ($data) {
                return $data;
            }
        }
        // An unsaved ID gets the hook that get_post_thumbnail_id() applies to the saved one.
        $featured = $featured === null ? self::thumbnail_id($post_id) : (int) apply_filters('post_thumbnail_id', $featured, get_post($post_id));
        return self::image_data($featured, 'text_sidebar');
    }

    /** Null suppresses the sidebar image, 0 uses the fallback chain, otherwise an attachment ID. */
    public static function sidebar_override(int $post_id): ?int
    {
        $raw = get_post_meta($post_id, '_teksttv_sidebar_image', true);
        return $raw === '0' || $raw === 0 ? null : self::attachment_id($raw);
    }

    /**
     * @param list<int>|null $categories
     * @return \Generator<int, int> Primary category first; lazy, so a primary image skips get_the_terms().
     */
    private static function category_ids(int $post_id, ?array $categories = null, ?int $primary = null): \Generator
    {
        // Queries only prime the terms of their own post type, so types without categories would cost a term query per post.
        $post_type = get_post_type($post_id);
        if ($post_type === false || !is_object_in_taxonomy($post_type, 'category')) {
            return;
        }
        $primary ??= get_post_meta($post_id, '_yoast_wpseo_primary_category', true);
        // With an edited category list the filter gets the saved meta form: the ID as a string while the list holds it, else ''.
        if ($categories !== null) {
            $primary = in_array((int) $primary, $categories, true) ? (string) (int) $primary : '';
        }
        $primary = apply_filters('teksttv_primary_category', $primary, $post_id);
        if (is_numeric($primary) && $primary) {
            yield (int) $primary;
        }
        $terms = match ($categories) {
            // Reuse the object-term cache primed by the caller's WP_Query.
            null => get_the_terms($post_id, 'category'),
            // An empty include would match every category.
            [] => [],
            // Unsaved IDs get the same name order.
            default => get_terms(['taxonomy' => 'category', 'include' => $categories, 'hide_empty' => false]),
        };
        foreach (is_array($terms) ? $terms : [] as $category) {
            yield (int) $category->term_id;
        }
    }

    public static function thumbnail_id(int $post_id): int
    {
        // Core's (int) cast turns corrupt meta such as an array or '1oops' into attachment 1; objects also warn.
        $raw = get_post_meta($post_id, '_thumbnail_id', true);
        // Empty or zero meta still lets a post_thumbnail_id filter supply a fallback.
        return in_array($raw, ['', '0', 0], true) || self::attachment_id($raw) > 0 ? (int) get_post_thumbnail_id($post_id) : 0;
    }

    /**
     * Resolves valid attachment IDs to image data.
     *
     * @return array<string, string>|null
     */
    public static function image_data(mixed $raw, string $slot): ?array
    {
        $id = self::attachment_id($raw);
        if ($id === 0) {
            return null;
        }
        // Filters added after priming (e.g. during rss2_head) may still resolve a missing ID.
        return isset(self::$missing_images[$id]) && !self::image_filters_active() ? null : Helpers::get_image_data($id, 'large', $slot);
    }

    /** Reject coercions such as '12.5' or '1e3' to unrelated attachments. */
    public static function attachment_id(mixed $raw): int
    {
        return is_int($raw) || is_string($raw) ? max(0, (int) filter_var($raw, FILTER_VALIDATE_INT)) : 0;
    }

    private static function image_filters_active(): bool
    {
        return has_filter('image_downsize') || has_filter('wp_get_attachment_image_src');
    }
}
