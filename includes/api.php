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
                'offset' => [
                    'description' => 'Aantal evenementen om over te slaan',
                    'type'        => 'integer',
                    'default'     => 0,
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

        public function get_events(WP_REST_Request $request) {
        $params = $request->get_params();

        $args = [
            'post_type'      => UitInAlmelo_Events_Plugin::CPT,
            'posts_per_page' => $params['limit'],
            'offset'         => $params['offset'],
            'orderby'        => 'meta_value',
            'order'          => 'ASC',
            'meta_key'       => 'event_start_date',
            'meta_type'      => 'DATE',
            'meta_query'     => [
                'relation' => 'AND',
                [
                    'key'     => 'event_end_date',
                    'value'   => date('Y-m-d'),
                    'compare' => '>=',
                    'type'    => 'DATE'
                ]
            ],
            's'              => isset($params['s']) ? sanitize_text_field($params['s']) : ''
        ];

        // Filter op start- en einddatum als parameters zijn meegegeven
        if (!empty($params['date_from'])) {
            $date_from = sanitize_text_field($params['date_from']);
            $args['meta_query'][] = [
                'key'     => 'event_start_date',
                'value'   => $date_from,
                'compare' => '>=',
                'type'    => 'DATE'
            ];
        }

        if (!empty($params['date_to'])) {
            $date_to = sanitize_text_field($params['date_to']);
            $args['meta_query'][] = [
                'key'     => 'event_end_date',
                'value'   => $date_to,
                'compare' => '<=',
                'type'    => 'DATE'
            ];
        }

        // Filter op categorie als parameter is meegegeven
        if (!empty($params['category'])) {
            $args['tax_query'] = [
                [
                    'taxonomy' => UitInAlmelo_Events_Plugin::TAXONOMY,
                    'field'    => 'slug',
                    'terms'    => sanitize_text_field($params['category']),
                ]
            ];
        }

        $posts = get_posts($args);
        $events = [];
        foreach ($posts as $post) {
            $start_date = get_post_meta($post->ID, 'event_start_date', true);
            $end_date = get_post_meta($post->ID, 'event_end_date', true);
            $date_display = date('d-m-Y', strtotime($start_date));
            if ($end_date && $end_date !== $start_date) {
                $date_display .= ' t/m ' . date('d-m-Y', strtotime($end_date));
            }

            $terms = get_the_terms($post->ID, UitInAlmelo_Events_Plugin::TAXONOMY);
            $category = $terms && !is_wp_error($terms) ? $terms[0]->name : '';

            $events[] = [
                'title'       => $post->post_title,
                'date'        => $date_display,
                'time'        => get_post_meta($post->ID, 'event_time', true),
                'location'    => get_post_meta($post->ID, 'event_location', true),
                'category'    => $category,
                'link'        => get_post_meta($post->ID, 'event_link', true),
                'excerpt'     => $post->post_content,
                'permalink'   => get_permalink($post->ID),
                'image'       => get_the_post_thumbnail_url($post->ID, 'full')
            ];
        }

        $response = new WP_REST_Response([
            'status' => 'success',
            'events' => $events
        ], 200);

        return $response;
    }

}