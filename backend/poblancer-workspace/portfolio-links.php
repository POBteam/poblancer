<?php
defined('ABSPATH') || exit;

final class POB_Portfolio_Links {
    const META = '_pob_portfolio_links';
    const VETTED_META = '_pob_portfolio_vetted';

    public static function boot() {
        add_action('rest_api_init', function () {
            register_rest_route('poblancer/v1', '/portfolio-links', [
                ['methods' => 'GET', 'callback' => [__CLASS__, 'read'], 'permission_callback' => '__return_true'],
                ['methods' => 'POST', 'callback' => [__CLASS__, 'save'], 'permission_callback' => [POB_Addons::class, 'permission']],
            ]);
        });
        add_action('wp-freeio-single-freelancer-details', [__CLASS__, 'render_native_links'], 30, 1);
    }

    private static function owns($id) {
        return POB_Addons::permission() && $id > 0 && (int) WP_Freeio_User::get_freelancer_by_user_id(WP_Freeio_User::get_user_id()) === (int) $id;
    }

    private static function valid_post($id) {
        return get_post_type($id) === 'freelancer' && get_post_status($id) !== 'trash';
    }

    public static function is_vetted($id) {
        return get_post_meta($id, self::VETTED_META, true) === '1';
    }

    private static function is_social_url($url) {
        $host = strtolower((string) wp_parse_url((string) $url, PHP_URL_HOST));
        $host = preg_replace('/^www\./i', '', $host);
        if ($host === '') return true;
        $social_hosts = [
            'youtube.com', 'youtu.be', 'youtube-nocookie.com', 'vimeo.com', 'facebook.com', 'fb.com', 'm.facebook.com', 'instagram.com', 'linkedin.com',
            'twitter.com', 'x.com', 'tiktok.com', 'wa.me', 'whatsapp.com',
            't.me', 'telegram.me', 'snapchat.com', 'threads.net', 'pinterest.com',
        ];
        foreach ($social_hosts as $s) {
            if ($host === $s || str_ends_with($host, '.' . $s)) {
                return true;
            }
        }
        return false;
    }

    public static function rows($id) {
        $rows = get_post_meta($id, self::META, true);
        if (!is_array($rows)) return [];
        $out = [];
        foreach (array_slice(array_values($rows), 0, 12) as $row) {
            if (!is_array($row) || empty($row['url'])) continue;
            $out[] = [
                'title' => sanitize_text_field((string) ($row['title'] ?? '')),
                'url'   => esc_url_raw((string) $row['url']),
            ];
        }
        return $out;
    }

    /**
     * Older private submissions remain private until the freelancer saves them for publication.
     */
    public static function public_rows($id) {
        if (!self::is_vetted($id) && get_post_meta($id, '_pob_public_links_revision', true) !== self::revision(self::rows($id))) return [];
        return array_values(array_filter(self::rows($id), fn($row) => !empty($row['url']) && !self::is_social_url($row['url'])));
    }

    private static function revision($rows) {
        return hash('sha256', wp_json_encode($rows));
    }

    public static function normalize($rows) {
        if (!is_array($rows) || count($rows) > 12) {
            return new WP_Error('pob_portfolio_links', 'Add up to 12 portfolio or work review links.', ['status' => 422]);
        }
        $out = [];
        $seen = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                return new WP_Error('pob_portfolio_links', 'Invalid portfolio link entry.', ['status' => 422]);
            }
            $raw_url = trim((string) ($row['url'] ?? ''));
            $title = sanitize_text_field((string) ($row['title'] ?? ''));
            if ($raw_url === '' && $title === '') continue;
            if ($raw_url === '') {
                return new WP_Error('pob_portfolio_links', 'Enter a valid URL for each link.', ['status' => 422]);
            }
            if (!preg_match('#^https?://#i', $raw_url)) {
                $raw_url = 'https://' . $raw_url;
            }
            if (strlen($raw_url) > 500) {
                return new WP_Error('pob_portfolio_links', 'Links must be under 500 characters.', ['status' => 422]);
            }
            $parts = wp_parse_url($raw_url);
            $scheme = strtolower($parts['scheme'] ?? '');
            $host = strtolower($parts['host'] ?? '');
            if (!in_array($scheme, ['http', 'https'], true) || $host === '' || strpos($host, '.') === false || isset($parts['user']) || isset($parts['pass'])) {
                return new WP_Error('pob_portfolio_links', 'Enter a valid website, social page, or portfolio link (https://...).', ['status' => 422]);
            }
            $clean_url = esc_url_raw($raw_url, ['http', 'https']);
            if ($clean_url === '') {
                return new WP_Error('pob_portfolio_links', 'Enter a valid portfolio link.', ['status' => 422]);
            }
            $dedupe = strtolower(rtrim($clean_url, '/'));
            if (isset($seen[$dedupe])) continue;
            $seen[$dedupe] = true;

