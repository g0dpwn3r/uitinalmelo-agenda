<?php
// includes/scraper-fixed.php

if (!defined('ABSPATH')) {
    exit;
}

class UitInAlmelo_Events_Scraper {
    private static $date_cache = [];

    /**
     * Start het scrape-proces. Haalt evenementen op van meerdere overzichtspagina's en verwerkt ze.
     *
     * @return int Het aantal succesvol gescrapte en opgeslagen evenementen.
     */
    public function scrape_events() {
        error_log('[Scraper] Starten met scrapen van uitinalmelo.nl...');
        $base_url = 'https://www.uitinalmelo.nl';
        $scraped_count = 0;
        $page = 1;

        // Loop door de paginering
        while (true) {
            $list_page_url = $base_url . '/uitagenda/all/' . ($page > 1 ? '?p=' . $page : '');
            error_log('[Scraper Debug] Ophalen van overzichtspagina: ' . $list_page_url);
            $content = self::fetch_url($list_page_url);

            if (!$content) {
                error_log('[Scraper] Geen content ontvangen, stoppen met scrapen.');
                break;
            }

            $dom = new DOMDocument();
            libxml_use_internal_errors(true);
            $dom->loadHTML('<?xml encoding="utf-8"?>' . $content);
            libxml_clear_errors();
            $xpath = new DOMXPath($dom);

            // Zoek naar evenementen op de overzichtspagina
            $event_nodes = $xpath->query('//article[contains(@class, "calendarbox")]');

            // Als er geen evenementen op deze pagina zijn, is het einde van de paginering bereikt
            if ($event_nodes->length === 0) {
                error_log('[Scraper Debug] Geen evenementen gevonden op pagina ' . $page . ', stoppen.');
                break;
            }

            foreach ($event_nodes as $node) {
                $link_node = $xpath->query('.//a[contains(@class, "box")]/@href', $node);
                $type_node = $xpath->query('.//em[contains(@class, "typelabel")]', $node);
                $date_node = $xpath->query('.//li[contains(@class, "date")]/time/@datetime', $node);
                $time_node = $xpath->query('.//li[contains(@class, "starttime")]', $node);

                if ($link_node->length > 0) {
                    $url = $base_url . $link_node->item(0)->nodeValue;
                    $type = $type_node->length > 0 ? trim($type_node->item(0)->nodeValue) : '';
                    $overview_date = $date_node->length > 0 ? $date_node->item(0)->nodeValue : '';
                    $overview_time = $time_node->length > 0 ? trim(strip_tags($time_node->item(0)->nodeValue)) : '';

                    error_log('[Scraper] Scrapen van detailpagina: ' . $url);
                    $event_data = $this->scrape_single_event($url, $type, $overview_date, $overview_time);

                    if ($event_data && $this->store_event_data($event_data)) {
                        $scraped_count++;
                    }
                }
            }
            $page++;
        }

        $this->delete_old_events();
        error_log('[Scraper] Klaar met scrapen. ' . $scraped_count . ' evenementen verwerkt.');

        return $scraped_count;
    }

