<?php
defined('ABSPATH') || exit;

final class POB_Onboarding {
    public static function boot() {
        add_action('rest_api_init', function () {
            register_rest_route('poblancer/v1', '/onboarding', [
                ['methods' => 'GET', 'callback' => [__CLASS__, 'read'], 'permission_callback' => [POB_Profile::class, 'permission']],
                ['methods' => 'POST', 'callback' => [__CLASS__, 'save'], 'permission_callback' => [POB_Profile::class, 'permission']],
            ]);
        });
    }

    private static function is_pob_freelancer_type($type_raw) {
        $clean = strtolower(wp_strip_all_tags((string) $type_raw));
        return str_contains($clean, 'pob internally trained freelancer') || str_contains($clean, 'pob experienced freelancer');
    }

    private static function attachment_files($ids_or_map) {
        $files = [];
        foreach ((array) $ids_or_map as $k => $v) {
            $att_id = is_numeric($k) && !is_numeric($v) ? (int) $k : (is_numeric($v) ? (int) $v : attachment_url_to_postid((string) $v));
            if ($att_id > 0 && get_post_type($att_id) === 'attachment') {
                $files[] = [
                    'id'   => $att_id,
                    'url'  => wp_get_attachment_url($att_id),
                    'name' => get_the_title($att_id) ?: basename((string) get_attached_file($att_id)),
                ];
            }
        }
        return $files;
    }

    private static function valid_attachment_ids($raw_ids, $owner, $existing_ids, $allowed_mimes) {
        $ids = array_values(array_unique(array_filter(array_map('absint', (array) $raw_ids))));
        foreach ($ids as $att_id) {
            $post = get_post($att_id);
            if (!$post || $post->post_type !== 'attachment') {
                return new WP_Error('pob_media', 'Selected uploaded file could not be found.', ['status' => 422]);
            }
            if ((int) $post->post_author !== (int) $owner && !in_array($att_id, $existing_ids, true)) {
                return new WP_Error('pob_media', 'Upload a file owned by this account.', ['status' => 403]);
            }
            $mime = get_post_mime_type($att_id);
            if ($allowed_mimes && !in_array($mime, $allowed_mimes, true)) {
                return new WP_Error('pob_media', 'This file type (' . esc_html((string) $mime) . ') is not allowed.', ['status' => 422]);
            }
        }
        return $ids;
    }

    private static function count_employer_listings($owner) {
        $statuses = ['publish', 'pending', 'pending_approve', 'pending_payment', 'draft', 'preview'];
        $projects = new WP_Query([
            'post_type' => 'project', 'post_status' => $statuses, 'author' => $owner,
            'posts_per_page' => 1, 'fields' => 'ids', 'update_post_meta_cache' => false, 'update_post_term_cache' => false,
        ]);
        $jobs = new WP_Query([
            'post_type' => 'job_listing', 'post_status' => $statuses, 'author' => $owner,
            'posts_per_page' => 1, 'fields' => 'ids', 'update_post_meta_cache' => false, 'update_post_term_cache' => false,
        ]);
        return (int) $projects->found_posts + (int) $jobs->found_posts;
    }

