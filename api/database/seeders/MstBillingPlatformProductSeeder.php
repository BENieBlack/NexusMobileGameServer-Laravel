<?php

namespace Database\Seeders;

use App\Models\Master\MstBillingPlatformProduct;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Nexus\Core\Models\Master\_BaseMst;

class MstBillingPlatformProductSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        // マスターデータの投入なので書き込みを許可する
        _BaseMst::allowWrites();

        // 既存データをクリア
        DB::connection('master')->table('mst_billing_platform_product')->truncate();

        $products = [
            // AppStore商品
            [
                'deploy_key' => 2026010101,
                'platform_product_id' => 'com.example.game.diamond100',
                'billing_platform' => 'app_store',
                'product_type' => 'consumable',
                'is_active' => true,
            ],
            [
                'deploy_key' => 2026010101,
                'platform_product_id' => 'com.example.game.diamond500',
                'billing_platform' => 'app_store',
                'product_type' => 'consumable',
                'is_active' => true,
            ],
            [
                'deploy_key' => 2026010101,
                'platform_product_id' => 'com.example.game.diamond1000',
                'billing_platform' => 'app_store',
                'product_type' => 'consumable',
                'is_active' => true,
            ],
            [
                'deploy_key' => 2026010101,
                'platform_product_id' => 'com.example.game.starter_pack',
                'billing_platform' => 'app_store',
                'product_type' => 'consumable',
                'is_active' => true,
            ],
            [
                'deploy_key' => 2026010101,
                'platform_product_id' => 'com.example.game.monthly_pass',
                'billing_platform' => 'app_store',
                'product_type' => 'subscription',
                'is_active' => true,
            ],

            // GooglePlay商品
            [
                'deploy_key' => 2026010101,
                'platform_product_id' => 'com.example.game.diamond100',
                'billing_platform' => 'google_play',
                'product_type' => 'consumable',
                'is_active' => true,
            ],
            [
                'deploy_key' => 2026010101,
                'platform_product_id' => 'com.example.game.diamond500',
                'billing_platform' => 'google_play',
                'product_type' => 'consumable',
                'is_active' => true,
            ],
            [
                'deploy_key' => 2026010101,
                'platform_product_id' => 'com.example.game.diamond1000',
                'billing_platform' => 'google_play',
                'product_type' => 'consumable',
                'is_active' => true,
            ],
            [
                'deploy_key' => 2026010101,
                'platform_product_id' => 'com.example.game.starter_pack',
                'billing_platform' => 'google_play',
                'product_type' => 'consumable',
                'is_active' => true,
            ],
            [
                'deploy_key' => 2026010101,
                'platform_product_id' => 'com.example.game.monthly_pass',
                'billing_platform' => 'google_play',
                'product_type' => 'subscription',
                'is_active' => true,
            ],
        ];

        foreach ($products as $product) {
            $product['id'] = MstBillingPlatformProduct::makeId($product['billing_platform'], $product['platform_product_id']);
            MstBillingPlatformProduct::create($product);
        }
    }
}
