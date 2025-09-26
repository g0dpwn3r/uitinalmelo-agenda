<?php
// Meta box toevoegen
add_action('init', function() {
    if (wp_next_scheduled('uitinalmelo_hourly_scrape')) {
        error_log('Cron still scheduled');
    } else {
        error_log('Cron unscheduled');
    }
});
function event_location_meta_box() {
    add_meta_box(
        'event_location_box',
        'Evenement Locatie',
        'event_location_meta_box_callback',
        'uitinalmelo_event', // vervang 'event' door je CPT slug
        'normal',
        'high'
    );
}
add_action('add_meta_boxes', 'event_location_meta_box');

// Callback om veld te tonen
function event_location_meta_box_callback($post) {
    wp_nonce_field('save_event_location', 'event_location_nonce');
    $value = get_post_meta($post->ID, 'event_location', true);
    echo '<label for="event_location_field">Locatie:</label>';
    echo '<input type="text" id="event_location_field" name="event_location_field" value="' . esc_attr($value) . '" style="width:100%">';
}

// Opslaan van de waarde
function save_event_location_meta($post_id) {
    if (!isset($_POST['event_location_nonce']) ||
        !wp_verify_nonce($_POST['event_location_nonce'], 'save_event_location')) {
        return;
    }
    if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
    if (!current_user_can('edit_post', $post_id)) return;

    if (isset($_POST['event_location_field'])) {
        update_post_meta($post_id, 'event_location', sanitize_text_field($_POST['event_location_field']));
    }
}
add_action('save_post', 'save_event_location_meta');