    public static function status($user_id, $role, $admin = false) {
        $owner = (int) $user_id;
        $profile_id = $role === 'employer'
            ? WP_Freeio_User::get_employer_by_user_id($owner)
            : WP_Freeio_User::get_freelancer_by_user_id($owner);

        if (!$profile_id) {
            return ['required' => false, 'role' => $role, 'profile_id' => 0];
        }

        $pending_flag = get_user_meta($owner, '_pob_onboarding_pending', true) === '1';
        $completed_at = (string) get_user_meta($owner, '_pob_onboarding_completed', true);
        $thumb_id = (int) get_post_thumbnail_id($profile_id);
        $has_picture = $thumb_id > 0;
        $bio = trim(wp_strip_all_tags((string) get_post_field('post_content', $profile_id)));
        $has_bio = $bio !== '';

        if ($role === 'employer') {
            $cats = wp_get_object_terms($profile_id, 'employer_category', ['fields' => 'ids']);
            $has_category = !is_wp_error($cats) && !empty($cats);
            $tagline = trim((string) get_post_meta($profile_id, '_employer_tagline', true));
            $has_tagline = $tagline !== '';
            $website = trim((string) get_post_meta($profile_id, '_employer_website', true));
            $listings_count = self::count_employer_listings($owner);
            $has_legitimacy = $website !== '' || $listings_count > 0;

            $required = !$admin && ($pending_flag || !$has_picture || !$has_bio);
            return [
                'required'          => $required,
                'role'              => 'employer',
                'profile_id'        => (int) $profile_id,
                'has_picture'       => $has_picture,
                'has_bio'           => $has_bio,
                'has_category'      => $has_category,
                'has_tagline'       => $has_tagline,
                'has_website'       => $website !== '',
                'listings_count'    => $listings_count,
                'completed'         => !$required && $completed_at !== '',
            ];
        }

        $cats = wp_get_object_terms($profile_id, 'freelancer_category', ['fields' => 'ids']);
        $has_category = !is_wp_error($cats) && !empty($cats);
        $cv_files = self::attachment_files(get_post_meta($profile_id, '_freelancer_cv_attachment', true));
        $portfolio_links = class_exists('POB_Portfolio_Links') ? POB_Portfolio_Links::rows($profile_id) : [];
        $raw_videos = class_exists('POB_Video_Portfolio') ? get_post_meta($profile_id, POB_Video_Portfolio::META, true) : [];
        $videos = is_array($raw_videos) ? array_values(array_filter($raw_videos)) : [];
        $freelancer_type = (string) get_post_meta($profile_id, '_freelancer_freelancer_type', true);

        $required = !$admin && ($pending_flag || !$has_picture || !$has_bio);
        return [
            'required'          => $required,
            'role'              => 'freelancer',
            'profile_id'        => (int) $profile_id,
            'freelancer_type'   => $freelancer_type,
            'is_pob_freelancer' => self::is_pob_freelancer_type($freelancer_type),
            'has_picture'       => $has_picture,
            'has_bio'           => $has_bio,
            'has_category'      => $has_category,
            'has_cv'            => !empty($cv_files),
            'has_portfolio'     => !empty($portfolio_links) || !empty($videos),
            'completed'         => !$required && $completed_at !== '',
        ];
    }

    private static function term_options($taxonomy, $limit = 60, $args = []) {
        $terms = get_terms(array_merge([
            'taxonomy' => $taxonomy, 'hide_empty' => false,
            'hierarchical' => false, 'number' => $limit, 'update_term_meta_cache' => false,
        ], $args));
        if (is_wp_error($terms) || !is_array($terms)) return [];
        return array_map(fn($t) => [
            'value' => (string) $t->term_id,
            'label' => html_entity_decode($t->name, ENT_QUOTES, 'UTF-8'),
        ], $terms);
    }

    private static function freelancer_type_label($raw) {
        $clean = wp_strip_all_tags((string) $raw);
        if ($clean === '') return '';
        $parts = explode(' - ', $clean);
        return trim($parts[0]);
    }

    private static function cached_options($employer) {
        $key = 'pob_onb_opts_v2_' . ($employer ? 'employer' : 'freelancer');
        $cached = get_transient($key);
        if (is_array($cached) && !empty($cached['locations'])) {
            return $cached;
        }
        $opts = [
            'categories' => self::term_options($employer ? 'employer_category' : 'freelancer_category', 60),
            'locations'  => self::term_options('location', 80, ['orderby' => 'count', 'order' => 'DESC']),
        ];
        if ($employer) {
            $opts['project_categories'] = self::term_options('project_category', 60);
            $opts['job_categories']     = self::term_options('job_listing_category', 60);
        } else {
            $opts['english_levels'] = ['Basic', 'Conversational', 'Fluent', 'Native Or Bilingual', 'Professional'];
        }
        set_transient($key, $opts, HOUR_IN_SECONDS);
        return $opts;
    }

