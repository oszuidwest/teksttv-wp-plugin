<?php

namespace TekstTV;

use WP_Error;
use WP_REST_Response;
use WP_REST_Request;

class RestApi
{
    private const REST_NAMESPACE = 'teksttv/v1';

    public static function init(): void
    {
        add_action('rest_api_init', [self::class, 'register_routes']);
    }

    /**
     * The sidebar image picker calls this after a media library choice, on every post type with the meta box.
     * Without upload_files the library is closed, so the endpoint must not reveal attachments either.
     */
    public static function can_read_image_data(): bool
    {
        return current_user_can('upload_files') && PostMeta::user_can_edit_any();
    }

    /** The post's editor; the post type decides which TekstTV capability that takes. */
    public static function can_read_default_image(WP_REST_Request $request): bool
    {
        $post_id = (int) $request->get_param('post_id');
        return current_user_can('edit_post', $post_id) && PostMeta::user_can_edit_type((string) get_post_type($post_id));
    }

    public static function register_routes(): void
    {
        register_rest_route(self::REST_NAMESPACE, '/image-data', [
            'methods' => 'GET',
            'callback' => [self::class, 'get_image_data'],
            'permission_callback' => [self::class, 'can_read_image_data'],
            'args' => [
                'id' => [
                    'required' => true,
                    'type' => 'integer',
                    'sanitize_callback' => 'absint',
                ],
                'slot' => [
                    'required' => false,
                    'type' => 'string',
                    'sanitize_callback' => 'sanitize_key',
                ],
            ],
        ]);

        register_rest_route(self::REST_NAMESPACE, '/default-image', [
            'methods' => 'GET',
            'callback' => [self::class, 'get_default_image'],
            'permission_callback' => [self::class, 'can_read_default_image'],
            'args' => [
                'post_id' => ['required' => true, 'type' => 'integer'],
                'featured' => ['required' => true, 'type' => 'integer'],
                'categories' => ['required' => true, 'type' => 'array', 'items' => ['type' => 'integer']],
                'primary' => ['type' => 'integer'],
            ],
        ]);

        register_rest_route(self::REST_NAMESPACE, '/generate', [
            'methods' => 'POST',
            'callback' => [self::class, 'generate_content'],
            'permission_callback' => function () {
                return current_user_can('edit_teksttv');
            },
            'args' => [
                'post_id' => [
                    'required' => true,
                    'type' => 'integer',
                    'sanitize_callback' => 'absint',
                ],
                'field' => [
                    'required' => true,
                    'type' => 'string',
                    'enum' => ['title', 'body', 'both'],
                ],
                'has_photo' => [
                    'required' => false,
                    'type' => 'boolean',
                    'default' => false,
                    'sanitize_callback' => 'rest_sanitize_boolean',
                ],
                'source_title' => [
                    'required' => true,
                    'type' => 'string',
                ],
                'source_content' => [
                    'required' => true,
                    'type' => 'string',
                ],
                'region_terms' => [
                    'required' => false,
                    'type' => 'array',
                    'items' => ['type' => 'integer', 'minimum' => 1],
                    'maxItems' => 100,
                ],
            ],
        ]);

        register_rest_route(self::REST_NAMESPACE, '/slides', [
            'methods' => 'GET',
            'callback' => [self::class, 'get_slides'],
            'permission_callback' => '__return_true',
            'args' => [
                'channel' => [
                    'required' => true,
                    'type' => 'string',
                    'description' => 'Channel slug (e.g., tv1, tv2)',
                    'validate_callback' => [self::class, 'validate_channel'],
                    'sanitize_callback' => 'sanitize_key',
                ],
            ],
        ]);
    }

    public static function validate_channel(string $value): bool
    {
        return in_array($value, Helpers::channel_slugs(), true);
    }

    public static function get_image_data(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id = $request->get_param('id');
        $slot = $request->get_param('slot') ?: null;
        $data = Helpers::get_image_data($id, 'large', $slot);
        if (!$data) {
            return new WP_Error('teksttv_not_found', 'Bijlage niet gevonden.', ['status' => 404]);
        }

        return new WP_REST_Response($data, 200);
    }

