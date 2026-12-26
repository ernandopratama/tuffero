<?php

namespace App\Services;

use App\Models\User;
use App\Notifications\StaffEvent;
use Illuminate\Support\Facades\Notification;

/**
 * Mengirim peristiwa operasional ke staf menurut peran. Penerima: akun aktif yang memegang salah satu peran
 * (Super Admin tidak otomatis ikut, supaya tidak kebanjiran). Langsung terkirim tanpa antrean, dan karena tersimpan
 * di database yang sama, ikut dibatalkan bila transaksi pemanggil dibatalkan.
 * Staf boleh mematikan jenis peristiwa tertentu di Profil (D-090); peringatan keamanan dan sebutan (@) tidak bisa dimatikan.
 */
class StaffNotifier
{
    /**
     * Jenis peristiwa yang bisa dimatikan: kunci => [label, peran penerima].
     *
     * @var array<string, array{0: string, 1: list<string>}>
     */
    public const EVENTS = [
        'order_paid' => ['Pesanan baru dibayar', ['store-admin', 'warehouse']],
        'order_completed' => ['Pesanan selesai (diterima pelanggan)', ['store-admin', 'super-admin']],
        'customer_blocked' => ['Pelanggan diblokir otomatis (retur berturut-turut, D-122)', ['store-admin', 'owner']],
        'block_rule_requested' => ['Pengajuan menyalakan blokir otomatis retur menunggu Pemilik', ['owner']],
        'block_rule_decided' => ['Pengajuan blokir otomatis retur diputuskan Pemilik', ['store-admin']],
        'block_rule_disabled' => ['Blokir otomatis retur dimatikan', ['owner']],
        'order_approval' => ['Pesanan menunggu persetujuan (total belum dibayar Rp3 juta ke atas)', ['store-admin', 'owner']],
        'order_review' => ['Pesanan Rp1 juta ke atas perlu ditinjau', ['store-admin', 'owner']],
        'shipment_problem' => ['Masalah pengiriman', ['store-admin', 'warehouse']],
        'payment_late' => ['Pembayaran masuk untuk pesanan yang sudah ditutup', ['store-admin']],
        'payment_unverified' => ['Pesanan ditutup tanpa jawaban gateway pembayaran', ['store-admin']],
        'otp_outage' => ['Kode WhatsApp checkout gagal terkirim dan cadangan email mati', ['customer-service', 'super-admin']],
        'low_stock' => ['Stok menipis', ['store-admin', 'warehouse']],
        'cancellation_submitted' => ['Pengajuan pembatalan baru', ['customer-service']],
        'order_hold' => ['Pesanan ditahan (pengajuan batal atau hold manual)', ['store-admin', 'warehouse']],
        'order_hold_released' => ['Hold pesanan dilepas', ['store-admin', 'warehouse']],
        'cancellation_validated' => ['Pembatalan menunggu ACC Admin Toko', ['store-admin']],
        'cancellation_store_approved' => ['Pembatalan pesanan dibayar disetujui Admin Toko', ['owner']],
        'refund_pending' => ['Dana perlu dikembalikan', ['store-admin']],
        // D-282: laporan ke CS sebelum form refund/retur dibuka.
        'complaint_submitted' => ['Laporan masalah pelanggan baru', ['customer-service']],
        'complaint_overdue' => ['Laporan pelanggan belum ditanggapi CS sampai batasnya', ['customer-service', 'store-admin', 'super-admin']],
        // D-283: chat pelanggan dengan CS di website.
        'chat_message' => ['Pesan chat baru dari pelanggan', ['customer-service', 'super-admin']],
        'chat_waiting' => ['Chat pelanggan belum dibalas lebih dari 10 menit', ['customer-service', 'super-admin']],
        'refund_submitted' => ['Pengajuan refund atau retur baru', ['customer-service', 'store-admin', 'owner', 'super-admin']],
        'refund_review' => ['Refund atau retur menunggu keputusan Admin Toko', ['store-admin']],
        'refund_approved' => ['Refund disetujui, dana menunggu dikembalikan', ['customer-service']],
        // D-239: pengiriman balik barang retur.
        'refund_return_arrived' => ['Barang retur tiba dan perlu diperiksa', ['warehouse', 'store-admin']],
        'refund_return_problem' => ['Pengiriman atau barang retur bermasalah', ['store-admin', 'customer-service']],
        'cancellation_overdue' => ['Pembatalan lewat batas proses', ['customer-service', 'store-admin']],
        'draft_submitted' => ['Draf konten menunggu keputusan Pemilik', ['owner']],
        'draft_decided' => ['Draf konten disetujui atau ditolak', ['marketing']],
        'draft_due' => ['Draf konten siap diposting (jadwal besok atau lewat)', ['marketing']],
        'draft_waiting' => ['Draf konten menunggu keputusan lebih dari 2 hari', ['owner']],
        'video_update' => ['Video draf: preview siap, pekerja bertanya, gagal, atau final siap', ['marketing']],
        'studio_video_update' => ['Studio Video: preview siap, pekerja bertanya, gagal, atau final siap', ['owner', 'super-admin', 'admin-akc']],
        // D-188: cerita Alur Kisah Cerita.
        'akc_story_submitted' => ['Cerita Alur Kisah Cerita menunggu keputusan', ['owner']],
        'akc_story_decided' => ['Cerita Alur Kisah Cerita disetujui atau ditolak', ['admin-akc']],
        'akc_research_ready' => ['Riset AI Alur Kisah Cerita siap dibaca', ['admin-akc']],
        // D-186: persetujuan dua orang. Pengaju bisa role mana saja yang mengubah harga, stok, voucher, atau akun.
        'approval_requested' => ['Perubahan menunggu persetujuan Anda (harga, stok, voucher, role tinggi)', ['owner', 'super-admin']],
        'approval_decided' => ['Permintaan persetujuan Anda diputuskan', ['super-admin', 'store-admin', 'warehouse', 'marketing']],
        // D-186: permintaan data pribadi pelanggan (UU PDP) untuk Super Admin.
        'privacy_request' => ['Permintaan data pribadi pelanggan baru', ['super-admin']],
        // D-183: penerima bisa akun admin mana saja, jadi semua role bisa mengatur notifikasi ini.
        'studio_video_shared' => ['Studio Video dibagikan ke Anda, hak aksesnya diubah, atau dicabut', ['owner', 'super-admin', 'store-admin', 'warehouse', 'customer-service', 'marketing']],
    ];

