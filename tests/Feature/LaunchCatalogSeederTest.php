<?php

namespace Tests\Feature;

use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Database\Seeders\LaunchCatalogSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\WarehouseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class LaunchCatalogSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_publishes_the_cakes_without_stock_and_never_touches_existing_products(): void
    {
        Storage::fake('public');
        Queue::fake();
        $this->seed([RolePermissionSeeder::class, WarehouseSeeder::class]);
        User::factory()->create()->assignRole('super-admin');

        $this->seed(LaunchCatalogSeeder::class);

        $this->assertSame(21, Product::where('is_published', true)->where('team_only', false)->whereNotNull('product_category_id')->has('images')->count());
        $this->assertSame(0, ProductVariant::where('sku', 'like', 'TERASI-%')->orWhere('sku', 'like', 'BUMBU-%')->count());
        $this->assertSame(0, InventoryStock::count());

        Product::first()->update(['is_published' => false]);
        $this->seed(LaunchCatalogSeeder::class);
        $this->assertSame(21, Product::count());
        $this->assertFalse(Product::first()->is_published);
    }
}
