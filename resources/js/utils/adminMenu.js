export const ROLE_LABELS = {
    'super-admin': 'Super Admin',
    owner: 'Pemilik',
    'store-admin': 'Admin Toko',
    'customer-service': 'Customer Service',
    warehouse: 'Gudang',
    marketing: 'Marketing',
    'admin-akc': 'Admin Alur Kisah Cerita',
};

// Nama tampilan role; role kustom buatan Super Admin (D-129) memakai label dari server.
export const roleLabel = (name, label) => ROLE_LABELS[name] || label || name || 'Tanpa role';

// `short`: label pendek untuk tab navbar bawah smartphone.
// Menu tanpa `to` belum dibangun dan tampil sebagai "Segera". Ini hanya tampilan; izin sebenarnya dijaga di server.
const MENU = [
    {
        label: 'Operasional',
        items: [
            { label: 'Pesanan', icon: 'receipt', any: ['orders.view'], to: { name: 'AdminOrders' } },
            { label: 'Pengemasan', icon: 'box', any: ['orders.view_fulfillment'], to: { name: 'AdminFulfillment' } },
            { label: 'Pengiriman', icon: 'truck', any: ['shipments.view'], to: { name: 'AdminShipments' } },
            { label: 'Gudang', icon: 'warehouse', any: ['warehouses.view'], to: { name: 'AdminWarehouses' } },
            { label: 'Pembayaran', icon: 'wallet', any: ['payments.view'], to: { name: 'AdminPayments' } },
            { label: 'Pelanggan', icon: 'user', any: ['customers.view'], to: { name: 'AdminCustomers' } },
            { label: 'Pelanggan Diblokir', short: 'Blokir', icon: 'ban', any: ['customer_blocks.view'], to: { name: 'AdminCustomerBlocks' } },
            { label: 'Pembatalan', icon: 'x', any: ['orders.cancel_request', 'orders.cancel', 'cancellations.view'], to: { name: 'AdminCancellations' } },
            { label: 'Chat Pelanggan', short: 'Chat', icon: 'chat', any: ['chats.manage'], to: { name: 'AdminSupportChats' } },
            { label: 'Laporan Pelanggan', short: 'Laporan', icon: 'alert', any: ['refunds.view'], to: { name: 'AdminComplaints' } },
            { label: 'Refund', icon: 'undo', any: ['refunds.view'], to: { name: 'AdminRefunds' } },
            { label: 'Retur Masuk', short: 'Retur', icon: 'inbox', any: ['refunds.receive'], to: { name: 'AdminRefundReturns' } },
            { label: 'Retur & Tukar', short: 'Tukar', icon: 'redo', any: ['refunds.view'], to: { name: 'AdminReplacements' } },
            { label: 'FAQ Chat', icon: 'chat', any: ['faqs.manage'], to: { name: 'AdminFaqs' } },
            { label: 'Template Balasan', short: 'Template', icon: 'mail', any: ['templates.manage'], to: { name: 'AdminReplyTemplates' } },
        ],
    },
    {
        label: 'Katalog',
        items: [
            { label: 'Produk dan Harga', short: 'Produk', icon: 'tag', any: ['products.view'], to: { name: 'AdminProducts' } },
            { label: 'Kategori', icon: 'layers', any: ['products.view'], to: { name: 'AdminCategories' } },
            { label: 'Stok', icon: 'boxes', any: ['stock.view'], to: { name: 'AdminStock' } },
        ],
    },
    {
        label: 'Promo',
        items: [
            { label: 'Kampanye', icon: 'megaphone', any: ['products.view'], to: { name: 'AdminCampaigns' } },
            { label: 'Voucher', icon: 'ticket', any: ['vouchers.view'], to: { name: 'AdminVouchers' } },
        ],
    },
    {
        label: 'Website',
        items: [
            { label: 'Konten Promo', short: 'Konten', icon: 'image', any: ['content.view'], to: { name: 'AdminContents' } },
            { label: 'Galeri Website', short: 'Galeri', icon: 'photos', any: ['content.view'], to: { name: 'AdminGallery' } },
            { label: 'Ulasan Toko', short: 'Ulasan', icon: 'store', any: ['reviews.manage'], to: { name: 'AdminReviews' } },
            { label: 'Ulasan Produk', short: 'Ulasan', icon: 'star', any: ['product_reviews.view'], to: { name: 'AdminProductReviews' } },
            { label: 'Berita Popup', short: 'Berita', icon: 'bell', any: ['news.view'], to: { name: 'AdminNews' } },
        ],
    },
    {
        label: 'Konten Marketing',
        items: [
            { label: 'Draf Konten', short: 'Draf', icon: 'edit', any: ['marketing_drafts.view'], to: { name: 'AdminMarketingDrafts' } },
            { label: 'Riset Tren', short: 'Riset', icon: 'trend', any: ['marketing_drafts.view'], to: { name: 'AdminTrendReports' } },
            { label: 'Performa Konten', short: 'Performa', icon: 'activity', any: ['marketing_drafts.manage', 'marketing_drafts.approve', 'content_metrics.manage'], to: { name: 'AdminContentMetrics' } },
            { label: 'Performa Akun', short: 'Akun', icon: 'user-chart', any: ['marketing_drafts.manage', 'marketing_drafts.approve', 'content_metrics.manage', 'social_metrics.manage'], to: { name: 'AdminSocialMetrics' } },
            { label: 'Generator Caption', short: 'Caption', icon: 'sparkles', any: ['marketing_drafts.manage'], to: { name: 'AdminCaptionGenerator' } },
            { label: 'Generator Skrip VO', short: 'Skrip VO', icon: 'mic', any: ['marketing_drafts.manage'], to: { name: 'AdminVoScript' } },
            { label: 'Data Pelajaran VO', short: 'Data VO', icon: 'database', any: ['vo_knowledge.manage'], to: { name: 'AdminVoKnowledge' } },
            { label: 'Studio Video', short: 'Studio', icon: 'video', any: ['studio.manage', 'studio.brand', 'studio.approve', 'studio.shared'], to: { name: 'AdminStudioVideo' } },
        ],
    },
    {
        // D-188: Instagram @alurkisahcerita, terpisah dari data Tuffero.
        label: 'Alur Kisah Cerita',
        items: [
            { label: 'Ringkasan AKC', short: 'AKC', icon: 'clipboard', any: ['akc.view'], to: { name: 'AdminAkc' } },
            { label: 'Cerita', icon: 'book', any: ['akc.view'], to: { name: 'AdminAkcStories' } },
            { label: 'Studio Video AKC', short: 'Video', icon: 'clapper', any: ['akc.view'], to: { name: 'AdminStudioVideoAkc' } },
            { label: 'Riset AI', short: 'Riset', icon: 'bulb', any: ['akc.view'], to: { name: 'AdminAkcResearch' } },
            { label: 'Generator Caption', short: 'Caption', icon: 'copy', any: ['akc.view'], to: { name: 'AdminAkcCaptions' } },
            { label: 'Metrik', icon: 'gauge', any: ['akc.metrics'], to: { name: 'AdminAkcMetrics' } },
            { label: 'Profil Niche', short: 'Niche', icon: 'target', any: ['akc.view'], to: { name: 'AdminAkcProfile' } },
        ],
    },
    {
        label: 'Laporan',
        items: [
            { label: 'Laporan', icon: 'chart', any: ['reports.view', 'reports.view_summary'], to: { name: 'AdminReports' } },
            { label: 'Pengunjung', icon: 'cursor', any: ['visitors.view'], to: { name: 'AdminVisitors' } },
            { label: 'Audit Log', icon: 'history', any: ['audit.view'], to: { name: 'AdminAudit' } },
        ],
    },
    {
        // Super Admin dan Pemilik (izin reports.view yang sudah ada).
        label: 'SEO',
        items: [
            { label: 'Ringkasan SEO', short: 'SEO', icon: 'search', any: ['reports.view'], to: { name: 'AdminSeo' } },
            { label: 'Konten dan Pratinjau', short: 'Pratinjau', icon: 'eye', any: ['reports.view'], to: { name: 'AdminSeoContent' } },
            { label: 'Search Console', short: 'Google', icon: 'globe', any: ['reports.view'], to: { name: 'AdminSeoGoogle' } },
        ],
    },
    {
        label: 'Sistem',
        items: [
            { label: 'Pengguna', icon: 'users', any: ['users.manage'], to: { name: 'AdminUsers' } },
            { label: 'Sesi Aktif Staf', short: 'Sesi', icon: 'clock', any: ['users.manage'], to: { name: 'AdminStaffSessions' } },
            { label: 'Persetujuan', icon: 'check', any: ['approvals.decide', 'products.manage', 'stock.adjust', 'vouchers.manage', 'users.manage'], to: { name: 'AdminApprovals' } },
            { label: 'Permintaan Data', short: 'Data', icon: 'file-down', any: ['privacy.manage'], to: { name: 'AdminPrivacyRequests' } },
            { label: 'Role dan Izin', short: 'Role', icon: 'key', any: ['roles.manage'], to: { name: 'AdminRoles' } },
            { label: 'Syarat dan Ketentuan', short: 'S&K', icon: 'document', any: ['terms.manage'], to: { name: 'AdminTerms' } },
            { label: 'Kebijakan Privasi', short: 'Privasi', icon: 'shield', any: ['terms.manage'], to: { name: 'AdminPrivacy' } },
            { label: 'Sistem dan Server', short: 'Server', icon: 'server', any: ['settings.manage'], to: { name: 'AdminSystem' } },
            { label: 'Pengaturan', icon: 'sliders', any: ['settings.manage', 'settings.manage_contact'], to: { name: 'AdminSettings' } },
        ],
    },
];

