<?php

namespace App\Http\Controllers\Store;

use App\Http\Controllers\Controller;
use App\Models\Campaign;
use App\Models\GalleryPhoto;
use App\Models\Order;
use App\Models\ProductReview;
use App\Models\ProductVariant;
use App\Models\PromoContent;
use App\Models\Setting;
use App\Models\TermsSection;
use App\Services\AccountCompletion;
use App\Services\DokuService;
use App\Services\MidtransService;
use App\Services\NewsService;
use App\Services\SiteLock;
use App\Services\StoreCatalogService;
use App\Services\TermsService;
use App\Support\StoreSite;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;

/**
 * Halaman toko Blade (D-053). Pengendali tipis: harga, stok, dan aturan bisnis tetap di service dan API yang ada.
 * Judul memakai teks meta yang sama dengan versi Vue; deskripsi memakai teks halaman yang sudah ada, bukan teks baru.
 */
class StorefrontController extends Controller
{
    public function __construct(private StoreCatalogService $catalog, private StoreSite $site, private NewsService $news) {}

    public function home(Request $request): View
    {
        $t = trans('store.landing');
        $items = $this->catalog->items()->keyBy('sku');
        $pick = fn (array $rows, array $photos) => collect($rows)
            ->map(fn (array $row, int $i) => ['label' => (string) $row[0], 'item' => $items->get($row[1]), 'photo' => (string) $photos[$i]])
            ->filter(fn (array $row) => $row['item'] !== null)
            ->values();
        $offers = $pick($t['offers']['items'], ['Pia premium', 'Cookies', 'Meringue', 'Selai', 'Dubai', 'macaron regular']);

        $google = $this->catalog->reviews();

        return view('store.pages.home', [
            'seo' => ['title' => $t['meta']['title'], 'description' => $t['meta']['description'], 'jsonld' => $this->site->homeJsonLd($items->pluck('price')->filter()->all())],
            'google' => ['rating' => number_format($google['rating'], 1, ',', ''), 'count' => $google['count']],
            // Popup berita (D-085): data saja; JS membangun popup setelah halaman siap.
            'newsPopup' => $this->news->popup(app()->getLocale()),
            'featured' => $this->featured($items, $pick($t['products']['items'], ['Nastar Sultan', 'Macaron isi 30', 'Dubai', 'Nastar Apel'])),
            'offerColumns' => [$offers->slice(0, 3)->values(), $offers->slice(3)->values()],
            // shortcut: bila katalog kosong, jumlah memakai data SKU lokal; ganti bila ada sumber jumlah resmi.
            'productTotal' => $items->count() ?: count(config('store_catalog.meta')),
            'welcome' => $this->welcome($request, $t['hero']['welcome']['greet']),
        ]);
    }

    /**
     * Bagian produk beranda: 4 produk terlaris dari pesanan dibayar 90 hari terakhir (disetujui 11 Des 2026).
     * Produk terlaris yang tidak tayang atau belum punya foto dilewati; kekurangannya diisi pilihan tetap lama.
     *
     * @param  Collection<string, array<string, mixed>>  $items
     * @param  Collection<int, array{label: string, item: array<string, mixed>, photo: string}>  $fallback
     * @return Collection<int, array{label: string, item: array<string, mixed>, src: string}>
     */
    private function featured(Collection $items, Collection $fallback): Collection
    {
        $bySku = $items->keyBy(fn (array $item) => strtolower($item['sku']));
        $locale = app()->getLocale();
        $best = collect($this->catalog->bestSellerSkus(90, 20))
            ->map(fn (string $sku) => $bySku->get($sku))
            ->filter(fn (?array $item) => $item !== null && ! empty($item['photos']))
            ->map(fn (array $item) => ['label' => (string) ($item['cat_name'][$locale] ?? ''), 'item' => $item, 'src' => (string) $item['photos'][0]['src']]);
        $fixed = $fallback->map(fn (array $row) => ['label' => $row['label'], 'item' => $row['item'], 'src' => "/images/Produk/thumb/{$row['photo']} 1.webp"]);

        return $best->concat($fixed)->unique(fn (array $row) => strtolower($row['item']['sku']))->take(4)->values();
    }

