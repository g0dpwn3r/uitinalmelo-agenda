<?php
// includes/api.php

if (!defined('ABSPATH')) { exit; }

class UitInAlmelo_Events_API {
    const REST_NAMESPACE = 'uitinalmelo/v1';
    const REST_ROUTE_EVENTS = '/events';

    public function __construct() {
        add_action('rest_api_init', [$this, 'register_routes']);
    }

    public function register_routes() {
        register_rest_route(self::REST_NAMESPACE, self::REST_ROUTE_EVENTS, [
            'methods'  => 'GET',
            'callback' => [$this, 'get_events'],
            'permission_callback' => '__return_true',
            'args' => [
                'limit' => [
                    'description' => 'Maximum aantal evenementen',
                    'type'        => 'integer',
                    'default'     => 500,
                ],
                'date_from' => [
                    'description' => 'Startdatum voor filteren',
                    'type' => 'string',
                    'format' => 'date'
                ],
                'date_to' => [
                    'description' => 'Einddatum voor filteren',
                    'type' => 'string',
                    'format' => 'date'
                ],
                's' => [
                    'description' => 'Zoekterm voor evenementen',
                    'type' => 'string',
                ],
                'category' => [
                    'description' => 'Filter op categorie slug',
                    'type' => 'string',
                ]
            ],
        ]);
    }

    public function get_events($request) {
        $limit = intval($request->get_param('limit'));
        if ($limit < 1) $limit = 50;
        if ($limit > 500) $limit = 500;

        $today = current_time('Y-m-d');
        $date_from = sanitize_text_field($request->get_param('date_from'));
        $date_to = sanitize_text_field($request->get_param('date_to'));

        $args = [
            'post_type'      => UitInAlmelo_Events_Plugin::CPT,
            'posts_per_page' => $limit,
            'post_status'    => 'publish',
            'meta_key'       => 'event_start_date',
            'orderby'        => 'meta_value',
            'order'          => 'ASC',
            'meta_query'     => [
                'relation' => 'AND',
                [
                    'key'     => 'event_start_date',
                    'value'   => $today,
                    'compare' => '>=',
                    'type'    => 'DATE'
                ]
            ],
            'tax_query' => [],
        ];

        if (!empty($date_from) && !empty($date_to)) {
             unset($args['meta_query'][0]);
            
            $args['meta_query'][] = [
                'key'     => 'event_start_date',
                'value'   => [$date_from, $date_to],
                'compare' => 'BETWEEN',
                'type'    => 'DATE'
            ];
        }

        if (!empty($request->get_param('s'))) {
            $args['s'] = sanitize_text_field($request->get_param('s'));
        }
        if (!empty($request->get_param('category'))) {
            $args['tax_query'][] = [
                'taxonomy' => UitInAlmelo_Events_Plugin::TAXONOMY,
                'field'    => 'slug',
                'terms'    => sanitize_text_field($request->get_param('category')),
            ];
        }

        $posts = get_posts($args);
        error_log('[API Debug] Retrieved ' . count($posts) . ' posts from query.');

        $events = [];
        foreach ($posts as $post) {
            try {
                $start_date = get_post_meta($post->ID, 'event_start_date', true);
                $end_date = get_post_meta($post->ID, 'event_end_date', true);
                $date_display = $start_date;
                if ($end_date && $end_date !== $start_date) {
                    $date_display .= ' - ' . $end_date;
                }

                $title = $post->post_title;
                $location = get_post_meta($post->ID, 'event_location', true);

                if (empty($title) || empty($location)) {
                    error_log('[API Debug] Skipping event ' . $post->ID . ' due to missing title or location.');
                    continue;
                }

                $categories = wp_get_post_terms($post->ID, UitInAlmelo_Events_Plugin::TAXONOMY, ['fields' => 'names']);
                $category_name = !empty($categories) ? $categories[0] : '';
                
                $events[] = [
                    'title' => $title,
                    'date' => $date_display,
                    'time' => get_post_meta($post->ID, 'event_time', true),
                    'location' => $location,
                    'category' => $category_name,
                    'link' => get_post_meta($post->ID, 'event_link', true),
                    'excerpt' => wp_strip_all_tags($post->post_content),
                    'permalink' => get_permalink($post->ID),
                    'image' => get_the_post_thumbnail_url($post->ID, 'medium') ?: plugin_dir_url(__FILE__) . '../assets/img/default.jpg'
                ];
            } catch (Exception $e) {
                error_log('[API Error] Could not process event ID ' . $post->ID . ': ' . $e->getMessage());
                continue;
            }
        }
        return new WP_REST_Response(['events' => $events], 200);
    }
}

new UitInAlmelo_Events_API();