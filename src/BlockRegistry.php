<?php

namespace TekstTV;

use TekstTV\Blocks\BuildContext;

/**
 * Registry for loop and ticker block types.
 */
class BlockRegistry
{
    /** @var array<string, array<string, mixed>> */
    private static array $types = [];

    /**
     * @param string                $slug  Unique block type identifier.
     * @param array<string, mixed>  $args  {
     *     @type string   $label   Display label.
     *     @type string   $icon    Dashicon class name (without 'dashicons-' prefix).
     *     @type string   $color   Icon background color (hex).
     *     @type string   $context 'loop', 'ticker', or 'both'.
     *     @type callable $render  Renders admin form fields. Receives ($index, $data, $prefix).
     *                             $prefix is 'teksttv_blocks' or 'teksttv_ticker'.
     *     @type callable $save    Sanitizes POST data. Receives ($raw_data). Returns sanitized array or null to skip.
     *     @type callable $build   Builds slides or ticker messages. Receives ($data, $channel).
     *                             Returns array of slides (loop) or array of ticker messages (ticker).
     * }
     */
    public static function register(string $slug, array $args): void
    {
        $args = wp_parse_args($args, [
            'label' => $slug,
            'icon' => 'admin-generic',
            'color' => '#8c8f94',
            'context' => 'loop',
            'render' => null,
            'save' => null,
            'build' => null,
        ]);

        self::$types[$slug] = $args;
    }

    /** @return array<string, mixed>|null */
    public static function get(string $slug): ?array
    {
        return self::$types[$slug] ?? null;
    }

    /**
     * @param string|null $context 'loop', 'ticker', or null for all.
     * @return array<string, array<string, mixed>>
     */
    public static function all(?string $context = null): array
    {
        if ($context === null) {
            return self::$types;
        }

        return array_filter(self::$types, function ($args) use ($context) {
            return $args['context'] === $context || $args['context'] === 'both';
        });
    }

    /** @param array<string, mixed> $data */
    public static function render(string $slug, int|string $index, array $data, string $prefix = 'teksttv_blocks'): void
    {
        $type = self::get($slug);
        if (!$type || !is_callable($type['render'])) {
            return;
        }

        call_user_func($type['render'], $index, $data, $prefix);
    }

    /**
     * @param array<string, mixed> $raw_data
     * @return array<string, mixed>|null Sanitized block data, or null to skip.
     */
    public static function save(string $slug, array $raw_data): ?array
    {
        $type = self::get($slug);
        if (!$type || !is_callable($type['save'])) {
            return null;
        }

        $saved = call_user_func($type['save'], $raw_data);
        if (!is_array($saved)) {
            return null;
        }

        $saved['type'] = $slug;
        return $saved;
    }

    /**
     * @param array<string, mixed> $data
     * @return list<array<string, mixed>> Array of slides (loop context) or ticker messages (ticker context).
     */
    public static function build(string $slug, array $data, string $channel = ''): array
    {
        $type = self::get($slug);
        if (!$type || !is_callable($type['build'])) {
            return [];
        }

        $seen = BuildContext::get_seen_post_ids();
        try {
            return call_user_func($type['build'], $data, $channel) ?: [];
        } catch (\Throwable $e) {
            // One broken block must not take the whole channel off the air, or keep its posts from later blocks.
            BuildContext::reset();
            array_map(BuildContext::mark_post_seen(...), $seen);
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            error_log('TekstTV: Block failed: ' . $e->getMessage());
            return [];
        }
    }
}