    /**
     * Sapaan hero untuk pelanggan yang sudah masuk: salam sesuai jam WIB (gudang Malang), nama depan, dan pesanan aktif terakhir.
     * Staf dan tamu mendapat null sehingga hero tampil seperti biasa; mesin pencari selalu melihat versi tamu.
     *
     * @param  array<string, string>  $greet
     * @return array{greeting: string, phase: string, name: string, order: ?Order}|null
     */
    private function welcome(Request $request, array $greet): ?array
    {
        $user = $request->user();
        if (! $user || $user->roles()->exists()) {
            return null;
        }

        $hour = now('Asia/Jakarta')->hour;
        $words = preg_split('/\s+/', trim($user->name), -1, PREG_SPLIT_NO_EMPTY) ?: [''];

        $phase = match (true) {
            $hour >= 4 && $hour < 11 => 'morning', $hour >= 11 && $hour < 15 => 'midday', $hour >= 15 && $hour < 18 => 'afternoon', default => 'night'
        };

        return [
            'greeting' => $greet[$phase],
            'phase' => $phase,
            'name' => $words[0],
            'order' => $user->orders()
                ->whereIn('status', [Order::AWAITING_APPROVAL, Order::PENDING_PAYMENT, Order::PAID, Order::PROCESSING, Order::SHIPPED])
                ->latest('id')
                ->first(['public_ref', 'order_number', 'status']),
        ];
    }

    public function about(): View
    {
        $p = trans('store.pages.about');

        return view('store.pages.about', ['p' => $p, 'seo' => ['title' => $p['meta'], 'description' => $p['hero']['text'], 'image' => $this->site->productPhoto('Nastar Classic 2')]]);
    }

    public function services(): View
    {
        $p = trans('store.pages.services');
        $items = $this->catalog->items()->keyBy('sku');
        $locale = app()->getLocale();

        // Poin { sku } mengambil nama dan harga dari katalog; produk yang ditarik dari toko tidak tampil.
        $rows = collect($p['rows'])->map(function (array $row) use ($items, $locale) {
            $row['points'] = collect($row['points'])->flatMap(function ($point) use ($items, $locale) {
                if (is_string($point)) {
                    return [$point];
                }
                $item = $items->get($point['sku']);

                return $item ? [$item['name'][$locale].($item['price'] === null ? '' : ": {$this->site->rupiah($item['price'])}")] : [];
            })->all();

            return $row;
        })->all();

        return view('store.pages.services', ['p' => $p, 'rows' => $rows, 'seo' => ['title' => $p['meta'], 'description' => $p['hero']['text'], 'image' => $this->site->productPhoto('Macaron isi 50 2')]]);
    }

    public function gallery(): View
    {
        $p = trans('store.pages.gallery');

        // Foto dan video Galeri dikelola Marketing di dashboard (D-042, D-057, D-083).
        return view('store.pages.gallery', ['p' => $p, 'photos' => GalleryPhoto::liveList(), 'liveVideos' => PromoContent::liveVideos(), 'seo' => ['title' => $p['meta'], 'description' => $p['hero']['text'], 'image' => $this->site->productPhoto('Macaron isi 50 3')]]);
    }

    public function contact(): View
    {
        $p = trans('store.pages.contact');
        $terms = $this->terms($p);

        return view('store.pages.contact', ['p' => $p, 'terms' => $terms, 'status' => $this->site->openStatus(), 'seo' => ['title' => $p['meta'], 'description' => $p['hero']['text'], 'image' => $this->site->productPhoto('Nastar Classic 5')]]);
    }

    /**
     * S&K dan Kebijakan Privasi dari dashboard (butir tayang, urut, D-139). Dokumen tanpa butir tayang memakai teks bawaan di berkas
     * bahasa, jadi halaman tidak pernah kosong. Versi dan tanggal tiap dokumen ditampilkan supaya jelas teks mana yang berlaku;
     * versi S&K juga yang disetujui pelanggan saat mengajukan refund.
     *
     * @param  array<string, mixed>  $p
     * @return array<string, array{version: string, date: string}> menurut id dokumen ('syarat', 'privasi'); hanya dokumen dari dashboard
     */
    private function terms(array &$p): array
    {
        $en = app()->getLocale() === 'en';
        $types = ['syarat' => TermsSection::TERMS, 'privasi' => TermsSection::PRIVACY];
        $versions = [];

        foreach ($p['legal']['docs'] as $i => $doc) {
            $type = $types[$doc['id']] ?? null;
            $sections = $type ? TermsSection::published($type)->get() : collect();

            if ($sections->isEmpty()) {
                continue;
            }

            $p['legal']['docs'][$i]['items'] = $sections->map(fn (TermsSection $s) => $en ? [$s->title_en, $s->body_en] : [$s->title_id, $s->body_id])->all();

            $updated = Setting::where('key', TermsService::versionKey($type))->value('updated_at');
            $versions[$doc['id']] = [
                'version' => app(TermsService::class)->version($type),
                'date' => ($updated ? Carbon::parse($updated) : now())->locale($en ? 'en' : 'id')->translatedFormat('j F Y'),
            ];
        }

        return $versions;
    }

