<?php
/**
 * SEO Utilities for AviationWX.org
 * Provides functions for generating structured data, Open Graph tags, and meta tags
 */

require_once __DIR__ . '/address-formatter.php';
require_once __DIR__ . '/public-api/config.php';

/**
 * Get the current page URL (canonical)
 * 
 * Returns the canonical URL for the current page. For airport pages, always uses
 * the subdomain URL format (e.g., https://kspb.aviationwx.org) regardless of how
 * the page was accessed.
 * 
 * Always uses HTTPS protocol for canonical URLs since all HTTP requests redirect
 * to HTTPS via nginx. This ensures canonical URLs are consistent regardless of
 * how the page was initially accessed.
 * 
 * @param string|null $airportId Optional airport ID to generate subdomain URL
 * @return string Canonical URL (always HTTPS, host + path, query params removed)
 */
function getCanonicalUrl($airportId = null) {
    // Always use HTTPS for canonical URLs - HTTP redirects to HTTPS via nginx (301)
    $protocol = 'https';
    
    // If airport ID is provided, use subdomain URL based on the primary
    // identifier (ICAO > IATA > FAA > config key) so aliases like gic
    // canonicalize to their primary identifier (kgic).
    if ($airportId) {
        $primary = getPrimaryIdentifier($airportId);
        return $protocol . '://' . strtolower($primary) . '.aviationwx.org';
    }
    
    // Otherwise, use current host (strip www. prefix for consistency)
    $host = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : 'aviationwx.org';
    // Remove www. prefix - www.aviationwx.org redirects to aviationwx.org
    if (strpos($host, 'www.') === 0) {
        $host = substr($host, 4);
    }
    // Remove port if present (for local dev)
    $host = preg_replace('/:\d+$/', '', $host);
    
    $path = isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '/';
    // Remove query parameters for canonical URL
    $path = strtok($path, '?');
    return $protocol . '://' . $host . $path;
}

/**
 * Get base URL (protocol + domain)
 * 
 * Returns the base URL for the current request (protocol + host).
 * Used for generating absolute URLs in structured data and meta tags.
 * 
 * Always uses HTTPS protocol since all HTTP requests redirect to HTTPS via nginx.
 * 
 * @return string Base URL (e.g., 'https://aviationwx.org')
 */
function getBaseUrl() {
    // Always use HTTPS - HTTP redirects to HTTPS via nginx (301)
    $protocol = 'https';
    $host = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : 'aviationwx.org';
    // Remove www. prefix for consistency
    if (strpos($host, 'www.') === 0) {
        $host = substr($host, 4);
    }
    // Remove port if present (for local dev)
    $host = preg_replace('/:\d+$/', '', $host);
    return $protocol . '://' . $host;
}

/**
 * Resolve the canonical slug for the current guide request.
 *
 * Strips a leading /guides/ prefix, the .md extension, and trailing slashes
 * so variants collapse to one slug. The index (README) resolves to the empty
 * string.
 *
 * @return string The canonical guide slug, or empty string for the index.
 */
function getGuideCanonicalSlug(): string {
    $path = isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '/';
    $path = strtok($path, '?');
    $path = preg_replace('#^/+|/+$#', '', $path);

    // Strip an optional /guides/ prefix so path-based and subdomain routes
    // resolve to the same canonical slug.
    if (preg_match('#^guides/(.+)$#', $path, $m)) {
        $path = $m[1];
    } elseif (preg_match('#^guides$#', $path)) {
        return '';
    }

    $path = rtrim($path, '/');
    $path = preg_replace('/\.md$/i', '', $path);

    if ($path === '' || preg_match('#^README$#i', $path)) {
        return '';
    }

    return $path;
}

/**
 * Resolve a guide slug to a real guide file on disk.
 *
 * Returns the path to a guide that exists, or null when the slug is unsafe
 * or no matching guide file is found. Callers treat null as "does not
 * resolve" and use the returned path directly for reads.
 *
 * @param string $slug Candidate guide slug.
 * @return string|null The absolute path to the guide file, or null.
 */
function resolveGuideFile(string $slug): ?string {
    $guidesDir = __DIR__ . '/../guides';

    if ($slug === '') {
        // Index resolves to the first present README.
        foreach (['README.md', 'readme.md'] as $readme) {
            $path = $guidesDir . '/' . $readme;
            if (is_file($path)) {
                return $path;
            }
        }
        return null;
    }

    // Guide slugs are numbered install guides or unnumbered reference content
    // (faq-, reference-), matching the prefixes scripts/validate-guides.php
    // accepts. Reject anything that could escape the guides directory via a
    // path separator or dot segment.
    if (!preg_match('/^(\d+|faq|reference)-[a-z0-9-]+$/', $slug)) {
        return null;
    }

    $path = $guidesDir . '/' . $slug . '.md';
    return is_file($path) ? $path : null;
}

/**
 * Build the canonical URL for a guide slug.
 *
 * @param string $slug The canonical guide slug, or empty string for the index.
 * @return string Absolute HTTPS canonical URL on the guides subdomain.
 */