    public static function payload($owner, $employer = false) {
        $owner = (int) $owner;
        $employer = (bool) $employer;
        $role = $employer ? 'employer' : 'freelancer';
        $profile_id = $employer
            ? WP_Freeio_User::get_employer_by_user_id($owner)
            : WP_Freeio_User::get_freelancer_by_user_id($owner);

        if (!$profile_id) {
            return new WP_Error('pob_onboarding', 'Profile unavailable.', ['status' => 404]);
        }

        $thumb_id = (int) get_post_thumbnail_id($profile_id);
        $featured_image = $thumb_id > 0 ? [
            'id'   => $thumb_id,
            'url'  => wp_get_attachment_url($thumb_id),
            'name' => get_the_title($thumb_id) ?: 'Profile picture',
        ] : null;

        $options = self::cached_options($employer);
        $locations = wp_get_object_terms($profile_id, 'location', ['update_term_meta_cache' => false]);
        $loc_id = '';
        if (!is_wp_error($locations) && !empty($locations)) {
            $depth = -1;
            foreach ($locations as $term) {
                $level = count(get_ancestors((int) $term->term_id, 'location', 'taxonomy'));
                if ($level > $depth) {
                    $loc_id = (string) $term->term_id;
                    $depth = $level;
                }
                if (!in_array((string) $term->term_id, array_column($options['locations'], 'value'), true)) {
                    $options['locations'][] = ['value' => (string) $term->term_id, 'label' => html_entity_decode($term->name, ENT_QUOTES, 'UTF-8')];
                }
            }
        }

        if ($employer) {
            $cats = wp_get_object_terms($profile_id, 'employer_category', ['fields' => 'ids']);
            return [
                'role'       => 'employer',
                'profile_id' => (int) $profile_id,
                'status'     => self::status($owner, 'employer', user_can($owner, 'manage_options')),
                'values'     => [
                    'featured_image' => $featured_image,
                    'title'          => get_the_title($profile_id),
                    'phone'          => (string) get_post_meta($profile_id, '_employer_phone', true),
                    'tagline'        => (string) get_post_meta($profile_id, '_employer_tagline', true),
                    'website'        => (string) get_post_meta($profile_id, '_employer_website', true),
                    'company_size'   => (string) get_post_meta($profile_id, '_employer_company_size', true),
                    'address'        => (string) get_post_meta($profile_id, '_employer_address', true),
                    'description'    => wp_strip_all_tags((string) get_post_field('post_content', $profile_id)),
                    'category'       => !is_wp_error($cats) && !empty($cats) ? (string) $cats[0] : '',
                    'location'       => $loc_id,
                ],
                'options'    => $options,
            ];
        }

        $cats = wp_get_object_terms($profile_id, 'freelancer_category', ['fields' => 'ids']);
        $cv_files = self::attachment_files(get_post_meta($profile_id, '_freelancer_cv_attachment', true));
        $portfolio_links = class_exists('POB_Portfolio_Links') ? POB_Portfolio_Links::rows($profile_id) : [];
        $freelancer_type = (string) get_post_meta($profile_id, '_freelancer_freelancer_type', true);
        return [
            'role'                  => 'freelancer',
            'profile_id'            => (int) $profile_id,
            'freelancer_type'       => $freelancer_type,
            'freelancer_type_label' => self::freelancer_type_label($freelancer_type),
            'is_pob_freelancer'     => self::is_pob_freelancer_type($freelancer_type),
            'status'                => self::status($owner, 'freelancer', user_can($owner, 'manage_options')),
            'values'                => [
                'featured_image'      => $featured_image,
                'title'               => get_the_title($profile_id),
                'phone'               => (string) get_post_meta($profile_id, '_freelancer_phone', true),
                'job_title'           => (string) get_post_meta($profile_id, '_freelancer_job_title', true),
                'address'             => (string) get_post_meta($profile_id, '_freelancer_address', true),
                'min_rate'            => (string) get_post_meta($profile_id, '_freelancer_min_rate', true),
                'max_rate'            => (string) get_post_meta($profile_id, '_freelancer_max_rate', true),
                'english_level'       => (string) get_post_meta($profile_id, '_freelancer_english_level', true),
                'description'         => wp_strip_all_tags((string) get_post_field('post_content', $profile_id)),
                'category'            => !is_wp_error($cats) && !empty($cats) ? (string) $cats[0] : '',
                'location'            => $loc_id,
                'cv_files'            => $cv_files,
                'portfolio_links'     => array_slice($portfolio_links, 0, 3),
                'tier_switch_request' => (string) get_post_meta($profile_id, '_pob_tier_switch_request', true),
                'tier_switch_agreed'  => get_post_meta($profile_id, '_pob_tier_switch_agreed', true) === '1',
            ],
            'options'               => $options,
        ];
    }