    public function catalog(): View
    {
        $c = trans('store.pages.catalog');

        $items = $this->catalog->items();
        $categories = $this->catalog->categories();

        return view('store.pages.catalog', ['c' => $c, 'items' => $items, 'categories' => $categories, 'categoryPages' => $categories->whereIn('slug', StoreSite::CATEGORY_PAGES)->values(), 'seo' => [
            'title' => $c['meta'],
            'description' => $c['lead'],
            'image' => $this->site->productPhoto('Nastar Classic 3'),
            'jsonld' => $this->site->catalogJsonLd($items, $c['meta'], app()->getLocale()),
        ]]);
    }

    /**
     * Halaman kategori (R-08): daftar produk satu kategori dengan teks pembuka dari fakta produk. Hanya kategori di
     * `StoreSite::CATEGORY_PAGES` yang punya produk tayang; selebihnya 404. Slug huruf besar dialihkan permanen.
     */
    public function category(Request $request, string $slug): View|Response|RedirectResponse
    {
        if ($slug !== strtolower($slug)) {
            $query = $request->getQueryString();

            return redirect()->to('/kategori/'.strtolower($slug).($query ? '?'.$query : ''), 301);
        }

        $category = in_array($slug, StoreSite::CATEGORY_PAGES, true) ? $this->catalog->categories()->firstWhere('slug', $slug) : null;
        $items = $this->catalog->items()->where('cat', $slug)->values();
        if (! $category || $items->isEmpty()) {
            return $this->missing($request);
        }

        $locale = app()->getLocale();
        $g = trans('store.pages.category');
        $name = $category['name'][$locale];
        $facts = $this->site->categoryFacts($items, $name, $locale);
        $title = $this->site->fill($g['title'], ['name' => $name]);

        return view('store.pages.category', [
            'g' => $g,
            'catalog' => trans('store.pages.catalog'),
            'p' => trans('store.pages.product'),
            'slug' => $slug,
            'name' => $name,
            'intro' => $facts['intro'],
            'items' => $items,
            'others' => $this->catalog->categories()->whereIn('slug', StoreSite::CATEGORY_PAGES)->where('slug', '!=', $slug)->values(),
            'seo' => [
                'title' => $title,
                'description' => $this->site->fill($g['metaDescription'], [
                    'name' => $name,
                    'count' => $items->count(),
                    'pack' => $facts['pack'] === '' ? '' : $this->site->fill($g['metaPack'], ['pack' => $facts['pack']]),
                ]),
                'image' => $items->first()['photos'][0]['src'] ?? null,
                'jsonld' => $this->site->catalogJsonLd($items, $title, $locale, ['name' => $name, 'path' => '/kategori/'.$slug]),
            ],
        ]);
    }

