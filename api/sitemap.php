<?php
/**
 * XML Sitemap Generator
 *
 * Serves the sitemap only from the configured base domain (apex or www) to
 * establish a single authoritative source. Subdomain and foreign-host requests
 * return 404 to prevent duplicate sitemap discovery by search engines. The
 * domain is not hardcoded: it comes from the base_domain config, so the same
 * code serves aviationwx.org and any self-hosted domain.
 *
 * Usage: https://<base_domain>/sitemap.xml (via .htaccess rewrite)
 */

require_once __DIR__ . '/../lib/config.php';
require_once __DIR__ . '/../lib/sitemap.php';

// Single authoritative sitemap: serve only from the configured base domain.
$host = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : '';
$baseDomain = getBaseDomain();

if (!shouldServeSitemapForHost($host, $baseDomain)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo "404 Not Found\n\n";
    echo "Sitemap is only available at https://" . $baseDomain . "/sitemap.xml\n";
    exit;
}

header('Content-Type: application/xml; charset=utf-8');

// Get all sitemap URLs
$urls = getAllSitemapUrls();

if (empty($urls)) {
    http_response_code(500);
    die('<?xml version="1.0" encoding="UTF-8"?><error>Configuration error</error>');
}

// Start XML output
echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"' . "\n";
echo '        xmlns:image="http://www.google.com/schemas/sitemap-image/1.1"' . "\n";
echo '        xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"' . "\n";
echo '        xsi:schemaLocation="http://www.sitemaps.org/schemas/sitemap/0.9' . "\n";
echo '        http://www.sitemaps.org/schemas/sitemap/0.9/sitemap.xsd">' . "\n";

foreach ($urls as $url) {
    echo "  <url>\n";
    echo "    <loc>" . htmlspecialchars($url['loc']) . "</loc>\n";
    echo "    <lastmod>{$url['lastmod']}</lastmod>\n";
    echo "    <changefreq>{$url['changefreq']}</changefreq>\n";
    echo "    <priority>{$url['priority']}</priority>\n";
    if (!empty($url['images']) && is_array($url['images'])) {
        foreach ($url['images'] as $image) {
            echo renderSitemapImageXml($image);
        }
    }
    echo "  </url>\n";
}

echo '</urlset>' . "\n";
