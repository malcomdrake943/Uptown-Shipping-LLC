<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Payment;
use App\Models\Platform;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CartOrderTest extends TestCase
{
    use RefreshDatabase;

    private Platform $amazon;
    private Platform $walmart;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('fee_rules')->insert([
            'min_price'  => 0.01,
            'max_price'  => null,
            'fee_type'   => 'percentage',
            'fee_value'  => 10.00,
            'sort_order' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('size_fee_rules')->insert([
            ['size_tier' => 'small', 'flat_fee' => 0.00, 'requires_manual_quote' => false, 'created_at' => now(), 'updated_at' => now()],
            ['size_tier' => 'medium', 'flat_fee' => 5.00, 'requires_manual_quote' => false, 'created_at' => now(), 'updated_at' => now()],
            ['size_tier' => 'large', 'flat_fee' => 12.00, 'requires_manual_quote' => false, 'created_at' => now(), 'updated_at' => now()],
            ['size_tier' => 'oversized', 'flat_fee' => 30.00, 'requires_manual_quote' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);

        Setting::set('mobile_money_phone', '+1 (555) 123-4567', 'Mobile Money Phone');

        $this->amazon = Platform::create([
            'name'      => 'Amazon',
            'logo'      => 'platforms/amazon.png',
            'url'       => 'https://www.amazon.com',
            'is_active' => true,
        ]);

        $this->walmart = Platform::create([
            'name'      => 'Walmart',
            'logo'      => 'platforms/walmart.png',
            'url'       => 'https://www.walmart.com',
            'is_active' => true,
        ]);
    }

    public function test_multi_store_cart_order_via_mobile_money_creates_order_and_items(): void
    {
        $payload = [
            'shipping_method' => 'Express Air',
            'items' => [
                [
                    'platform_id'             => $this->amazon->id,
                    'product_url'             => 'https://www.amazon.com/dp/B001',
                    'product_name'            => 'Kindle Paperwhite',
                    'estimated_product_price' => 100.00,
                    'size_tier'               => 'small',
                    'quantity'                => 1,
                    'item_notes'              => 'Black cover',
                ],
                [
                    'platform_id'             => $this->walmart->id,
                    'product_url'             => 'https://www.walmart.com/ip/999',
                    'product_name'            => 'Stand Mixer',
                    'estimated_product_price' => 50.00,
                    'size_tier'               => 'medium',
                    'quantity'                => 2,
                    'item_notes'              => 'Rose pink',
                ],
            ],
            'customer_name'  => 'Ama Boateng',
            'customer_email' => 'ama@example.com',
            'customer_phone' => '+233201234567',
            'shipping_address' => [
                'line1'       => '14 Liberation Road',
                'city'        => 'Accra',
                'postal_code' => 'GA-100-1234',
                'country'     => 'Ghana',
            ],
        ];

        $response = $this->postJson(route('order.mobile-money'), $payload);

        $response->assertStatus(200)
            ->assertJson(['success' => true]);

        $order = Order::with('items')->where('customer_email', 'ama@example.com')->first();
        $this->assertNotNull($order);
        $this->assertEquals('pending', $order->status);
        $this->assertEquals('Express Air', $order->shipping_method);
        $this->assertEquals(3, $order->quantity);
        $this->assertEquals('medium', $order->size_tier);
        // Item 1: 100 + 10 = 110; Item 2: (50*2)=100 + 10 + 5 = 115 => Total = 225.00
        $this->assertEquals(20.00, (float) $order->service_fee);
        $this->assertEquals(5.00, (float) $order->size_handling_fee);
        $this->assertEquals(225.00, (float) $order->total_charged);

        $this->assertCount(2, $order->items);
        $this->assertDatabaseHas('order_items', [
            'order_id'      => $order->id,
            'platform_id'   => $this->amazon->id,
            'platform_name' => 'Amazon',
            'product_name'  => 'Kindle Paperwhite',
            'quantity'      => 1,
            'line_total'    => 110.00,
        ]);
        $this->assertDatabaseHas('order_items', [
            'order_id'      => $order->id,
            'platform_id'   => $this->walmart->id,
            'platform_name' => 'Walmart',
            'product_name'  => 'Stand Mixer',
            'quantity'      => 2,
            'line_total'    => 115.00,
        ]);

        // Tracking page and receipt PDF work and render all cart items
        $trackRes = $this->get(route('order.track-public', ['order_number' => $order->order_number]));
        $trackRes->assertStatus(200)
            ->assertSee('Amazon')
            ->assertSee('Walmart')
            ->assertSee('Kindle Paperwhite')
            ->assertSee('Stand Mixer');

        $pdfRes = $this->get(route('order.receipt.download', $order->id));
        $pdfRes->assertStatus(200);
        $this->assertStringContainsString('application/pdf', (string) $pdfRes->headers->get('content-type'));

        $receiptHtml = view('order.receipt-pdf', compact('order'))->render();
        $this->assertStringContainsString('Kindle Paperwhite', $receiptHtml);
        $this->assertStringContainsString('Stand Mixer', $receiptHtml);
        $this->assertStringContainsString('Amazon', $receiptHtml);
        $this->assertStringContainsString('Walmart', $receiptHtml);
    }

    public function test_multi_store_cart_order_via_mock_card_creates_succeeded_payment(): void
    {
        config(['cashier.secret' => '']);

        $payload = [
            'payment_method_id' => 'pm_mock_test123',
            'shipping_method'   => 'Standard Air',
            'items' => [
                [
                    'platform_id'             => $this->amazon->id,
                    'product_url'             => 'https://www.amazon.com/dp/B002',
                    'product_name'            => 'Skincare Serum',
                    'estimated_product_price' => 40.00,
                    'size_tier'               => 'small',
                    'quantity'                => 1,
                ],
                [
                    'platform_id'             => $this->walmart->id,
                    'product_url'             => 'https://www.walmart.com/ip/888',
                    'product_name'            => 'Coffee Maker',
                    'estimated_product_price' => 80.00,
                    'size_tier'               => 'large',
                    'quantity'                => 1,
                ],
            ],
            'customer_name'  => 'Kwame Mensah',
            'customer_email' => 'kwame@example.com',
            'customer_phone' => '+233240000001',
            'shipping_address' => [
                'line1'       => '22 Oxford St',
                'city'        => 'Accra',
                'postal_code' => 'GA-222-3333',
                'country'     => 'Ghana',
            ],
        ];

        $response = $this->postJson(route('order.charge'), $payload);
        $response->assertStatus(200)->assertJson(['success' => true]);

        $order = Order::with('items')->where('customer_email', 'kwame@example.com')->first();
        $this->assertNotNull($order);
        $this->assertCount(2, $order->items);
        // 40 + 4 + 80 + 8 + 12 = 144.00
        $this->assertEquals(144.00, (float) $order->total_charged);

        $payment = Payment::where('order_id', $order->id)->first();
        $this->assertNotNull($payment);
        $this->assertEquals('succeeded', $payment->status);
    }

    public function test_multi_store_cart_with_oversized_item_routes_to_manual_quote(): void
    {
        $payload = [
            'shipping_method' => 'Sea Freight',
            'items' => [
                [
                    'platform_id'             => $this->amazon->id,
                    'product_url'             => 'https://www.amazon.com/dp/B003',
                    'product_name'            => 'Phone Case',
                    'estimated_product_price' => 20.00,
                    'size_tier'               => 'small',
                    'quantity'                => 1,
                ],
                [
                    'platform_id'             => $this->walmart->id,
                    'product_url'             => 'https://www.walmart.com/ip/777',
                    'product_name'            => '65 Inch TV',
                    'estimated_product_price' => 600.00,
                    'size_tier'               => 'oversized',
                    'quantity'                => 1,
                ],
            ],
            'customer_name'  => 'Efua Sarpong',
            'customer_email' => 'efua@example.com',
            'customer_phone' => '+233501112222',
            'shipping_address' => [
                'line1'       => '8 Cantonments',
                'city'        => 'Accra',
                'postal_code' => 'GA-333-4444',
                'country'     => 'Ghana',
            ],
        ];

        $response = $this->postJson(route('order.create-session'), $payload);
        $response->assertStatus(200)->assertJson(['manual_quote' => true]);

        $order = Order::with('items')->where('customer_email', 'efua@example.com')->first();
        $this->assertNotNull($order);
        $this->assertEquals('under_review', $order->status);
        $this->assertEquals(0.00, (float) $order->total_charged);
        $this->assertEquals('oversized', $order->size_tier);
        $this->assertCount(2, $order->items);
    }

    public function test_cardnest_is_removed_and_order_page_offers_direct_stripe_and_mobile_money(): void
    {
        $this->assertFalse(class_exists(\App\Services\CardScanService::class));

        $this->post('/order/scan/initiate')->assertStatus(404);

        $response = $this->get(route('order.index'));
        $response->assertStatus(200)
            ->assertSee('Pay with Stripe')
            ->assertSee('Mobile Money')
            ->assertDontSee('cardnest', false)
            ->assertDontSee('initiateCardScan', false)
            ->assertDontSee('CryptoJS', false)
            ->assertDontSee('Scan Card with Mobile', false);
    }

    public function test_multi_store_cart_order_via_stripe_checkout_session_mock_creates_order_and_returns_checkout_url(): void
    {
        config(['cashier.secret' => '']);

        $payload = [
            'shipping_method' => 'Standard Air',
            'items' => [
                [
                    'platform_id'             => $this->amazon->id,
                    'product_url'             => 'https://www.amazon.com/dp/B010',
                    'product_name'            => 'Mechanical Keyboard',
                    'estimated_product_price' => 100.00,
                    'size_tier'               => 'medium',
                    'quantity'                => 1,
                ],
                [
                    'platform_id'             => $this->walmart->id,
                    'product_url'             => 'https://www.walmart.com/ip/555',
                    'product_name'            => 'USB Hub',
                    'estimated_product_price' => 25.00,
                    'size_tier'               => 'small',
                    'quantity'                => 2,
                ],
            ],
            'customer_name'  => 'Kojo Mensah',
            'customer_email' => 'kojo@example.com',
            'customer_phone' => '+233245550000',
            'shipping_address' => [
                'line1'       => '10 Ring Road',
                'city'        => 'Accra',
                'postal_code' => 'GA-555-6666',
                'country'     => 'Ghana',
            ],
        ];

        $response = $this->postJson(route('order.create-session'), $payload);

        $response->assertStatus(200);
        $checkoutUrl = (string) $response->json('checkout_url');
        $this->assertStringContainsString('/order/success?session_id=pi_mock_', $checkoutUrl);

        $order = Order::with('items')->where('customer_email', 'kojo@example.com')->first();
        $this->assertNotNull($order);
        $this->assertEquals('pending', $order->status);
        $this->assertCount(2, $order->items);
        // Item 1: 100 + 10 + 5 = 115; Item 2: 50 + 5 = 55 => 170.00
        $this->assertEquals(170.00, (float) $order->total_charged);

        $payment = Payment::where('order_id', $order->id)->first();
        $this->assertNotNull($payment);
        $this->assertEquals('succeeded', $payment->status);

        $this->get($checkoutUrl)
            ->assertStatus(200)
            ->assertSee($order->order_number);
    }
}