function getGuideCanonicalUrl(string $slug = ''): string {
    $baseDomain = getBaseDomain();
    if ($slug === '') {
        return 'https://guides.' . $baseDomain . '/';
    }
    return 'https://guides.' . $baseDomain . '/' . $slug;
}

/**
 * Rewrite local guide links in rendered Markdown to extensionless URLs.
 *
 * Only bare same-directory .md filenames that resolve to a real guide are
 * touched; external, rooted, and non-guide documentation links stay intact.
 * README links to the index.
 *
 * @param string $html Rendered guide HTML.
 * @return string HTML with local guide hrefs normalized.
 */
function normalizeGuideLinks(string $html): string {
    return preg_replace_callback(
        '/href="([^"]*\.md(?:\?[^"]*)?(?:#[^"]*)?)"/',
        function ($m) {
            $raw = $m[1];
            if (preg_match('/^([^?#]*)(\?[^#]*)?(#[^#]*)?$/', $raw, $parts) !== 1) {
                return $m[0];
            }
            $path = $parts[1];
            $suffix = ($parts[2] ?? '') . ($parts[3] ?? '');

            // Only a bare same-directory filename is a candidate guide link.
            if ($path === '' || strpos($path, '/') !== false || strpos($path, '\\') !== false) {
                return $m[0];
            }

            $slug = preg_replace('/\.md$/i', '', $path);
            if (strcasecmp($slug, 'README') === 0) {
                return 'href="/' . $suffix . '"';
            }

            if (resolveGuideFile($slug) === null) {
                return $m[0];
            }
            return 'href="' . $slug . $suffix . '"';
        },
        $html
    );
}

/**
 * Generate Organization structured data (JSON-LD) for homepage
 * 
 * Creates Schema.org Organization structured data for the homepage.
 * Includes name, URL, logo, description, social links, and contact information.
 * 
 * @return array Schema.org Organization JSON-LD structure
 */
function generateOrganizationSchema() {
    $baseUrl = getBaseUrl();
    return [
        '@context' => 'https://schema.org',
        '@type' => 'Organization',
        'name' => 'AviationWX.org',
        'url' => $baseUrl,
        'logo' => getLogoUrl(),
        'description' => 'Free real-time aviation weather with live airport webcams and runway conditions for pilots',
        'sameAs' => [
            'https://github.com/alexwitherspoon/aviationwx'
        ],
        'contactPoint' => [
            '@type' => 'ContactPoint',
            'email' => 'contact@aviationwx.org',
            'contactType' => 'Customer Service'
        ]
    ];
}

/**
 * Generate WebSite structured data (JSON-LD) with SearchAction for homepage
 * 
 * Creates Schema.org WebSite structured data that enables Google's
 * Sitelinks Search Box feature. Users can search for airports directly
 * from Google search results using the subdomain URL pattern.
 * 
 * @return array Schema.org WebSite JSON-LD structure
 */
function generateWebSiteSchema() {
    return [
        '@context' => 'https://schema.org',
        '@type' => 'WebSite',
        'name' => 'AviationWX.org',
        'alternateName' => ['AviationWX', 'Aviation Weather'],
        'url' => 'https://aviationwx.org',
        'description' => 'Free real-time aviation weather with live airport webcams and runway conditions for pilots',
        'potentialAction' => [
            '@type' => 'SearchAction',
            'target' => [
                '@type' => 'EntryPoint',
                'urlTemplate' => 'https://{search_term_string}.aviationwx.org'
            ],
            'query-input' => 'required name=search_term_string'
        ]
    ];
}

/**
 * Generate Airport structured data (JSON-LD) for airport pages
 *
 * Creates Schema.org Airport structured data for airport pages.
 * Uses the specific Airport type (better than generic LocalBusiness) with
 * aviation-specific properties like icaoCode, iataCode, and a sameAs URL
 * for the airport on AirNav (primary identifier).
 *
 * PostalAddress is omitted when the configured address is GPS-style text
 * (addressLooksLikeGpsCoordinates); location is expressed with GeoCoordinates only.
 *
 * Metadata only, by contract: no live observation values (flight category, wind,
 * temperature) belong here. Machine-readable observations go through the vetted API
 * endpoint, never this schema block.
 *
 * @param array $airport Airport configuration array
 * @param string $airportId Airport ID (e.g., 'kspb')
 * @return array Schema.org Airport JSON-LD structure
 */
