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
        error_log('[Scraper Debug] HTTP-status voor ' . $url . ': ' . $status_code . ' | Content-Lengte: ' . strlen($body) . ' | Headers: ' . print_r($headers, true));

        if ($status_code !== 200) {
            error_log('[UitInAlmelo Scraper] HTTP-fout bij ophalen URL: ' . $url . ' - Status: ' . $status_code);
            return '';
        }

        $snippet = substr($body, 0, 5000);
        error_log('[Scraper Debug] HTML snippet pagina (5000 tekens): ' . $snippet);
        if (strpos($body, '<body') === false || strlen($body) < 5000) {
            error_log('[Scraper Warning] Mogelijk incomplete HTML: Geen <body> gevonden of te kort (' . strlen($body) . ' tekens). Mogelijk JS-afhankelijk of bot-blokkade.');
            file_put_contents(WP_CONTENT_DIR . '/debug_full_html_' . time() . '.html', $body);
        }
        if (strpos($body, 'struct triplelist') !== false || strpos($body, 'contentbox calendarbox') !== false) {
            error_log('[Scraper Debug] Event-content gedetecteerd in HTML.');
        } else {
            error_log('[Scraper Warning] Geen event-content (bijv. triplelist of calendarbox) gevonden. Mogelijk JS-geladen.');
        }
        if (preg_match('#<script[^>]*>\s*(fetch|xhr|XMLHttpRequest|innerHTML|appendChild)\s*#i', $body)) {
            error_log('[Scraper Warning] Mogelijke JS-rendering gedetecteerd (fetch/xhr/innerHTML/appendChild aanwezig). Overweeg een headless browser.');
        }
        return $body;
    }

    public static function scrape_events($limit = 50) {
        require_once(ABSPATH . 'wp-admin/includes/post.php');
        require_once(ABSPATH . 'wp-admin/includes/image.php');
        require_once(ABSPATH . 'wp-admin/includes/file.php');
        require_once(ABSPATH . 'wp-admin/includes/media.php');

        $all_links = [];
        $page_num = 1;

        while (true) {
            $overview_url = 'https://www.uitinalmelo.nl/uitagenda/all/';
            if ($page_num > 1) {
                $overview_url .= '?p=' . ($page_num - 1);
            }

            $html = self::fetch_url($overview_url);
            if (!$html) {
                error_log('[Scraper] Geen HTML opgehaald van overzichtspagina ' . $page_num . '. Scraper stopt.');
                break;
            }

            $doc = new DOMDocument();
            libxml_use_internal_errors(true);
            $doc->loadHTML('<?xml encoding="UTF-8">' . $html);
            $xpath = new DOMXPath($doc);

            $ul_nodes = $xpath->query('//ul[contains(@class, "struct triplelist")]');
            if ($ul_nodes->length === 0) {
                error_log('[Scraper] Geen <ul class="struct triplelist"> gevonden op pagina ' . $page_num . '. Slaat HTML op voor debug.');
                file_put_contents(WP_CONTENT_DIR . '/debug_page_' . $page_num . '_' . time() . '.html', $html);
                break;
            }

            $links_on_page = [];
            $ul_content = $doc->saveHTML($ul_nodes->item(0));
            error_log('[Scraper Debug] Volledige inhoud van <ul class="struct triplelist">: ' . substr($ul_content, 0, 1000));

            $li_nodes = $xpath->query('//ul[contains(@class, "struct triplelist")]/li');
            error_log('[Scraper Debug] Aantal <li> items in triplelist (DOM): ' . $li_nodes->length);

            foreach ($li_nodes as $index => $li_node) {
                $li_html = $doc->saveHTML($li_node);
                error_log('[Scraper Debug] LI item ' . ($index + 1) . ': ' . substr($li_html, 0, 200));

                $a_nodes = $xpath->query('.//a[starts-with(@href, "/agenda-item/")]', $li_node);
                $url = ($a_nodes->length > 0) ? 'https://www.uitinalmelo.nl' . $a_nodes->item(0)->getAttribute('href') : '';
                if (empty($url)) {
                    error_log('[Scraper Debug] Geen URL gevonden in LI item ' . ($index + 1));
                }

                $em_nodes = $xpath->query('.//em[contains(@class, "typelabel")]', $li_node);
                $category = ($em_nodes->length > 0) ? trim(strip_tags($em_nodes->item(0)->nodeValue)) : '';
                if (empty($category)) {
                    error_log('[Scraper Debug] Geen categorie gevonden in LI item ' . ($index + 1));
                }

                if (!empty($url) && !empty($category)) {
                    $links_on_page[$url] = $category;
                }
            }

            if (empty($links_on_page)) {
                error_log('[Scraper] Geen geldige links/categorieën gevonden op pagina ' . $page_num . ', ondanks ' . $li_nodes->length . ' <li> items.');
                break;
            }

            $all_links = array_merge($all_links, $links_on_page);
            error_log('[Scraper] ' . count($links_on_page) . ' links gevonden op pagina ' . $page_num);

            if (count($all_links) >= $limit) {
                error_log('[Scraper] Limiet van ' . $limit . ' unieke evenementen bereikt. Stopt met pagineren.');
                break;
            }

            $next_nodes = $xpath->query('//div[contains(@class, "pagination")]//span[contains(@class, "next")]/a');
            if ($next_nodes->length === 0) {
                error_log('[Scraper] Geen volgende pagina gevonden. Stopt met pagineren.');
                break;
            }

            sleep(2);
            $page_num++;
        }

        error_log('[Scraper] Totaal ' . count($all_links) . ' unieke evenement-links gevonden.');

        if (empty($all_links)) {
            return 0;
        }

        $today = current_time('Y-m-d');
        $processed_count = 0;

        foreach ($all_links as $url => $category) {
            if ($processed_count >= $limit) {
                break;
            }

            $event = self::scrape_event_detail($url);

            if (empty($event) || empty($event['title']) || empty($event['date'])) {
                error_log('[Scraper] Fout: Event overgeslagen van URL ' . $url . ' vanwege ontbrekende titel of datum.');
                continue;
            }

            $event_date = self::parse_event_date($event['date']);

            if ($event_date === false) {
                error_log('[Scraper] Fout: Event overgeslagen "' . $event['title'] . '" vanwege onleesbare datum: ' . $event['date']);
                continue;
            }

            if ($event_date < $today) {
                continue;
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
            }
        }
        error_log('[Scraper] Scrape voltooid. Totaal ' . $processed_count . ' evenementen verwerkt.');
        return $processed_count;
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
        $upload_dir = wp_upload_dir();
        $image_data = @file_get_contents($image_url);
        if ($image_data === false) {
            error_log('[Scraper Error] Kon afbeelding niet ophalen: ' . $image_url);
            return;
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
            'post_title' => sanitize_file_name($filename),
            'post_content' => '',
            'post_status' => 'inherit'
        ];
        $attach_id = wp_insert_attachment($attachment, $file, $post_id);
        if (is_wp_error($attach_id)) {
            error_log('[Scraper Error] Kon afbeelding niet toevoegen als attachment: ' . $attach_id->get_error_message());
            return;
        }
        require_once(ABSPATH . 'wp-admin/includes/image.php');
        $attach_data = wp_generate_attachment_metadata($attach_id, $file);
        wp_update_attachment_metadata($attach_id, $attach_data);
        set_post_thumbnail($post_id, $attach_id);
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

        return '';
    }

    private static function scrape_event_detail($url) {
        $html = self::fetch_url($url);
        if (!$html) {
            error_log('[Scraper Error] Geen HTML opgehaald voor detailpagina: ' . $url);
            return [];
        }

        error_log('[Scraper Debug] Detailpagina HTML snippet (eerste 1000 tekens) voor ' . $url . ': ' . substr($html, 0, 1000));

        // Use DOMDocument for robust parsing
        $doc = new DOMDocument();
        libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8">' . $html);
        $xpath = new DOMXPath($doc);

        // Extract title
        $title = '';
        $title_nodes = $xpath->query('//h1');
        if ($title_nodes->length > 0) {
            $title = trim(strip_tags($title_nodes->item(0)->nodeValue));
        }
        if (empty($title)) {
            error_log('[Scraper Warning] Geen titel gevonden voor ' . $url);
        }

        // Extract content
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

        // Clean content with proper regex delimiters and null checks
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

        // Extract date
        $date_string = '';
        $date_nodes = $xpath->query('//li[contains(@class, "date")]//time');
        if ($date_nodes->length > 0) {
            $date_string = trim($date_nodes->item(0)->nodeValue);
            error_log('[Scraper Debug] Datum gevonden in <li class="date">:<time>: ' . $date_string);
        } else {
            $label_nodes = $xpath->query('//em[contains(@class, "label")]');
            if ($label_nodes->length > 0) {
                $date_string = trim($label_nodes->item(0)->nodeValue);
                error_log('[Scraper Debug] Datum gevonden in <em class="label">: ' . $date_string);
            } else {
                $when_nodes = $xpath->query('//h3[contains(text(), "Wanneer") or contains(text(), "Datum")]/following-sibling::div');
                if ($when_nodes->length > 0) {
                    $date_text = trim(strip_tags($when_nodes->item(0)->nodeValue));
                    $date_string = preg_replace('#(\d{1,2}:\d{2}(?:\s*[-–]\s*\d{1,2}:\d{2})?)#', '', $date_text);
                    $date_string = trim(strstr($date_string, 'Prijs:', true) ?: $date_string);
                    error_log('[Scraper Debug] Datum gevonden in <h3>Wanneer/Datum</h3>: ' . $date_string);
                }
            }
        }

        // Fallback: Extract date from content if not found in structured elements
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

        // Extract time
        $time = '';
        $time_nodes = $xpath->query('//li[contains(@class, "starttime")]');
        if ($time_nodes->length > 0) {
            $time_text = trim(strip_tags($time_nodes->item(0)->nodeValue));
            $time = str_replace('-', ' - ', $time_text);
            error_log('[Scraper Debug] Tijd gevonden in <li class="starttime">: ' . $time);
        } else if (!empty($content)) {
            // Fallback: Extract time from content (e.g., "9.30-11.30 uur")
            if (preg_match('/\b(\d{1,2}\.\d{2}\s*(?:-|–)\s*\d{1,2}\.\d{2}\s*(?:uur)?)\b/i', $content, $matches)) {
                $time = $matches[1];
                error_log('[Scraper Debug] Tijd gevonden in content (fallback): ' . $time);
            }
        }

        // Extract location
        $location = self::extract_location($html);

        // Extract image
        $image = '';
        $picture_nodes = $xpath->query('//picture/source[@srcset]');
        if ($picture_nodes->length > 0) {
            $images = [];
            foreach ($picture_nodes as $node) {
                $srcset = $node->getAttribute('srcset');
                $images[] = strtok($srcset, ' ');
            }
            foreach ($images as $img_url) {
                if (strpos($img_url, 'C1000X') !== false || strpos($img_url, 'C800X800') !== false) {
                    $image = $img_url;
                    break;
                }
            }
            $image = $image ?: $images[0];
            error_log('[Scraper Debug] Afbeelding geselecteerd: ' . $image);
        } else {
            error_log('[Scraper Debug] Geen <picture/source[@srcset]> gevonden voor ' . $url);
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
}
?>