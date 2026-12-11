// Label status Studio Video (D-167), dipakai halaman daftar dan halaman detail supaya istilahnya sama.
export const STUDIO_STATE = {
    idle: ['Belum dibuat', 'bg-accent-tint-12 text-primary'],
    queued: ['Antre', 'bg-warning-surface text-warning'],
    working: ['Sedang dibuat', 'bg-accent-tint-12 text-primary'],
    storyboard: ['Storyboard siap', 'bg-info-surface text-info'],
    review: ['Preview siap', 'bg-info-surface text-info'],
    needs_input: ['Butuh jawaban', 'bg-warning-surface text-warning'],
    failed: ['Gagal', 'bg-error-surface text-on-error-surface'],
    finalizing: ['Render final', 'bg-accent-tint-12 text-primary'],
    final_ready: ['Final siap', 'bg-success-surface text-success'],
};

// Laptop editor sedang memegang video ini: isian, bahan, dan hapus dikunci.
export const STUDIO_BUSY = ['queued', 'working', 'finalizing'];

// Ruang Tuffero dan AKC (D-188) punya halaman sendiri; nama rute daftar dan detail mengikuti ruang video.
export const studioListRoute = (workspace) => (workspace === 'akc' ? 'AdminStudioVideoAkc' : 'AdminStudioVideo');
export const studioDetailRoute = (workspace) => (workspace === 'akc' ? 'AdminStudioVideoAkcDetail' : 'AdminStudioVideoDetail');

export const studioToolLabel = (tools, item) => tools[item.video_tool]?.label ?? item.video_tool;
export const studioStyleLabel = (tools, item) => (item.video_style ? tools[item.video_tool]?.styles?.[item.video_style] ?? item.video_style : null);

// Preview gaya: strip 4 bingkai WebP di public/images/studio-styles, diambil dari video contoh. Gaya tanpa berkas di sini
// menampilkan catatan "contoh belum ada". Tambah kuncinya setelah berkas contoh dibuat.
const STYLE_PREVIEWS = new Set([
    'lemo/caption-news', 'lemo/tuffero-kabar-dapur', 'lemo/tuffero-sketsa-dapur', 'lemo/tuffero-peta-isometrik', 'lemo/tuffero-etalase-kaca',
    'lemo/tuffero-buku-popup', 'lemo/tuffero-miniatur', 'kit3d/A', 'kit3d/B', 'kit3d/C', 'kit3d/D',
]);
export const studioStylePreview = (tool, style) => (STYLE_PREVIEWS.has(`${tool}/${style}`) ? `/images/studio-styles/${tool}-${style}.webp` : null);