    /** Kirim ke satu akun tertentu (mis. penerima bagikan Studio Video), tetap menghormati notifikasi yang dimatikan. */
    public function toUser(User $user, StaffEvent $event): void
    {
        if ($user->is_active && ! in_array($event->event(), $user->notification_muted ?? [], true)) {
            Notification::sendNow($user, $event);
        }
    }

    /** @param  list<string>  $roles */
    public function toRoles(array $roles, StaffEvent $event, ?User $except = null): void
    {
        $key = $event->event();

        $users = User::role($roles)
            ->where('is_active', true)
            ->when($except, fn ($query) => $query->whereKeyNot($except->id))
            ->get()
            ->reject(fn (User $user) => in_array($key, $user->notification_muted ?? [], true));

        if ($users->isNotEmpty()) {
            Notification::sendNow($users, $event);
        }
    }

    /**
     * Jenis peristiwa yang relevan untuk akun ini (menurut perannya), lengkap dengan status dimatikan.
     *
     * @return list<array{key: string, label: string, muted: bool}>
     */
    public function preferencesFor(User $user): array
    {
        $roles = $user->getRoleNames()->all();
        $muted = $user->notification_muted ?? [];

        return collect(self::EVENTS)
            ->filter(fn (array $event) => array_intersect($event[1], $roles) !== [])
            ->map(fn (array $event, string $key) => ['key' => $key, 'label' => $event[0], 'muted' => in_array($key, $muted, true)])
            ->values()
            ->all();
    }
}
