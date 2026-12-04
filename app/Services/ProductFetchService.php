<?php

namespace App\Services;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ProductFetchService
{
    private Client $http;

    public function __construct(?Client $http = null)
    {
        $this->http = $http ?? new Client([
            'timeout'         => 18,
            'connect_timeout' => 8,
            'decode_content'  => true,
            'headers'         => [
                'User-Agent'                => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
                'Accept'                    => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8',
                'Accept-Language'           => 'en-US,en;q=0.9',
                'Accept-Encoding'           => 'gzip, deflate',
                'Upgrade-Insecure-Requests' => '1',
                'Sec-Fetch-Dest'            => 'document',
                'Sec-Fetch-Mode'            => 'navigate',
                'Sec-Fetch-Site'            => 'none',
                'Connection'                => 'keep-alive',
            ],
            'allow_redirects' => ['max' => 5],
            'http_errors'     => false,
        ]);
    }

    /**
     * Fetch product metadata from a URL.
     * Returns null on any failure so callers can gracefully fall back to manual entry.
     *
     * @return array{name: ?string, image_url: ?string, price: ?float, description: ?string, platform: string}|null
     */
    public function fetch(string $url): ?array
    {
        $url = trim($url);
        if (! str_starts_with($url, 'http://') && ! str_starts_with($url, 'https://')) {
            $url = 'https://' . $url;
        }

        $cacheKey = 'product_fetch_' . md5($url);
        $cacheTtl = (int) config('app.product_fetch_cache_ttl', 3600);

        if ($cached = Cache::get($cacheKey)) {
            return $cached;
        }

        $platform = $this->detectPlatform($url);

        // ── 1. If Amazon & Rainforest API Key exists, try it ────────────────────
        if ($platform === 'amazon' && ($apiKey = config('services.rainforest.key'))) {
            $asin = $this->extractAsin($url);
            $domain = $this->extractAmazonDomain($url);
            if ($asin) {
                try {
                    $apiUrl = "https://api.rainforestapi.com/request?api_key={$apiKey}&type=product&amazon_domain={$domain}&asin={$asin}";
                    $response = $this->http->get($apiUrl);
                    $status = $response->getStatusCode();

                    if ($status === 200) {
                        $data = json_decode((string) $response->getBody(), true);
                        if (isset($data['product'])) {
                            $product = $data['product'];

                            $price = $this->normalizePrice(
                                $product['buybox_winner']['price']['value']
                                    ?? $product['price']['value']
                                    ?? null
                            );

                            $result = [
                                'name'        => $product['title'] ?? null,
                                'image_url'   => $this->normalizeImageUrl($product['main_image']['link'] ?? ($product['images'][0]['link'] ?? null)),
                                'price'       => $price,
                                'description' => Str::limit(strip_tags($product['description'] ?? $product['feature_bullets_flat'] ?? ''), 300),
                                'platform'    => 'amazon',
                            ];

                            if ($result['name']) {
                                Cache::put($cacheKey, $result, $cacheTtl);
                                return $result;
                            }
                        }
                    } else {
                        Log::warning('Rainforest API non-200 response', [
                            'status' => $status,
                            'url'    => $url,
                        ]);
                    }
                } catch (\Throwable $e) {
                    Log::warning('Rainforest API failed', [
                        'url'   => $url,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        // ── 2. Route through ScraperAPI proxy if key exists ─────────────────────
        if ($scraperKey = config('services.scraperapi.key')) {
            try {
                $proxyUrl = 'https://api.scraperapi.com/?api_key=' . urlencode($scraperKey) . '&url=' . urlencode($url);
                $response = $this->http->get($proxyUrl);
                $status = $response->getStatusCode();

                if ($status === 200) {
                    $html = (string) $response->getBody();
                    $result = $this->parse($html, $platform, $url);
                    if ($result) {
                        Cache::put($cacheKey, $result, $cacheTtl);
                        return $result;
                    }

                    Log::warning('ScraperAPI HTML parsed no product', [
                        'url'      => $url,
                        'platform' => $platform,
                    ]);
                } else {
                    Log::warning('ScraperAPI non-200 response', [
                        'status' => $status,
                        'url'    => $url,
                        'body'   => Str::limit(trim(strip_tags((string) $response->getBody())), 200),
                    ]);
                }
            } catch (\Throwable $e) {
                Log::warning('ScraperAPI failed', [
                    'url'   => $url,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // ── 3. Direct Scraping Fallback ─────────────────────────────────────────
        try {
            $response = $this->http->get($url);
            $status = $response->getStatusCode();

            if ($status !== 200) {
                Log::warning('Direct product fetch non-200 response', [
                    'status' => $status,
                    'url'    => $url,
                ]);
                return null;
            }

            $html = (string) $response->getBody();
            $result = $this->parse($html, $platform, $url);

            if ($result) {
                Cache::put($cacheKey, $result, $cacheTtl);
            }

            return $result;

        } catch (RequestException $e) {
            Log::warning('Direct product fetch failed', [
                'url'   => $url,
                'error' => $e->getMessage(),
            ]);
            return null;
        } catch (\Throwable $e) {
            Log::warning('Direct product fetch failed', [
                'url'   => $url,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Detect platform from URL.
     */
    public function detectPlatform(string $url): string
    {
        $host = strtolower(parse_url($url, PHP_URL_HOST) ?? '');
        if (str_contains($host, 'amazon'))  return 'amazon';
        if (str_contains($host, 'ebay'))    return 'ebay';
        if (str_contains($host, 'walmart')) return 'walmart';
        return 'other';
    }

    /**
     * Helper to extract Amazon ASIN.
     */
    private function extractAsin(string $url): ?string
    {
        if (preg_match('/\/([A-Z0-9]{10})(?:[?\/]|$)/i', $url, $matches)) {
            return $matches[1];
        }
        return null;
    }

    /**
     * Extract Amazon domain (e.g. amazon.ca, amazon.co.uk).
     */
    private function extractAmazonDomain(string $url): string
    {
        $host = strtolower(parse_url($url, PHP_URL_HOST) ?? '');
        $domain = str_replace('www.', '', $host);
        return $domain ?: 'amazon.com';
    }

    /**
     * Parse HTML for product metadata: JSON-LD first, then OG/meta tags, then platform/HTML fallbacks.
     */
    private function parse(string $html, string $platform, string $url): ?array
    {
        $name        = null;
        $imageUrl    = null;
        $price       = null;
        $description = null;
        $hasJsonLdProduct = false;

        // ── 1. Try JSON-LD (Product schema) ─────────────────────────────────────
        if (preg_match_all('/<script[^>]*type=["\']application\/ld\+json["\'][^>]*>(.*?)<\/script>/is', $html, $matches)) {
            foreach ($matches[1] as $json) {
                try {
                    $decoded = json_decode(trim($json), true, 512, JSON_THROW_ON_ERROR);
                    $productNode = $this->extractProductFromJsonLd($decoded);
                    if ($productNode) {
                        $hasJsonLdProduct = true;
                        $name = isset($productNode['name']) ? html_entity_decode(trim((string) $productNode['name']), ENT_QUOTES | ENT_HTML5) : null;
                        $imageUrl = $this->extractImageUrl($productNode['image'] ?? null);
                        $description = ! empty($productNode['description'])
                            ? Str::limit(html_entity_decode(trim(strip_tags((string) $productNode['description'])), ENT_QUOTES | ENT_HTML5), 300)
                            : null;
                        $price = $this->extractPriceFromOffers($productNode['offers'] ?? null);
                        break;
                    }
                } catch (\JsonException) {
                    continue;
                }
            }
        }

        // ── 2. OG / Twitter / General Meta Fallback ─────────────────────────────
        if (! $name) {
            $name = $this->extractMetaContent($html, 'property', 'og:title')
                ?? $this->extractMetaContent($html, 'name', 'twitter:title');
        }
        if (! $imageUrl) {
            $imageUrl = $this->normalizeImageUrl(
                $this->extractMetaContent($html, 'property', 'og:image')
                    ?? $this->extractMetaContent($html, 'name', 'twitter:image')
            );
        }
        if (! $description) {
            $metaDesc = $this->extractMetaContent($html, 'property', 'og:description')
                ?? $this->extractMetaContent($html, 'name', 'description');
            if ($metaDesc) {
                $description = Str::limit($metaDesc, 300);
            }
        }

        // Meta price extraction fallbacks
        if (! $price) {
            $metaPrice = $this->extractMetaContent($html, 'property', 'og:price:amount')
                ?? $this->extractMetaContent($html, 'property', 'product:price:amount')
                ?? $this->extractMetaContent($html, 'name', 'twitter:data1');
            $price = $this->normalizePrice($metaPrice);

            if (! $price && preg_match('/itemprop=["\']price["\'][^>]*content=["\']([^"\']+)["\']/i', $html, $m)) {
                $price = $this->normalizePrice($m[1]);
            }
        }

        // ── 3. Amazon-specific HTML Fallbacks ───────────────────────────────────
        if ($platform === 'amazon') {
            if (! $price) {
                if (preg_match('/<span[^>]*class=["\'][^"\']*a-offscreen[^"\']*["\'][^>]*>\s*\$?([0-9.,]+)\s*<\/span>/i', $html, $m)) {
                    $price = $this->normalizePrice($m[1]);
                } elseif (preg_match('/<span[^>]*class=["\'][^"\']*a-price-whole[^"\']*["\'][^>]*>([0-9,]+)<span[^>]*class=["\'][^"\']*a-price-decimal[^"\']*["\'][^>]*>\.<\/span><\/span><span[^>]*class=["\'][^"\']*a-price-fraction[^"\']*["\'][^>]*>([0-9]+)<\/span>/i', $html, $m)) {
                    $price = $this->normalizePrice($m[1] . '.' . $m[2]);
                } elseif (preg_match('/id=["\']priceblock_[^"\']+["\'][^>]*>\s*\$?([0-9.,]+)/i', $html, $m)) {
                    $price = $this->normalizePrice($m[1]);
                }
            }

            if (! $imageUrl) {
                if (preg_match('/data-old-hires=["\'](https:\/\/[^"\']+\.jpg)["\']/i', $html, $m)) {
                    $imageUrl = $m[1];
                } elseif (preg_match('/data-a-dynamic-image=["\']\{&quot;(https:\/\/[^&]+)&quot;/i', $html, $m)) {
                    $imageUrl = $m[1];
                } elseif (preg_match('/id=["\']landingImage["\'][^>]*src=["\']([^"\']+)["\']/i', $html, $m)) {
                    $imageUrl = $m[1];
                }
            }
        }

        // ── 4. eBay-specific HTML Fallbacks ─────────────────────────────────────
        if ($platform === 'ebay') {
            if (! $price) {
                if (preg_match('/class=["\']?x-price-primary["\']?[^>]*>.*?<span[^>]*class=["\']?ux-textspans["\']?[^>]*>[A-Z\s]*\$([0-9.,]+)/is', $html, $m)) {
                    $price = $this->normalizePrice($m[1]);
                } elseif (preg_match('/itemprop=["\']price["\'][^>]*content=["\']([\d.,]+)["\']/i', $html, $m)) {
                    $price = $this->normalizePrice($m[1]);
                } elseif (preg_match('/data-testid=["\']x-price-primary["\'][^>]*>.*?\$([0-9.,]+)/is', $html, $m)) {
                    $price = $this->normalizePrice($m[1]);
                }
            }

            if (! $imageUrl) {
                if (preg_match('/data-zoom-src=["\']?(https:\/\/i\.ebayimg\.com\/[^\s"\']+\.(?:jpg|webp))["\']?/i', $html, $m)) {
                    $imageUrl = $m[1];
                } elseif (preg_match('/src=["\']?(https:\/\/i\.ebayimg\.com\/images\/g\/[^\/]+\/s-l[0-9]+\.(?:jpg|webp))["\']?/i', $html, $m)) {
                    $imageUrl = $m[1];
                }
            }

            if ($name) {
                $name = preg_replace('/\s*\|\s*eBay\s*$/i', '', $name);
            }
        }

        // ── 5. Walmart-specific HTML & JSON Fallbacks ───────────────────────────
        if ($platform === 'walmart' || str_contains($url, 'walmart.com')) {
            if (! $price) {
                if (preg_match('/"currentPrice"\s*:\s*\{\s*"price"\s*:\s*([\d.]+)/i', $html, $m)) {
                    $price = $this->normalizePrice($m[1]);
                } elseif (preg_match('/"priceInfo"\s*:\s*\{[^}]*"currentPrice"\s*:\s*\{[^}]*"price"\s*:\s*([\d.]+)/i', $html, $m)) {
                    $price = $this->normalizePrice($m[1]);
                } elseif (preg_match('/"price"\s*:\s*([\d.]+)\s*,\s*"priceString"/i', $html, $m)) {
                    $price = $this->normalizePrice($m[1]);
                } elseif (preg_match('/itemprop=["\']price["\'][^>]*>\s*\$?([0-9.,]+)/i', $html, $m)) {
                    $price = $this->normalizePrice($m[1]);
                } elseif (preg_match('/aria-label=["\']current price \$([0-9.,]+)["\']/i', $html, $m)) {
                    $price = $this->normalizePrice($m[1]);
                } elseif (preg_match('/data-seo-id=["\']hero-price["\'][^>]*>.*?\$([0-9.,]+)/is', $html, $m)) {
                    $price = $this->normalizePrice($m[1]);
                } elseif (preg_match('/<span[^>]*class=["\'][^"\']*price-characteristic[^"\']*["\'][^>]*>([0-9]+)<\/span>.*?<span[^>]*class=["\'][^"\']*price-mantissa[^"\']*["\'][^>]*>([0-9]+)<\/span>/is', $html, $m)) {
                    $price = $this->normalizePrice($m[1] . '.' . $m[2]);
                } elseif (preg_match('/\$([0-9]{1,4}\.[0-9]{2})/', $html, $m)) {
                    $price = $this->normalizePrice($m[1]);
                }
            }

            if (! $imageUrl) {
                if (preg_match('/"hero"\s*:\s*\{\s*"url"\s*:\s*["\']([^"\']+)["\']/i', $html, $m)) {
                    $imageUrl = $m[1];
                }
            }

            if ($name) {
                $name = preg_replace('/\s*[-–|]\s*Walmart\.com.*$/i', '', $name);
            }
        }

        // ── 6. <title> last resort ───────────────────────────────────────────────
        $titleTag = null;
        if (preg_match('/<title[^>]*>(.*?)<\/title>/is', $html, $m)) {
            $titleTag = html_entity_decode(trim(strip_tags($m[1])), ENT_QUOTES | ENT_HTML5);
        }
        if (! $name && $titleTag) {
            $name = $titleTag;
        }

        // Amazon title cleaning fallback
        if ($platform === 'amazon' && $name) {
            if (preg_match('/^Amazon\.[a-z\.]+\s*:\s*(.*)$/i', $name, $m)) {
                $name = trim($m[1]);
            }
        }

        $hasProductSignal = $hasJsonLdProduct || ($price !== null && $price > 0);
        if ($this->isBlockedPage($name ?? $titleTag, $html, $hasProductSignal)) {
            return null;
        }

        if (! $name) {
            return null;
        }

        return [
            'name'        => $name,
            'image_url'   => $this->normalizeImageUrl($imageUrl),
            'price'       => $price,
            'description' => $description,
            'platform'    => $platform,
        ];
    }

    private function extractProductFromJsonLd(mixed $node): ?array
    {
        if (! is_array($node)) {
            return null;
        }

        $type = $node['@type'] ?? null;
        $isProduct = $type === 'Product'
            || (is_array($type) && in_array('Product', $type, true));

        if ($isProduct) {
            return $node;
        }

        if (isset($node['@graph']) && is_array($node['@graph'])) {
            foreach ($node['@graph'] as $child) {
                $found = $this->extractProductFromJsonLd($child);
                if ($found) {
                    return $found;
                }
            }
        }

        foreach ($node as $key => $value) {
            if (is_int($key) && is_array($value)) {
                $found = $this->extractProductFromJsonLd($value);
                if ($found) {
                    return $found;
                }
            }
        }

        return null;
    }

    private function extractImageUrl(mixed $image): ?string
    {
        if (is_string($image)) {
            return $this->normalizeImageUrl($image);
        }

        if (is_array($image)) {
            if (isset($image['url']) && is_string($image['url'])) {
                return $this->normalizeImageUrl($image['url']);
            }
            if (isset($image['contentUrl']) && is_string($image['contentUrl'])) {
                return $this->normalizeImageUrl($image['contentUrl']);
            }
            foreach ($image as $item) {
                $resolved = $this->extractImageUrl($item);
                if ($resolved) {
                    return $resolved;
                }
            }
        }

        return null;
    }

    private function normalizeImageUrl(?string $url): ?string
    {
        if (! $url) {
            return null;
        }

        $url = trim($url);
        if ($url === '') {
            return null;
        }

        if (str_starts_with($url, '//')) {
            return 'https:' . $url;
        }

        return $url;
    }

    private function extractPriceFromOffers(mixed $offers): ?float
    {
        if (! is_array($offers)) {
            return null;
        }

        if (isset($offers['price'])) {
            return $this->normalizePrice($offers['price']);
        }
        if (isset($offers['lowPrice'])) {
            return $this->normalizePrice($offers['lowPrice']);
        }
        if (isset($offers[0]['price'])) {
            return $this->normalizePrice($offers[0]['price']);
        }
        if (isset($offers['offers'][0]['price'])) {
            return $this->normalizePrice($offers['offers'][0]['price']);
        }

        return null;
    }

    private function normalizePrice(mixed $raw): ?float
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        if (is_int($raw) || is_float($raw)) {
            return $raw > 0 ? round((float) $raw, 2) : null;
        }

        if (! is_string($raw)) {
            return null;
        }

        $cleaned = preg_replace('/[^0-9.,]/', '', $raw) ?? '';
        if ($cleaned === '') {
            return null;
        }

        // Remove thousands commas when formatted like 1,299.99 or 1,299
        $cleaned = str_replace(',', '', $cleaned);
        if (! is_numeric($cleaned)) {
            return null;
        }

        $val = round((float) $cleaned, 2);

        return $val > 0 ? $val : null;
    }

    private function extractMetaContent(string $html, string $attrName, string $attrValue): ?string
    {
        if (! preg_match_all('/<meta\b[^>]*>/is', $html, $metaTags)) {
            return null;
        }

        $attrPattern = '/\b' . preg_quote($attrName, '/') . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i';
        $contentPattern = '/\bcontent\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i';

        foreach ($metaTags[0] as $tag) {
            if (! preg_match($attrPattern, $tag, $aMatch)) {
                continue;
            }

            $matchedAttr = $aMatch[1] !== '' ? $aMatch[1] : ($aMatch[2] !== '' ? $aMatch[2] : ($aMatch[3] ?? ''));
            if (strcasecmp(trim($matchedAttr), $attrValue) !== 0) {
                continue;
            }

            if (preg_match($contentPattern, $tag, $cMatch)) {
                $val = $cMatch[1] !== '' ? $cMatch[1] : ($cMatch[2] ?? '');
                $decoded = html_entity_decode(trim($val), ENT_QUOTES | ENT_HTML5);
                if ($decoded !== '') {
                    return $decoded;
                }
            }
        }

        return null;
    }

    private function isBlockedPage(?string $title, string $html, bool $hasProductSignal): bool
    {
        $titleLower = strtolower(trim((string) $title));

        $blockedTitleMarkers = [
            'robot check',
            'sorry! something went wrong',
            'access denied',
            'just a moment',
            'attention required',
            'are you a human',
            'pardon our interruption',
            'verify your identity',
            'security check',
            'captcha',
        ];

        foreach ($blockedTitleMarkers as $marker) {
            if ($titleLower !== '' && str_contains($titleLower, $marker)) {
                return true;
            }
        }

        if (! $hasProductSignal) {
            if (in_array($titleLower, ['amazon.com', 'amazon', 'walmart.com', 'walmart', 'ebay.com', 'ebay', 'robot or human?'], true)) {
                return true;
            }

            if (str_contains(strtolower($html), 'api-services-support@amazon.com') || str_contains(strtolower($html), '/errors/validatecaptcha')) {
                return true;
            }
        }

        return false;
    }
}
