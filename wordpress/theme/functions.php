<?php
defined('ABSPATH') || exit;

function gag_site_root() {
    return dirname(untrailingslashit(ABSPATH));
}

function gag_request_path() {
    $path = wp_parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    $prefix = rtrim((string) wp_parse_url(site_url(), PHP_URL_PATH), '/');
    if ($prefix !== '' && ($path === $prefix || strpos($path, $prefix . '/') === 0)) {
        $path = substr($path, strlen($prefix));
    }
    return rtrim($path, '/') ?: '/';
}

function gag_site_live() {
    return is_file(gag_site_root() . '/.wordpress-live');
}

function gag_wordpress_page($html, $path) {
    if (!gag_site_live()) header('X-Robots-Tag: noindex, nofollow', true);
    $tags = '<meta name="gag-wordpress-posts" content="' . esc_url(rest_url('gag/v1/posts')) . '">' .
        '<meta name="gag-wordpress-route" content="' . esc_attr($path) . '">';
    return str_replace('</head>', $tags . '</head>', $html);
}

function gag_guide_fingerprint(WP_Post $post) {
    return hash('sha256', serialize([$post->post_name, $post->post_title, $post->post_content, $post->post_excerpt, (int) get_post_thumbnail_id($post)]));
}

function gag_original_guide(WP_Post $post) {
    return get_post_meta($post->ID, '_gag_original_guide', true) === gag_guide_fingerprint($post);
}

add_action('after_setup_theme', function () {
    add_theme_support('post-thumbnails');
    add_theme_support('editor-styles');
});

// The existing URLs and SEO headers are emitted by this theme, including pages
// whose calculator markup is prerendered outside WordPress.
remove_action('template_redirect', 'redirect_canonical');
remove_action('template_redirect', 'wp_old_slug_redirect');
add_filter('rest_pre_serve_request', function ($served) {
    if (!gag_site_live()) header('X-Robots-Tag: noindex, nofollow', true);
    return $served;
});

function gag_post_html($post) {
    $previous = $GLOBALS['post'] ?? null;
    $GLOBALS['post'] = $post;
    try {
        $html = wp_kses_post(apply_filters('the_content', $post->post_content));
    } finally {
        $GLOBALS['post'] = $previous;
    }
    // WordPress blocks can supply their own anchors. Add stable IDs to others
    // so the existing article table of contents works for WordPress posts.
    $used = [];
    preg_match_all('/\bid="([^"]+)"/i', $html, $ids);
    foreach ($ids[1] as $id) $used[$id] = true;
    return preg_replace_callback('~<h([23])\b([^>]*)>(.*?)</h\1>~is', function ($m) use (&$used) {
        if (preg_match('/\bid\s*=/i', $m[2])) return $m[0];
        $base = sanitize_title(wp_strip_all_tags($m[3])) ?: 'section';
        $id = $base;
        for ($n = 2; isset($used[$id]); $n++) $id = $base . '-' . $n;
        $used[$id] = true;
        return '<h' . $m[1] . ' id="' . esc_attr($id) . '"' . $m[2] . '>' . $m[3] . '</h' . $m[1] . '>';
    }, $html);
}