export const OVERVIEW = { label: 'Ringkasan', icon: 'home', to: { name: 'Dashboard' } };

// D-188: akun yang hanya memegang izin AKC (Admin AKC) mendapat menu sendiri. Ringkasan membuka Ringkasan AKC,
// jadi menu "Ringkasan AKC" tidak muncul dua kali, dan menu dikelompokkan menurut pekerjaannya.
const AKC_MENU = [
    {
        label: 'Konten',
        items: [
            { label: 'Cerita', icon: 'book', any: ['akc.view'], to: { name: 'AdminAkcStories' } },
            { label: 'Studio Video', short: 'Video', icon: 'clapper', any: ['akc.view'], to: { name: 'AdminStudioVideoAkc' } },
            { label: 'Riset AI', short: 'Riset', icon: 'bulb', any: ['akc.view'], to: { name: 'AdminAkcResearch' } },
            { label: 'Generator Caption', short: 'Caption', icon: 'copy', any: ['akc.view'], to: { name: 'AdminAkcCaptions' } },
        ],
    },
    { label: 'Analisis', items: [{ label: 'Metrik', icon: 'gauge', any: ['akc.metrics'], to: { name: 'AdminAkcMetrics' } }] },
    { label: 'Pengaturan', items: [{ label: 'Profil Niche', short: 'Niche', icon: 'target', any: ['akc.view'], to: { name: 'AdminAkcProfile' } }] },
];

const AKC_OVERVIEW = { label: 'Ringkasan', icon: 'home', to: { name: 'AdminAkc' } };

export const akcOnly = (permissions) => permissions.length > 0 && permissions.every((permission) => permission.startsWith('akc.'));

export const overviewFor = (permissions) => (akcOnly(permissions) ? AKC_OVERVIEW : OVERVIEW);

export function menuFor(permissions) {
    return (akcOnly(permissions) ? AKC_MENU : MENU)
        .map((group) => ({
            ...group,
            items: group.items.filter((item) => item.any.some((permission) => permissions.includes(permission))),
        }))
        .filter((group) => group.items.length > 0);
}

// Ikon dan grup menu untuk judul halaman (PageHeader), dicari dari nama rute.
// Halaman turunan memakai ikon dan grup induknya.
const PAGE_PARENT = { AdminStockHistory: 'AdminStock' };

export function pageMeta(routeName) {
    const name = PAGE_PARENT[routeName] || routeName;
    for (const group of MENU) {
        const item = group.items.find((entry) => entry.to?.name === name);
        if (item) return { group: group.label, icon: item.icon };
    }
    return null;
}