function generateAirportSchema($airport, $airportId) {
    $primary = getPrimaryIdentifier($airportId, $airport);
    $airportUrl = 'https://' . strtolower($primary) . '.aviationwx.org';
    
    $formalIdentifier = getFormalIdentifierForDisplay($airport);
    $descriptionIdentifierSuffix = $formalIdentifier !== null ? ' (' . $formalIdentifier . ')' : '';
    
    // Build alternate names from all available identifiers
    $alternateNames = [$airport['name']];
    if (!empty($airport['icao'])) {
        $alternateNames[] = $airport['icao'];
    }
    if (!empty($airport['iata'])) {
        $alternateNames[] = $airport['iata'];
    }
    if (!empty($airport['faa']) && $airport['faa'] !== ($airport['icao'] ?? '')) {
        $alternateNames[] = $airport['faa'];
    }
    $alternateNames = array_unique($alternateNames);
    
    $schema = [
        '@context' => 'https://schema.org',
        '@type' => 'Airport',
        'name' => $airport['name'],
        'alternateName' => $alternateNames,
        'description' => 'Live webcams and real-time weather conditions for ' . $airport['name'] . $descriptionIdentifierSuffix,
        'url' => $airportUrl
    ];
    
    if ($formalIdentifier !== null) {
        $schema['identifier'] = $formalIdentifier;
    }
    
    // Add ICAO code if available
    if (!empty($airport['icao'])) {
        $schema['icaoCode'] = $airport['icao'];
    }
    
    // Add IATA code if available
    if (!empty($airport['iata'])) {
        $schema['iataCode'] = $airport['iata'];
    }
    
    if ($formalIdentifier !== null) {
        $schema['sameAs'] = ['https://www.airnav.com/airport/' . $formalIdentifier];
    }
    
    $addr = isset($airport['address']) ? trim((string) $airport['address']) : '';
    if ($addr !== '' && !addressLooksLikeGpsCoordinates($addr)) {
        $schema['address'] = [
            '@type' => 'PostalAddress',
            'addressLocality' => $addr
        ];
    }
    
    // Add geo coordinates if available
    if (isset($airport['lat']) && isset($airport['lon'])) {
        $schema['geo'] = [
            '@type' => 'GeoCoordinates',
            'latitude' => $airport['lat'],
            'longitude' => $airport['lon']
        ];
    }
    
    // Add webcam images if available (emphasize live webcams in structured data)
    if (isset($airport['webcams']) && is_array($airport['webcams']) && count($airport['webcams']) > 0) {
        $images = [];
        foreach ($airport['webcams'] as $index => $cam) {
            // Public API image URL: the subdomain endpoint serves the
            // dashboard only, and crawlers read the schema without it.
            // Precomputed variant under the size cap, no transform at fetch time.
            $webcamUrl = buildSocialCardImageUrl($airportId, $index) ?? getDefaultSocialCardImageUrl();
            $images[] = $webcamUrl;
        }
        if (!empty($images)) {
            $schema['image'] = count($images) === 1 ? $images[0] : $images;
        }
        // Update description to emphasize live webcams
        $webcamCount = count($airport['webcams']);
        $schema['description'] = 'Live webcams (' . $webcamCount . ' camera' . ($webcamCount > 1 ? 's' : '') . ') and real-time runway conditions for ' . $airport['name'] . $descriptionIdentifierSuffix;
    }
    
    // Add service description emphasizing live webcams and runway conditions
    $services = ['Live Airport Webcams', 'Real-time Runway Conditions', 'Aviation Weather Data'];
    $schema['hasOfferCatalog'] = [
        '@type' => 'OfferCatalog',
        'name' => 'Aviation Services',
        'itemListElement' => array_map(function($service) {
            return [
                '@type' => 'Offer',
                'itemOffered' => [
                    '@type' => 'Service',
                    'name' => $service
                ]
            ];
        }, $services)
    ];
    
    return $schema;
}

/**
 * Generate BreadcrumbList structured data (JSON-LD)
 * 
 * Creates Schema.org BreadcrumbList for navigation breadcrumbs.
 * Helps search engines understand site hierarchy and can display
 * breadcrumb trails in search results instead of raw URLs.
 * 
 * @param array $items Array of breadcrumb items, each with 'name' and optional 'url'
 *                     The last item should NOT have a 'url' (it's the current page)
 * @return array Schema.org BreadcrumbList JSON-LD structure
 */
function generateBreadcrumbSchema($items) {
    $elements = [];
    foreach ($items as $i => $item) {
        $element = [
            '@type' => 'ListItem',
            'position' => $i + 1,
            'name' => $item['name']
        ];
        // Only add 'item' URL if provided (last breadcrumb shouldn't have URL)
        if (isset($item['url']) && !empty($item['url'])) {
            $element['item'] = $item['url'];
        }
        $elements[] = $element;
    }
    return [
        '@context' => 'https://schema.org',
        '@type' => 'BreadcrumbList',
        'itemListElement' => $elements
    ];
}

/**
 * Generate breadcrumbs for airport pages
 * 
 * Creates a simple two-level breadcrumb: Home > Airport Name
 * 
 * @param array $airport Airport configuration array
 * @return array Schema.org BreadcrumbList JSON-LD structure
 */
function generateAirportBreadcrumbs(array $airport) {
    $formalIdentifier = getFormalIdentifierForDisplay($airport);
    $crumbLabel = $formalIdentifier !== null
        ? $formalIdentifier . ' - ' . $airport['name']
        : $airport['name'];

    return generateBreadcrumbSchema([
        ['name' => 'AviationWX', 'url' => 'https://aviationwx.org'],
        ['name' => $crumbLabel]
    ]);
}