    /**
     * Semua ulasan pembeli satu produk (semua varian), 10 per halaman, hanya yang tampil. Tetap punya canonical dan hreflang,
     * tetapi `noindex, follow` supaya tidak menyaingi halaman produk.
     */
    public function productReviews(Request $request, string $sku): Response|RedirectResponse
    {
        if ($sku !== strtolower($sku)) {
            $query = $request->getQueryString();

            return redirect()->to('/produk/'.strtolower($sku).'/ulasan'.($query ? '?'.$query : ''), 301);
        }

        $c = trans('store.pages.catalog');
        $p = trans('store.pages.product');
        $item = $this->catalog->find($sku);
        $productId = $item ? ProductVariant::where('sku', $item['sku'])->value('product_id') : null;

        if (! $item || ! $productId) {
            return response()->view('store.pages.product-missing', [
                'c' => $c, 'p' => $p,
                'seo' => ['title' => $p['notFoundTitle'].$p['metaSuffix'], 'description' => $p['notFoundText'], 'noindex' => true],
            ], 404);
        }

        $name = $item['name'][app()->getLocale()];
        $page = ProductReview::where('product_id', $productId)->where('is_published', true)
            ->with('photos')
            ->latest('id')
            ->paginate(10, ['id', 'author_name', 'rating', 'body'], 'halaman')
            ->withQueryString();

        return response()->view('store.pages.product-reviews', [
            'p' => $p, 'x' => $item, 'reviews' => $page, 'rating' => $item['rating'],
            'seo' => [
                'title' => $this->site->fill($p['allReviewsMeta'], ['name' => $name]).$p['metaSuffix'],
                'description' => $this->site->fill($p['allReviewsDesc'], ['n' => $page->total(), 'name' => $name]),
                'image' => $item['photos'][0]['src'] ?? null,
                'robots' => 'noindex, follow',
            ],
        ]);
    }

    public function product(Request $request, string $sku): Response|RedirectResponse
    {
        // Satu alamat per produk (R-07): SKU huruf besar dialihkan permanen ke huruf kecil, query ikut.
        if ($sku !== strtolower($sku)) {
            $query = $request->getQueryString();

            return redirect()->to('/produk/'.strtolower($sku).($query ? '?'.$query : ''), 301);
        }

        $c = trans('store.pages.catalog');
        $p = trans('store.pages.product');
        $locale = app()->getLocale();
        $item = $this->catalog->find($sku);

        if (! $item) {
            return response()->view('store.pages.product-missing', [
                'c' => $c, 'p' => $p,
                'seo' => ['title' => $p['notFoundTitle'].$p['metaSuffix'], 'description' => $p['notFoundText'], 'noindex' => true],
            ], 404);
        }

        $description = $this->productDescription($item, $p, $locale);
        $items = $this->catalog->items();

        // R-08: bila kategori produk punya halaman sendiri, breadcrumb (tampilan dan JSON-LD) memuatnya.
        $categoryPage = $item['cat'] && in_array($item['cat'], StoreSite::CATEGORY_PAGES, true);
        $crumbs = [
            ['@type' => 'ListItem', 'position' => 1, 'name' => $p['home'], 'item' => url('/')],
            ['@type' => 'ListItem', 'position' => 2, 'name' => $p['products'], 'item' => url('/produk')],
        ];
        if ($categoryPage) {
            $crumbs[] = ['@type' => 'ListItem', 'position' => 3, 'name' => $item['cat_name'][$locale], 'item' => url('/kategori/'.$item['cat'])];
        }
        $crumbs[] = ['@type' => 'ListItem', 'position' => count($crumbs) + 1, 'name' => $item['name'][$locale]];

        // Dua daftar tanpa produk yang sama: pilihan toko (samping) dan produk lain (kategori yang sama lebih dulu).
        $picks = collect(['NAS-TOP-01', 'MAC-MIN-31', 'CHO-DUB-01', 'NAS-APEL-01', 'PIA-OLH-02', 'MAC-REG-06'])
            ->map(fn (string $code) => $items->firstWhere('sku', $code))
            ->filter(fn ($row) => $row && $row['sku'] !== $item['sku'])
            ->take(5)
            ->values();
        $used = $picks->pluck('sku')->push($item['sku']);
        $rest = $items->reject(fn (array $row) => $used->contains($row['sku']));
        $also = $rest->where('cat', $item['cat'])->concat($rest->where('cat', '!==', $item['cat']))->take(12)->values();

        $photo = $item['photos'][0]['src'] ?? null;

        // Ulasan pembeli untuk produk ini (semua varian), terpisah dari ulasan toko.
        $productId = ProductVariant::where('sku', $item['sku'])->value('product_id');
        $buyerReviews = ProductReview::where('product_id', $productId)->where('is_published', true);
        $buyer = [
            'count' => (clone $buyerReviews)->count(),
            'rating' => round((float) (clone $buyerReviews)->avg('rating'), 1),
            'items' => $buyerReviews->with('photos')->latest('id')->limit(10)->get(['id', 'author_name', 'rating', 'body']),
        ];

        return response()->view('store.pages.product', [
            'c' => $c, 'p' => $p, 'x' => $item, 'categoryPage' => $categoryPage, 'description' => $description, 'picks' => $picks, 'also' => $also, 'reviews' => $this->catalog->reviews(), 'buyer' => $buyer,
            'seo' => [
                'title' => $item['name'][$locale].$p['metaSuffix'],
                'description' => $description,
                'image' => $photo,
                'type' => 'product',
                'jsonld' => [
                    '@context' => 'https://schema.org',
                    '@graph' => [
                        array_filter([
                            '@type' => 'Product',
                            'name' => $item['name'][$locale],
                            'sku' => $item['sku'],
                            'description' => $description,
                            'image' => $photo ? url($photo) : null,
                            'brand' => ['@type' => 'Brand', 'name' => 'Tuffero'],
                            'offers' => $item['price'] === null ? null : [
                                '@type' => 'Offer', 'priceCurrency' => 'IDR', 'price' => $item['price'], 'url' => url($item['path']),
                                'availability' => $item['in_stock'] ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock',
                                'hasMerchantReturnPolicy' => $this->site->returnPolicyJsonLd(),
                            ],
                        ]),
                        [
                            '@type' => 'BreadcrumbList',
                            'itemListElement' => $crumbs,
                        ],
                    ],
                ],
            ],
        ]);
    }

