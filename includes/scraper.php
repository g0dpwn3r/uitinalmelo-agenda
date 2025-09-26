<?php
// includes/scraper.php

if (!defined('ABSPATH')) {
    exit;
}

class UitInAlmelo_Events_Scraper {
    private static $date_cache = [];

    private static function fetch_url($url) {
        $res = wp_remote_get($url, [
            'timeout' => 60,
            'headers' => [
                'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/128.0.0.0 Safari/537.36',
                'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/webp,*/*;q=0.8',
                'Accept-Language' => 'nl-NL,nl;q=0.9,en-US;q=0.8,en;q=0.7',
                'Accept-Encoding' => 'gzip, deflate, br',
                'Referer' => 'https://www.uitinalmelo.nl/',
                'Cookie' => 'session_id=scraping_session_'.uniqid().'; consent=true; accept_cookies=1',
            ],
        ]);

        if (is_wp_error($res)) {
            error_log('[UitInAlmelo Scraper] Fout bij ophalen URL: ' . $url . ' - ' . $res->get_error_message());
            return '';
        }

        $status_code = wp_remote_retrieve_response_code($res);
        $headers = wp_remote_retrieve_headers($res);
        $body = wp_remote_retrieve_body($res);
        error_log('[Scraper Debug] HTTP-status voor ' . $url . ': ' . $status_code . ' | Content-Lengte: ' . strlen($body));

        if ($status_code !== 200) {
            error_log('[UitInAlmelo Scraper] HTTP-fout bij ophalen URL: ' . $url . ' - Status: ' . $status_code);
            return '';
        }

        return $body;
    }