/**
 * Generate breadcrumbs for guide pages
 * 
 * Creates breadcrumbs for guides: Home > Guides > [Guide Name] (if not index)
 * 
 * @param string|null $guideTitle Title of the current guide (null for index page)
 * @return array Schema.org BreadcrumbList JSON-LD structure
 */
function generateGuideBreadcrumbs($guideTitle = null) {
    $items = [
        ['name' => 'Home', 'url' => 'https://aviationwx.org'],
    ];
    
    if ($guideTitle !== null) {
        // Individual guide page
        $items[] = ['name' => 'Guides', 'url' => 'https://guides.aviationwx.org'];
        $items[] = ['name' => $guideTitle];
    } else {
        // Guides index page
        $items[] = ['name' => 'Guides'];
    }
    
    return generateBreadcrumbSchema($items);
}

/**
 * Generate Article structured data (JSON-LD) for guide pages
 * 
 * Creates Schema.org Article structured data for individual guide pages.
 * Helps search engines understand the content type and can enable rich
 * results like article snippets in search results.
 * 
 * @param string $title Article headline/title
 * @param string $description Article description/summary
 * @param string $url Canonical URL of the article
 * @param string $datePublished ISO 8601 date when article was first published
 * @param string $dateModified ISO 8601 date when article was last modified
 * @param string|null $image Optional image URL for the article
 * @return array Schema.org Article JSON-LD structure
 */
function generateArticleSchema(string $title, string $description, string $url, string $datePublished, string $dateModified, ?string $image = null): array {
    $schema = [
        '@context' => 'https://schema.org',
        '@type' => 'Article',
        'headline' => $title,
        'description' => $description,
        'url' => $url,
        'datePublished' => $datePublished,
        'dateModified' => $dateModified,
        'author' => [
            '@type' => 'Organization',
            'name' => 'AviationWX.org',
            'url' => 'https://aviationwx.org'
        ],
        'publisher' => [
            '@type' => 'Organization',
            'name' => 'AviationWX.org',
            'url' => 'https://aviationwx.org',
            'logo' => [
                '@type' => 'ImageObject',
                'url' => getLogoUrl()
            ]
        ],
        'mainEntityOfPage' => [
            '@type' => 'WebPage',
            '@id' => $url
        ]
    ];
    
    // Add image if provided
    if ($image) {
        $schema['image'] = $image;
    }
    
    return $schema;
}

/**
 * Extract a meta description from markdown content
 * 
 * Automatically extracts the first paragraph after the H1 heading
 * to use as a meta description. Falls back to a default if extraction fails.
 * Truncates to ~155 characters for optimal SEO.
 * 
 * @param string $markdownContent Raw markdown content
 * @param string $fallback Fallback description if extraction fails
 * @return string Meta description (max ~160 chars)
 */
function extractMetaDescriptionFromMarkdown($markdownContent, $fallback = 'AviationWX guide for airport weather installations.') {
    // Normalize line endings
    $content = str_replace(["\r\n", "\r"], "\n", $markdownContent);
    
    // Split into lines and find first real paragraph after H1
    $lines = explode("\n", $content);
    $foundH1 = false;
    $paragraphLines = [];
    $inParagraph = false;
    
    foreach ($lines as $line) {
        $trimmedLine = trim($line);
        
        // Skip until we find the H1
        if (!$foundH1) {
            if (preg_match('/^#\s+/', $trimmedLine)) {
                $foundH1 = true;
            }
            continue;
        }
        
        // Skip empty lines before first paragraph
        if (empty($trimmedLine)) {
            if ($inParagraph) {
                // End of paragraph
                break;
            }
            continue;
        }
        
        // Skip H2+ headings, lists, code blocks, etc.
        if (preg_match('/^(#{2,}|\*|-|\d+\.|\||```|>)/', $trimmedLine)) {
            if ($inParagraph) {
                break; // Stop if we hit another element after starting a paragraph
            }
            continue;
        }
        
        // This is paragraph content
        $inParagraph = true;
        $paragraphLines[] = $trimmedLine;
    }
    
    if (!empty($paragraphLines)) {
        $firstParagraph = implode(' ', $paragraphLines);
        
        // Remove any markdown formatting (links, bold, etc.)
        $firstParagraph = preg_replace('/\[([^\]]+)\]\([^)]+\)/', '$1', $firstParagraph); // Links
        $firstParagraph = preg_replace('/\*\*([^*]+)\*\*/', '$1', $firstParagraph); // Bold
        $firstParagraph = preg_replace('/\*([^*]+)\*/', '$1', $firstParagraph); // Italic
        $firstParagraph = preg_replace('/`([^`]+)`/', '$1', $firstParagraph); // Code
        $firstParagraph = strip_tags($firstParagraph);
        $firstParagraph = trim($firstParagraph);
        
        // Truncate to ~155 chars at word boundary
        if (strlen($firstParagraph) > 155) {
            $firstParagraph = substr($firstParagraph, 0, 152);
            // Cut at last space to avoid mid-word truncation
            $lastSpace = strrpos($firstParagraph, ' ');
            if ($lastSpace !== false && $lastSpace > 100) {
                $firstParagraph = substr($firstParagraph, 0, $lastSpace);
            }
            $firstParagraph .= '...';
        }
        
        if (!empty($firstParagraph)) {
            return $firstParagraph;
        }
    }
    
    return $fallback;
}

