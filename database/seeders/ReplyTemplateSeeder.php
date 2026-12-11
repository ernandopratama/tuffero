<?php

namespace Database\Seeders;

use App\Models\ReplyTemplate;
use Illuminate\Database\Seeder;

/**
 * Template balasan awal untuk CS. Paket awal hanya diisi bila tabel masih kosong, jadi suntingan admin tidak tertimpa saat deploy.
 * Templat kabar manual untuk tamu (D-160) ditambahkan per judul bila belum ada, sehingga aman dijalankan ulang di production.
 * Isinya sengaja tidak menyebut nominal atau menjanjikan hasil; CS melengkapi bagian dalam tanda kurung sebelum mengirim.
 */
class ReplyTemplateSeeder extends Seeder
{
    /** @return list<array{title: string, scope: string, body: string}> */
    public function templates(): array
    {
        return [
            [
                'title' => 'Info status dan resi', 'scope' => 'order',
                'body' => "Halo {nama}, pesanan {no_pesanan} saat ini {status}. Nomor resi: {resi}.\nBila ada yang ingin ditanyakan, silakan balas pesan ini. Terima kasih sudah berbelanja di Tuffero.",
            ],
            [
                'title' => 'Minta video unboxing', 'scope' => 'refund',
                'body' => 'Halo {nama}, kami menerima pengajuan {no_refund} untuk pesanan {no_pesanan}. Agar bisa kami periksa, mohon kirim video unboxing paket: nomor resi terlihat di awal video, paket masih tersegel saat mulai direkam, isi dan kondisi produk terlihat jelas, dan video utuh tanpa dipotong. Terima kasih.',
            ],
            [
                'title' => 'Konfirmasi retur produk utuh', 'scope' => 'refund',
                'body' => 'Halo {nama}, terkait pengajuan {no_refund} untuk pesanan {no_pesanan}. Retur produk utuh hanya bisa diproses bila paket diterima paling lama 3 hari kalender yang lalu, produk masih utuh dan belum dibuka, dan Anda mengirim video unboxing. Mohon konfirmasi bahwa syarat ini terpenuhi.',
            ],
            [
                'title' => 'Refund disetujui, minta data transfer', 'scope' => 'refund',
                'body' => 'Halo {nama}, pengajuan {no_refund} untuk pesanan {no_pesanan} sudah disetujui. Untuk pengembalian dana, mohon kirim nama pemilik dan data rekening atas nama pemesan. Setelah dana kami transfer, kami kabari kembali.',
            ],
            [
                'title' => 'Pembatalan belum bisa disetujui', 'scope' => 'cancellation',
                'body' => 'Halo {nama}, mohon maaf, pengajuan pembatalan {no_pengajuan} untuk pesanan {no_pesanan} belum bisa kami setujui. Alasannya: (isi alasan). Terima kasih atas pengertiannya.',
            ],
        ];
    }

    /**
     * Tamu hanya menerima pesan otomatis (WhatsApp atau email, D-208) untuk pengajuan, persetujuan pesanan, dan resi (D-160). Kabar lainnya dikirim CS
     * lewat templat ini. Tanpa nominal atau kode; bagian dalam tanda kurung dilengkapi CS sebelum mengirim.
     *
     * @return list<array{title: string, scope: string, body: string}>
     */
    public function guestTemplates(): array
    {
        $safety = ' Tuffero tidak pernah meminta kode OTP, PIN, atau kata sandi Anda.';

        return [
            [
                'title' => 'Pembatalan disetujui, minta data rekening', 'scope' => 'cancellation',
                'body' => 'Halo {nama}, pengajuan pembatalan {no_pengajuan} untuk pesanan {no_pesanan} sudah kami setujui. Karena pesanan sudah dibayar, dana akan kami kembalikan. Mohon kirim nama pemilik dan data rekening atas nama pemesan lewat chat ini.'.$safety,
            ],
            [
                'title' => 'Dana pembatalan sudah dikembalikan', 'scope' => 'cancellation',
                'body' => 'Halo {nama}, dana untuk pembatalan {no_pengajuan} (pesanan {no_pesanan}) sudah kami kembalikan. Waktu dana tiba bergantung pada bank atau metode pembayaran Anda. Bila dana belum masuk, silakan balas pesan ini.',
            ],
            [
                'title' => 'Dana masuk setelah pesanan ditutup sudah dikembalikan', 'scope' => 'order',
                'body' => 'Halo {nama}, pembayaran Anda untuk pesanan {no_pesanan} masuk setelah pesanan ditutup, dan dananya sudah kami kembalikan. Waktu dana tiba bergantung pada bank atau metode pembayaran Anda. Bila dana belum masuk, silakan balas pesan ini.',
            ],
            [
                'title' => 'Refund ditolak', 'scope' => 'refund',
                'body' => 'Halo {nama}, mohon maaf, pengajuan refund {no_refund} untuk pesanan {no_pesanan} tidak dapat kami setujui. Alasannya: (isi alasan). Bila ada pertanyaan, silakan balas pesan ini.',
            ],
            [
                'title' => 'Video unboxing refund belum lengkap', 'scope' => 'refund',
                'body' => 'Halo {nama}, video unboxing untuk refund {no_refund} belum lengkap, jadi pengajuan belum bisa dilanjutkan. Mohon kirim ulang video yang jelas: mulai dari nomor resi, paket masih tersegel, sampai produk di dalamnya.',
            ],
            [
                'title' => 'Dana refund sudah ditransfer', 'scope' => 'refund',
                'body' => 'Halo {nama}, dana refund {no_refund} untuk pesanan {no_pesanan} sudah kami transfer. Waktu dana tiba bergantung pada bank Anda. Bila dana belum masuk, silakan balas pesan ini.',
            ],
            [
                'title' => 'Refund diselesaikan dengan kirim ulang barang', 'scope' => 'refund',
                'body' => 'Halo {nama}, refund {no_refund} untuk pesanan {no_pesanan} kami selesaikan dengan kirim ulang barang. Informasi pengiriman: (isi kurir dan nomor resi).',
            ],
            [
                'title' => 'Refund diselesaikan dengan voucher pengganti', 'scope' => 'refund',
                'body' => 'Halo {nama}, refund {no_refund} untuk pesanan {no_pesanan} kami selesaikan dengan voucher pengganti. Kode voucher: (isi kode voucher). Syarat pemakaian: (isi syarat).',
            ],
        ];
    }

    public function run(): void
    {
        if (! ReplyTemplate::query()->exists()) {
            foreach ($this->templates() as $i => $template) {
                ReplyTemplate::create([...$template, 'sort_order' => $i + 1]);
            }
        }

        foreach ($this->guestTemplates() as $template) {
            ReplyTemplate::firstOrCreate(['title' => $template['title']], [...$template, 'sort_order' => (int) ReplyTemplate::max('sort_order') + 1]);
        }
    }
}