    public function scrape_events($limit = 100) {
        require_once(ABSPATH . 'wp-admin/includes/post.php');
        require_once(ABSPATH . 'wp-admin/includes/image.php');
        require_once(ABSPATH . 'wp-admin/includes/file.php');
        require_once(ABSPATH . 'wp-admin/includes/media.php');

        $all_links = [];
        $page_num = 1;
        $consecutive_empty_pages = 0;
        $max_empty_pages = 3; // Allow up to 3 consecutive empty pages before stopping

        while (true) {
            $overview_url = 'https://www.uitinalmelo.nl/uitagenda/all/';
            if ($page_num > 1) {
                $overview_url .= '?p=' . ($page_num - 1);
            }

            $html = self::fetch_url($overview_url);
            if (!$html) {
                error_log('[Scraper] Geen HTML opgehaald van overzichtspagina ' . $page_num . '. Scraper stopt met pagineren.');
                break;
            }

            $doc = new DOMDocument();
            libxml_use_internal_errors(true);
            $doc->loadHTML('<?xml encoding="UTF-8">' . $html);
            $xpath = new DOMXPath($doc);

            $ul_nodes = $xpath->query('//ul[contains(@class, "struct triplelist")]');
            if ($ul_nodes->length === 0) {
                $consecutive_empty_pages++;
                error_log('[Scraper] Geen <ul class="struct triplelist"> gevonden op pagina ' . $page_num . '. Lege pagina ' . $consecutive_empty_pages . '/' . $max_empty_pages);
                
                if ($consecutive_empty_pages >= $max_empty_pages) {
                    error_log('[Scraper] Te veel lege pagina\'s achter elkaar. Stopt met pagineren.');
                    break;
                }
                $page_num++;
                sleep(2);
                continue;
            }

            $links_on_page = [];
            $li_nodes = $xpath->query('.//li', $ul_nodes->item(0));
            error_log('[Scraper Debug] Aantal <li> items in triplelist (DOM) op pagina ' . $page_num . ': ' . $li_nodes->length);

            foreach ($li_nodes as $index => $li_node) {
                $a_nodes = $xpath->query('.//a[starts-with(@href, "/agenda-item/")]', $li_node);
                $url = ($a_nodes->length > 0) ? 'https://www.uitinalmelo.nl' . $a_nodes->item(0)->getAttribute('href') : '';

                $em_nodes = $xpath->query('.//em[contains(@class, "typelabel")]', $li_node);
                $category = ($em_nodes->length > 0) ? trim(strip_tags($em_nodes->item(0)->nodeValue)) : 'Algemeen'; // Default category instead of empty

                if (!empty($url)) { // Only require URL, not category
                    $links_on_page[$url] = $category;
                }
            }

            if (empty($links_on_page)) {
                $consecutive_empty_pages++;
                error_log('[Scraper] Geen geldige links gevonden op pagina ' . $page_num . '. Lege pagina ' . $consecutive_empty_pages . '/' . $max_empty_pages);
                
                if ($consecutive_empty_pages >= $max_empty_pages) {
                    error_log('[Scraper] Te veel lege pagina\'s achter elkaar. Stopt met pagineren.');
                    break;
                }
            } else {
                $consecutive_empty_pages = 0; // Reset counter when we find events
            }

            $all_links = array_merge($all_links, $links_on_page);
            error_log('[Scraper] ' . count($links_on_page) . ' links gevonden op pagina ' . $page_num . '. Totaal nu: ' . count($all_links));

            if (count($all_links) >= $limit) {
                error_log('[Scraper] Limiet van ' . $limit . ' unieke evenementen bereikt. Stopt met pagineren.');
                break;
            }
            
            sleep(2);
            $page_num++;
        }

        error_log('[Scraper] Totaal ' . count($all_links) . ' unieke evenement-links gevonden na het scannen van ' . ($page_num -1) . ' pagina(s).');

        if (empty($all_links)) {
            return 0;
        }

        $today = current_time('Y-m-d');
        $processed_count = 0;
        $skipped_count = 0; // Track skipped events for better debugging

        foreach ($all_links as $url => $category) {
            if ($processed_count >= $limit) {
                break;
            }

            $event = $this->scrape_event_detail($url);

            if (empty($event) || empty($event['title'])) {
                error_log('[Scraper] Fout: Event overgeslagen van URL ' . $url . ' vanwege ontbrekende titel.');
                $skipped_count++;
                continue;
            }

            if (!empty($event['date'])) {
                $event_date = self::parse_event_date($event['date']);
                
                if ($event_date === false) {
                    error_log('[Scraper] Waarschuwing: Event "' . $event['title'] . '" heeft onleesbare datum: ' . $event['date'] . ' - wordt toch verwerkt.');
                    $event_date = date('Y-m-d', strtotime('+1 week')); // Default to next week instead of skipping
                }

                if ($event_date < $today) {
                    error_log('[Scraper] Event overgeslagen "' . $event['title'] . '" vanwege verstreken datum: ' . $event_date);
                    $skipped_count++;
                    continue;
                }
            } else {
                error_log('[Scraper] Waarschuwing: Event "' . $event['title'] . '" heeft geen datum - wordt toch verwerkt.');
                $event_date = date('Y-m-d', strtotime('+1 week')); // Default date for events without dates
            }

            $existing_event_id = post_exists($event['title']);
            $post_data = [
                'post_title'   => $event['title'],
                'post_content' => $event['content'],
                'post_status'  => 'publish',
                'post_type'    => 'uitinalmelo_event',
            ];

            $post_id = $existing_event_id ? $existing_event_id : 0;
            if ($post_id) {
                $post_data['ID'] = $post_id;
                wp_update_post($post_data);
                error_log('[Scraper] Evenement geüpdatet: ' . $event['title']);
            } else {
                $post_id = wp_insert_post($post_data);
                if (!is_wp_error($post_id)) {
                    error_log('[Scraper] Nieuw evenement aangemaakt: ' . $event['title']);
                }
            }

            if (!is_wp_error($post_id) && $post_id > 0) {
                update_post_meta($post_id, 'event_start_date', $event_date);
                update_post_meta($post_id, 'event_end_date', $event_date);
                update_post_meta($post_id, 'event_time', $event['time']);
                update_post_meta($post_id, 'event_location', $event['location']);
                update_post_meta($post_id, 'event_link', $event['link']);

                self::set_event_category($post_id, $category);
                if ($event['image']) {
                    self::set_featured_image($post_id, $event['image']);
                }

                $processed_count++;
            } else {
                $error_message = is_wp_error($post_id) ? $post_id->get_error_message() : 'Onbekende fout.';
                error_log('[Scraper Error] Kon post niet aanmaken/updaten voor "' . $event['title'] . '": ' . $error_message);
                $skipped_count++;
            }
        }
        
        error_log('[Scraper] Scrape voltooid. Totaal ' . $processed_count . ' evenementen verwerkt, ' . $skipped_count . ' overgeslagen.');
        return $processed_count;
    }

