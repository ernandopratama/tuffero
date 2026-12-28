import { createRouter, createWebHistory } from 'vue-router';
import { useAuthStore } from './stores/auth';

const routes = [
    {
        path: '/login',
        name: 'Login',
        component: () => import('./pages/Login.vue'),
        meta: { guestOnly: true },
    },
    {
        path: '/lupa-kata-sandi',
        name: 'ForgotPassword',
        component: () => import('./pages/ForgotPassword.vue'),
        meta: { guestOnly: true },
    },
    {
        // Label resi untuk dicetak: halaman penuh tanpa kerangka admin.
        // :id = UUID public_ref pesanan (D-143), bukan ID angka.
        path: '/admin/label/:id',
        name: 'AdminOrderLabel',
        component: () => import('./pages/admin/OrderLabel.vue'),
        meta: { requiresAuth: true, permission: 'shipments.manage' },
    },
    {
        // Cetak resi banyak pesanan sekaligus (id dipisah koma di ?ids=).
        path: '/admin/label-massal',
        name: 'AdminOrderLabels',
        component: () => import('./pages/admin/OrderLabel.vue'),
        meta: { requiresAuth: true, permission: 'shipments.manage' },
    },
    {
        // Daftar ambil barang untuk beberapa pesanan, halaman penuh untuk dicetak.
        path: '/admin/daftar-ambil',
        name: 'AdminPickList',
        component: () => import('./pages/admin/PickList.vue'),
        meta: { requiresAuth: true, permission: 'orders.view_fulfillment' },
    },
    {
        path: '/admin',
        component: () => import('./layouts/AdminLayout.vue'),
        meta: { requiresAuth: true },
        children: [
            {
                path: '',
                name: 'Dashboard',
                component: () => import('./pages/Dashboard.vue'),
                // D-188: akun yang hanya Admin AKC tidak melihat ringkasan Tuffero; langsung ke ringkasan Alur Kisah Cerita.
                // Query ikut dibawa supaya ?notif= dari notifikasi HP (D-202) tidak hilang.
                beforeEnter: (to) => {
                    const roles = useAuthStore().user?.roles || [];
                    return roles.length === 1 && roles[0] === 'admin-akc' ? { name: 'AdminAkc', query: to.query } : true;
                },
            },
            {
                path: 'produk',
                name: 'AdminProducts',
                component: () => import('./pages/admin/Products.vue'),
                meta: { permission: 'products.view' },
            },
            {
                path: 'produk/:id',
                name: 'AdminProductEdit',
                component: () => import('./pages/admin/ProductEdit.vue'),
                meta: { permission: 'products.view', menu: 'AdminProducts' },
            },
            {
                path: 'kampanye',
                name: 'AdminCampaigns',
                component: () => import('./pages/admin/Campaigns.vue'),
                meta: { permission: 'products.view' },
            },
            {
                path: 'kategori',
                name: 'AdminCategories',
                component: () => import('./pages/admin/Categories.vue'),
                meta: { permission: 'products.view' },
            },
            {
                path: 'faq-chat',
                name: 'AdminFaqs',
                component: () => import('./pages/admin/Faqs.vue'),
                meta: { permission: 'faqs.manage' },
            },
            {
                path: 'template-balasan',
                name: 'AdminReplyTemplates',
                component: () => import('./pages/admin/ReplyTemplates.vue'),
                meta: { permission: 'templates.manage' },
            },
            {
                path: 'stok',
                name: 'AdminStock',
                component: () => import('./pages/admin/Stock.vue'),
                meta: { permission: 'stock.view' },
            },
            {
                path: 'stok/riwayat',
                name: 'AdminStockHistory',
                component: () => import('./pages/admin/StockHistory.vue'),
                meta: { permission: 'stock.view', menu: 'AdminStock', crumb: ['Katalog', 'Riwayat Stok'] },
            },
            {
                path: 'pelanggan-diblokir',
                name: 'AdminCustomerBlocks',
                component: () => import('./pages/admin/CustomerBlocks.vue'),
                meta: { permission: 'customer_blocks.view' },
            },
            {
                path: 'gudang',
                name: 'AdminWarehouses',
                component: () => import('./pages/admin/Warehouses.vue'),
                meta: { permission: 'warehouses.view' },
            },
            {
                path: 'pesanan',
                name: 'AdminOrders',
                component: () => import('./pages/admin/Orders.vue'),
                meta: { permission: 'orders.view' },
            },
            {
                path: 'pengemasan',
                name: 'AdminFulfillment',
                component: () => import('./pages/admin/Fulfillment.vue'),
                meta: { permission: 'orders.view_fulfillment' },
            },
            {
                path: 'pengiriman',
                name: 'AdminShipments',
                component: () => import('./pages/admin/Shipments.vue'),
                meta: { permission: 'shipments.view' },
            },
            {
                path: 'pembayaran',
                name: 'AdminPayments',
                component: () => import('./pages/admin/Payments.vue'),
                meta: { permission: 'payments.view' },
            },
            {
                path: 'pembatalan',
                name: 'AdminCancellations',
                component: () => import('./pages/admin/Cancellations.vue'),
                meta: { anyPermission: ['orders.cancel_request', 'orders.cancel', 'cancellations.view'] },
            },
            {
                path: 'syarat-ketentuan',
                name: 'AdminTerms',
                component: () => import('./pages/admin/Terms.vue'),
                meta: { permission: 'terms.manage' },
            },
            {
                path: 'kebijakan-privasi',
                name: 'AdminPrivacy',
                component: () => import('./pages/admin/Terms.vue'),
                props: { kind: 'privacy' },
                meta: { permission: 'terms.manage' },
            },
            // D-283: chat pelanggan dari website.
            {
                path: 'chat-pelanggan',
                name: 'AdminSupportChats',
                component: () => import('./pages/admin/SupportChats.vue'),
                meta: { permission: 'chats.manage' },
            },
            // D-282: laporan masalah ke CS sebelum pengajuan refund/retur.
            {
                path: 'laporan-pelanggan',
                name: 'AdminComplaints',
                component: () => import('./pages/admin/Complaints.vue'),
                meta: { permission: 'refunds.view' },
            },
            {
                path: 'refund',
                name: 'AdminRefunds',
                component: () => import('./pages/admin/Refunds.vue'),
                meta: { permission: 'refunds.view', kind: 'refund' },
            },
            {
                path: 'refund/:number(RF\\d{4}-\\d{6})',
                name: 'AdminRefundDetail',
                component: () => import('./pages/admin/RefundDetail.vue'),
                meta: { permission: 'refunds.view', menu: 'AdminRefunds' },
            },
            // D-249: pengajuan dengan pilihan kirim ulang, tukar, atau voucher. Halaman sama, menu dan tahap akhir berbeda.
            {
                path: 'retur-tukar',
                name: 'AdminReplacements',
                component: () => import('./pages/admin/Refunds.vue'),
                meta: { permission: 'refunds.view', kind: 'replacement' },
            },
            {
                path: 'retur-tukar/:number(RF\\d{4}-\\d{6})',
                name: 'AdminReplacementDetail',
                component: () => import('./pages/admin/RefundDetail.vue'),
                meta: { permission: 'refunds.view', menu: 'AdminReplacements' },
            },
            {
                path: 'retur-masuk',
                name: 'AdminRefundReturns',
                component: () => import('./pages/admin/RefundReturns.vue'),
                meta: { permission: 'refunds.receive' },
            },
            {
                path: 'retur-masuk/:number(RF\\d{4}-\\d{6})',
                name: 'AdminRefundReturnDetail',
                component: () => import('./pages/admin/RefundReturnDetail.vue'),
                meta: { permission: 'refunds.receive', menu: 'AdminRefundReturns' },
            },
            {
                path: 'voucher',
                name: 'AdminVouchers',
                component: () => import('./pages/admin/Vouchers.vue'),
                meta: { permission: 'vouchers.view' },
            },
            {
                path: 'konten',
                name: 'AdminContents',
                component: () => import('./pages/admin/Contents.vue'),
                meta: { permission: 'content.view' },
            },
            {
                path: 'galeri',
                name: 'AdminGallery',
                component: () => import('./pages/admin/Gallery.vue'),
                meta: { permission: 'content.view' },
            },
            {
                path: 'berita',
                name: 'AdminNews',
                component: () => import('./pages/admin/News.vue'),
                meta: { permission: 'news.view' },
            },
            {
                path: 'ulasan',
                name: 'AdminReviews',
                component: () => import('./pages/admin/Reviews.vue'),
                meta: { permission: 'reviews.manage' },
            },
            {
                path: 'ulasan-produk',
                name: 'AdminProductReviews',
                component: () => import('./pages/admin/ProductReviews.vue'),
                meta: { permission: 'product_reviews.view' },
            },
            {
                path: 'pelanggan',
                name: 'AdminCustomers',
                component: () => import('./pages/admin/Customers.vue'),
                meta: { permission: 'customers.view' },
            },
            {
                path: 'pelanggan/:id',
                name: 'AdminCustomerDetail',
                component: () => import('./pages/admin/CustomerDetail.vue'),
                meta: { permission: 'customers.view', menu: 'AdminCustomers' },
            },
            {
                path: 'pengguna',
                name: 'AdminUsers',
                component: () => import('./pages/admin/Users.vue'),
                meta: { permission: 'users.manage' },
            },
            {
                path: 'role-izin',
                name: 'AdminRoles',
                component: () => import('./pages/admin/Roles.vue'),
                meta: { permission: 'roles.manage' },
            },
            {
                path: 'sistem-server',
                name: 'AdminSystem',
                component: () => import('./pages/admin/SystemServer.vue'),
                meta: { permission: 'settings.manage' },
            },
            {
                path: 'pengaturan',
                name: 'AdminSettings',
                component: () => import('./pages/admin/Settings.vue'),
                meta: { anyPermission: ['settings.manage', 'settings.manage_contact'] },
            },
            {
                path: 'draf-konten',
                name: 'AdminMarketingDrafts',
                component: () => import('./pages/admin/MarketingDrafts.vue'),
                meta: { permission: 'marketing_drafts.view' },
            },
            {
                // D-202: riset tren punya halaman sendiri, terpisah dari Draf Konten.
                path: 'riset-tren',
                name: 'AdminTrendReports',
                component: () => import('./pages/admin/TrendReports.vue'),
                meta: { permission: 'marketing_drafts.view' },
            },
            {
                path: 'performa-konten',
                name: 'AdminContentMetrics',
                component: () => import('./pages/admin/ContentMetrics.vue'),
                meta: { anyPermission: ['marketing_drafts.manage', 'marketing_drafts.approve', 'content_metrics.manage'] },
            },
            {
                path: 'performa-akun',
                name: 'AdminSocialMetrics',
                component: () => import('./pages/admin/SocialMetrics.vue'),
                meta: { anyPermission: ['marketing_drafts.manage', 'marketing_drafts.approve', 'content_metrics.manage', 'social_metrics.manage'] },
            },
            {
                path: 'generator-caption',
                name: 'AdminCaptionGenerator',
                component: () => import('./pages/admin/CaptionGenerator.vue'),
                meta: { permission: 'marketing_drafts.manage' },
            },
            {
                path: 'generator-skrip-vo',
                name: 'AdminVoScript',
                component: () => import('./pages/admin/VoScript.vue'),
                meta: { permission: 'marketing_drafts.manage' },
            },
            {
                // Data pelajaran AI Skrip VO: Marketing melihat, Pemilik/Admin Toko/Super Admin mengelola.
                path: 'generator-skrip-vo/data-pelajaran',
                name: 'AdminVoKnowledge',
                component: () => import('./pages/admin/VoKnowledge.vue'),
                meta: { anyPermission: ['marketing_drafts.manage', 'vo_knowledge.manage'], crumb: ['Konten Marketing', 'Data Pelajaran VO'] },
            },
            {
                path: 'studio-video',
                name: 'AdminStudioVideo',
                component: () => import('./pages/admin/StudioVideo.vue'),
                // D-183: pembuat (studio.manage) atau penerima bagikan (penanda studio.shared dari server). D-188: tim AKC (akc.view).
                // Ruang Tuffero saja; ruang AKC punya halaman sendiri supaya hanya satu menu yang aktif. Tautan lama ?ruang=akc
                // dan akun yang hanya tim AKC dialihkan ke sana.
                props: { ruang: 'tuffero' },
                meta: { anyPermission: ['studio.manage', 'studio.brand', 'studio.approve', 'studio.shared', 'akc.view'] },
                beforeEnter: (to) => {
                    const auth = useAuthStore();
                    const akcOnly = !['studio.manage', 'studio.brand', 'studio.approve', 'studio.shared'].some((p) => auth.can(p));
                    if (to.query.ruang !== 'akc' && !akcOnly) return true;
                    const { ruang, ...query } = to.query;
                    return { name: 'AdminStudioVideoAkc', query };
                },
            },
            {
                path: 'studio-video-akc',
                name: 'AdminStudioVideoAkc',
                component: () => import('./pages/admin/StudioVideo.vue'),
                props: { ruang: 'akc' },
                meta: { anyPermission: ['akc.view'] },
            },
            {
                path: 'studio-video/:id',
                name: 'AdminStudioVideoDetail',
                component: () => import('./pages/admin/StudioVideoDetail.vue'),
                // Video AKC yang dibuka lewat rute ini dipindah ke AdminStudioVideoAkcDetail oleh halamannya.
                meta: { anyPermission: ['studio.manage', 'studio.brand', 'studio.approve', 'studio.shared', 'akc.view'], menu: 'AdminStudioVideo' },
            },
            {
                path: 'studio-video-akc/:id',
                name: 'AdminStudioVideoAkcDetail',
                component: () => import('./pages/admin/StudioVideoDetail.vue'),
                meta: { anyPermission: ['akc.view'], menu: 'AdminStudioVideoAkc' },
            },
            {
                path: 'laporan',
                name: 'AdminReports',
                component: () => import('./pages/admin/Reports.vue'),
                meta: { anyPermission: ['reports.view', 'reports.view_summary'] },
            },
            {
                path: 'seo',
                name: 'AdminSeo',
                component: () => import('./pages/admin/Seo.vue'),
                meta: { permission: 'reports.view' },
            },
            {
                path: 'seo/konten',
                name: 'AdminSeoContent',
                component: () => import('./pages/admin/SeoContent.vue'),
                meta: { permission: 'reports.view' },
            },
            {
                path: 'seo/search-console',
                name: 'AdminSeoGoogle',
                component: () => import('./pages/admin/SeoGoogle.vue'),
                meta: { permission: 'reports.view' },
            },
            {
                path: 'persetujuan',
                name: 'AdminApprovals',
                component: () => import('./pages/admin/Approvals.vue'),
                meta: { anyPermission: ['approvals.decide', 'products.manage', 'stock.adjust', 'vouchers.manage', 'users.manage'] },
            },
            {
                path: 'permintaan-data',
                name: 'AdminPrivacyRequests',
                component: () => import('./pages/admin/PrivacyRequests.vue'),
                meta: { permission: 'privacy.manage' },
            },
            {
                path: 'sesi-staf',
                name: 'AdminStaffSessions',
                component: () => import('./pages/admin/StaffSessions.vue'),
                meta: { permission: 'users.manage' },
            },
            {
                path: 'pengunjung',
                name: 'AdminVisitors',
                component: () => import('./pages/admin/Visitors.vue'),
                meta: { permission: 'visitors.view' },
            },
            {
                path: 'alur-kisah-cerita',
                name: 'AdminAkc',
                // Ringkasan AKC memakai halaman Ringkasan Tuffero dengan sumber data AKC (bentuk datanya sama).
                component: () => import('./pages/Dashboard.vue'),
                props: { endpoint: '/admin/akc/overview', akc: true },
                meta: { permission: 'akc.view' },
            },
            {
                path: 'alur-kisah-cerita/cerita',
                name: 'AdminAkcStories',
                component: () => import('./pages/admin/AkcStories.vue'),
                meta: { permission: 'akc.view' },
            },
            {
                path: 'alur-kisah-cerita/riset',
                name: 'AdminAkcResearch',
                component: () => import('./pages/admin/AkcResearch.vue'),
                meta: { permission: 'akc.view' },
            },
            {
                path: 'alur-kisah-cerita/caption',
                name: 'AdminAkcCaptions',
                component: () => import('./pages/admin/AkcCaptions.vue'),
                meta: { permission: 'akc.view' },
            },
            {
                path: 'alur-kisah-cerita/metrik',
                name: 'AdminAkcMetrics',
                component: () => import('./pages/admin/AkcMetrics.vue'),
                meta: { permission: 'akc.metrics' },
            },
            {
                path: 'alur-kisah-cerita/profil-niche',
                name: 'AdminAkcProfile',
                component: () => import('./pages/admin/AkcProfile.vue'),
                meta: { permission: 'akc.view' },
            },
            {
                path: 'audit-log',
                name: 'AdminAudit',
                component: () => import('./pages/admin/AuditLog.vue'),
                meta: { permission: 'audit.view' },
            },
            {
                path: 'profil',
                name: 'AdminProfile',
                component: () => import('./pages/admin/Profile.vue'),
                meta: { crumb: ['Akun', 'Profil'] },
            },
            {
                path: 'forbidden',
                name: 'AccessDenied',
                component: () => import('./pages/AccessDenied.vue'),
            },
            {
                // Harus terakhir: menangkap semua alamat /admin/... yang tidak dikenal.
                path: ':pathMatch(.*)*',
                name: 'AdminNotFound',
                component: () => import('./pages/admin/NotFound.vue'),
            },
        ],
    },
];

const router = createRouter({
    history: createWebHistory(),
    routes,
});

router.beforeEach(async (to) => {
    const authStore = useAuthStore();

    // Check initial user state if not loaded for protected routes only
    if (!authStore.isAuthenticated && !authStore.user) {
        await authStore.fetchUser();
    }

    if (to.meta.requiresAuth && !authStore.isAuthenticated) {
        return { name: 'Login' };
    }

    if (to.meta.guestOnly && authStore.isAuthenticated) {
        return { name: 'Dashboard' };
    }

    // Akun tanpa role bukan staf. Ini hanya tampilan; endpoint admin dijaga permission di server.
    if (to.meta.requiresAuth && to.name !== 'AccessDenied' && !authStore.activeRole) {
        return { name: 'AccessDenied' };
    }

    if (to.meta.permission && !authStore.can(to.meta.permission)) {
        return { name: 'AccessDenied' };
    }

    if (to.meta.anyPermission && !to.meta.anyPermission.some((permission) => authStore.can(permission))) {
        return { name: 'AccessDenied' };
    }

    if (to.meta.role && !authStore.hasRole(to.meta.role)) {
        return { name: 'AccessDenied' };
    }

    return true;
});

export default router;