    /** The default sidebar image for the editor's unsaved featured image, categories and primary category; the saved one without media access. */
    public static function get_default_image(WP_REST_Request $request): WP_REST_Response
    {
        $post_id = $request->get_param('post_id');
        // Without media access only the saved state counts, as image-data reveals no attachments then.
        if (current_user_can('upload_files')) {
            $data = ArticleContent::default_sidebar_image_data($post_id, $request->get_param('featured'), $request->get_param('categories'), $request->get_param('primary'));
        } else {
            $data = ArticleContent::default_sidebar_image_data($post_id);
        }
        // Playout drops a default image whose filtered URL is empty, so the preview does too.
        return new WP_REST_Response(empty($data['url']) ? null : $data);
    }

    /**
     * Return WP_Error so every failure uses the client's {code, message} shape.
     */
    public static function generate_content(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        if (!Helpers::has_feature('ai_generate')) {
            return new WP_Error(
                'teksttv_ai_disabled',
                'AI-generatie is uitgeschakeld.',
                ['status' => 403]
            );
        }

        if (!Helpers::ai_supported()) {
            return new WP_Error(
                'teksttv_ai_unavailable',
                'AI is niet beschikbaar. Configureer een AI-provider in WordPress instellingen.',
                ['status' => 503]
            );
        }

        $post_id = $request->get_param('post_id');
        $field = $request->get_param('field');

        // Reject title requests from stale tabs when custom titles are disabled.
        if ($field !== 'body' && !Helpers::has_feature('custom_title')) {
            return new WP_Error(
                'teksttv_custom_title_disabled',
                'Kop-generatie is uitgeschakeld.',
                ['status' => 403]
            );
        }

        $post = get_post($post_id);
        if (!$post) {
            return new WP_Error('teksttv_post_not_found', 'Post niet gevonden.', ['status' => 404]);
        }

        if (!current_user_can('edit_post', $post_id)) {
            return new WP_Error('teksttv_forbidden', 'Onvoldoende rechten.', ['status' => 403]);
        }

        $source_title = $request->get_param('source_title');
        $source_content = $request->get_param('source_content');
        if (!is_string($source_title) || !is_string($source_content)) {
            return new WP_Error(
                'teksttv_editor_state_unavailable',
                'De actuele editorinhoud ontbreekt. Genereren is gestopt.',
                ['status' => 400]
            );
        }

        $source_post = clone $post;
        $source_post->post_title = sanitize_text_field($source_title);
        $source_post->post_content = wp_kses_post($source_content);

        // Reject invalid requests before consuming quota.
        $config = Helpers::get_ai_prompts();
        $provider_requests = ($field === 'both' ? 2 : 1) + (int) ($field !== 'title' && $config['fact_check']);
        if (!AiGenerator::within_rate_limit(get_current_user_id(), $provider_requests)) {
            return new WP_Error(
                'teksttv_rate_limited',
                sprintf('Te veel verzoeken (maximaal %d per minuut). Probeer het over een minuut opnieuw.', AiGenerator::REQUESTS_PER_MINUTE),
                ['status' => 429]
            );
        }

        $result = AiGenerator::generate_for_post(
            $source_post,
            $field,
            $config,
            (bool) $request->get_param('has_photo'),
            $request->get_param('region_terms')
        );
        if (is_wp_error($result)) {
            return $result;
        }

        // The client expects {content} or {title, body}.
        $response = $field !== 'both' ? ['content' => $result['fields'][$field]] : $result['fields'];

        if ($result['warning'] !== '') {
            $response['warning'] = $result['warning'];
        }
        if (isset($result['checks'])) {
            $response['checks'] = $result['checks'];
        }

        return new WP_REST_Response($response, 200);
    }

    public static function get_slides(WP_REST_Request $request): WP_REST_Response
    {
        $channel = $request->get_param('channel');

        return new WP_REST_Response([
            'slides' => SlidesBuilder::build($channel),
            'ticker' => SlidesBuilder::build_ticker($channel),
        ], 200);
    }
}