    private function scrape_event_detail($url) {
        $html = self::fetch_url($url);
        if (!$html) {
            error_log('[Scraper Error] Geen HTML opgehaald voor detailpagina: ' . $url);
            return [];
        }

        error_log('[Scraper Debug] Detailpagina HTML snippet (eerste 1000 tekens) voor ' . $url . ': ' . substr($html, 0, 1000));

        $doc = new DOMDocument();
        libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8">' . $html);
        $xpath = new DOMXPath($doc);

        $title = '';
        $title_nodes = $xpath->query('//h1');
        if ($title_nodes->length > 0) {
            $title = trim(strip_tags($title_nodes->item(0)->nodeValue));
        }
        if (empty($title)) {
            error_log('[Scraper Warning] Geen titel gevonden voor ' . $url);
        }

        $content = '';
        $lead = '';
        $lead_nodes = $xpath->query('//div[contains(@class, "lead")]');
        if ($lead_nodes->length > 0) {
            $lead = trim(preg_replace('/\s+/', ' ', strip_tags($lead_nodes->item(0)->nodeValue, '<a><strong><br><em>')));
        }
        $markdown_nodes = $xpath->query('//div[contains(@class, "markdown")]');
        if ($markdown_nodes->length > 0) {
            $content = trim(preg_replace('/\s+/', ' ', strip_tags($markdown_nodes->item(0)->nodeValue, '<a><strong><br><em><h2>')));
        }
        if (!empty($lead)) {
            $content = $lead . ' ' . $content;
        }

        if (!empty($content)) {
            $content = preg_replace('#<ul class="quickcontact struct">[\s\S]*?</ul>#i', '', $content);
            $content = preg_replace('#<div class="extras">[\s\S]*?</div>#i', '', $content);
            $content = preg_replace('#<picture>[\s\S]*?</picture>#i', '', $content);
            $content = preg_replace('#<svg[^>]*>[\s\S]*?</svg>#i', '', $content);
            $content = preg_replace('#<script[^>]*>[\s\S]*?</script>#i', '', $content);
            $content = preg_replace('#<style[^>]*>[\s\S]*?</style>#i', '', $content);
            $content = trim(preg_replace('#\s+#', ' ', $content));
        } else {
            error_log('[Scraper Warning] Geen content gevonden voor ' . $url);
        }

        $date_string = '';
        $date_nodes = $xpath->query('//li[contains(@class, "date")]//time');
        if ($date_nodes->length > 0) {
            $date_string = trim(preg_replace('/\s+/', ' ', $date_nodes->item(0)->nodeValue));
            error_log('[Scraper Debug] Datum gevonden in <li class="date">:<time>: ' . $date_string);
        } else {
            $label_nodes = $xpath->query('//em[contains(@class, "label")]');
            if ($label_nodes->length > 0) {
                $date_string = trim(preg_replace('/\s+/', ' ', $label_nodes->item(0)->nodeValue));
                error_log('[Scraper Debug] Datum gevonden in <em class="label">: ' . $date_string);
            } else {
                $when_nodes = $xpath->query('//h3[contains(text(), "Wanneer") or contains(text(), "Datum")]/following-sibling::div');
                if ($when_nodes->length > 0) {
                    $date_text = trim(strip_tags($when_nodes->item(0)->nodeValue));
                    $date_string = preg_replace('#(\d{1,2}:\d{2}(?:\s*[-–]\s*\d{1,2}:\d{2})?)#', '', $date_text);
                    $date_string = trim(strstr($date_string, 'Prijs:', true) ?: $date_string);
                    $date_string = trim(preg_replace('/\s+/', ' ', $date_string));
                    error_log('[Scraper Debug] Datum gevonden in <h3>Wanneer/Datum</h3>: ' . $date_string);
                }
            }
        }

        if (empty($date_string) && !empty($content)) {
            $dutch_months = 'januari|februari|maart|april|mei|juni|juli|augustus|september|oktober|november|december|jan|feb|mrt|apr|mei|jun|jul|aug|sep|okt|nov|dec';
            if (preg_match("/\b(\d{1,2}\s+(?:$dutch_months)\s*(?:\d{4})?)\b/i", $content, $matches)) {
                $date_string = $matches[1];
                error_log('[Scraper Debug] Datum gevonden in content (fallback): ' . $date_string);
            }
        }

        if (empty($date_string)) {
            error_log('[Scraper Warning] Geen datum gevonden voor ' . $url);
        }

        $time = '';
        $time_nodes = $xpath->query('//li[contains(@class, "starttime")]');
        if ($time_nodes->length > 0) {
            $time_text = trim(strip_tags($time_nodes->item(0)->nodeValue));
            $time = str_replace('-', ' - ', $time_text);
            error_log('[Scraper Debug] Tijd gevonden in <li class="starttime">: ' . $time);
        } else if (!empty($content)) {
            if (preg_match('/\b(\d{1,2}\.\d{2}\s*(?:-|–)\s*\d{1,2}\.\d{2}\s*(?:uur)?)\b/i', $content, $matches)) {
                $time = $matches[1];
                error_log('[Scraper Debug] Tijd gevonden in content (fallback): ' . $time);
            }
        }

        $location = self::extract_location($html);

        $image = '';
        $img_nodes = $xpath->query("//div[@class='maincol']//div[@class='image']//picture//img[@data-src or @src]");
        if ($img_nodes->length > 0) {
            $img_node = $img_nodes->item(0);
            $image = $img_node->getAttribute('data-src') ?: $img_node->getAttribute('src');
            error_log('[Scraper Debug] Afbeelding gevonden in img tag: ' . $image);
        } else {
            error_log('[Scraper Debug] Geen img tag gevonden voor ' . $url);
        }

        $event_data = [
            'title'    => html_entity_decode($title),
            'link'     => esc_url_raw($url),
            'date'     => $date_string,
            'time'     => $time,
            'location' => html_entity_decode($location),
            'content'  => $content,
            'image'    => esc_url_raw($image),
        ];

        error_log('[Scraper Debug] Event data voor ' . $url . ': ' . print_r($event_data, true));

        return $event_data;
    }

