// Pesan Bahasa Indonesia untuk halaman admin (D-046). `fields` berisi pesan validasi per kolom dari server.
export function apiError(e) {
    const status = e.response?.status;
    const fields = status === 422 ? e.response.data?.errors || {} : {};
    const messages = {
        // D-186: perubahan ditahan menunggu persetujuan (lihat interceptor di api.js).
        202: e.response?.data?.message,
        401: 'Sesi berakhir. Masuk lagi.',
        // D-185: batas akses dashboard (IP atau jam) memakai pesan server.
        403: e.response?.data?.errors?.access ? e.response.data.message : 'Anda tidak punya izin untuk aksi ini, atau MFA akun Anda belum aktif.',
        404: 'Data tidak ditemukan.',
        419: 'Sesi berakhir. Muat ulang halaman.',
        422: e.response?.data?.message && !Object.keys(fields).length ? e.response.data.message : 'Periksa kembali isian Anda.',
        429: 'Terlalu banyak percobaan. Coba lagi sebentar lagi.',
    };

    return { message: messages[status] || 'Terjadi kesalahan. Coba lagi.', fields };
}