function gag_wordpress_post_rows(array $query = []) {
    $args = [
        'post_type' => 'post',
        'post_status' => 'publish',
        'has_password' => false,
        'posts_per_page' => min(1000, max(1, (int) ($query['limit'] ?? 100))),
        'orderby' => 'date',
        'order' => 'DESC',
        'no_found_rows' => true,
        'ignore_sticky_posts' => true,
        'date_query' => [['column' => 'post_date_gmt', 'before' => gmdate('Y-m-d H:i:s'), 'inclusive' => true]],
    ];
    if (isset($query['slug'])) $args['name'] = substr($query['slug'], 3);
    $fields = isset($query['select']) && $query['select'] !== '*' ? explode(',', $query['select']) : null;
    $rows = [];
    foreach (get_posts($args) as $article) {
        $row = [
            'slug' => $article->post_name,
            'published_at' => get_post_time('c', true, $article),
            'updated_at' => get_post_modified_time('c', true, $article),
        ];
        if ($fields && !array_diff($fields, array_keys($row))) {
            $rows[] = array_intersect_key($row, array_flip($fields));
            continue;
        }
        $image_id = get_post_thumbnail_id($article);
        $categories = get_the_category($article->ID);
        $tags = wp_get_post_tags($article->ID, ['fields' => 'names']);
        $title = wp_specialchars_decode(get_the_title($article), ENT_QUOTES);
        $excerpt = wp_specialchars_decode(wp_strip_all_tags(get_the_excerpt($article)), ENT_QUOTES);
        $row += [
            'id' => (string) $article->ID,
            'title' => $title,
            'excerpt' => $excerpt,
            'category' => $categories[0]->name ?? 'Personal Finance',
            'author' => get_post_meta($article->ID, '_gag_byline', true) ?: 'The GAG Calculator Editorial Team',
            'image' => ($image_id ? wp_get_attachment_image_url($image_id, 'full') : '') ?: get_post_meta($article->ID, '_gag_image', true),
            'image_alt' => ($image_id ? get_post_meta($image_id, '_wp_attachment_image_alt', true) : '') ?: get_post_meta($article->ID, '_gag_image_alt', true),
            'og_image' => get_post_meta($article->ID, '_gag_og_image', true),
            'seo_title' => get_post_meta($article->ID, '_gag_seo_title', true),
            'seo_description' => get_post_meta($article->ID, '_gag_seo_description', true),
            'social_description' => get_post_meta($article->ID, '_gag_social_description', true),
            'canonical_url' => get_post_meta($article->ID, '_gag_canonical_url', true),
            'calc_link' => get_post_meta($article->ID, '_gag_calc_link', true),
            'tags' => is_wp_error($tags) ? [] : $tags,
            'status' => 'published',
            'original_guide' => gag_original_guide($article),
        ];
        if (!$fields || in_array('content', $fields, true)) $row['content'] = '<!--fc-html-->' . gag_post_html($article);
        $rows[] = $fields ? array_intersect_key($row, array_flip($fields)) : $row;
    }
    return $rows;
}

add_action('rest_api_init', function () {
    register_rest_route('gag/v1', '/posts', [
        'methods' => WP_REST_Server::READABLE,
        'permission_callback' => '__return_true',
        'args' => [
            'slug' => ['type' => 'string', 'pattern' => '^[a-z0-9]+(?:-[a-z0-9]+)*$'],
        ],
        'callback' => function (WP_REST_Request $request) {
            $slug = $request->get_param('slug');
            return $slug
                ? gag_wordpress_post_rows(['slug' => 'eq.' . $slug, 'limit' => 1])
                : gag_wordpress_post_rows(['select' => 'slug,title,excerpt,image,calc_link,published_at,status,original_guide', 'limit' => 500]);
        },
    ]);
});

add_action('admin_menu', function () {
    add_management_page('Calculator website', 'Calculator website', 'manage_options', 'gag-cutover', 'gag_cutover_screen');
});

function gag_cutover_screen() {
    if (!current_user_can('manage_options')) wp_die('Access denied.');
    $site = untrailingslashit(site_url());
    $home = substr($site, 0, -strlen('/wordpress'));
    $correct_path = substr($site, -strlen('/wordpress')) === '/wordpress';
    $marker = gag_site_root() . '/.wordpress-live';
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['gag_import_posts'])) {
        check_admin_referer('gag_import');
        $result = gag_import_post_file($_FILES['gag_export'] ?? []);
        if (is_wp_error($result)) {
            echo '<div class="notice notice-error"><p>' . esc_html($result->get_error_message()) . '</p></div>';
        } else {
            echo '<div class="notice notice-success"><p>' . esc_html(sprintf('Imported %d posts; %d posts already existed.', $result['created'], $result['existing'])) . '</p></div>';
        }
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['gag_enable_wordpress'])) {
        check_admin_referer('gag_cutover');
        if (!$correct_path || !get_option('gag_posts_imported') || !is_file(gag_site_root() . '/index.html') || !is_file(gag_site_root() . '/blog-shell.html')) {
            echo '<div class="notice notice-error"><p>The Calculator build, /wordpress installation, and a completed post import are required.</p></div>';
        } else {
            $previous_options = [
                'home' => get_option('home'),
                'permalink_structure' => get_option('permalink_structure'),
                'blog_public' => get_option('blog_public'),
            ];
            update_option('home', $home);
            update_option('permalink_structure', '/blog/%postname%');
            update_option('blog_public', 1);
            flush_rewrite_rules(false);
            if (file_put_contents($marker, "wordpress\n", LOCK_EX) === false) {
                foreach ($previous_options as $key => $value) update_option($key, $value);
                flush_rewrite_rules(false);
                echo '<div class="notice notice-error"><p>The public switch file could not be saved.</p></div>';
            }
        }
    }
    ?>
    <div class="wrap">
      <h1>Calculator website</h1>
      <p>Public mode: <strong><?php echo gag_site_live() ? 'WordPress' : 'Staging'; ?></strong></p>
      <p><a href="<?php echo esc_url(site_url('/')); ?>">Open website preview</a></p>
      <form method="post" enctype="multipart/form-data">
        <?php wp_nonce_field('gag_import'); ?>
        <p><label for="gag-export">Private blog export (JSON)</label>
        <input type="file" accept=".json,application/json" name="gag_export" id="gag-export" required></p>
        <?php submit_button('Import existing posts', 'secondary', 'gag_import_posts'); ?>
      </form>
      <?php if (!gag_site_live() && $correct_path && get_option('gag_posts_imported')) : ?>
        <form method="post">
          <?php wp_nonce_field('gag_cutover'); ?>
          <?php submit_button('Make WordPress live', 'primary', 'gag_enable_wordpress'); ?>
        </form>
      <?php endif; ?>
    </div>
    <?php
}

