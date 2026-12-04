<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignId('platform_id')->nullable()->constrained('platforms')->nullOnDelete();
            $table->string('platform_name')->nullable();
            $table->text('product_url');
            $table->string('product_name')->nullable();
            $table->text('product_image_url')->nullable();
            $table->string('source_platform', 50)->default('other');
            $table->unsignedInteger('quantity')->default(1);
            $table->enum('size_tier', ['small', 'medium', 'large', 'oversized']);
            $table->decimal('estimated_product_price', 10, 2);
            $table->decimal('service_fee', 10, 2)->default(0);
            $table->decimal('size_handling_fee', 10, 2)->default(0);
            $table->decimal('line_total', 10, 2)->default(0);
            $table->text('item_notes')->nullable();
            $table->timestamps();

            $table->index('order_id');
            $table->index('platform_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_items');
    }
};
