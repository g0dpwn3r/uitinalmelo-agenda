<?php
/**
 * Plugin Name: Uit in Almelo – Events (Scraper + JS)
 * Description: Importeer en toon evenementen rechtstreeks vanaf uitinalmelo.nl. Inclusief REST API en JS-rendering. Uitbreidbaar met extra functies.
 * Version: 1.2.0
 * Author: Carlon van Spijker
 * Text Domain: uitinalmelo
 */

if (!defined('ABSPATH')) {
    exit;
}

// Includes laden
require_once plugin_dir_path(__FILE__) . 'includes/scraper.php';
require_once plugin_dir_path(__FILE__) . 'includes/api.php';

class UitInAlmelo_Events_Plugin {
    const CPT = 'uitinalmelo_event';
    const TAXONOMY = 'event_category';
    const CRON_HOOK = 'uitinalmelo_hourly_scrape';

    public function __construct() {
        // CPT en Taxonomie
        add_action('init', [$this, 'register_post_type_and_taxonomy']);

        // Shortcode
        add_shortcode('uitinalmelo_events', [$this, 'shortcode_events']);

        // Assets
        add_action('wp_enqueue_scripts', [$this, 'enqueue_front_assets']);

        // Admin kolommen
        add_filter('manage_edit-' . self::CPT . '_columns', [$this, 'add_event_columns']);
        add_action('manage_' . self::CPT . '_posts_custom_column', [$this, 'display_event_columns'], 10, 2);

        // Admin pagina
        add_action('admin_menu', [$this, 'add_admin_menu']);
        add_action('admin_post_uitinalmelo_scrape_events', [$this, 'handle_manual_scrape']);
        add_action('admin_post_uitinalmelo_delete_all_events', [$this, 'handle_delete_all_events']);

        // Cron Job
        add_action(self::CRON_HOOK, [UitInAlmelo_Events_Scraper::class, 'scrape_events']);

        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time(), 'hourly', self::CRON_HOOK);
        }
    }

    public function __destruct() {
        if (wp_next_scheduled(self::CRON_HOOK)) {
            wp_clear_scheduled_hook(self::CRON_HOOK);
        }
    }

    public function register_post_type_and_taxonomy() {
        register_post_type(self::CPT, [
            'labels' => [
                'name' => 'Evenementen',
                'singular_name' => 'Evenement',
                'add_new_item' => 'Nieuw evenement toevoegen',
                'edit_item' => 'Evenement bewerken',
                'new_item' => 'Nieuw evenement',
                'view_item' => 'Bekijk evenement',
                'search_items' => 'Zoek evenementen',
                'not_found' => 'Geen evenementen gevonden',
                'not_found_in_trash' => 'Geen evenementen in prullenbak gevonden',
            ],
            'public' => true,
            'has_archive' => true,
            'rewrite' => ['slug' => 'agenda'],
            'supports' => ['title', 'editor', 'thumbnail'],
            'show_in_rest' => true,
            'menu_icon' => 'dashicons-calendar',
        ]);

        register_taxonomy(self::TAXONOMY, self::CPT, [
            'labels' => [
                'name' => 'Evenement Categorieën',
                'singular_name' => 'Categorie',
                'all_items' => 'Alle Categorieën',
                'edit_item' => 'Bewerk Categorie',
                'update_item' => 'Update Categorie',
                'add_new_item' => 'Nieuwe Categorie toevoegen',
                'new_item_name' => 'Naam nieuwe Categorie',
                'menu_name' => 'Categorieën',
            ],
            'hierarchical' => true,
            'show_ui' => true,
            'show_in_rest' => true,
            'show_admin_column' => true,
            'rewrite' => ['slug' => 'event-category'],
        ]);
    }

    public function shortcode_events($atts) {
        ob_start();
        $cats = get_terms(['taxonomy' => self::TAXONOMY, 'hide_empty' => false]);
        ?>
        <div class="uitinalmelo-events">
            <div class="uitinalmelo-events__filters">
                <input type="text" id="uitinalmelo-search" placeholder="Zoek evenementen...">
                <select id="uitinalmelo-category">
                    <option value="">Alle categorieën</option>
                    <?php foreach ($cats as $cat) : ?>
                        <option value="<?php echo esc_attr($cat->slug); ?>"><?php echo esc_html($cat->name); ?></option>
                    <?php endforeach; ?>
                </select>
                <input type="date" id="uitinalmelo-date-from" title="Datum van">
                <input type="date" id="uitinalmelo-date-to" title="Datum tot">
            </div>
            <div class="uitinalmelo-events__loading">Laden...</div>
            <div class="uitinalmelo-events__list"></div>
        </div>
        <?php
        return ob_get_clean();
    }

    public function enqueue_front_assets() {
        wp_enqueue_style('uitinalmelo-css', plugin_dir_url(__FILE__) . 'assets/css/uitinalmelo-events.css', [], '1.0.0');
        wp_enqueue_script('uitinalmelo-js', plugin_dir_url(__FILE__) . 'assets/js/uitinalmelo-events.js', ['jquery'], '1.0.0', true);

        $api_url = get_rest_url(null, UitInAlmelo_Events_API::REST_NAMESPACE . UitInAlmelo_Events_API::REST_ROUTE_EVENTS);

        wp_localize_script('uitinalmelo-js', 'UitinalmeloConfig', [
            'endpoint' => $api_url,
            'nonce' => wp_create_nonce('wp_rest'),
            'limit' => 500,
        ]);
    }

    public function add_event_columns($columns) {
        unset($columns['date']);
        $columns['event_date'] = 'Datum';
        $columns['event_location'] = 'Locatie';
        $columns['event_category'] = 'Categorie';
        return $columns;
    }

    public function display_event_columns($column, $post_id) {
        switch ($column) {
            case 'event_date':
                echo esc_html(get_post_meta($post_id, 'event_start_date', true));
                break;
            case 'event_location':
                echo esc_html(get_post_meta($post_id, 'event_location', true));
                break;
            case 'event_category':
                $terms = get_the_terms($post_id, self::TAXONOMY);
                if (!empty($terms)) {
                    $term_names = array_map(function($term) {
                        return esc_html($term->name);
                    }, $terms);
                    echo implode(', ', $term_names);
                } else {
                    echo 'Geen';
                }
                break;
        }
    }

    public function add_admin_menu() {
        add_submenu_page(
            'edit.php?post_type=' . self::CPT,
            'Uit in Almelo Scraper',
            'Scraper Opties',
            'manage_options',
            'uitinalmelo-scraper',
            [$this, 'render_admin_page']
        );
    }

    public function render_admin_page() {
        ?>
        <div class="wrap">
            <h1>Uit in Almelo Scraper Opties</h1>
            <hr>
            <div class="card" style="max-width: 600px;">
                <h2>Evenementen Handmatig Scrapen</h2>
                <p>Klik op de knop om de evenementen onmiddellijk te scrapen. Dit kan enkele seconden tot minuten duren, afhankelijk van het aantal evenementen. Dit is een gefaseerde scrape.</p>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="uitinalmelo_scrape_events">
                    <?php wp_nonce_field('uitinalmelo_scrape_events', 'uitinalmelo_scrape_nonce'); ?>
                    <input type="submit" name="submit" class="button button-primary" value="Start Scraper">
                </form>
            </div>
            <div class="card" style="max-width: 600px; margin-top: 20px;">
                <h2>Alles Verwijderen</h2>
                <p>Dit verwijdert permanent alle evenementen en de bijbehorende afbeeldingen. Dit kan niet ongedaan worden gemaakt.</p>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" onsubmit="return confirm('Weet je zeker dat je ALLE evenementen en hun afbeeldingen permanent wilt verwijderen?');">
                    <input type="hidden" name="action" value="uitinalmelo_delete_all_events">
                    <?php wp_nonce_field('uitinalmelo_delete_all_events', 'uitinalmelo_delete_nonce'); ?>
                    <input type="submit" name="submit" class="button button-danger" style="background: #d63638; border-color: #d63638; color: white;" value="Verwijder Alles">
                </form>
            </div>
        </div>
        <?php
    }

    public function handle_manual_scrape() {
        check_admin_referer('uitinalmelo_scrape_events', 'uitinalmelo_scrape_nonce');
        UitInAlmelo_Events_Scraper::scrape_events();
        wp_redirect(admin_url('edit.php?post_type=' . self::CPT . '&page=uitinalmelo-scraper&message=scraped'));
        exit;
    }

    public function handle_delete_all_events() {
        check_admin_referer('uitinalmelo_delete_all_events', 'uitinalmelo_delete_nonce');
        $this->delete_all_events_data();
        wp_redirect(admin_url('edit.php?post_type=' . self::CPT . '&page=uitinalmelo-scraper&message=deleted'));
        exit;
    }

    // Aangepast van 'private' naar 'public'
    public function delete_all_events_data() {
        $events = new WP_Query([
            'post_type' => self::CPT,
            'posts_per_page' => -1,
            'fields' => 'ids',
        ]);

        if ($events->have_posts()) {
            foreach ($events->posts as $post_id) {
                // Verwijder de featured image
                $thumbnail_id = get_post_thumbnail_id($post_id);
                if ($thumbnail_id) {
                    wp_delete_attachment($thumbnail_id, true);
                }
                // Verwijder het evenement zelf
                wp_delete_post($post_id, true);
            }
            error_log('[Scraper] Alle evenementen zijn permanent verwijderd.');
        }
    }
}

$uitinalmelo_events_plugin = new UitInAlmelo_Events_Plugin();

// Activatiefunctie
register_activation_hook(__FILE__, 'uitinalmelo_activation_hook');
function uitinalmelo_activation_hook() {
    $plugin = new UitInAlmelo_Events_Plugin();
    $plugin->register_post_type_and_taxonomy();
    flush_rewrite_rules();
}

// Deactivatiefunctie voor opruimen
register_deactivation_hook(__FILE__, 'uitinalmelo_deactivation_hook');
function uitinalmelo_deactivation_hook() {
    $plugin = new UitInAlmelo_Events_Plugin();
    $plugin->delete_all_events_data();
    wp_clear_scheduled_hook(UitInAlmelo_Events_Plugin::CRON_HOOK);
    flush_rewrite_rules();
}