    /**
     * Scrape een enkele evenementenpagina en haal alle details op.
      *
      * @param string $url De URL van de detailpagina.
      * @param string $event_type De categorie van het evenement (geëxtraheerd van de overzichtspagina).
      * @param string $overview_date De datum van de overzichtspagina.
      * @param string $overview_time De tijd van de overzichtspagina.
      * @return array|null De evenementgegevens of null als het scrapen mislukt.
      */
     private function scrape_single_event($url, $event_type = '', $overview_date = '', $overview_time = '') {
        $html = self::fetch_url($url);
        if (!$html) {
            return null;
        }

        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?>' . $html);
        libxml_clear_errors();
        $xpath = new DOMXPath($dom);

        // Titel
        $title_node = $xpath->query('//h1[contains(@class, "t1")]');
        $title = $title_node->length > 0 ? trim($title_node->item(0)->nodeValue) : '';

        // Beschrijving (Lead + Markdown)
        $lead_node = $xpath->query('//div[contains(@class, "lead")]');
        $markdown_node = $xpath->query('//div[contains(@class, "markdown")]');
        $description = '';
        if ($lead_node->length > 0) {
            $description .= trim(strip_tags($lead_node->item(0)->nodeValue));
        }
        if ($markdown_node->length > 0) {
            $description .= ' ' . trim(strip_tags($markdown_node->item(0)->nodeValue, '<h1><h2><h3><h4><h5><h6><p><a><ul><ol><li><strong><em><br>'));
        }

        // Datum en Tijd
        $date_range_node = $xpath->query('//div[contains(@class, "prices")]/h3[text()="Wanneer"]/following-sibling::div/strong');
        $date_range_string = $date_range_node->length > 0 ? trim($date_range_node->item(0)->nodeValue) : '';
        $start_date = '';
        $end_date = '';

        // Als geen datum in detail, gebruik van overzicht
        if (empty($date_range_string) && !empty($overview_date)) {
            $start_date = date('Y-m-d', strtotime($overview_date));
            $end_date = $start_date;
            error_log('[Scraper Debug] Datum uit overzicht gebruikt: ' . $overview_date . ' -> ' . $start_date);
        } else {
            if (isset(self::$date_cache[$date_range_string])) {
                $start_date = self::$date_cache[$date_range_string]['start_date'];
                $end_date = self::$date_cache[$date_range_string]['end_date'];
                error_log('[Scraper Debug] Datum uit cache gehaald voor: ' . $date_range_string);
            } else {
                $start_date = self::parse_event_date($date_range_string);
                $end_date = $start_date; // Standaard gelijk aan startdatum
                if (preg_match('/(tot en met|-|t\/m)/i', $date_range_string)) {
                    $parts = preg_split('/(tot en met|-|t\/m)/i', $date_range_string);
                    if (count($parts) == 2) {
                        $end_date_parsed = self::parse_event_date(trim($parts[1]));
                        if ($end_date_parsed) {
                            $end_date = $end_date_parsed;
                        }
                    }
                }
                self::$date_cache[$date_range_string] = [
                    'start_date' => $start_date,
                    'end_date'   => $end_date
                ];
                error_log('[Scraper Debug] Datum geparsed en in cache opgeslagen voor: ' . $date_range_string);
            }
        }

        // Tijd
        $times = [];
        $time_nodes = $xpath->query('//div[contains(@class, "prices")]/h3[text()="Wanneer"]/following-sibling::div/ul/li');
        foreach ($time_nodes as $node) {
            $times[] = trim(strip_tags($node->nodeValue));
        }
        $time_string = implode('; ', $times);

        // Als geen tijd in detail, gebruik van overzicht
        if (empty($time_string) && !empty($overview_time)) {
            $time_string = $overview_time;
            error_log('[Scraper Debug] Tijd uit overzicht gebruikt: ' . $overview_time);
        }

        // Locatie en Adres
        $location_node = $xpath->query('//div[contains(@class, "contactbox")]//div[contains(@class, "adddress")]');
        $location = '';
        if ($location_node->length > 0) {
            $location = self::extract_location($dom->saveHTML($location_node->item(0)));
        }

        // Afbeelding
        $image = '';
        $picture_nodes = $xpath->query('//picture/source[@data-srcset or @srcset]');
        if ($picture_nodes->length > 0) {
            foreach ($picture_nodes as $node) {
                $srcset = $node->getAttribute('data-srcset') ?: $node->getAttribute('srcset');
                if (strpos($srcset, 'C1000X') !== false || strpos($srcset, 'C800X800') !== false) {
                    $image = strtok($srcset, ' ');
                    break;
                }
            }
        }

        // Fallback to <img> tag if no picture source found
        if (empty($image)) {
            $img_nodes = $xpath->query('//img[@data-src or @src]');
            if ($img_nodes->length > 0) {
                $img_src = $img_nodes->item(0)->getAttribute('data-src') ?: $img_nodes->item(0)->getAttribute('src');
                if ($img_src) {
                    $image = $img_src;
                }
            }
        }
        
        // Link van de website
        $link_node = $xpath->query('//ul[contains(@class, "quickcontact")]//a[contains(text(), "Bezoek de website")]/@href');
        $external_link = $link_node->length > 0 ? $link_node->item(0)->nodeValue : $url;
        
        // Prijs
        $price_node = $xpath->query('//div[contains(@class, "prices")]/h3[text()="Prijzen"]/following-sibling::dl/dd');
        $price = $price_node->length > 0 ? trim($price_node->item(0)->nodeValue) : 'Onbekend';

        //Categorie is al meegegeven vanuit de overzichtspagina
        // Indien leeg, proberen te extraheren van de detailpagina
        if (empty($event_type)) {
            $type_node = $xpath->query('//div[contains(@class, "typelabel")]/em');
            if ($type_node->length > 0) {
                $event_type = trim($type_node->item(0)->nodeValue);
            }
        }
        $event_data = [
            'title'      => html_entity_decode($title),
            'link'       => esc_url_raw($external_link),
            'start_date' => $start_date,
            'end_date'   => $end_date,
            'time'       => $time_string,
            'location'   => html_entity_decode($location),
            'type'       => html_entity_decode($event_type),
            'excerpt'    => wp_trim_words($description, 55, '...'),
            'content'    => $description,
            'image'      => $image,
            'category'   => html_entity_decode($event_type),
            'price'      => html_entity_decode($price),
        ];
        
        error_log('[Scraper Debug] Evenement gegevens verwerkt: ' . print_r($event_data, true));

        return $event_data;
    }