    public function cart(): View
    {
        $checkout = trans('store.pages.checkout');
        $c = [
            ...trans('store.pages.voucherCard'),
            ...trans('store.pages.cart'),
            'voucher' => $checkout['voucher'],
            'errors' => $checkout['errors'],
            'tooMany' => $checkout['tooMany'],
        ];

        return view('store.pages.cart', ['c' => $c, 'seo' => ['title' => $c['meta'], 'noindex' => true]]);
    }

    public function checkout(Request $request): View|RedirectResponse
    {
        if (SiteLock::ordersLocked($request)) {
            return view('store.pages.checkout-closed', ['c' => trans('store.ordersSoon'), 'seo' => ['title' => trans('store.ordersSoon.meta'), 'noindex' => true]]);
        }

        $user = $request->user();

        // Member yang email atau nomor WhatsApp-nya belum terverifikasi melengkapinya di /akun (kartu kelengkapan), bukan di checkout.
        if ($user && $user->roles()->doesntExist() && ! AccountCompletion::checkoutReady($user)) {
            $request->session()->put(AccountCompletion::PROMPT_KEY, true);

            return redirect()->to($this->site->route('profile'));
        }

        $c = trans('store.pages.checkout');

        return view('store.pages.checkout', ['c' => $c, 'seo' => ['title' => $c['meta'], 'noindex' => true]]);
    }

    /**
     * Status pesanan tidak dirender server: token tamu ada di fragmen URL (D-050), jadi data diambil browser lewat API yang memeriksa aksesnya.
     */
    public function order(string $ref, MidtransService $midtrans, DokuService $doku, ?string $section = null): View
    {
        $c = trans('store.pages.order');
        // D-252: /retur dan /penilaian memakai halaman yang sama, hanya menampilkan satu bagian.
        $section = ['retur' => 'returns', 'penilaian' => 'reviews'][$section] ?? '';
        // Client key Midtrans memang publik (dipakai snap.js); server key Midtrans dan secret key DOKU tidak pernah ke browser.
        // Dua-duanya disiapkan karena pesanan lama bisa memakai gateway yang bukan pilihan saklar (D-169).
        $pay = $midtrans->enabled() || $doku->enabled()
            ? ['clientKey' => config('services.midtrans.client_key'), 'snapJs' => $midtrans->snapJsUrl()]
            : null;

        $title = $section ? $c['sections'][$section.'Meta'] : $c['meta'];

        return view('store.pages.order', ['c' => $c, 'ref' => $ref, 'section' => $section, 'pay' => $pay, 'seo' => ['title' => $title, 'noindex' => true]]);
    }