/**
 * Generate Open Graph and Twitter Card meta tags
 * 
 * Creates HTML meta tags for social media sharing (Open Graph and Twitter Cards).
 * Includes title, description, URL, image, and type. Uses default image if none provided.
 * 
 * @param string $title Page title
 * @param string $description Page description
 * @param string $url Canonical URL
 * @param string|null $image Image URL (optional, uses default if null)
 * @param string $type Open Graph type (default: 'website')
 * @return string HTML meta tags (newline-separated)
 */
function generateSocialMetaTags($title, $description, $url, $image = null, $type = 'website') {
    $image = $image ?: getDefaultSocialCardImageUrl();
    
    $tags = [];
    
    // Open Graph tags
    $tags[] = '<meta property="og:title" content="' . htmlspecialchars($title) . '">';
    $tags[] = '<meta property="og:description" content="' . htmlspecialchars($description) . '">';
    $tags[] = '<meta property="og:url" content="' . htmlspecialchars($url) . '">';
    $tags[] = '<meta property="og:type" content="' . htmlspecialchars($type) . '">';
    $tags[] = '<meta property="og:image" content="' . htmlspecialchars($image) . '">';
    $tags[] = '<meta property="og:site_name" content="AviationWX.org">';
    $tags[] = '<meta property="og:locale" content="en_US">';
    
    // Twitter Card tags
    $tags[] = '<meta name="twitter:card" content="summary_large_image">';
    $tags[] = '<meta name="twitter:title" content="' . htmlspecialchars($title) . '">';
    $tags[] = '<meta name="twitter:description" content="' . htmlspecialchars($description) . '">';
    $tags[] = '<meta name="twitter:image" content="' . htmlspecialchars($image) . '">';
    
    return implode("\n    ", $tags);
}

/**
 * Generate enhanced meta tags
 * 
 * Creates standard HTML meta tags including description, keywords, author,
 * robots, and content-language.
 * 
 * @param string $description Page description
 * @param string $keywords Comma-separated keywords (default: empty)
 * @param string $author Author name (default: 'Alex Witherspoon')
 * @return string HTML meta tags (newline-separated)
 */
function generateEnhancedMetaTags($description, $keywords = '', $author = 'Alex Witherspoon') {
    $tags = [];
    
    // Description (if not already set)
    if (!empty($description)) {
        $tags[] = '<meta name="description" content="' . htmlspecialchars($description) . '">';
    }
    
    // Keywords
    if (!empty($keywords)) {
        $tags[] = '<meta name="keywords" content="' . htmlspecialchars($keywords) . '">';
    }
    
    // Author
    if (!empty($author)) {
        $tags[] = '<meta name="author" content="' . htmlspecialchars($author) . '">';
    }
    
    // Robots (allow indexing)
    $tags[] = '<meta name="robots" content="index, follow">';
    
    // Language
    $tags[] = '<meta http-equiv="content-language" content="en">';
    
    return implode("\n    ", $tags);
}

/**
 * Generate canonical URL tag
 * 
 * Creates HTML canonical link tag to prevent duplicate content issues.
 * Uses provided URL or generates canonical URL automatically.
 * 
 * @param string|null $url Canonical URL (optional, auto-generated if null)
 * @return string HTML canonical link tag
 */
function generateCanonicalTag($url = null) {
    $url = $url ?: getCanonicalUrl();
    return '<link rel="canonical" href="' . htmlspecialchars($url) . '">';
}

/**
 * Generate structured data JSON-LD script tag
 * 
 * Wraps structured data in a JSON-LD script tag for embedding in HTML.
 * Formats JSON with pretty printing for readability.
 * 
 * @param array $data Structured data array (Schema.org format)
 * @return string HTML script tag with JSON-LD content
 */
function generateStructuredDataScript($data) {
    return '<script type="application/ld+json">' . "\n" . 
           json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n" . 
           '</script>';
}

/**
 * Generate favicon and icon tags for HTML head
 * 
 * Returns all necessary favicon, Apple touch icon, and manifest links.
 * Includes standard favicons, Android Chrome icons, Apple touch icon, and
 * web app manifest for PWA support.
 * 
 * @return string HTML link and meta tags (newline-separated)
 */
