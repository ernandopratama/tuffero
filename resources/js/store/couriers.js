// Logo dan estimasi tiba kurir, dipakai checkout, halaman pesanan, dan form retur.
const COURIER_LOGOS = ['jnt', 'sicepat'];

export const courierLogo = (code) => (COURIER_LOGOS.includes(code) ? `/images/Logo/kurir/${code}.webp` : '');
export const courierInitials = (code) => String(code).slice(0, 2).toUpperCase();
export const etdText = (rate, words) => {
    if (!rate.etd) return '';
    const unit = rate.etd_unit === 'hours' ? 'hours' : 'days';
    // Tepat "1" memakai bentuk tunggal bila bahasanya punya (Inggris: "1 day"); Indonesia tidak membedakan.
    const one = String(rate.etd).trim() === '1' ? words[`${unit}One`] : null;

    return (one ?? words[unit]).replace(':range', rate.etd);
};
