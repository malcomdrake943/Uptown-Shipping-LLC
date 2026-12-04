<?php

namespace Tests\Feature;

use App\Services\ProductFetchService;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class ProductFetchTest extends TestCase
{
    use RefreshDatabase;

    public function test_fetch_product_runs_synchronously_without_queue_worker_and_caches_result(): void
    {
        config(['queue.default' => 'database']);

        $mockResult = [
            'name'        => 'Wireless Headphones Pro',
            'image_url'   => 'https://cdn.example.com/headphones.jpg',
            'price'       => 89.99,
            'description' => 'Active noise cancelling headphones.',
            'platform'    => 'other',
        ];

        $this->mock(ProductFetchService::class, function ($mock) use ($mockResult) {
            $mock->shouldReceive('fetch')
                ->once()
                ->with('https://www.example.com/item/1')
                ->andReturn($mockResult);
        });

        $response = $this->postJson(route('order.fetch-product'), [
            'url' => 'www.example.com/item/1',
        ]);

        $response->assertStatus(200)
            ->assertJson([
                'status' => 'done',
                'data'   => $mockResult,
            ]);

        $jobKey = $response->json('job_key');
        $this->assertNotEmpty($jobKey);

        $pollResponse = $this->getJson(route('order.fetch-product.result', ['jobKey' => $jobKey]));
        $pollResponse->assertStatus(200)
            ->assertJson([
                'status' => 'done',
                'data'   => $mockResult,
            ]);
    }

    public function test_product_fetch_service_parses_json_ld_array_and_reversed_meta_tags(): void
    {
        Cache::flush();
        config(['services.scraperapi.key' => null, 'services.rainforest.key' => null]);

        $jsonLdHtml = <<<'HTML'
<!doctype html>
<html>
<head>
    <script type="application/ld+json">
    [
        {
            "@context": "https://schema.org",
            "@type": "BreadcrumbList"
        },
        {
            "@context": "https://schema.org",
            "@type": ["Product"],
            "name": "Ceramic Espresso Set",
            "image": {
                "@type": "ImageObject",
                "url": "//cdn.example.com/espresso.webp"
            },
            "description": "Set of 4 handmade ceramic cups",
            "offers": {
                "@type": "Offer",
                "price": "$49.99"
            }
        }
    ]
    </script>
</head>
<body></body>
</html>
HTML;

        $reversedMetaHtml = <<<'HTML'
<!doctype html>
<html>
<head>
    <meta content="Silk Travel Pillow &amp; Eye Mask" property="og:title">
    <meta content="//cdn.example.com/pillow.jpg" property="og:image">
    <meta content="34.50" property="product:price:amount">
</head>
<body></body>
</html>
HTML;

        $mockHandler = new MockHandler([
            new Response(200, [], $jsonLdHtml),
            new Response(200, [], $reversedMetaHtml),
        ]);

        $client = new Client([
            'handler'     => HandlerStack::create($mockHandler),
            'http_errors' => false,
        ]);

        $service = new ProductFetchService($client);

        $jsonLdResult = $service->fetch('https://shop.example.com/espresso-set');
        $this->assertNotNull($jsonLdResult);
        $this->assertEquals('Ceramic Espresso Set', $jsonLdResult['name']);
        $this->assertEquals('https://cdn.example.com/espresso.webp', $jsonLdResult['image_url']);
        $this->assertSame(49.99, $jsonLdResult['price']);

        $metaResult = $service->fetch('https://shop.example.com/travel-pillow');
        $this->assertNotNull($metaResult);
        $this->assertEquals('Silk Travel Pillow & Eye Mask', $metaResult['name']);
        $this->assertEquals('https://cdn.example.com/pillow.jpg', $metaResult['image_url']);
        $this->assertSame(34.50, $metaResult['price']);
    }

    public function test_product_fetch_service_rejects_bot_check_pages(): void
    {
        Cache::flush();
        config(['services.scraperapi.key' => null, 'services.rainforest.key' => null]);

        $botHtml = <<<'HTML'
<!doctype html>
<html>
<head><title>Robot Check</title></head>
<body>
    <p>Sorry, we just need to make sure you're not a robot.</p>
    <form action="/errors/validateCaptcha"></form>
</body>
</html>
HTML;

        $mockHandler = new MockHandler([
            new Response(200, [], $botHtml),
        ]);

        $client = new Client([
            'handler'     => HandlerStack::create($mockHandler),
            'http_errors' => false,
        ]);

        $service = new ProductFetchService($client);
        $targetUrl = 'https://www.amazon.com/dp/B09V3KXJPB';

        $result = $service->fetch($targetUrl);

        $this->assertNull($result);
        $this->assertNull(Cache::get('product_fetch_' . md5($targetUrl)));
    }
}