function generateFaviconTags() {
    // Root-relative paths work in all environments (local dev + production)
    $faviconPath = '/public/favicons';
    
    $tags = [];
    
    // Standard favicon (for older browsers)
    $tags[] = '<link rel="icon" type="image/x-icon" href="' . $faviconPath . '/favicon.ico">';
    
    // Modern favicons with sizes (available: 16x16, 32x32)
    $faviconSizes = [16, 32];
    foreach ($faviconSizes as $size) {
        $tags[] = '<link rel="icon" type="image/png" sizes="' . $size . 'x' . $size . '" href="' . $faviconPath . '/favicon-' . $size . 'x' . $size . '.png">';
    }
    
    // Android Chrome icons
    $tags[] = '<link rel="icon" type="image/png" sizes="192x192" href="' . $faviconPath . '/android-chrome-192x192.png">';
    $tags[] = '<link rel="icon" type="image/png" sizes="512x512" href="' . $faviconPath . '/android-chrome-512x512.png">';
    
    // Apple Touch Icon (single file for all iOS devices)
    $tags[] = '<link rel="apple-touch-icon" href="' . $faviconPath . '/apple-touch-icon.png">';
    
    // Web App Manifest (PWA support) - now site.webmanifest
    $tags[] = '<link rel="manifest" href="' . $faviconPath . '/site.webmanifest">';
    
    // Theme color for mobile browsers
    $tags[] = '<meta name="theme-color" content="#3b82f6">';
    
    return implode("\n    ", $tags);
}

/**
 * Get logo URL for structured data
 * 
 * Determines the logo URL for use in structured data. Prefers the horizontal
 * logo (wordmark + icon) in the images directory, then common logo file names
 * in the favicon directory, then falls back to the largest favicon, then to
 * the about-photo image. Prefers SVG then PNG/WebP when available.
 * 
 * @return string Absolute URL to logo/image file
 */
function getLogoUrl() {
    $baseUrl = getBaseUrl();
    
    // Prefer the horizontal logo (wordmark + icon) in public/images/
    $imageDir = __DIR__ . '/../public/images';
    foreach (['logo.svg', 'logo.png', 'logo.webp', 'logo.jpg'] as $logoFile) {
        if (file_exists($imageDir . '/' . $logoFile)) {
            return $baseUrl . '/public/images/' . $logoFile;
        }
    }
    
    // Fall back to common logo file names in the favicon directory
    $faviconDir = __DIR__ . '/../public/favicons';
    foreach (['logo.png', 'logo.jpg', 'logo.svg', 'logo.webp'] as $logoFile) {
        if (file_exists($faviconDir . '/' . $logoFile)) {
            return $baseUrl . '/public/favicons/' . $logoFile;
        }
    }
    
    // Fallback to largest favicon (android-chrome-512x512) if no logo found
    if (file_exists($faviconDir . '/android-chrome-512x512.png')) {
        return $baseUrl . '/public/favicons/android-chrome-512x512.png';
    }
    
    // Final fallback to about-photo (prefer WebP, fallback to JPG)
    $aboutPhotoWebp = __DIR__ . '/../public/images/about-photo.webp';
    $aboutPhotoJpg = __DIR__ . '/../public/images/about-photo.jpg';
    return file_exists($aboutPhotoWebp) 
        ? $baseUrl . '/public/images/about-photo.webp'
        : $baseUrl . '/public/images/about-photo.jpg';
}

/**
 * Default social-card image: the raster brand logo. Open Graph and Twitter
 * cards need a raster (SVG is not rendered there), so this prefers logo.png
 * over the vector and falls back to the about-photo when no raster logo exists.
 *
 * @return string Absolute URL
 */
function getDefaultSocialCardImageUrl(): string
{
    $baseUrl = getBaseUrl();
    $imageDir = __DIR__ . '/../public/images';
    foreach (['logo.png', 'logo.webp', 'logo.jpg'] as $logoFile) {
        if (file_exists($imageDir . '/' . $logoFile)) {
            return $baseUrl . '/public/images/' . $logoFile;
        }
    }

    $aboutPhotoWebp = __DIR__ . '/../public/images/about-photo.webp';
    $aboutPhotoJpg = __DIR__ . '/../public/images/about-photo.jpg';
    return file_exists($aboutPhotoWebp)
        ? $baseUrl . '/public/images/about-photo.webp'
        : $baseUrl . '/public/images/about-photo.jpg';
}

/**
 * Pick the social-card variant height whose longest edge stays under $maxEdge.
 *
 * Social crawlers want one bounded image, not a custom-size transform. The
 * largest variant that keeps the long edge under the cap is the sharpest
 * choice that stays cheap to serve. When source dimensions are unknown, the
 * largest candidate wins; when nothing fits under the cap, the smallest
 * candidate wins. The original is never an option.
 *
 * @param array $candidateHeights Variant heights in any order
 * @param int|null $sourceWidth Source image width, null when unknown
 * @param int|null $sourceHeight Source image height, null when unknown
 * @param int $maxEdge Longest allowed edge in pixels
 * @return int|null Chosen height, or null when no positive candidates remain
 */
function pickSocialCardVariantHeight(array $candidateHeights, ?int $sourceWidth, ?int $sourceHeight, int $maxEdge): ?int
{
    $heights = [];
    foreach ($candidateHeights as $height) {
        if (is_numeric($height)) {
            $height = (int)$height;
            if ($height > 0) {
                $heights[$height] = true;
            }
        }
    }
    if ($heights === []) {
        return null;
    }

    $heights = array_keys($heights);
    rsort($heights);

    $dimensionsKnown = $sourceWidth !== null && $sourceHeight !== null
        && $sourceWidth > 0 && $sourceHeight > 0;

    foreach ($heights as $height) {
        if (!$dimensionsKnown) {
            return $height;
        }
        // Same width derivation the embed srcset uses
        $width = (int)round(($height * $sourceWidth) / $sourceHeight);
        if (max($height, $width) < $maxEdge) {
            return $height;
        }
    }

    // Nothing fits under the cap: take the smallest variant, never the original
    return min($heights);
}

