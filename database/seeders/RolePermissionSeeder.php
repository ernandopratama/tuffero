<?php

namespace Database\Seeders;

use App\Support\PermissionCatalog;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RolePermissionSeeder extends Seeder
{
    /**
     * Matriks D-041 dan D-045 (docs/product/BUSINESS_RULES.md). super-admin memegang semua izin.
     * Seeder menyinkronkan role bawaan ke matriks ini (lihat `run()`); migrasi `2026_11_16_000010` juga membacanya sekali.
     *
     * @var array<string, list<string>>
     */
    private const ROLES = [
        'owner' => [
            'audit.view', 'reports.view', 'reports.export', 'products.view', 'vouchers.view', 'content.view', 'stock.view',
            'customers.view', 'customers.deactivate', 'customer_blocks.view', 'customer_blocks.approve',
            'orders.view', 'orders.review_alert', 'cancellations.view', 'shipments.view', 'payments.view',
            // D-239: Pemilik hanya melihat refund; keputusannya di Admin Toko.
            'refunds.view', 'comments.create', 'news.view', 'marketing_drafts.approve',
            // D-167: Studio Video, video bebas yang tidak harus tentang Tuffero. Hanya Pemilik (dan Super Admin lewat semua izin).
            'studio.manage',
            // D-210: menyetujui video brand buatan Marketing di Studio Video sebelum render final.
            'studio.approve',
            // D-184: statistik pengunjung.
            'visitors.view',
            // D-186: memutuskan persetujuan dua orang.
            'approvals.decide',
            // D-188: modul Alur Kisah Cerita (lihat, putuskan cerita, metrik).
            // D-196: Pemilik juga mengelola AKC (membuat video Studio AKC, cerita, riset, metrik).
            'akc.view', 'akc.manage', 'akc.approve', 'akc.metrics',
            // 15 Des 2026: data pelajaran AI Skrip VO (contoh naskah, gaya bahasa, kata dipakai dan dilarang).
            'vo_knowledge.manage',
        ],
        'store-admin' => [
            'customers.view', 'customer_blocks.view', 'customer_blocks.manage', 'products.view', 'products.manage', 'categories.manage', 'campaigns.manage', 'vouchers.view', 'vouchers.manage', 'stock.view',
            'orders.view', 'orders.review', 'orders.review_alert', 'orders.update_status', 'orders.complete', 'orders.cancel', 'shipments.view', 'shipments.manage', 'warehouses.manage',
            // Hold manual pesanan (24 Nov 2026). Melepas hold dari pengajuan batal (`orders.hold_release_cancellation`) hanya Super Admin.
            'orders.hold_manage',
            // D-134: semua izin Gudang juga dimiliki Admin Toko (role Gudang akan dilebur ke Admin Toko; mengubah D-084).
            'orders.view_fulfillment', 'stock.adjust',
            // D-239: Admin Toko memutuskan semua refund dan boleh memeriksa barang retur.
            'refunds.view', 'refunds.decide', 'refunds.receive',
            'payments.view', 'settings.manage_contact', 'reviews.manage', 'faqs.manage', 'terms.manage', 'comments.create', 'news.view',
            // D-150 (revisi 23 Nov 2026): Admin Toko dan Marketing mengisi metrik performa konten; Pemilik hanya melihat.
            'content_metrics.manage', 'social_metrics.manage',
            'visitors.view',
            // D-202: supervisor riset tren (buat, ubah, setujui, hapus; lihat yang belum disetujui).
            'marketing_trends.manage',
            // D-210: menyetujui video brand buatan Marketing di Studio Video.
            'studio.approve',
            // 7 Des 2026: Pencarian cepat juga untuk Admin Toko; hasilnya tetap dibatasi izin lihat.
            'search.quick',
            // 12 Des 2026: menyembunyikan dan menampilkan ulasan produk; tambah, ubah, hapus tetap hanya Super Admin.
            'product_reviews.moderate',
            // 15 Des 2026: data pelajaran AI Skrip VO.
            'vo_knowledge.manage',
        ],
        'customer-service' => [
            'products.view', 'stock.view', 'orders.view', 'orders.cancel_request', 'shipments.view',
            'customers.view', 'customer_blocks.view', 'payments.view',
            'refunds.view', 'refunds.process', 'chats.manage', 'faqs.manage', 'comments.create', 'comments.cs', 'templates.manage', 'search.quick', 'followups.manage', 'emails.send', 'news.view',
        ],
        'warehouse' => [
            'products.view', 'stock.view', 'stock.adjust', 'orders.view_fulfillment', 'orders.update_status',
            'shipments.view', 'shipments.manage', 'warehouses.manage', 'comments.create', 'news.view',
            // D-239: memeriksa barang retur yang tiba, tanpa melihat nominal atau kontak pelanggan.
            'refunds.receive',
        ],
        'marketing' => [
            'reports.view_summary', 'products.view', 'vouchers.view', 'vouchers.manage',
            'content.view', 'content.manage', 'comments.create', 'news.view', 'news.manage', 'marketing_drafts.manage', 'content_metrics.manage', 'social_metrics.manage',
            // D-202: pemegang utama riset tren.
            'marketing_trends.manage',
            // D-210: video brand Tuffero/King Abdi di Studio Video, disetujui Pemilik, Admin Toko, atau Super Admin.
            'studio.brand',
        ],
        // D-188: hanya modul Alur Kisah Cerita, tanpa izin Tuffero apa pun (juga tanpa izin lihat bersama di `defaults()`).
        'admin-akc' => ['akc.view', 'akc.manage', 'akc.metrics'],
    ];

    /** @var list<string> role yang tidak menerima izin lihat bersama (ulasan, gudang, draf konten Tuffero). */
    private const ISOLATED_ROLES = ['admin-akc'];

    private const VIEW_REVIEWS = 'product_reviews.view';

    /** Semua peran boleh melihat draf konten AI Marketing; menyusunnya Marketing dan Super Admin, memutuskannya Pemilik dan Super Admin. */
    private const VIEW_DRAFTS = 'marketing_drafts.view';

    /** Semua peran boleh melihat data gudang; mengubahnya hanya Super Admin, Admin Toko, dan Gudang (`warehouses.manage`). */
    private const VIEW_WAREHOUSES = 'warehouses.view';

    /**
     * Izin tiap role bawaan persis seperti yang akan dipasang `run()`. Dipakai halaman Role dan Izin untuk menandai role
     * yang sudah diubah (D-178), karena perubahan itu hilang saat seeder dijalankan.
     *
     * @return array<string, list<string>>
     */
    public static function matrix(): array
    {
        $matrix = [];
        foreach (self::ROLES as $role => $rolePermissions) {
            $matrix[$role] = self::defaults($rolePermissions, $role);
        }

        return $matrix;
    }

    /**
     * Sinkron (diminta Ernando 16 Nov 2026, D-129): setiap seeder dijalankan, izin lima role bawaan dikembalikan persis ke matriks di
     * atas. **Perubahan izin role bawaan dari halaman Role dan Izin hilang saat seeder dijalankan ulang (mis. saat deploy)**, jadi
     * Super Admin mengatur ulang sesudahnya. Role kustom dan izin kustom tidak disentuh.
     */
    public function run(): void
    {
        $this->ensurePermissions();

        foreach (self::ROLES as $role => $rolePermissions) {
            Role::findOrCreate($role, 'web')->syncPermissions(self::defaults($rolePermissions, $role));
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * Sekali jalan dari migrasi D-129: menyusulkan izin matriks yang belum dimiliki role bawaan (mis. izin fitur yang dulu hanya
     * diberikan lewat seeder), sebelum Super Admin mulai mengubah izin dari dashboard. Hanya menambah.
     */
    public function grantMissingDefaults(): void
    {
        $this->ensurePermissions();

        foreach (self::ROLES as $role => $rolePermissions) {
            $model = Role::findOrCreate($role, 'web');
            $missing = array_diff(self::defaults($rolePermissions, $role), $model->permissions->pluck('name')->all());
            if ($missing) {
                $model->givePermissionTo($missing);
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function ensurePermissions(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        // Semua izin di katalog dibuat, termasuk yang belum dimiliki role mana pun selain Super Admin.
        $names = array_keys(PermissionCatalog::PERMISSIONS);
        foreach ($names as $name) {
            Permission::findOrCreate($name, 'web');
        }

        // Super Admin selalu memegang semua izin, termasuk izin kustom (rolenya tidak bisa diubah dari dashboard).
        Role::findOrCreate(PermissionCatalog::SUPER_ADMIN, 'web')->syncPermissions(Permission::all());
    }

    /**
     * @param  list<string>  $rolePermissions
     * @return list<string>
     */
    private static function defaults(array $rolePermissions, string $role): array
    {
        $shared = in_array($role, self::ISOLATED_ROLES, true) ? [] : [self::VIEW_REVIEWS, self::VIEW_WAREHOUSES, self::VIEW_DRAFTS];

        return array_values(array_unique([...$rolePermissions, ...$shared]));
    }
}
