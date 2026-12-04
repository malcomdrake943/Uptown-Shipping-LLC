<?php

namespace Tests\Feature;

use App\Filament\Resources\PlatformResource\Pages\CreatePlatform;
use App\Filament\Resources\PlatformResource\Pages\EditPlatform;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Platform;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class AdminPlatformManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->admin = User::factory()->create([
            'email' => 'admin@example.com',
            'role'  => 'superadmin',
        ]);
    }

    public function test_admin_can_create_store_without_scheme_and_upload_logo(): void
    {
        Storage::fake('public');

        $logo = UploadedFile::fake()->image('sephora.png', 200, 200);

        Livewire::actingAs($this->admin)
            ->test(CreatePlatform::class)
            ->fillForm([
                'name'      => 'Sephora',
                'url'       => 'www.sephora.com',
                'logo'      => $logo,
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $platform = Platform::where('name', 'Sephora')->first();
        $this->assertNotNull($platform);
        $this->assertEquals('https://www.sephora.com', $platform->url);
        $this->assertTrue($platform->is_active);
        $this->assertStringStartsWith('platforms/', $platform->logo);
        Storage::disk('public')->assertExists($platform->logo);

        // Media endpoint serves the uploaded store logo
        $mediaRes = $this->get('/media?file=/' . $platform->logo);
        $mediaRes->assertStatus(200);

        // Public order page renders the newly added store and logo_url (inside JSON-encoded platforms)
        $orderRes = $this->get(route('order.index'));
        $orderRes->assertStatus(200)
            ->assertSee('Sephora')
            ->assertSee(trim(json_encode($platform->logo_url), '"'), false);
    }

    public function test_admin_can_edit_and_safely_delete_store_keeping_order_item_snapshot(): void
    {
        Storage::fake('public');

        $platform = Platform::create([
            'name'      => 'Target',
            'url'       => 'https://www.target.com',
            'logo'      => 'platforms/target.png',
            'is_active' => true,
        ]);
        Storage::disk('public')->put('platforms/target.png', 'dummy-image-bytes');

        Livewire::actingAs($this->admin)
            ->test(EditPlatform::class, ['record' => $platform->getRouteKey()])
            ->fillForm([
                'name'      => 'Target USA',
                'url'       => 'target.com',
                'is_active' => false,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $platform->refresh();
        $this->assertEquals('Target USA', $platform->name);
        $this->assertEquals('https://target.com', $platform->url);
        $this->assertFalse($platform->is_active);

        $order = Order::create([
            'platform_id'             => $platform->id,
            'order_number'            => 'PP-8888',
            'product_url'             => 'https://target.com/p/1',
            'product_name'            => 'Candle Set',
            'source_platform'         => 'other',
            'quantity'                => 1,
            'size_tier'               => 'small',
            'shipping_method'         => 'Standard Air',
            'estimated_product_price' => 25.00,
            'service_fee'             => 2.50,
            'size_handling_fee'       => 0.00,
            'total_charged'           => 27.50,
            'customer_name'           => 'Test User',
            'customer_email'          => 'test@example.com',
            'customer_phone'          => '+15551112222',
            'shipping_address'        => ['line1' => '1 St', 'city' => 'Accra', 'postal_code' => '00233', 'country' => 'Ghana'],
            'status'                  => 'pending',
        ]);

        $item = OrderItem::create([
            'order_id'                => $order->id,
            'platform_id'             => $platform->id,
            'platform_name'           => $platform->name,
            'product_url'             => 'https://target.com/p/1',
            'product_name'            => 'Candle Set',
            'source_platform'         => 'other',
            'quantity'                => 1,
            'size_tier'               => 'small',
            'estimated_product_price' => 25.00,
            'service_fee'             => 2.50,
            'size_handling_fee'       => 0.00,
            'line_total'              => 27.50,
        ]);

        $platform->delete();
        $item->refresh();

        $this->assertNull($item->platform_id);
        $this->assertEquals('Target USA', $item->platform_name);
        $this->assertEquals('Target USA', $item->displayStoreName());
    }
}