    private static function parse_event_date($date_string) {
        $original_date_string = $date_string;
        $date_string = strtolower(trim(preg_replace('/\s+/', ' ', $date_string)));

        error_log('[Scraper Debug] Parsing datum (na reiniging): ' . $date_string);

        // Handle special cases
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

        // Handle date ranges and single dates
        $dutch_months = 'januari|februari|maart|april|mei|juni|juli|augustus|september|oktober|november|december|jan|feb|mrt|apr|mei|jun|jul|aug|sep|okt|nov|dec';
        $range_pattern = '/^(\d{1,2})\s+(' . $dutch_months . ')(?:\s+(\d{4}))?\s*(?:-|–|tot en met)\s*(\d{1,2})\s+(' . $dutch_months . ')(?:\s+(\d{4}))?$/i';
        $same_month_pattern = '/^(\d{1,2})\s*-\s*(\d{1,2})\s+(' . $dutch_months . ')(?:\s+(\d{4}))?$/i';
        $single_date_pattern = '/^(\d{1,2})\s+(' . $dutch_months . ')(?:\s+(\d{4}))?$/i';

        // Check for cross-month range (e.g., "4 augustus - 30 september")
        if (preg_match($range_pattern, $date_string, $matches)) {
            $start_day = $matches[1];
            $start_month = $matches[2];
            $start_year = !empty($matches[3]) ? $matches[3] : date('Y');
            $start_date_string = "$start_day $start_month $start_year";
            error_log('[Scraper Debug] Cross-month datum range gedetecteerd, startdatum: ' . $start_date_string);
        }
        // Check for same-month range (e.g., "27 - 28 september")
        elseif (preg_match($same_month_pattern, $date_string, $matches)) {
            $start_day = $matches[1];
            $start_month = $matches[3];
            $start_year = !empty($matches[4]) ? $matches[4] : date('Y');
            $start_date_string = "$start_day $start_month $start_year";
            error_log('[Scraper Debug] Same-month datum range gedetecteerd, startdatum: ' . $start_date_string);
        }
        // Check for single date (e.g., "4 oktober")
        elseif (preg_match($single_date_pattern, $date_string, $matches)) {
            $start_day = $matches[1];
            $start_month = $matches[2];
            $start_year = !empty($matches[3]) ? $matches[3] : date('Y');
            $start_date_string = "$start_day $start_month $start_year";
            error_log('[Scraper Debug] Enkele datum gedetecteerd: ' . $start_date_string);
        } else {
            $start_date_string = $date_string;
        }

        // Clean up the start date string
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
        
        $start_date_string = str_replace($dutch_days, '', $start_date_string);
        $start_date_string = str_replace(array_keys($dutch_to_english), array_values($dutch_to_english), $start_date_string);
        $start_date_string = trim(preg_replace('/\s+/', ' ', $start_date_string));
        $start_date_string = ucwords($start_date_string);

        $start_date_string = preg_replace('/(\w+)(\w{4,})\1/i', '$1', $start_date_string); // Remove duplicated suffixes
        $start_date_string = preg_replace('/(january|february|march|april|may|june|july|august|september|october|november|december)\w*\1/i', '$1', $start_date_string);
        $start_date_string = preg_replace('/september\w*tember/i', 'september', $start_date_string);
        $start_date_string = preg_replace('/oktober\w*tober/i', 'oktober', $start_date_string);
        $start_date_string = preg_replace('/november\w*vember/i', 'november', $start_date_string);
        $start_date_string = preg_replace('/december\w*cember/i', 'december', $start_date_string);
        
        error_log('[Scraper Debug] Gestandaardiseerde datum na vertaling en typo correctie: ' . $start_date_string);

        // Try parsing with various date formats
        $formats = [
            'j F Y', 
            'j F',   
            'd-m-Y', 'j-n-Y', 'd m Y', 'j n Y',
            'd F Y', 'j F Y',
            'd M Y', 'j M Y',
            'd-m', 'j-n', 'd m', 'j n',
            'd F', 'j F',
            'd M', 'j M'
        ];

        foreach ($formats as $format) {
            $date = date_create_from_format($format, $start_date_string);
            if ($date) {
                if (strpos($format, 'Y') === false) {
                    $current_year = date('Y');
                    $date->setDate($current_year, $date->format('m'), $date->format('d'));
                    // Adjust year if the date is in the past
                    if ($date->format('Y-m-d') < current_time('Y-m-d')) {
                        $date->setDate($current_year + 1, $date->format('m'), $date->format('d'));
                    }
                }
                error_log('[Scraper Debug] Datum succesvol geparseerd: ' . $date->format('Y-m-d') . ' (formaat: ' . $format . ')');
                return $date->format('Y-m-d');
            }
        }

        // Fallback to strtotime
        $timestamp = strtotime($start_date_string);
        if ($timestamp) {
            $parsed_date = date('Y-m-d', $timestamp);
            // Adjust year if the date is in the past
            if ($parsed_date < current_time('Y-m-d')) {
                $date = date_create_from_format('Y-m-d', $parsed_date);
                $date->setDate(date('Y') + 1, $date->format('m'), $date->format('d'));
                $parsed_date = $date->format('Y-m-d');
            }
            error_log('[Scraper Debug] Datum succesvol geparseerd via strtotime: ' . $parsed_date);
            return $parsed_date;
        }

        error_log('[Scraper Debug] Kon datum niet parsen: ' . $original_date_string);
        return false;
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

    private static function set_featured_image($post_id, $image_url) {
        if (empty($image_url)) {
            return;
        }

        // Check if an attachment with this URL already exists
        $args = [
            'post_type'      => 'attachment',
            'post_status'    => 'inherit',
            'posts_per_page' => 1,
            'meta_query'     => [
                [
                    'key'     => '_scraped_from_url',
                    'value'   => $image_url,
                    'compare' => '=',
                ],
            ],
        ];

        $existing_attachment = new WP_Query($args);
        error_log('[Scraper Debug] Existing attachment have_posts: ' . ($existing_attachment->have_posts() ? 'yes' : 'no'));
        if ($existing_attachment->have_posts()) {
            $attach_id = $existing_attachment->posts[0]->ID;
            error_log('[Scraper] Afbeelding bestaat al, hergebruiken Media Library ID: ' . $attach_id);

            // Ensure it's set as the thumbnail for the current post
            if (get_post_thumbnail_id($post_id) != $attach_id) {
                set_post_thumbnail($post_id, $attach_id);
            }
            return; // Stop here, we're done.
        }

        // --- If we are here, the image is new and needs to be downloaded ---
        error_log('[Scraper] Nieuwe afbeelding downloaden van: ' . $image_url);

        // These includes are needed for media_handle_sideload()
        require_once(ABSPATH . 'wp-admin/includes/image.php');
        require_once(ABSPATH . 'wp-admin/includes/file.php');
        require_once(ABSPATH . 'wp-admin/includes/media.php');

        // Download image using wp_remote_get with proper headers
        $response = wp_remote_get($image_url, [
            'timeout' => 60,
            'headers' => [
                'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/128.0.0.0 Safari/537.36',
                'Accept' => 'image/webp,image/apng,image/*,*/*;q=0.8',
                'Referer' => 'https://www.uitinalmelo.nl/',
            ],
        ]);
        error_log('[Scraper Debug] wp_remote_get response: ' . print_r($response, true));
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            $error_msg = is_wp_error($response) ? $response->get_error_message() : 'HTTP ' . wp_remote_retrieve_response_code($response);
            error_log('[Scraper Error] Kon afbeelding niet downloaden: ' . $image_url . ' - ' . $error_msg);
            return;
        }

        $image_data = wp_remote_retrieve_body($response);
        $content_type = wp_remote_retrieve_header($response, 'content-type');
        if (empty($image_data) || strpos($content_type, 'image/') !== 0) {
            error_log('[Scraper Error] Ongeldige afbeelding data voor: ' . $image_url . ' - Content-Type: ' . $content_type);
            return;
        }

        // Create temporary file
        $tmp = wp_tempnam();
        if (!$tmp) {
            error_log('[Scraper Error] Kon tijdelijk bestand niet aanmaken voor: ' . $image_url);
            return;
        }

        file_put_contents($tmp, $image_data);

        $file_array = [];
        $file_array['name'] = sanitize_file_name(basename(parse_url($image_url, PHP_URL_PATH)));
        $file_array['tmp_name'] = $tmp;

        // Upload the image to the media library
        $attach_id = media_handle_sideload($file_array, $post_id);

        @unlink($tmp); // Clean up the temporary file

        if (is_wp_error($attach_id)) {
            error_log('[Scraper Error] Fout bij media_handle_sideload: ' . $attach_id->get_error_message());
            return;
        }

        // Store the original URL in the attachment's meta data for future checks
        update_post_meta($attach_id, '_scraped_from_url', $image_url);
        error_log('[Scraper] Nieuwe afbeelding opgeslagen met Media Library ID: ' . $attach_id . ' en bron-URL gemarkeerd.');
        set_post_thumbnail($post_id, $attach_id);
    }