    /**
     * D-272: tautan dari pesan otomatis. Nomor tamu tidak diverifikasi (D-208), jadi aksesnya hanya melihat status dengan data pribadi
     * disamarkan (Store\OrderController::show). Pesanan yang belum dibayar tetap lewat Cek Pesanan, karena halaman bayar memuat data pemesan.
     */
    public function openOrder(Request $request, string $ref): RedirectResponse
    {
        $order = Order::where('public_ref', $ref)->first();

        if (! $order || ! $request->hasValidSignature(false)) {
            return redirect('/cek-pesanan');
        }

        $locale = app()->getLocale();
        $owner = $order->user_id !== null && $order->user_id === $request->user()?->id;

        if (! $owner && in_array($order->status, [Order::AWAITING_APPROVAL, Order::PENDING_PAYMENT], true)) {
            return redirect($order->lookupUrl($locale));
        }

        $request->session()->put("order_view.{$ref}", true);

        // Dialihkan supaya tanda tangan tidak tertinggal di alamat halaman.
        return redirect("/pesanan/{$ref}?lang={$locale}");
    }

    /** D-264: tautan tidak sah, kedaluwarsa, atau pesanan belum selesai diarahkan ke Cek Pesanan. */
    public function guestReview(Request $request, string $ref): View|RedirectResponse
    {
        $order = Order::with('items.variant', 'items.review')->where('public_ref', $ref)->where('status', Order::COMPLETED)->first();

        if (! $order || ! $request->hasValidSignature(false)) {
            return redirect('/cek-pesanan');
        }

        // Hanya untuk endpoint penilaian; halaman dan data pesanan tetap tertutup.
        $request->session()->put("review_access.{$ref}", true);

        $c = trans('store.pages.order');
        $items = $order->items->filter(fn ($item) => $item->variant?->product_id !== null)->map(fn ($item) => [
            'sku' => $item->sku_snapshot,
            'name' => trim($item->product_name_snapshot.($item->variant_name_snapshot === 'Standar' ? '' : ' '.$item->variant_name_snapshot)),
            'auto_rating' => $item->review?->is_auto ? $item->review->rating : null,
            'review' => $item->review && ! $item->review->is_auto ? ['rating' => $item->review->rating] : null,
        ])->values();

        return view('store.pages.review', ['c' => $c, 'ref' => $ref, 'orderNumber' => $order->order_number, 'items' => $items, 'seo' => ['title' => $c['sections']['reviewsMeta'], 'noindex' => true]]);
    }

    public function lookup(): View
    {
        $c = trans('store.pages.lookup');

        return view('store.pages.lookup', ['c' => $c, 'seo' => ['title' => $c['meta'], 'noindex' => true]]);
    }

    public function refund(): View
    {
        $c = trans('store.pages.refund');

        // Halaman alur pribadi (data pesanan): tidak diindeks dan tidak masuk sitemap.
        return view('store.pages.refund', ['c' => $c, 'seo' => ['title' => $c['meta'], 'noindex' => true]]);
    }

    public function signIn(): View
    {
        return $this->authView('login');
    }

    public function register(): View
    {
        return $this->authView('register');
    }

    private function authView(string $mode): View
    {
        $a = trans('store.pages.auth');

        return view('store.pages.auth', ['a' => $a, 'mode' => $mode, 'seo' => ['title' => $a[$mode]['meta'], 'noindex' => true]]);
    }

    public function account(): View
    {
        $c = trans('store.pages.account');
        // Popup kelengkapan hanya setelah masuk: penanda dipasang saat masuk dan dipakai sekali.
        $prompt = (bool) session()->pull(AccountCompletion::PROMPT_KEY, false);

        return view('store.pages.account', ['c' => $c, 'prompt' => $prompt, 'seo' => ['title' => $c['meta'], 'noindex' => true]]);
    }

    public function accountOrders(): View
    {
        $c = trans('store.pages.accountOrders');

        return view('store.pages.account-orders', ['c' => $c, 'seo' => ['title' => $c['meta'], 'noindex' => true]]);
    }

    /** Daftar kampanye yang sedang berjalan atau akan datang (D-073). */
    public function promos(): View
    {
        $c = trans('store.pages.promo');
        $campaigns = Campaign::visible()->orderBy('starts_at')->get();

        return view('store.pages.promos', [
            'c' => $c,
            'campaigns' => $campaigns,
            // R-12: halaman daftar tipis, tidak diindeks dan tidak ada di sitemap. Halaman tiap promo tetap diindeks.
            'seo' => ['title' => $c['meta'], 'description' => $c['description'], 'noindex' => true],
        ]);
    }

