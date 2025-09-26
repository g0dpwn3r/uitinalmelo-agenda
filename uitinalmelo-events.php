<?php
/**
 * Plugin Name: Uit in Almelo – Events (Scraper + JS)
 * Description: Importeer en toon evenementen rechtstreeks vanaf uitinalmelo.nl. Inclusief REST API en JS-rendering. Uitbreidbaar met extra functies.
 * Version: 1.3.0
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
        add_action('manage_' . self::CPT . '_posts_custom_column', [$this, 'render_event_columns'], 10, 2);
        
        // Cronjob voor scraping
        add_action(self::CRON_HOOK, [$this, 'run_scrape']);
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time(), 'hourly', self::CRON_HOOK);
        }
        // Cronjob voor het verwijderen van oude evenementen (30 dagen oud)
        add_action('uitinalmelo_daily_cleanup', [$this, 'delete_old_events_cron']);
        if (!wp_next_scheduled('uitinalmelo_daily_cleanup')) {
            wp_schedule_event(time(), 'daily', 'uitinalmelo_daily_cleanup');
        }

        // API
        add_action('rest_api_init', [$this, 'start_output_buffer']);
        add_action('rest_post_dispatch', [$this, 'end_output_buffer'], 10, 2);
        new UitInAlmelo_Events_API();

        // Extra functies
        add_action('before_delete_post', [$this, 'delete_associated_media_on_post_delete']);

        // Admin-menu en acties toevoegen
        add_action('admin_menu', [$this, 'add_admin_menu']);
        add_action('admin_post_uitinalmelo_scrape_events', [$this, 'handle_manual_scrape']);
        add_action('admin_post_uitinalmelo_delete_all_events', [$this, 'handle_delete_all_events']);
    }

    public function register_post_type_and_taxonomy() {
        $labels = [
            'name'                  => _x('Evenementen', 'Post Type General Name', 'uitinalmelo'),
            'singular_name'         => _x('Evenement', 'Post Type Singular Name', 'uitinalmelo'),
            'menu_name'             => __('Evenementen', 'uitinalmelo'),
            'name_admin_bar'        => __('Evenement', 'uitinalmelo'),
            'add_new'               => __('Nieuw toevoegen', 'uitinalmelo'),
            'add_new_item'          => __('Nieuw evenement toevoegen', 'uitinalmelo'),
            'new_item'              => __('Nieuw evenement', 'uitinalmelo'),
            'edit_item'             => __('Evenement bewerken', 'uitinalmelo'),
            'view_item'             => __('Bekijk evenement', 'uitinalmelo'),
            'all_items'             => __('Alle evenementen', 'uitinalmelo'),
            'search_items'          => __('Zoek evenementen', 'uitinalmelo'),
            'parent_item_colon'     => __('Ouder evenement:', 'uitinalmelo'),
            'not_found'             => __('Geen evenementen gevonden.', 'uitinalmelo'),
            'not_found_in_trash'    => __('Geen evenementen gevonden in de prullenbak.', 'uitinalmelo'),
            'archives'              => __('Evenementenarchieven', 'uitinalmelo'),
            'attributes'            => __('Evenementattributen', 'uitinalmelo'),
        ];
        $args = [
            'labels'              => $labels,
            'public'              => true,
            'has_archive'         => true,
            'rewrite'             => ['slug' => 'evenementen'],
            'supports'            => ['title', 'editor', 'thumbnail'],
            'taxonomies'          => [self::TAXONOMY],
            'menu_icon'           => 'dashicons-calendar-alt',
            'show_in_rest'        => true,
        ];
        register_post_type(self::CPT, $args);

        // Registreer de aangepaste taxonomie voor categorieën
        $labels = [
            'name'                       => _x('Categorieën', 'Taxonomy General Name', 'uitinalmelo'),
            'singular_name'              => _x('Categorie', 'Taxonomy Singular Name', 'uitinalmelo'),
            'menu_name'                  => __('Categorieën', 'uitinalmelo'),
            'all_items'                  => __('Alle categorieën', 'uitinalmelo'),
            'parent_item'                => __('Ouder categorie', 'uitinalmelo'),
            'parent_item_colon'          => __('Ouder categorie:', 'uitinalmelo'),
            'new_item_name'              => __('Nieuwe categorienaam', 'uitinalmelo'),
            'add_new_item'               => __('Nieuwe categorie toevoegen', 'uitinalmelo'),
            'edit_item'                  => __('Categorie bewerken', 'uitinalmelo'),
            'update_item'                => __('Categorie bijwerken', 'uitinalmelo'),
            'view_item'                  => __('Bekijk categorie', 'uitinalmelo'),
            'separate_items_with_commas' => __('Scheid categorieën met komma\'s', 'uitinalmelo'),
            'add_or_remove_items'        => __('Categorieën toevoegen of verwijderen', 'uitinalmelo'),
            'choose_from_most_used'      => __('Kies uit de meest gebruikte', 'uitinalmelo'),
            'popular_items'              => __('Populaire categorieën', 'uitinalmelo'),
            'search_items'               => __('Zoek categorieën', 'uitinalmelo'),
            'not_found'                  => __('Geen categorieën gevonden', 'uitinalmelo'),
            'no_terms'                   => __('Geen categorieën', 'uitinalmelo'),
            'items_list'                 => __('Lijst met categorieën', 'uitinalmelo'),
            'items_list_navigation'      => __('Navigatie van categorieën', 'uitinalmelo'),
        ];
        $args = [
            'labels'             => $labels,
            'hierarchical'       => true,
            'public'             => true,
            'show_ui'            => true,
            'show_admin_column'  => true,
            'show_in_nav_menus'  => true,
            'show_tagcloud'      => true,
            'show_in_rest'       => true,
        ];
        register_taxonomy(self::TAXONOMY, [self::CPT], $args);
    }

         /**
     * Laad de front-end assets (CSS en JS).
     *
     * Deze functie is aangepast om het script in de juiste map te vinden.
     */


    
    public function scrape_events_from_cron() {
        $scraper = new UitInAlmelo_Events_Scraper();
        $count = $scraper->scrape_events();
        error_log('[Scraper] Cronjob voltooid. ' . $count . ' evenementen verwerkt.');
    }


    // TOEGEVOEGD: Functie om alle evenementen te verwijderen
    private function delete_all_events()
    {
        $args = [
            'post_type' => self::CPT,
            'posts_per_page' => -1,
            'fields' => 'ids',
        ];
        $posts_to_delete = get_posts($args);
        $count = count($posts_to_delete);
        foreach ($posts_to_delete as $post_id) {
            // Get all attachments for the post
            $attachments = get_attached_media('image', $post_id);
            foreach ($attachments as $attachment) {
                wp_delete_attachment($attachment->ID, true);
                error_log('[Cleanup] Deleted attachment ' . $attachment->ID . ' for post ' . $post_id);
            }
            wp_delete_post($post_id, true);
        }
        return $count;
    }

    public function delete_associated_media_on_post_delete($post_id) {
        // Controleer of de post die verwijderd wordt van ons custom post type is
        if (get_post_type($post_id) === self::CPT) {
            // Haal de ID van de uitgelichte afbeelding op
            $thumbnail_id = get_post_thumbnail_id($post_id);

            // Als er een afbeelding bestaat, verwijder deze dan permanent
            if (!empty($thumbnail_id)) {
                wp_delete_attachment($thumbnail_id, true);
            }
        }
    }

    // TOEGEVOEGD: Functie om de scraper handmatig uit te voeren
    public function update_events()
    {
        $scraper = new UitInAlmelo_Events_Scraper();
        $scraper->scrape_events();  
    }
    
    public function enqueue_front_assets() {
        // Enqueue het CSS-bestand vanuit de 'assets/css' map.
        wp_enqueue_style(
            'uitinalmelo-events-css',
            plugins_url('assets/css/uitinalmelo-events.css', __FILE__),
            [],
            filemtime(plugin_dir_path(__FILE__) . 'assets/css/uitinalmelo-events.css')
        );

        wp_enqueue_style(
            'uitinalmelo-frontend-css',
            plugins_url('assets/css/frontend-style.css', __FILE__),
            [],
            filemtime(plugin_dir_path(__FILE__) . 'assets/css/frontend-style.css')
        );

        wp_enqueue_style(
            'uitinalmelo-admin-css',
            plugins_url('assets/css/admin-style.css', __FILE__),
            [],
            filemtime(plugin_dir_path(__FILE__) . 'assets/css/admin-style.css')
        );

        // Enqueue het JavaScript-bestand vanuit de 'assets/js' map.
        wp_enqueue_script(
            'uitinalmelo-events-js',
            plugins_url('assets/js/uitinalmelo-events.js', __FILE__),
            ['jquery'],
            filemtime(plugin_dir_path(__FILE__) . 'assets/js/uitinalmelo-events.js'),
            true
        );

        // Zend configuratie door naar JavaScript
        wp_localize_script('uitinalmelo-events-js', 'UitinalmeloConfig', [
            'endpoint' => esc_url_raw(get_rest_url(null, 'uitinalmelo/v1/events')),
            'nonce'    => wp_create_nonce('wp_rest'),
            'limit'    => 12
        ]);
    }
    public function shortcode_events($atts) {
        $atts = shortcode_atts([
            'limit' => 12,
            'show_filters' => 'true',
            'show_load_more' => 'true',
        ], $atts, 'uitinalmelo_events');

        $show_filters = filter_var($atts['show_filters'], FILTER_VALIDATE_BOOLEAN);
        $show_load_more = filter_var($atts['show_load_more'], FILTER_VALIDATE_BOOLEAN);

        ob_start();
        ?>
        <div class="uitinalmelo-events" data-limit="<?php echo esc_attr($atts['limit']); ?>" data-show-load-more="<?php echo $show_load_more ? 'true' : 'false'; ?>">
            <?php if ($show_filters): ?>
            <div class="uitinalmelo-events__filters">
                <input type="text" id="uitinalmelo-search" placeholder="Zoek evenementen...">
                <input type="date" id="uitinalmelo-date-from">
                <input type="date" id="uitinalmelo-date-to">
                <select id="uitinalmelo-category">
                    <option value="">Alle categorieën</option>
                    <?php
                    $categories = get_terms([
                        'taxonomy'   => self::TAXONOMY,
                        'hide_empty' => false,
                    ]);
                    foreach ($categories as $category) {
                        echo '<option value="' . esc_attr($category->slug) . '">' . esc_html($category->name) . '</option>';
                    }
                    ?>
                </select>
            </div>
            <?php endif; ?>
            <div class="uitinalmelo-events__loading">Laden...</div>
            <div class="uitinalmelo-events__list"></div>
            <?php if ($show_load_more): ?>
            <button class="uitinalmelo-events__load-more-btn">Toon meer</button>
            <?php endif; ?>
        </div>
        <?php
        return ob_get_clean();
    }

    public function add_event_columns($columns) {
        $columns = [
            'cb'          => '<input type="checkbox" />',
            'thumbnail'   => __('Afbeelding', 'uitinalmelo'),
            'title'       => __('Titel', 'uitinalmelo'),
            'event_date'  => __('Datum', 'uitinalmelo'),
            'event_time'  => __('Tijd', 'uitinalmelo'),
            'event_location' => __('Locatie', 'uitinalmelo'),
            'event_category' => __('Categorie', 'uitinalmelo'),
            'date'        => __('Publicatiedatum', 'uitinalmelo'),
        ];
        return $columns;
    }

    public function render_event_columns($column, $post_id) {
        switch ($column) {
            case 'thumbnail':
                echo get_the_post_thumbnail($post_id, 'thumbnail');
                break;
            case 'event_date':
                $start_date = get_post_meta($post_id, 'event_start_date', true);
                $end_date = get_post_meta($post_id, 'event_end_date', true);
                if ($start_date) {
                    echo date('d-m-Y', strtotime($start_date));
                    if ($end_date && $end_date !== $start_date) {
                        echo ' t/m ' . date('d-m-Y', strtotime($end_date));
                    }
                }
                break;
            case 'event_time':
                echo get_post_meta($post_id, 'event_time', true);
                break;
            case 'event_location':
                echo get_post_meta($post_id, 'event_location', true);
                break;
            case 'event_category':
                $terms = get_the_terms($post_id, self::TAXONOMY);
                if ($terms && !is_wp_error($terms)) {
                    $categories = [];
                    foreach ($terms as $term) {
                        $categories[] = $term->name;
                    }
                    echo implode(', ', $categories);
                } else {
                    echo '—';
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
        if (!current_user_can('manage_options')) {
            wp_die('U heeft geen toestemming om dit te doen.');
        }

        // Check if plugin is active
        if (!is_plugin_active('almelokaal-events-plugin/uitinalmelo-events.php')) {
            wp_die('Plugin is gedeactiveerd. Scrapen is niet mogelijk.');
        }

        check_admin_referer('uitinalmelo_scrape_events', 'uitinalmelo_scrape_nonce');

        // Oorspronkelijke, foutieve code: UitInAlmelo_Events_Scraper::scrape_events();
        // Opgeloste code: Maak een instantie en roep de methode aan.
        $scraper = new UitInAlmelo_Events_Scraper();
        $scraped_count = $scraper->scrape_events();

        if ($scraped_count > 0) {
            $message = urlencode("Scrapen voltooid. " . $scraped_count . " evenementen bijgewerkt.");
        } else {
            $message = urlencode("Scrapen voltooid, maar geen nieuwe evenementen gevonden.");
        }
        
        $redirect_url = add_query_arg('uitinalmelo_scraper_message', $message, admin_url('index.php'));
        wp_redirect($redirect_url);
        exit;
    }

     public function handle_delete_all_events() {
         check_admin_referer('uitinalmelo_delete_all_events', 'uitinalmelo_delete_nonce');
         $this->delete_all_events();
         wp_redirect(admin_url('edit.php?post_type=' . self::CPT . '&page=uitinalmelo-scraper&message=deleted'));
         exit;
     }

    public function run_scrape() {
        // Zorgt ervoor dat de cronjob op de juiste manier wordt aangeroepen
        $scraper = new UitInAlmelo_Events_Scraper();
        $scraper->scrape_events();
    }
    
    // NIEUWE FUNCTIE: Oude evenementen verwijderen
    public function delete_old_events_cron() {
        $scraper = new UitInAlmelo_Events_Scraper();
        $scraper->delete_old_events();
        error_log('[Scraper] Oude evenementen zijn permanent verwijderd.');
    }
    
    public function manage_event_columns($column, $post_id) {
        switch ($column) {
            case 'event_date':
                $start_date = get_post_meta($post_id, 'event_start_date', true);
                $end_date = get_post_meta($post_id, 'event_end_date', true);
                if ($start_date) {
                    echo date('d-m-Y', strtotime($start_date));
                    if ($end_date && $end_date !== $start_date) {
                        echo ' t/m ' . date('d-m-Y', strtotime($end_date));
                    }
                }
                break;
            case 'event_location':
                echo esc_html(get_post_meta($post_id, 'event_location', true));
                break;
        }
    }

     // TOEGEVOEGD: Start output buffering om te voorkomen dat andere plugins of thema's de JSON-uitvoer verstoren
    public function start_output_buffer() {
        ob_start();
    }

    // TOEGEVOEGD: Sluit de output buffer en verwijder de inhoud
    public function end_output_buffer($result, $server) {
        if (ob_get_level() > 0) {
            ob_end_clean();
        }
        return $result;
    }
}

$uitinalmelo_events_plugin = new UitInAlmelo_Events_Plugin();

register_activation_hook(__FILE__, 'uitinalmelo_activation_hook');
function uitinalmelo_activation_hook() {
    $plugin = new UitInAlmelo_Events_Plugin();
    $plugin->register_post_type_and_taxonomy();
    flush_rewrite_rules();
}

register_deactivation_hook(__FILE__, 'uitinalmelo_deactivation_hook');
function uitinalmelo_deactivation_hook() {
    error_log('[Plugin Deactivation] Starting cleanup...');
    // Verwijder de geplande cronjobs
    $timestamp = wp_next_scheduled('uitinalmelo_hourly_scrape');
    if ($timestamp) {
        wp_unschedule_event($timestamp, 'uitinalmelo_hourly_scrape');
        error_log('[Plugin Deactivation] Unscheduled hourly cron');
    }
    $timestamp_daily = wp_next_scheduled('uitinalmelo_daily_cleanup');
    if ($timestamp_daily) {
        wp_unschedule_event($timestamp_daily, 'uitinalmelo_daily_cleanup');
        error_log('[Plugin Deactivation] Unscheduled daily cron');
    }

    // Verwijder alle evenementen en hun afbeeldingen
    $args = [
        'post_type' => 'uitinalmelo_event',
        'posts_per_page' => -1,
        'fields' => 'ids',
    ];
    $posts_to_delete = get_posts($args);
    error_log('[Plugin Deactivation] Found ' . count($posts_to_delete) . ' events to delete');
    foreach ($posts_to_delete as $post_id) {
        // Get all attachments for the post
        $attachments = get_attached_media('image', $post_id);
        foreach ($attachments as $attachment) {
            wp_delete_attachment($attachment->ID, true);
            error_log('[Plugin Deactivation] Deleted attachment ' . $attachment->ID . ' for post ' . $post_id);
        }
        wp_delete_post($post_id, true);
        error_log('[Plugin Deactivation] Deleted post ' . $post_id);
    }
    error_log('[Plugin Deactivation] Cleanup completed');
    flush_rewrite_rules();
}

// Toon admin notificatie na handmatige scrape
add_action('admin_notices', function() {
    if (isset($_GET['uitinalmelo_scraper_message'])) {
        $message = esc_html($_GET['uitinalmelo_scraper_message']);
        echo '<div class="notice notice-success is-dismissible"><p>' . $message . '</p></div>';
    }
});