    private static function extract_location($html) {
        if (preg_match('#<div[^>]*class="[^"]*contactbox[^"]*"[^>]*>[\s\S]*?<div[^>]*class="[^"]*adddress[^"]*"[^>]*>[\s\S]*?<p[^>]*>([\s\S]*?)</p>#is', $html, $matches)) {
            $location_text = trim(wp_strip_all_tags($matches[1], '<br>'));
            $location_text = preg_replace('/\s+/', ' ', str_replace('<br>', ', ', $location_text));
            error_log('[Scraper Debug] Locatie gevonden in contactbox adddress: ' . $location_text);
            return $location_text;
        }

        if (preg_match('#<p[^>]*itemtype="http://schema.org/PostalAddress"[^>]*>([\s\S]*?)</p>#is', $html, $matches)) {
            $address_html = $matches[1];
            $parts = [];
            if (preg_match('#<span[^>]*itemprop="streetAddress"[^>]*>(.*?)</span>#is', $address_html, $m)) $parts[] = trim(wp_strip_all_tags($m[1]));
            if (preg_match('#<span[^>]*itemprop="postalCode"[^>]*>(.*?)</span>#is', $address_html, $m)) $parts[] = trim(wp_strip_all_tags($m[1]));
            if (preg_match('#<span[^>]*itemprop="addressLocality"[^>]*>(.*?)</span>#is', $address_html, $m)) $parts[] = trim(wp_strip_all_tags($m[1]));
            if (!empty($parts)) {
                $location_text = implode(', ', $parts);
                error_log('[Scraper Debug] Locatie gevonden in schema.org PostalAddress: ' . $location_text);
                return $location_text;
            }
        }

        if (preg_match('#<svg[^>]*><use[^>]*xlink:href="[^#]+#pin"[^>]*></use></svg>\s*<p[^>]*>([\s\S]*?)</p>#is', $html, $matches)) {
            $location_text = trim(wp_strip_all_tags($matches[1], '<br>'));
            $location_text = preg_replace('/\s+/', ' ', str_replace('<br>', ', ', $location_text));
            error_log('[Scraper Debug] Locatie gevonden in SVG pin adres: ' . $location_text);
            return $location_text;
        }

        if (preg_match('#(Locatie|Adres)</h2>\s*<div[^>]*>([\s\S]*?)</div>#i', $html, $lm)) {
            $location_text = preg_replace('#<a[^>]*>.*?</a>#is', '', $lm[2]);
            $location_text = trim(wp_strip_all_tags($location_text));
            $lines = array_filter(array_map('trim', explode("\n", $location_text)));
            $location_text = implode(', ', array_slice($lines, 0, 3));
            error_log('[Scraper Debug] Locatie gevonden in Locatie/Adres div: ' . $location_text);
            return $location_text;
        }

        if (preg_match('#<address[^>]*>(.*?)</address>#is', $html, $am)) {
            $location_text = trim(preg_replace('/\s+/', ' ', wp_strip_all_tags($am[1])));
            error_log('[Scraper Debug] Locatie gevonden in address tag: ' . $location_text);
            return $location_text;
        }

        error_log('[Scraper Debug] Geen locatie gevonden');
        return '';
    }

    /**
     * Verwijdert evenementen die in het verleden liggen.
     */
    public function delete_old_events() {
        $args = [
            'post_type'      => 'uitinalmelo_event',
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
?>