    public function promo(Request $request, string $slug): View|Response
    {
        $campaign = Campaign::visible()->where('slug', $slug)->first();
        if (! $campaign) {
            return $this->missing($request);
        }

        $c = [...trans('store.pages.promo'), 'claim' => [...trans('store.pages.voucherCard'), ...trans('store.pages.vouchers')]];

        return view('store.pages.promo', [
            'c' => $c,
            'campaign' => $campaign,
            'live' => $campaign->starts_at->lte(now()),
            'items' => $this->catalog->campaignItems($campaign),
            'seo' => ['title' => $campaign->title.$c['metaSuffix'], 'description' => $campaign->description ?: $c['description']],
        ]);
    }

    public function vouchers(): View
    {
        $c = [...trans('store.pages.voucherCard'), ...trans('store.pages.vouchers')];

        // R-12: halaman tipis, tidak diindeks dan tidak ada di sitemap.
        return view('store.pages.vouchers', ['c' => $c, 'seo' => ['title' => $c['meta'], 'description' => $c['description'], 'noindex' => true]]);
    }

    public function accountVouchers(): View
    {
        $c = [...trans('store.pages.voucherCard'), ...trans('store.pages.accountVouchers')];

        return view('store.pages.account-vouchers', ['c' => $c, 'seo' => ['title' => $c['meta'], 'noindex' => true]]);
    }

    /** Penilaian Saya: barang yang belum dan sudah dinilai (data dari GET /api/v1/account/reviews). */
    public function accountReviews(): View
    {
        $c = trans('store.pages.accountReviews');
        $r = trans('store.pages.order.review');

        return view('store.pages.account-reviews', ['c' => $c, 'r' => $r, 'seo' => ['title' => $c['meta'], 'noindex' => true]]);
    }

    public function accountAddresses(): View
    {
        $c = trans('store.pages.accountAddresses');

        return view('store.pages.account-addresses', ['c' => $c, 'seo' => ['title' => $c['meta'], 'noindex' => true]]);
    }

    public function sitemap(): Response
    {
        // lastmod hanya untuk halaman yang punya tanggal ubah di database; halaman statis tanpa lastmod.
        $urls = collect(StoreSite::STATIC_PAGES)
            ->map(fn (string $path) => ['path' => $path, 'lastmod' => null])
            ->merge($this->catalog->categories()->whereIn('slug', StoreSite::CATEGORY_PAGES)->map(fn (array $category) => ['path' => '/kategori/'.$category['slug'], 'lastmod' => null]))
            ->merge(Campaign::visible()->get(['slug', 'updated_at'])->map(fn (Campaign $campaign) => ['path' => '/promo/'.$campaign->slug, 'lastmod' => $campaign->updated_at]))
            ->merge($this->catalog->publishedProducts()->flatMap(fn ($product) => $product->variants->map(fn ($variant) => [
                'path' => '/produk/'.strtolower($variant->sku),
                'lastmod' => max($product->updated_at, $variant->updated_at),
            ])));

        return response()->view('store.sitemap', ['urls' => $urls])->header('Content-Type', 'application/xml');
    }

    public function missing(Request $request): Response
    {
        // Alamat API yang tidak ada tetap menjawab JSON.
        abort_if($request->is('api/*'), 404);

        $p = trans('store.pages.product');

        return response()->view('store.pages.not-found', ['seo' => ['title' => trans('errors.404.title').$p['metaSuffix'], 'noindex' => true]], 404);
    }

    /**
     * Deskripsi dari dashboard per bahasa (D-065); bila kosong dipakai ringkasan dari data.
     *
     * @param  array<string, mixed>  $x
     * @param  array<string, mixed>  $p
     */
    private function productDescription(array $x, array $p, string $locale): string
    {
        $written = $locale === 'id' ? $x['description'] : $x['description_en'];
        if ($written) {
            return $written;
        }

        $parts = [$this->site->fill($p['descPack'], ['pack' => $x['pack']])];
        if ($x['net']) {
            $parts[] = $this->site->fill($p['descNet'], ['net' => $x['net']]);
        }
        if ($x['shelf']) {
            $parts[] = $this->site->fill($p['descShelf'], ['shelf' => $this->site->shelfPlain($x)]);
        }

        return $x['name'][$locale].'. '.implode(', ', $parts).'.';
    }
}
