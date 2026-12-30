<?php

// Email otomatis pembatalan dan refund untuk pelanggan (CustomerOrderUpdate). Jangan memuat alamat, data kartu, atau token.
return [
    'greeting' => 'Halo,',
    'order' => 'Nomor pesanan',
    'reference' => 'Nomor pengajuan',
    'status' => 'Status',
    'next' => 'Langkah berikutnya',
    'contact' => 'Ada pertanyaan? Hubungi CS Tuffero lewat WhatsApp :phone.',
    'safety' => 'Tuffero tidak pernah meminta kode OTP, PIN, atau kata sandi Anda.',
    'check' => 'Cek status pesanan',
    'footer' => 'Email otomatis dari Tuffero, mohon tidak dibalas.',
    // Isi notifikasi push aplikasi toko (D-224); judulnya memakai subject pesan di bawah.
    'push_body' => 'Ketuk untuk melihat detail di aplikasi Tuffero.',

    // Nama kurir di pesan resi (kode lain tampil dalam huruf besar).
    'couriers' => ['jnt' => 'J&T', 'sicepat' => 'SiCepat'],

    'messages' => [
        // Pengingat ulasan, sekali per pesanan, 1 hari setelah Selesai (reviews:remind). Member ke Penilaian Saya; tamu lewat Cek Pesanan.
        'review_reminder' => [
            'subject' => 'Bagaimana pesanan :order? Beri ulasan untuk Tuffero',
            'status' => 'Pesanan :order sudah selesai. Terima kasih sudah berbelanja di Tuffero.',
            'next' => 'Bantu pembeli lain dengan memberi bintang, ulasan singkat, dan foto (opsional). Buka Cek Pesanan, masukkan nomor pesanan dan nomor HP Anda, lalu isi bagian Beri rating produk. Ulasan tampil dengan nama depan Anda saja.',
            'button' => 'Beri ulasan',
        ],
        'review_reminder_member' => [
            'subject' => 'Bagaimana pesanan :order? Beri ulasan untuk Tuffero',
            'status' => 'Pesanan :order sudah selesai. Terima kasih sudah berbelanja di Tuffero.',
            'next' => 'Bantu pembeli lain dengan memberi bintang, ulasan singkat, dan foto (opsional) di halaman Penilaian Saya setelah masuk ke akun. Ulasan tampil dengan nama depan Anda saja.',
            'button' => 'Buka Penilaian Saya',
            'path' => '/akun/penilaian',
        ],
        // Pembayaran dikonfirmasi gateway, khusus tamu (D-271); :ref berisi total yang dibayar.
        'order_paid' => [
            'subject' => 'Pembayaran pesanan :order sudah diterima',
            'status' => 'Pembayaran pesanan :order sebesar :ref sudah kami terima.',
            'next' => 'Kami akan mengirim nomor resi setelah pesanan dikirim. Lihat status pesanan kapan saja lewat tautan di bawah.',
            'reference_label' => 'Total',
        ],
        // Pesanan Selesai, khusus member (D-271).
        'order_delivered_member' => [
            'subject' => 'Pesanan :order sudah sampai',
            'status' => 'Pesanan :order sudah sampai.',
            'next' => 'Bagaimana produk yang Anda terima? Beri penilaian di halaman Penilaian Saya setelah masuk ke akun. Bila ada kendala dengan pesanan, silakan hubungi kami.',
            'button' => 'Buka Penilaian Saya',
            'path' => '/akun/penilaian',
        ],
        // Pesanan Selesai, khusus tamu (D-264).
        'order_delivered' => [
            'subject' => 'Pesanan :order sudah sampai',
            'status' => 'Pesanan :order sudah sampai.',
            'next' => 'Bagaimana produk yang Anda terima? Beri penilaian lewat tombol di bawah. Bila ada kendala dengan pesanan, silakan hubungi kami.',
            'button' => 'Beri Penilaian',
        ],
        // Pesanan Dikirim dan nomor resi sudah ada (sekali per pesanan).
        'order_shipped' => [
            'subject' => 'Pesanan :order sudah dikirim, nomor resi :ref',
            'status' => 'Pesanan :order sudah diproses dan dikirim lewat :courier dengan nomor resi :ref.',
            'next' => 'Lacak paket lewat tautan di bawah, atau di situs :courier dengan nomor resi di atas.',
            'reference_label' => 'Nomor resi',
        ],
        // Pesanan yang menunggu persetujuan (D-132) disetujui Admin Toko; :ref berisi batas bayar (D-159).
        'order_approved' => [
            'subject' => 'Pesanan :order disetujui, silakan bayar',
            'status' => 'Pesanan :order sudah disetujui dan bisa dibayar sebelum :ref.',
            'next' => 'Buka halaman Cek Pesanan, masukkan nomor pesanan dan nomor HP Anda, lalu tekan Bayar Sekarang. Lewat batas bayar, pesanan ditutup otomatis.',
            'reference_label' => 'Batas bayar',
        ],
        'cancelled_unpaid' => [
            'subject' => 'Pesanan :order dibatalkan',
            'status' => 'Pesanan :order dibatalkan sebelum dibayar.',
            'next' => 'Tidak ada yang perlu dibayar. Bila Anda sempat membayar, hubungi CS agar dana dikembalikan.',
        ],
        'cancellation_submitted' => [
            'subject' => 'Pengajuan pembatalan pesanan :order diterima',
            'status' => 'Pengajuan pembatalan :ref sedang menunggu pemeriksaan CS.',
            'next' => 'CS memeriksa pengajuan Anda dan kami akan mengabari hasilnya. Anda tidak perlu mengirim ulang pengajuan.',
        ],
        'cancellation_approved' => [
            'subject' => 'Pesanan :order dibatalkan',
            'status' => 'Pengajuan pembatalan :ref disetujui. Pesanan dibatalkan.',
            'next' => 'Pesanan ini belum dibayar, jadi tidak ada dana yang perlu dikembalikan.',
        ],
        'cancellation_refund_pending' => [
            'subject' => 'Pesanan :order dibatalkan, dana akan dikembalikan',
            'status' => 'Pengajuan pembatalan :ref disetujui. Pesanan dibatalkan dan dana Anda sedang diproses untuk dikembalikan.',
            'next' => 'Kami akan mengabari Anda saat dana sudah dikembalikan. Bila data rekening diperlukan, CS menghubungi Anda lewat kontak resmi Tuffero.',
        ],
        'cancellation_rejected' => [
            'subject' => 'Pengajuan pembatalan pesanan :order tidak disetujui',
            'status' => 'Pengajuan pembatalan :ref tidak disetujui. Pesanan tidak dibatalkan.',
            'next' => 'Hubungi CS bila ada pertanyaan tentang keputusan ini.',
        ],
        'cancellation_refunded' => [
            'subject' => 'Dana pesanan :order sudah dikembalikan',
            'status' => 'Dana untuk pembatalan :ref sudah dikembalikan.',
            'next' => 'Waktu dana tiba bergantung pada bank atau metode pembayaran Anda. Hubungi CS bila dana belum Anda terima.',
        ],
        'late_payment_refunded' => [
            'subject' => 'Dana pesanan :order sudah dikembalikan',
            'status' => 'Pembayaran Anda untuk pesanan :order masuk setelah pesanan ditutup, dan dananya sudah dikembalikan.',
            'next' => 'Waktu dana tiba bergantung pada bank atau metode pembayaran Anda. Hubungi CS bila dana belum Anda terima.',
        ],
        // D-282: laporan ke CS sebelum form refund/retur dibuka.
        'complaint_submitted' => [
            'subject' => 'Laporan :ref diterima',
            'status' => 'Laporan :ref untuk pesanan :order sudah kami terima dan menunggu tanggapan CS.',
            'next' => 'Hubungi CS lewat tombol Bicara dengan CS di chat website dengan menyebut nomor pesanan Anda supaya lebih cepat ditanggapi. Setelah CS memeriksa laporan, kami mengabari Anda saat form pengajuan refund atau retur dibuka.',
            'reference_label' => 'Nomor laporan',
            'button' => 'Buka halaman laporan',
            'path' => '/ajukan-refund',
        ],
        'complaint_opened' => [
            'subject' => 'Form refund atau retur untuk pesanan :order sudah dibuka',
            'status' => 'CS sudah membuka pengajuan Anda. Form refund atau retur untuk pesanan :order bisa diisi dalam 3 hari.',
            'next' => 'Buka halaman Ajukan Refund, masukkan nomor pesanan dan email atau nomor HP Anda, lalu lengkapi barang, pilihan penyelesaian, dan foto atau video bukti dalam 3 hari. Admin Toko memutuskan setelah bukti diperiksa.',
            'reference_label' => 'Nomor laporan',
            'button' => 'Isi form pengajuan',
            'path' => '/ajukan-refund',
        ],
        'complaint_closed' => [
            'subject' => 'Laporan pesanan :order sudah ditutup',
            'status' => 'Laporan Anda untuk pesanan :order sudah ditutup CS tanpa pengajuan refund atau retur.',
            'next' => 'Bila masalahnya belum selesai, isi form di halaman Ajukan Refund selama batas klaim belum lewat.',
            'reference_label' => 'Nomor laporan',
            'button' => 'Buka halaman laporan',
            'path' => '/ajukan-refund',
        ],
        'refund_submitted' => [
            'subject' => 'Pengajuan refund :ref diterima',
            'status' => 'Pengajuan refund :ref untuk pesanan :order sudah kami terima.',
            'next' => 'Bila video unboxing belum diunggah di form, kirim ke WhatsApp atau email admin Tuffero dengan menyebut nomor pesanan Anda. CS akan menghubungi Anda.',
        ],
        'refund_approved' => [
            'subject' => 'Refund :ref disetujui',
            'status' => 'Pengajuan refund :ref untuk pesanan :order disetujui.',
            'next' => 'CS menghubungi Anda lewat kontak resmi Tuffero untuk menyelesaikan pengembalian.',
        ],
        // D-239: resi Biteship untuk mengirim balik barang; tautannya Cek Pesanan, tanpa token.
        'refund_return_label' => [
            'subject' => 'Resi retur :ref siap dicetak',
            'status' => 'Resi pengembalian untuk pengajuan :ref sudah bisa diunduh.',
            'next' => 'Buka Cek Pesanan, masukkan nomor pesanan dan nomor HP Anda, lalu unduh atau cetak resi retur dan tempel di paket. Kurir menjemput paket di alamat pengiriman pesanan, jadi tidak perlu diantar ke kantor ekspedisi. Resi berlaku 3 hari; bila kurir belum datang sampai saat itu, hubungi CS untuk resi baru. Dana atau produk pengganti diproses setelah barang kami terima dan periksa.',
        ],
        // D-270: barang wajib kembali lebih dulu. Dipakai refund maupun retur, jadi kalimatnya netral.
        'refund_send_back' => [
            'subject' => 'Pengajuan :ref disetujui, barang perlu dikirim balik',
            'status' => 'Pengajuan :ref untuk pesanan :order disetujui.',
            'next' => 'Kirim barang ke gudang Tuffero di Malang dalam 7 hari. CS menghubungi Anda untuk alamat dan cara kirimnya. Dana atau produk pengganti diproses setelah barang kami terima dan periksa.',
        ],
        'refund_send_reminder' => [
            'subject' => 'Batas kirim balik barang :ref hampir habis',
            'status' => 'Barang untuk pengajuan :ref (pesanan :order) belum kami terima, dan batas kirimnya tinggal 2 hari.',
            'next' => 'Serahkan barang ke kurir sebelum batasnya lewat. Bila resi sudah tidak berlaku atau kurir belum datang, segera hubungi CS. Bila barang sudah dikirim, abaikan pesan ini.',
        ],
        'refund_rejected' => [
            'subject' => 'Refund :ref tidak disetujui',
            'status' => 'Pengajuan refund :ref untuk pesanan :order tidak disetujui.',
            'next' => 'Hubungi CS bila ada pertanyaan tentang keputusan ini.',
        ],
        'refund_evidence_insufficient' => [
            'subject' => 'Video unboxing refund :ref perlu dilengkapi',
            'status' => 'Video unboxing untuk refund :ref belum lengkap, jadi pengajuan belum bisa dilanjutkan.',
            'next' => 'Kirim ulang video yang jelas ke WhatsApp atau email admin Tuffero dengan menyebut nomor pesanan Anda: mulai dari nomor resi, paket masih tersegel, sampai produk di dalamnya.',
        ],
        // D-251: Retur & Tukar (kirim ulang, tukar produk, voucher) tanpa uang kembali, jadi tidak memakai kata refund.
        'return_submitted' => [
            'subject' => 'Pengajuan retur :ref diterima',
            'status' => 'Pengajuan retur :ref untuk pesanan :order sudah kami terima.',
            'next' => 'Bila video unboxing belum diunggah di form, kirim ke WhatsApp atau email admin Tuffero dengan menyebut nomor pesanan Anda. CS akan menghubungi Anda.',
        ],
        'return_approved' => [
            'subject' => 'Retur :ref disetujui',
            'status' => 'Pengajuan retur :ref untuk pesanan :order disetujui.',
            'next' => 'CS menghubungi Anda lewat kontak resmi Tuffero untuk mengatur barang pengganti atau voucher.',
        ],
        'return_rejected' => [
            'subject' => 'Retur :ref tidak disetujui',
            'status' => 'Pengajuan retur :ref untuk pesanan :order tidak disetujui.',
            'next' => 'Hubungi CS bila ada pertanyaan tentang keputusan ini.',
        ],
        'return_evidence_insufficient' => [
            'subject' => 'Video unboxing retur :ref perlu dilengkapi',
            'status' => 'Video unboxing untuk retur :ref belum lengkap, jadi pengajuan belum bisa dilanjutkan.',
            'next' => 'Kirim ulang video yang jelas ke WhatsApp atau email admin Tuffero dengan menyebut nomor pesanan Anda: mulai dari nomor resi, paket masih tersegel, sampai produk di dalamnya.',
        ],
        'refund_paid_manual_transfer' => [
            'subject' => 'Dana refund :ref sudah ditransfer',
            'status' => 'Dana refund :ref untuk pesanan :order sudah ditransfer.',
            'next' => 'Waktu dana tiba bergantung pada bank Anda. Hubungi CS bila dana belum Anda terima.',
        ],
        'refund_paid_midtrans' => [
            'subject' => 'Dana refund :ref sudah dikembalikan',
            'status' => 'Refund :ref untuk pesanan :order sudah dikembalikan ke metode pembayaran yang Anda pakai saat memesan.',
            'next' => 'Waktu dana tiba bergantung pada bank atau metode pembayaran Anda. Perkiraannya ada di halaman pesanan. Hubungi CS bila dana belum Anda terima.',
        ],
        'refund_paid_resend' => [
            'subject' => 'Barang pengganti retur :ref sudah dikirim',
            'status' => 'Retur :ref untuk pesanan :order diselesaikan dengan mengirim barang pengganti.',
            'next' => 'Hubungi CS untuk informasi pengiriman barang pengganti.',
        ],
        'refund_paid_voucher' => [
            'subject' => 'Voucher pengganti retur :ref sudah diberikan',
            'status' => 'Retur :ref untuk pesanan :order diselesaikan dengan voucher pengganti.',
            'next' => 'Detail voucher disampaikan oleh CS. Hubungi CS bila Anda belum menerimanya.',
        ],
    ],
];