function gag_import_post_file(array $file) {
    if (!current_user_can('manage_options') || empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name']) ||
        !empty($file['error']) || $file['size'] > 12 * 1024 * 1024) {
        return new WP_Error('gag_export', 'Select a valid export file up to 12 MB.');
    }
    $data = json_decode(file_get_contents($file['tmp_name']), true);
    if (($data['format'] ?? null) !== 1 || empty($data['posts']) || !is_array($data['posts'])) {
        return new WP_Error('gag_export', 'The selected file is not a Calculator export.');
    }
    if (!add_option('gag_import_lock', time(), '', false)) {
        return new WP_Error('gag_import_busy', 'A post import is already running.');
    }
    $result = ['created' => 0, 'existing' => 0];
    try {
        if (function_exists('set_time_limit')) set_time_limit(120);
        foreach ($data['posts'] as $record) {
            $slug = $record['slug'] ?? '';
            $date = strtotime($record['publishedAt'] ?? '');
            if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $slug) || empty($record['title']) ||
                (!in_array($record['status'], ['draft', 'published'], true)) ||
                ($record['status'] === 'published' && !$date)) {
                return new WP_Error('gag_export', 'A record has an invalid slug, title, status or publish date.');
            }
            if (get_page_by_path($slug, OBJECT, 'post')) {
                $result['existing']++;
                continue;
            }
            $status = $record['status'] === 'draft' ? 'draft' : ($date > time() ? 'future' : 'publish');
            $args = [
                'post_type' => 'post',
                'post_status' => $status,
                'post_name' => $slug,
                'post_title' => sanitize_text_field($record['title']),
                'post_excerpt' => sanitize_textarea_field($record['excerpt'] ?? ''),
                'post_content' => wp_kses_post($record['content'] ?? ''),
                'post_author' => get_current_user_id(),
                'tags_input' => array_map('sanitize_text_field', $record['tags'] ?? []),
            ];
            if ($date) {
                $args['post_date_gmt'] = gmdate('Y-m-d H:i:s', $date);
                $args['post_date'] = get_date_from_gmt($args['post_date_gmt']);
            }
            $category = sanitize_text_field($record['category'] ?? '');
            if ($category) {
                $category_id = wp_create_category($category);
                if ($category_id) $args['post_category'] = [$category_id];
            }
            $id = wp_insert_post(wp_slash($args), true);
            if (is_wp_error($id)) return $id;
            $meta = [
                '_gag_byline' => 'author',
                '_gag_image' => 'image',
                '_gag_image_alt' => 'imageAlt',
                '_gag_og_image' => 'ogImage',
                '_gag_seo_title' => 'seoTitle',
                '_gag_seo_description' => 'seoDescription',
                '_gag_social_description' => 'socialDescription',
                '_gag_calc_link' => 'calcLink',
            ];
            foreach ($meta as $key => $field) {
                if (!empty($record[$field])) update_post_meta($id, $key, sanitize_text_field($record[$field]));
            }
            if (!empty($record['canonicalUrl'])) update_post_meta($id, '_gag_canonical_url', esc_url_raw($record['canonicalUrl']));
            if (!empty($record['guide'])) update_post_meta($id, '_gag_original_guide', gag_guide_fingerprint(get_post($id)));
            $result['created']++;
        }
        update_option('gag_posts_imported', count($data['posts']), false);
    } finally {
        delete_option('gag_import_lock');
    }
    return $result;
}