/**
 * Drop variant heights the generator would never produce.
 *
 * The pipeline only writes variants at or below the source height (see the
 * eligibility filter in webcam-format-generation.php). A configured height
 * above the source would render a size= URL the image endpoint 400s, so the
 * no-manifest fallback applies the same rule before picking. Unknown source
 * height keeps every candidate: the best available guess beats no guess.
 *
 * @param array $candidateHeights Variant heights in any order
 * @param int|null $sourceHeight Source image height, null when unknown
 * @return array Eligible heights, re-indexed
 */
function filterGeneratableVariantHeights(array $candidateHeights, ?int $sourceHeight): array
{
    if ($sourceHeight === null) {
        return array_values($candidateHeights);
    }

    return array_values(array_filter($candidateHeights, function ($height) use ($sourceHeight) {
        return $height <= $sourceHeight;
    }));
}

/**
 * Map a configured variant height to the height the generator writes.
 *
 * The pipeline caps variant width at 3840px and renames ultrawide outputs
 * to the recomputed height (see generateVariantsFromOriginal() in
 * lib/webcam-format-generation.php). A size= URL naming the configured
 * height would 400 on those sources, so the no-manifest fallback
 * normalizes candidates to what the generator actually writes. Heights
 * that stay under the cap pass through unchanged.
 *
 * @param int $height Configured variant height
 * @param int|null $sourceWidth Source image width, null when unknown
 * @param int|null $sourceHeight Source image height, null when unknown
 * @return int Height as written, or the input when the cap does not apply
 */
function generatorVariantHeightAsWritten(int $height, ?int $sourceWidth, ?int $sourceHeight): int
{
    // Unknown or non-positive dimensions: nothing to normalize against,
    // the configured height is the best available guess.
    if ($sourceWidth === null || $sourceHeight === null || $sourceWidth <= 0 || $sourceHeight <= 0) {
        return $height;
    }

    // Mirrors the cap block in generateVariantsFromOriginal(): the aspect
    // ratio is a float division and the cap comparison is strict >.
    $aspectRatio = $sourceWidth / $sourceHeight;
    $maxWidth = 3840;
    $targetWidth = (int)round($height * $aspectRatio);
    if ($targetWidth > $maxWidth) {
        return (int)round($maxWidth / $aspectRatio);
    }

    return $height;
}

/**
 * Source dimensions for the no-manifest fallback.
 *
 * Reads the second-newest frame instead of the newest one. During variant
 * generation the newest original is already on disk while its variants are
 * still being written, and the image endpoint serves the last promoted
 * frame through the original.jpg symlink. The second-newest frame is the
 * frame the endpoint is serving during that window, and a social card only
 * needs to be recent, not real time. A single frame leaves no older
 * candidate, so the newest is used. Returns null dimensions when no frame
 * has a readable original; buildSocialCardImageUrl() treats that as
 * nothing to point at and falls back to the brand image.
 *
 * Depends on collectWebcamFrameTimestampsFromFiles (webcam-metadata.php),
 * getImageDimensions (webcam-format-generation.php), and the scan-cache
 * TTL constant; buildSocialCardImageUrl's lazy require of
 * webcam-variant-manifest.php pulls in all of them.
 *
 * @param string $airportId Airport identifier
 * @param int $camIndex Camera index (0-based)
 * @param array|null $knownTimestamps Descending frame timestamps already
 * collected by the manifest scan (getLatestVariantScanTimestamps()), or
 * null to scan the camera directory here
 * @return array Pair of [width, height]; entries are null when unknown
 */
function getFallbackSourceDimensions(string $airportId, int $camIndex, ?array $knownTimestamps = null): array
{
    // This runs on request paths whenever the manifest lookup comes up
    // empty, so cache the scan briefly with the same TTL as the manifest
    // scan: dimensions only change when a frame is promoted, and a social
    // card only needs to be recent, not real time.
    $dimsKey = "webcam_fallback_dims:{$airportId}:{$camIndex}";
    if (function_exists('apcu_fetch')) {
        $cached = @apcu_fetch($dimsKey, $success);
        if ($success && is_array($cached) && count($cached) === 2) {
            return $cached;
        }
    }

    $dimensions = [null, null];
    $timestamps = $knownTimestamps ?? collectWebcamFrameTimestampsFromFiles($airportId, $camIndex);

    // Second-newest first: it is the last fully promoted frame while the
    // newest frame's variants are still generating. The newest is the
    // fallback for a one-frame camera or an unreadable older original.
    $candidates = [];
    if (isset($timestamps[1])) {
        $candidates[] = $timestamps[1];
    }
    if (isset($timestamps[0])) {
        $candidates[] = $timestamps[0];
    }

    foreach ($candidates as $timestamp) {
        $framesDir = getWebcamFramesDir($airportId, $camIndex, $timestamp);
        $originals = @glob($framesDir . '/' . $timestamp . '_original.*');
        if ($originals === false) {
            continue;
        }
        foreach ($originals as $original) {
            $dims = getImageDimensions($original);
            if ($dims !== null) {
                $dimensions = [(int)$dims['width'], (int)$dims['height']];
                break 2;
            }
        }
    }

    if (function_exists('apcu_store')) {
        @apcu_store($dimsKey, $dimensions, WEBCAM_MANIFEST_SCAN_APCU_TTL_SECONDS);
    }

    return $dimensions;
}