    /**
     * Haalt de HTML-inhoud op van een opgegeven URL met een geavanceerde User-Agent.
     *
     * @param string $url De URL om op te halen.
     * @return string|false De HTML-inhoud of false bij een fout.
     */
    private static function fetch_url($url) {
        $res = wp_remote_get($url, [
            'timeout' => 60,
            'headers' => [
                'User-Agent'      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/128.0.0.0 Safari/537.36',
                'Accept'          => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/webp,*/*;q=0.8',
                'Accept-Language' => 'nl-NL,nl;q=0.9,en-US;q=0.8,en;q=0.7',
                'Accept-Encoding' => 'gzip, deflate, br',
                'Referer'         => 'https://www.uitinalmelo.nl/',
                'Cookie'          => 'session_id=scraping_session_'.uniqid().'; consent=true; accept_cookies=1',
            ],
        ]);

        if (is_wp_error($res)) {
            error_log('[UitInAlmelo Scraper] Fout bij ophalen URL: ' . $url . ' - ' . $res->get_error_message());
            return false;
        }

        $body = wp_remote_retrieve_body($res);
        $http_code = wp_remote_retrieve_response_code($res);
        error_log('[Scraper Debug] HTTP-status voor ' . $url . ': ' . $http_code);
        
        if ($http_code !== 200 || empty($body)) {
            error_log('[Scraper Debug] Lege of ongeldige response van ' . $url);
            return false;
        }
        
        return $body;
    }

    /**
     * Slaat de evenementgegevens op in de database.
     *
     * @param array $event_data De evenementgegevens.
     * @return bool True als het succesvol is opgeslagen, anders false.
     */
    private function store_event_data($event_data) {
        // Controleer of het evenement al bestaat op basis van de link
        $existing_posts = get_posts([
            'post_type'  => UitInAlmelo_Events_Plugin::CPT,
            'meta_key'   => 'event_link',
            'meta_value' => $event_data['link'],
            'fields'     => 'ids',
        ]);
        
        $post_id = 0;
        if (!empty($existing_posts)) {
            $post_id = $existing_posts[0];
            error_log('[Scraper] Evenement "' . $event_data['title'] . '" bestaat al, bijwerken van post ID: ' . $post_id);
            wp_update_post([
                'ID'           => $post_id,
                'post_title'   => $event_data['title'],
                'post_content' => $event_data['content'],
                'post_excerpt' => $event_data['excerpt'],
            ]);
        } else {
            error_log('[Scraper] Nieuw evenement gevonden, aanmaken van post voor: ' . $event_data['title']);
            $post_id = wp_insert_post([
                'post_title'   => $event_data['title'],
                'post_content' => $event_data['content'],
                'post_status'  => 'publish',
                'post_type'    => UitInAlmelo_Events_Plugin::CPT,
                'post_excerpt' => $event_data['excerpt'],
            ]);
        }

        if (is_wp_error($post_id) || $post_id === 0) {
            error_log('[Scraper] Fout bij het opslaan van het evenement: ' . $event_data['title']);
            return false;
        }

        // Metavelden opslaan
        update_post_meta($post_id, 'event_link', $event_data['link']);
        update_post_meta($post_id, 'event_start_date', $event_data['start_date']);
        update_post_meta($post_id, 'event_end_date', $event_data['end_date']);
        update_post_meta($post_id, 'event_time', $event_data['time']);
        update_post_meta($post_id, 'event_location', $event_data['location']);
        update_post_meta($post_id, 'event_type', $event_data['type']);
        update_post_meta($post_id, 'event_price', $event_data['price']);

        // Afbeelding verwerken
        if (!empty($event_data['image'])) {
            $old_thumbnail = get_post_thumbnail_id($post_id);
            $image_id = $this->handle_image($event_data['image'], $event_data['title'], $post_id);
            if ($image_id) {
                set_post_thumbnail($post_id, $image_id);
                // Verwijder oude afbeelding als er een nieuwe is
                if ($old_thumbnail && $old_thumbnail != $image_id) {
                    wp_delete_attachment($old_thumbnail, true);
                }
            }
        }

        // Categorie toewijzen
        $category_id = term_exists($event_data['type'], UitInAlmelo_Events_Plugin::TAXONOMY);
        if ($category_id === 0 || $category_id === null) {
            $category_id = wp_insert_term($event_data['type'], UitInAlmelo_Events_Plugin::TAXONOMY);
        }
        if (!is_wp_error($category_id)) {
            wp_set_post_terms($post_id, (int)$category_id['term_id'], UitInAlmelo_Events_Plugin::TAXONOMY);
        }
        
        error_log('[Scraper Debug] Evenement "' . $event_data['title'] . '" succesvol opgeslagen/bijgewerkt.');
        return true;
    }

    /**
     * Verwerkt een afbeelding van een URL en slaat deze op als bijlage.
     *
     * @param string $image_url De URL van de afbeelding.
     * @param string $title De titel van het evenement.
     * @param int $parent_post_id De ID van de post waaraan de afbeelding gekoppeld moet worden.
     * @return int|false De ID van de bijlage of false bij een fout.
     */
    private function handle_image($image_url, $title, $parent_post_id) {
        require_once(ABSPATH . 'wp-admin/includes/media.php');
        require_once(ABSPATH . 'wp-admin/includes/file.php');
        require_once(ABSPATH . 'wp-admin/includes/image.php');

        $upload_dir = wp_upload_dir();
        $response = wp_remote_get($image_url, ['timeout' => 30]);
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            error_log('[Scraper] Kon afbeelding niet ophalen: ' . $image_url . ' - ' . (is_wp_error($response) ? $response->get_error_message() : 'HTTP ' . wp_remote_retrieve_response_code($response)));
            return false;
        }

        $image_data = wp_remote_retrieve_body($response);
        if (empty($image_data) || strlen($image_data) < 1000) {
            error_log('[Scraper] Lege of te kleine afbeelding data voor: ' . $image_url);
            return false;
        }

        $filename = basename($image_url);
        if (wp_mkdir_p($upload_dir['path'])) {
            $file = $upload_dir['path'] . '/' . $filename;
        } else {
            $file = $upload_dir['basedir'] . '/' . $filename;
        }

        file_put_contents($file, $image_data);
        
        $wp_filetype = wp_check_filetype($filename, null);
        
        $attachment = [
            'post_mime_type' => $wp_filetype['type'],
            'post_title'     => sanitize_file_name($title),
            'post_content'   => '',
            'post_status'    => 'inherit',
        ];
        
        $attach_id = wp_insert_attachment($attachment, $file, $parent_post_id);
        
        if (is_wp_error($attach_id)) {
            error_log('[Scraper] Fout bij het aanmaken van de bijlage: ' . $attach_id->get_error_message());
            return false;
        }
        
        $attach_data = wp_generate_attachment_metadata($attach_id, $file);
        wp_update_attachment_metadata($attach_id, $attach_data);
        
        return $attach_id;
    }

    private static function set_event_category($post_id, $category) {
        $category_name = trim($category);
        $term = get_term_by('name', $category_name, 'event_category');
        $term_id = 0;
        if ($term && is_object($term)) {
            $term_id = $term->term_id;
        } else if (!$term) {
            $insert_result = wp_insert_term($category_name, 'event_category');
            if (!is_wp_error($insert_result)) {
                $term_id = $insert_result['term_id'];
            }
        }
        if ($term_id) {
            wp_set_post_terms($post_id, [$term_id], 'event_category');
        }
    }

    private static function parse_event_date($date_string) {
        $original_date_string = $date_string;
        $date_string = strtolower(trim($date_string));

        error_log('[Scraper Debug] Parsing datum: ' . $date_string);

        $date_parts = preg_split('/(tot en met|-|t\/m)/i', $date_string);
        $date_string = trim($date_parts[0]);

        if ($date_string === 'vandaag') {
            error_log('[Scraper Debug] Datum herkend als vandaag: ' . current_time('Y-m-d'));
            return current_time('Y-m-d');
        }
        if ($date_string === 'morgen') {
            error_log('[Scraper Debug] Datum herkend als morgen: ' . date('Y-m-d', strtotime('+1 day')));
            return date('Y-m-d', strtotime('+1 day'));
        }
        if ($date_string === 'overmorgen') {
            error_log('[Scraper Debug] Datum herkend als overmorgen: ' . date('Y-m-d', strtotime('+2 days')));
            return date('Y-m-d', strtotime('+2 days'));
        }

        $dutch_to_english = [
            'januari' => 'january', 'jan' => 'january', 'feb' => 'february', 'februari' => 'february', 'fev' => 'february',
            'maart' => 'march', 'mrt' => 'march', 'apr' => 'april', 'april' => 'april', 'mei' => 'may',
            'juni' => 'june', 'jun' => 'june', 'juli' => 'july', 'jul' => 'july', 'augustus' => 'august', 'aug' => 'august',
            'september' => 'september', 'sep' => 'september', 'okt' => 'october', 'oktober' => 'october',
            'november' => 'november', 'nov' => 'november', 'dec' => 'december', 'december' => 'december'
        ];

        $dutch_days = [
            'maandag', 'dinsdag', 'woensdag', 'donderdag', 'vrijdag', 'zaterdag', 'zondag',
            'ma', 'di', 'wo', 'do', 'vr', 'za', 'zo',
            'man', 'din', 'woe', 'don', 'vrij', 'zat', 'zon'
        ];
        $date_string = str_replace($dutch_days, '', $date_string);
        $date_string = str_replace(array_keys($dutch_to_english), array_values($dutch_to_english), $date_string);
        $date_string = trim(preg_replace('/\s+/', ' ', $date_string));
        $date_string = ucwords($date_string);

        $formats = [
            'd-m-Y', 'j-n-Y', 'd m Y', 'j n Y',
            'd F Y', 'j F Y',
            'd M Y', 'j M Y',
            'd-m', 'j-n', 'd m', 'j n',
            'd F', 'j F',
            'd M', 'j M'
        ];

        foreach ($formats as $format) {
            $date = date_create_from_format($format, $date_string);
            if ($date) {
                if (strpos($format, 'Y') === false) {
                    $date->setDate(date('Y'), $date->format('m'), $date->format('d'));
                }
                error_log('[Scraper Debug] Datum succesvol geparseerd: ' . $date->format('Y-m-d') . ' (formaat: ' . $format . ')');
                return $date->format('Y-m-d');
            }
        }

        $timestamp = strtotime($date_string);
        if ($timestamp) {
            error_log('[Scraper Debug] Datum succesvol geparseerd via strtotime: ' . date('Y-m-d', $timestamp));
            return date('Y-m-d', $timestamp);
        }

        error_log('[Scraper Debug] Kon datum niet parsen: ' . $original_date_string);
        return false;
    }

    private static function extract_location($html) {
        if (preg_match('#<p[^>]*itemtype="http://schema.org/PostalAddress"[^>]*>([\s\S]*?)</p>#is', $html, $matches)) {
            $address_html = $matches[1];
            $parts = [];
            if (preg_match('#<span[^>]*itemprop="streetAddress"[^>]*>(.*?)</span>#is', $address_html, $m)) $parts[] = trim(wp_strip_all_tags($m[1]));
            if (preg_match('#<span[^>]*itemprop="postalCode"[^>]*>(.*?)</span>#is', $address_html, $m)) $parts[] = trim(wp_strip_all_tags($m[1]));
            if (preg_match('#<span[^>]*itemprop="addressLocality"[^>]*>(.*?)</span>#is', $address_html, $m)) $parts[] = trim(wp_strip_all_tags($m[1]));
            if (!empty($parts)) return implode(', ', $parts);
        }

        if (preg_match('#<svg[^>]*><use[^>]*xlink:href="[^#]+#pin"[^>]*></use></svg>\s*<p[^>]*>([\s\S]*?)</p>#is', $html, $matches)) {
            $location_text = trim(wp_strip_all_tags($matches[1], '<br>'));
            return trim(preg_replace('/\s+/', ' ', str_replace('<br>', ', ', $location_text)));
        }

        if (preg_match('#(Locatie|Adres)</h2>\s*<div[^>]*>([\s\S]*?)</div>#i', $html, $lm)) {
            $location_text = preg_replace('#<a[^>]*>.*?</a>#is', '', $lm[2]);
            $location_text = trim(wp_strip_all_tags($location_text));
            $lines = array_filter(array_map('trim', explode("\n", $location_text)));
            return implode(', ', array_slice($lines, 0, 3));
        }

        if (preg_match('#<address[^>]*>(.*?)</address>#is', $html, $am)) {
            return trim(preg_replace('/\s+/', ' ', wp_strip_all_tags($am[1])));
        }

        // New pattern for <p> with <br> separated address
        if (preg_match('#<p[^>]*>(.*?)</p>#is', $html, $matches)) {
            $address_html = $matches[1];
            $address_text = wp_strip_all_tags($address_html, '<br>');
            $address_text = str_replace('<br>', ', ', $address_text);
            return trim(preg_replace('/\s+/', ' ', $address_text));
        }

        return '';
    }

    /**
     * Verwijdert evenementen die in het verleden liggen.
     */
    public function delete_old_events() {
        $args = [
            'post_type'      => UitInAlmelo_Events_Plugin::CPT,
            'posts_per_page' => -1,
            'meta_query'     => [
                [
                    'key'     => 'event_end_date',
                    'value'   => date('Y-m-d'),
                    'compare' => '<',
                    'type'    => 'DATE',
                ],
            ],
        ];

        $old_events = get_posts($args);
        $count = count($old_events);
        foreach ($old_events as $event) {
            wp_delete_post($event->ID, true);
        }
        error_log('[Scraper] ' . $count . ' oude evenementen zijn permanent verwijderd.');
    }
}
