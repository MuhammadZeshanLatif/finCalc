<?php
defined('ABSPATH') || exit;

$root = gag_site_root();
$path = gag_request_path();

if ($path === '/sitemap.xml') {
    status_header(200);
    require $root . '/sitemap.php';
    return;
}

if (preg_match('~^/blog/([a-z0-9]+(?:-[a-z0-9]+)*)$~D', $path, $match)) {
    $static_guide = $root . $path . '/index.html';
    $post = gag_wordpress_post_rows(['slug' => 'eq.' . $match[1], 'limit' => 1, 'select' => 'original_guide'])[0] ?? [];
    if (!is_file($static_guide) || empty($post['original_guide'])) {
        status_header(200);
        $_GET['slug'] = $match[1];
        require $root . '/blog-router.php';
        return;
    }
}

$page = $root . '/404.html';
if (preg_match('~^/(?:[a-z0-9-]+(?:/[a-z0-9-]+)*)?$~D', $path) &&
    !preg_match('~^/(?:404|admin|wordpress)(?:/|$)~D', $path)) {
    $candidate = $root . rtrim($path, '/') . '/index.html';
    if (is_file($candidate)) $page = $candidate;
}
status_header($page === $root . '/404.html' ? 404 : 200);
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-cache');
echo gag_wordpress_page(file_get_contents($page), $path);