/**
 * Build the Open Graph / social card image URL for a webcam.
 *
 * Points at the largest precomputed variant whose long edge stays under the
 * cap, so social crawlers get a bounded image without triggering an
 * on-the-fly transform. Candidates come from the latest variant manifest
 * when one exists, otherwise the configured variant heights the generator
 * could produce for this source. When no candidate stays under the cap,
 * the smallest one wins: an oversized card still renders, a dead URL does
 * not. Returns null when nothing usable is found, including a manifest
 * that lists no variants; callers fall back to the brand image.
 *
 * @param string $airportId Airport identifier
 * @param int $camIndex Camera index (0-based)
 * @param int $maxEdge Longest allowed edge in pixels
 * @return string|null Absolute URL, or null when no variant can be resolved
 */
function buildSocialCardImageUrl(string $airportId, int $camIndex, int $maxEdge = 1600): ?string
{
    // Loaded lazily: most pages include seo.php for meta tags and never
    // touch webcam storage.
    require_once __DIR__ . '/webcam-variant-manifest.php';

    $candidateHeights = [];
    $sourceWidth = null;
    $sourceHeight = null;

    $manifest = getLatestVariantManifest($airportId, $camIndex);
    if ($manifest !== null) {
        $sourceDimensions = $manifest['source_dimensions'] ?? [];
        if (isset($sourceDimensions['width']) && is_numeric($sourceDimensions['width'])
            && (int)$sourceDimensions['width'] > 0) {
            $sourceWidth = (int)$sourceDimensions['width'];
        }
        if (isset($sourceDimensions['height']) && is_numeric($sourceDimensions['height'])
            && (int)$sourceDimensions['height'] > 0) {
            $sourceHeight = (int)$sourceDimensions['height'];
        }
        $variants = $manifest['variants'] ?? [];
        if (is_array($variants)) {
            foreach ($variants as $height => $formats) {
                // The image endpoint defaults to fmt=jpg and 400s when the
                // requested size has no file in that format, so only
                // heights the manifest lists as jpg are safe candidates.
                if (is_array($formats) && in_array('jpg', $formats, true)) {
                    $candidateHeights[] = $height;
                }
            }
        }

        if ($candidateHeights === []) {
            // The manifest is authoritative: empty variants means the
            // pipeline wrote no variant files, so any size= URL would
            // 400. Let the caller fall back to the brand image instead
            // of guessing a configured height.
            return null;
        }
    } else {
        $candidateHeights = getVariantHeights($airportId, $camIndex);
        // Second-newest frame: the one the image endpoint serves while
        // the newest frame's variants are still generating. The frame
        // list usually comes from the manifest scan above, which stored
        // it on the cache entry when the manifest came up empty; the
        // fallback scans on its own when APCu is unavailable.
        $scanTimestamps = getLatestVariantScanTimestamps($airportId, $camIndex);
        [$sourceWidth, $sourceHeight] = getFallbackSourceDimensions($airportId, $camIndex, $scanTimestamps);
        // No readable original anywhere: the endpoint has nothing to derive
        // a variant from, so every size= URL would dead-end. Return null
        // and let the caller fall back to the brand image instead of
        // guessing a configured height.
        if ($sourceWidth === null && $sourceHeight === null) {
            return null;
        }
        // Mirror the generator's write rules so a size= URL always names a
        // file the pipeline produces: heights above the source are never
        // written, and ultrawide outputs are renamed under the 3840px
        // width cap. A rename only fires when the configured width is over
        // the cap and lands at or below the source height, so this never
        // re-admits a candidate the filter dropped.
        $candidateHeights = filterGeneratableVariantHeights($candidateHeights, $sourceHeight);
        $candidateHeights = array_values(array_unique(array_map(
            function ($height) use ($sourceWidth, $sourceHeight) {
                return generatorVariantHeightAsWritten($height, $sourceWidth, $sourceHeight);
            },
            $candidateHeights
        )));
    }

    $chosen = pickSocialCardVariantHeight($candidateHeights, $sourceWidth, $sourceHeight, $maxEdge);
    if ($chosen === null) {
        return null;
    }

    return publicApiV1Url(
        '/airports/' . rawurlencode($airportId) . '/webcams/' . $camIndex . '/image',
        true,
        ['size' => $chosen]
    );
}