            if (mb_strlen($title) > 100) {
                return new WP_Error('pob_portfolio_links', 'Link labels can have up to 100 characters.', ['status' => 422]);
            }
            if ($title === '') {
                $title = preg_replace('/^www\./i', '', $host);
            }
            $out[] = ['title' => $title, 'url' => $clean_url];
        }
        return $out;
    }

    /**
     * Automatically mirror YouTube, Instagram, and Facebook video URLs from submitted portfolio links
     * into the Video Portfolio Gallery carousel so UGC creators and video editors show embedded work.
     */
    public static function sync_video_links($post_id, $links, $owner) {
        if (!class_exists('POB_Video_Portfolio') || !is_array($links) || empty($links)) return;
        $existing = get_post_meta($post_id, POB_Video_Portfolio::META, true);
        $existing = is_array($existing) ? array_values($existing) : [];
        $candidates = [];
        foreach ($links as $item) {
            if (empty($item['url'])) continue;
            $url = (string) $item['url'];
            $single = POB_Video_Portfolio::normalize([['title' => $item['title'] ?? '', 'url' => $url, 'aspect' => '16:9']], $owner);
            if (!is_wp_error($single) && !empty($single[0])) {
                $candidates[] = $single[0];
            }
        }
        if (empty($candidates)) return;

        $merged = $existing;
        $seen = [];
        foreach ($merged as $m) {
            if (!empty($m['provider']) && !empty($m['video_id'])) {
                $seen[$m['provider'] . ':' . $m['video_id']] = true;
            }
        }
        $changed = false;
        foreach ($candidates as $cand) {
            $k = $cand['provider'] . ':' . $cand['video_id'];
            if (!isset($seen[$k]) && count($merged) < 12) {
                $seen[$k] = true;
                $merged[] = $cand;
                $changed = true;
            }
        }
        if ($changed) {
            update_post_meta($post_id, POB_Video_Portfolio::META, $merged);
        }
    }

    public static function read($r) {
        $id = absint($r['id']);
        $edit = $r['context'] === 'edit';
        if (!self::valid_post($id) || ($edit ? !self::owns($id) : get_post_status($id) !== 'publish')) {
            return new WP_Error('pob_portfolio_links', 'Portfolio links unavailable.', ['status' => $edit ? 403 : 404]);
        }
        $rows = $edit ? self::rows($id) : self::public_rows($id);
        $out = new WP_REST_Response([
            'id'       => $id,
            'vetted'   => self::is_vetted($id),
            'items'    => $rows,
            'revision' => $edit ? self::revision(self::rows($id)) : null,
        ]);
        $out->header('Cache-Control', $edit ? 'private, no-store' : 'public, max-age=60');
        return $out;
    }

    public static function save($r) {
        $p = $r->get_json_params();
        $id = absint($p['id'] ?? 0);
        if (!self::valid_post($id) || !self::owns($id)) {
            return new WP_Error('pob_owner', 'This profile belongs to another account.', ['status' => 403]);
        }
        $rows = self::normalize($p['items'] ?? []);
        if (is_wp_error($rows)) return $rows;

        global $wpdb;
        $lock = 'pob_portfolio_links_' . $id;
        if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 3)', $lock)) !== 1) {
            return new WP_Error('pob_busy', 'Portfolio links are being updated. Try again shortly.', ['status' => 409]);
        }
        try {
            wp_cache_delete($id, 'post_meta');
            $before = self::rows($id);
            if (($p['revision'] ?? '') !== self::revision($before)) {
                return new WP_Error('pob_stale', 'Portfolio links changed. Reload before saving.', ['status' => 409]);
            }
            if ($rows !== $before) {
                update_post_meta($id, self::META, $rows);
                // Re-require QA review whenever links are modified by the freelancer
                delete_post_meta($id, self::VETTED_META);
            }
            if (self::rows($id) !== $rows) return new WP_Error('pob_save', 'Unable to save links.', ['status'=>500]);
            update_post_meta($id, '_pob_public_links_revision', self::revision($rows));
            $saved = self::rows($id);
            $response = new WP_REST_Response([
                'ok'       => true,
                'id'       => $id,
                'vetted'   => self::is_vetted($id),
                'items'    => $saved,
                'revision' => self::revision($saved),
                'message'  => 'Portfolio links saved. Public videos appear in your gallery.',
            ]);
            $response->header('Cache-Control', 'private, no-store');
            return $response;
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    public static function render_native_links($post) {
        if (!$post || empty($post->ID)) return;
        $rows = self::public_rows($post->ID);
        if (empty($rows)) return;
        foreach ($rows as $row) {
            echo '<li><div class="icon"><i class="flaticon-link"></i></div><div class="details"><div class="text">' . esc_html($row['title']) . '</div><div class="value"><a href="' . esc_url($row['url']) . '" target="_blank" rel="noopener noreferrer">' . esc_html($row['url']) . '</a></div></div></li>';
        }
    }
}
POB_Portfolio_Links::boot();
