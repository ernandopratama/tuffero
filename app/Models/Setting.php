<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['key', 'value', 'type', 'group', 'is_public', 'updated_by_user_id'])]
class Setting extends Model
{
    /** Grup yang boleh diubah Admin Toko lewat settings.manage_contact (D-054); sisanya hanya Super Admin. */
    public const STORE_ADMIN_GROUPS = ['contact', 'reviews', 'discount'];

    /**
     * Kunci yang boleh diubah dari dashboard beserta validasinya (docs/database/DATABASE.md).
     *
     * @var array<string, list<string>>
     */
    public const RULES = [
        'contact.whatsapp_number' => ['required', 'string', 'regex:/^\+[1-9][0-9]{7,14}$/'],
        'contact.admin_email' => ['required', 'string', 'email', 'max:255'],
        // Tujuan pesan "Lupa kata sandi" admin (halaman publik), jadi is_public; hanya Super Admin yang mengubahnya (grup security).
        'security.super_admin_whatsapp' => ['required', 'string', 'regex:/^\+[1-9][0-9]{7,14}$/'],
        'refund.claim_window_hours' => ['required', 'integer', 'min:1', 'max:8760'],
        'refund.return_window_days' => ['required', 'integer', 'min:1', 'max:30'],
        'refund.payout_days_max' => ['required', 'integer', 'min:1', 'max:90'],
        // D-239: resi retur Biteship untuk pelanggan.
        'refund.return_label_enabled' => ['required', 'integer', 'in:0,1'],
        // D-294: nilai barang tertinggi yang resi returnya terbit otomatis saat diajukan; 0 = selalu menunggu Admin Toko.
        'refund.auto_label_max' => ['required', 'integer', 'min:0', 'max:100000000'],
        // D-246: refund per barang lewat Midtrans.
        'refund.auto_refund_enabled' => ['required', 'integer', 'in:0,1'],
        'refund.terms_version' => ['nullable', 'string', 'max:50'],
        'cancellation.process_days_max' => ['required', 'integer', 'min:1', 'max:90'],
        'cancellation.auto_unpaid_enabled' => ['required', 'integer', 'in:0,1'],
        'cancellation.auto_max_per_phone' => ['required', 'integer', 'min:1', 'max:50'],
        'cancellation.auto_refund_enabled' => ['required', 'integer', 'in:0,1'],
        'reviews.rating' => ['required', 'numeric', 'between:1,5'],
        'reviews.count' => ['required', 'integer', 'min:0', 'max:1000000'],
        'antifraud.review_min_total' => ['required', 'integer', 'min:100000', 'max:100000000'],
        'antifraud.approval_min_unpaid' => ['required', 'integer', 'min:100000', 'max:100000000'],
        'antifraud.review_open_hours' => ['required', 'integer', 'min:1', 'max:70'],
        'antifraud.max_orders_per_day' => ['required', 'integer', 'min:1', 'max:100'],
        'antifraud.return_block_enabled' => ['required', 'integer', 'in:0,1'],
        'antifraud.return_block_streak' => ['required', 'integer', 'min:2', 'max:10'],
        'loyalty.repeat_order_count' => ['required', 'integer', 'min:2', 'max:100'],
        'discount.max_percent' => ['required', 'integer', 'min:1', 'max:90'],
        'checkout.reservation_minutes' => ['required', 'integer', 'min:5', 'max:1440'],
        // D-161: batas jumlah pesanan belum dibayar sekaligus per tamu atau member; tidak ada nilai "tanpa batas".
        'checkout.max_unpaid_orders' => ['required', 'integer', 'min:1', 'max:10'],
        'inventory.low_stock_threshold' => ['required', 'integer', 'min:0', 'max:1000'],
        'marketing.videos_per_week' => ['required', 'integer', 'min:0', 'max:14'],
        // D-162: hash password situs sengaja tidak ada di sini; diatur lewat /admin/site-lock/password.
        'site.lock_enabled' => ['required', 'integer', 'in:0,1'],
        // D-304: toko terbuka, pemesanan dan klaim voucher ditutup.
        'site.orders_locked' => ['required', 'integer', 'in:0,1'],
        // D-185: batas akses dashboard staf. Isi daftar IP diperiksa lagi di SettingController (IP atau CIDR).
        'admin_access.ip_enabled' => ['required', 'integer', 'in:0,1'],
        'admin_access.ips' => ['nullable', 'string', 'max:1000'],
        'admin_access.hours_enabled' => ['required', 'integer', 'in:0,1'],
        'admin_access.hours_start' => ['required', 'date_format:H:i'],
        'admin_access.hours_end' => ['required', 'date_format:H:i'],
        'admin_access.days' => ['required', 'string', 'regex:/^[1-7](,[1-7]){0,6}$/'],
        'pwa.store_enabled' => ['required', 'integer', 'in:0,1'],
        'pwa.admin_enabled' => ['required', 'integer', 'in:0,1'],
        'push.admin_enabled' => ['required', 'integer', 'in:0,1'],
        'push.store_enabled' => ['required', 'integer', 'in:0,1'],
        'registration.whatsapp_required' => ['required', 'integer', 'in:0,1'],
        // Master koneksi pelanggan (D-156): `auto` mengikuti APP_ENV, selain itu pilihan Super Admin.
        'connection.channels' => ['required', 'string', 'in:auto,both,whatsapp,email,off'],
        // D-169: gateway untuk pembayaran baru. Hanya Super Admin (grup payment).
        'payment.gateway' => ['required', 'string', 'in:midtrans,doku'],
        // Nama template Meta: huruf kecil, angka, garis bawah (aturan penamaan Meta).
        'notifications.customer_whatsapp_template' => ['nullable', 'string', 'max:100', 'regex:/^[a-z0-9_]+$/'],
        'notifications.customer_whatsapp_delivered_template' => ['nullable', 'string', 'max:100', 'regex:/^[a-z0-9_]+$/'],
        'notifications.customer_whatsapp_paid_template' => ['nullable', 'string', 'max:100', 'regex:/^[a-z0-9_]+$/'],
        'notifications.customer_whatsapp_shipped_template' => ['nullable', 'string', 'max:100', 'regex:/^[a-z0-9_]+$/'],
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_public' => 'boolean',
        ];
    }
}
