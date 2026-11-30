// Label status Studio Video (D-167), dipakai halaman daftar dan halaman detail supaya istilahnya sama.
export const STUDIO_STATE = {
    idle: ['Belum dibuat', 'bg-accent-tint-12 text-primary'],
    queued: ['Antre', 'bg-warning-surface text-warning'],
    working: ['Sedang dibuat', 'bg-accent-tint-12 text-primary'],
    review: ['Preview siap', 'bg-info-surface text-info'],
    needs_input: ['Butuh jawaban', 'bg-warning-surface text-warning'],
    failed: ['Gagal', 'bg-error-surface text-on-error-surface'],
    finalizing: ['Render final', 'bg-accent-tint-12 text-primary'],
    final_ready: ['Final siap', 'bg-success-surface text-success'],
};

// Laptop editor sedang memegang video ini: isian, bahan, dan hapus dikunci.
export const STUDIO_BUSY = ['queued', 'working', 'finalizing'];

export const studioToolLabel = (tools, item) => tools[item.video_tool]?.label ?? item.video_tool;
export const studioStyleLabel = (tools, item) => (item.video_style ? tools[item.video_tool]?.styles?.[item.video_style] ?? item.video_style : null);