    public static function read($r) {
        if (!POB_Profile::permission()) {
            return new WP_Error('pob_onboarding', 'Marketplace account required.', ['status' => 403]);
        }
        $data = self::payload(WP_Freeio_User::get_user_id(), WP_Freeio_User::is_employer());
        if (is_wp_error($data)) return $data;

        $out = new WP_REST_Response($data);
        $out->header('Cache-Control', 'private, no-store');
        return $out;
    }

    public static function save($r) {
        if (!POB_Profile::permission()) {
            return new WP_Error('pob_onboarding', 'Marketplace account required.', ['status' => 403]);
        }
        $owner = WP_Freeio_User::get_user_id();
        $employer = WP_Freeio_User::is_employer();
        $role = $employer ? 'employer' : 'freelancer';
        $profile_id = $employer
            ? WP_Freeio_User::get_employer_by_user_id($owner)
            : WP_Freeio_User::get_freelancer_by_user_id($owner);

        if (!$profile_id) {
            return new WP_Error('pob_onboarding', 'Profile unavailable.', ['status' => 404]);
        }

        $p = $r->get_json_params();
        if (!is_array($p)) {
            return new WP_Error('pob_onboarding', 'Invalid onboarding submission.', ['status' => 422]);
        }

        global $wpdb;
        $lock = 'pob_onboarding_' . $profile_id;
        if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock)) !== 1) {
            return new WP_Error('pob_busy', 'Your profile is currently saving. Please try again.', ['status' => 409]);
        }

        try {
            $image_mimes = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
            $doc_mimes = [
                'application/pdf',
                'application/msword',
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'image/jpeg',
                'image/png',
                'image/webp',
            ];

            $existing_thumb = (int) get_post_thumbnail_id($profile_id);
            $featured_id = absint($p['featured_image_id'] ?? $existing_thumb);
            if ($featured_id <= 0) {
                return new WP_Error('pob_picture', 'Please upload a profile picture or logo image to complete your profile.', ['status' => 422]);
            }
            $valid_thumb = self::valid_attachment_ids([$featured_id], $owner, $existing_thumb ? [$existing_thumb] : [], $image_mimes);
            if (is_wp_error($valid_thumb)) return $valid_thumb;

            $title = sanitize_text_field((string) ($p['title'] ?? ''));
            $phone = sanitize_text_field((string) ($p['phone'] ?? ''));
            $description = wp_kses_post((string) ($p['description'] ?? ''));
            $category_id = absint($p['category'] ?? 0);
            $location_id = absint($p['location'] ?? 0);
            $address = sanitize_text_field((string) ($p['address'] ?? ''));

            if ($title === '' || $phone === '') {
                return new WP_Error('pob_fields', 'Please provide your name and phone number.', ['status' => 422]);
            }
            if (trim(wp_strip_all_tags($description)) === '') {
                return new WP_Error('pob_fields', 'Please add a short description about yourself or your business.', ['status' => 422]);
            }
            if ($category_id <= 0) {
                return new WP_Error('pob_fields', 'Please select your primary category.', ['status' => 422]);
            }

            $created_listing = null;

            if ($employer) {
                $tagline = sanitize_text_field((string) ($p['tagline'] ?? ''));
                if ($tagline === '') {
                    return new WP_Error('pob_fields', 'Please add a company tagline or headline.', ['status' => 422]);
                }
                $raw_website = trim((string) ($p['website'] ?? ''));
                $website = '';
                if ($raw_website !== '') {
                    if (!preg_match('#^https?://#i', $raw_website)) {
                        $raw_website = 'https://' . $raw_website;
                    }
                    $parts = wp_parse_url($raw_website);
                    $scheme = strtolower($parts['scheme'] ?? '');
                    $host = strtolower($parts['host'] ?? '');
                    if (!in_array($scheme, ['http', 'https'], true) || $host === '' || strpos($host, '.') === false) {
                        return new WP_Error('pob_website', 'Please enter a valid company website or social profile link (https://...).', ['status' => 422]);
                    }
                    $website = esc_url_raw($raw_website, ['http', 'https']);
                }

                $first_listing = is_array($p['first_listing'] ?? null) ? $p['first_listing'] : null;
                $listing_title = $first_listing ? sanitize_text_field((string) ($first_listing['title'] ?? '')) : '';
                $listing_desc = $first_listing ? wp_kses_post((string) ($first_listing['description'] ?? '')) : '';
                $listing_kind = ($first_listing && ($first_listing['kind'] ?? '') === 'job') ? 'job' : 'project';
                $listing_cat = $first_listing ? absint($first_listing['category'] ?? 0) : 0;
                $listing_budget = $first_listing ? trim((string) ($first_listing['budget'] ?? '')) : '';

                $existing_listings = self::count_employer_listings($owner);
                if ($website === '' && $existing_listings === 0 && ($listing_title === '' || trim(wp_strip_all_tags($listing_desc)) === '')) {
                    return new WP_Error('pob_legitimacy', 'To verify your account, please provide your business/social website OR submit your first project or job brief.', ['status' => 422]);
                }

                // Update employer profile post & metadata
                wp_update_post([
                    'ID'           => $profile_id,
                    'post_title'   => $title,
                    'post_content' => $description,
                ]);
                wp_update_user(['ID' => $owner, 'display_name' => $title]);

                set_post_thumbnail($profile_id, $featured_id);
                update_post_meta($profile_id, '_employer_featured_image', wp_get_attachment_url($featured_id));
                update_post_meta($profile_id, '_employer_display_name', $title);
                update_post_meta($profile_id, '_employer_title', $title);
                update_post_meta($profile_id, '_employer_phone', $phone);
                update_post_meta($profile_id, '_employer_tagline', $tagline);
                update_post_meta($profile_id, '_employer_website', $website);
                update_post_meta($profile_id, '_employer_company_size', sanitize_text_field((string) ($p['company_size'] ?? '')));
                update_post_meta($profile_id, '_employer_address', $address);
                wp_set_object_terms($profile_id, [$category_id], 'employer_category', false);
                if ($location_id > 0) {
                    wp_set_object_terms($profile_id, POB_Service_Editor::location_ids([$location_id]), 'location', false);
                }

                if ($listing_title !== '' && trim(wp_strip_all_tags($listing_desc)) !== '') {
                    $post_type = $listing_kind === 'job' ? 'job_listing' : 'project';
                    $requires_mod = wp_freeio_get_option('submission_requires_approval', 'on') === 'on';
                    $listing_id = wp_insert_post([
                        'post_title'   => $listing_title,
                        'post_content' => $listing_desc,
                        'post_type'    => $post_type,
                        'post_status'  => $requires_mod ? 'pending' : 'publish',
                        'post_author'  => $owner,
                    ]);
                    if ($listing_id && !is_wp_error($listing_id)) {
                        $prefix = $listing_kind === 'job' ? '_job_' : '_project_';
                        update_post_meta($listing_id, $prefix . 'employer_posted_by', $profile_id);
                        if ($listing_budget !== '' && is_numeric($listing_budget)) {
                            $price_key = $listing_kind === 'job' ? '_job_salary' : '_project_price';
                            update_post_meta($listing_id, $price_key, (string) abs((float) $listing_budget));
                        }
                        if ($listing_kind === 'project') {
                            update_post_meta($listing_id, '_project_project_type', 'fixed');
                            update_post_meta($listing_id, '_project_location_type', 'Remote');
                        } else {
                            update_post_meta($listing_id, '_job_apply_type', 'internal');
                            update_post_meta($listing_id, '_job_salary_type', 'monthly');
                        }
                        if ($listing_cat > 0) {
                            $tax = $listing_kind === 'job' ? 'job_listing_category' : 'project_category';
                            wp_set_object_terms($listing_id, [$listing_cat], $tax, false);
                        }
                        if ($location_id > 0) {
                            wp_set_object_terms($listing_id, POB_Service_Editor::location_ids([$location_id]), 'location', false);
                        }
                        $created_listing = [
                            'id'     => (int) $listing_id,
                            'kind'   => $listing_kind,
                            'title'  => $listing_title,
                            'status' => get_post_status($listing_id),
                        ];
                    }
                }
            } else {
                // Freelancer onboarding save
                $existing_cv = self::attachment_files(get_post_meta($profile_id, '_freelancer_cv_attachment', true));
                $existing_cv_ids = array_column($existing_cv, 'id');
                $cv_ids = self::valid_attachment_ids($p['cv_attachment_ids'] ?? [], $owner, $existing_cv_ids, $doc_mimes);
                if (is_wp_error($cv_ids)) return $cv_ids;
                if (count($cv_ids) > 5) {
                    return new WP_Error('pob_media', 'Upload up to 5 CV or portfolio files.', ['status' => 422]);
                }

                $raw_links = is_array($p['portfolio_links'] ?? null) ? array_slice($p['portfolio_links'], 0, 12) : [];
                $clean_links = class_exists('POB_Portfolio_Links') ? POB_Portfolio_Links::normalize($raw_links) : [];
                if (is_wp_error($clean_links)) return $clean_links;

                wp_update_post([
                    'ID'           => $profile_id,
                    'post_title'   => $title,
                    'post_content' => $description,
                ]);
                wp_update_user(['ID' => $owner, 'display_name' => $title]);

                set_post_thumbnail($profile_id, $featured_id);
                update_post_meta($profile_id, '_freelancer_featured_image', wp_get_attachment_url($featured_id));
                update_post_meta($profile_id, '_freelancer_display_name', $title);
                update_post_meta($profile_id, '_freelancer_title', $title);
                update_post_meta($profile_id, '_freelancer_phone', $phone);
                update_post_meta($profile_id, '_freelancer_job_title', sanitize_text_field((string) ($p['job_title'] ?? '')));
                update_post_meta($profile_id, '_freelancer_address', $address);

                $min_rate = trim((string) ($p['min_rate'] ?? ''));
                $max_rate = trim((string) ($p['max_rate'] ?? ''));
                if ($min_rate !== '' && is_numeric($min_rate)) {
                    update_post_meta($profile_id, '_freelancer_min_rate', (string) abs((float) $min_rate));
                }
                if ($max_rate !== '' && is_numeric($max_rate)) {
                    update_post_meta($profile_id, '_freelancer_max_rate', (string) abs((float) $max_rate));
                }
                $eng = sanitize_text_field((string) ($p['english_level'] ?? ''));
                if ($eng !== '') {
                    update_post_meta($profile_id, '_freelancer_english_level', $eng);
                }

                wp_set_object_terms($profile_id, [$category_id], 'freelancer_category', false);
                if ($location_id > 0) {
                    wp_set_object_terms($profile_id, POB_Service_Editor::location_ids([$location_id]), 'location', false);
                }

                // Store CV attachments in WP Freeio associative format [id => url]
                $cv_map = [];
                foreach ($cv_ids as $att_id) {
                    $url = wp_get_attachment_url($att_id);
                    if ($url) $cv_map[$att_id] = $url;
                }
                update_post_meta($profile_id, '_freelancer_cv_attachment', $cv_map);

                $switch_request = sanitize_text_field((string) ($p['tier_switch_request'] ?? ''));
                $switch_agreed = !empty($p['tier_switch_agreed']);
                if ($switch_request !== '') {
                    $allowed_tiers = ['POB Internally Trained Freelancer', 'POB Experienced Freelancer'];
                    if (!in_array($switch_request, $allowed_tiers, true)) {
                        return new WP_Error('pob_tier_switch', 'Select a valid POB Freelancer tier to request.', ['status' => 422]);
                    }
                    if (!$switch_agreed) {
                        return new WP_Error('pob_tier_switch', 'Please confirm you agree to our Terms and Conditions, Community Guidelines, and Support policy before requesting a tier switch.', ['status' => 422]);
                    }
                }

                // Store portfolio/work review links internally for QA and mirror video links to Video Portfolio Gallery
                if (class_exists('POB_Portfolio_Links')) {
                    $existing_links = POB_Portfolio_Links::rows($profile_id);
                    $extra_links = array_slice($existing_links, 3);
                    $merged_links = array_slice(array_merge($clean_links, $extra_links), 0, 12);
                    if ($merged_links !== $existing_links) {
                        update_post_meta($profile_id, POB_Portfolio_Links::META, $merged_links);
                        delete_post_meta($profile_id, POB_Portfolio_Links::VETTED_META);
                    }
                    POB_Portfolio_Links::sync_video_links($profile_id, $merged_links, $owner);
                }

                if ($switch_request !== '') {
                    update_post_meta($profile_id, '_pob_tier_switch_request', $switch_request);
                    update_post_meta($profile_id, '_pob_tier_switch_requested_at', current_time('mysql'));
                    update_post_meta($profile_id, '_pob_tier_switch_agreed', '1');
                    update_user_meta($owner, '_pob_tier_switch_request', $switch_request);
                    update_user_meta($owner, '_pob_tier_switch_requested_at', current_time('mysql'));
                } else {
                    delete_post_meta($profile_id, '_pob_tier_switch_request');
                    delete_post_meta($profile_id, '_pob_tier_switch_requested_at');
                    delete_post_meta($profile_id, '_pob_tier_switch_agreed');
                    delete_user_meta($owner, '_pob_tier_switch_request');
                    delete_user_meta($owner, '_pob_tier_switch_requested_at');
                }

                if (method_exists('WP_Freeio_User', 'compute_profile_percent')) {
                    $percent = WP_Freeio_User::compute_profile_percent($profile_id);
                    if (isset($percent['percent'])) {
                        update_post_meta($profile_id, '_freelancer_profile_percent', $percent['percent']);
                    }
                }
            }

            delete_user_meta($owner, '_pob_onboarding_pending');
            update_user_meta($owner, '_pob_onboarding_completed', current_time('mysql'));
            delete_transient('pobws_' . POB_Workspace::VERSION . '_' . get_current_user_id() . '_' . $owner . '_' . $role);
            clean_post_cache($profile_id);
            if (class_exists('POB_Frontend_Sync')) {
                POB_Frontend_Sync::post($profile_id);
            }

            $out = new WP_REST_Response([
                'ok'              => true,
                'role'            => $role,
                'profile_id'      => (int) $profile_id,
                'onboarding'      => self::status($owner, $role, current_user_can('manage_options')),
                'created_listing' => $created_listing,
                'message'         => 'Basic submission for internal review saved. Please complete the rest of your profile details in the dashboard.',
            ]);
            $out->header('Cache-Control', 'private, no-store');
            return $out;
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }
}
POB_Onboarding::boot();
