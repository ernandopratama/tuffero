// Penanda Hold pesanan (pengajuan batal terbuka atau hold manual staf) di daftar pesanan dan antrean kemas.
// Kelas ditulis utuh supaya Tailwind mendeteksinya.
export const HOLD_ROW = 'bg-warning-surface/60 shadow-[inset_4px_0_0_var(--color-warning)]';

export const holdRowClass = (row) => (row.hold ? HOLD_ROW : '');

export const holdLabel = (hold) => {
    if (!hold) return '';
    if (hold.auto && hold.manual) return 'Ditahan: pengajuan batal dan manual';
    return hold.auto ? 'Ditahan: pengajuan batal' : 'Ditahan manual';
};
