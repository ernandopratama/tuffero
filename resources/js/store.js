// Entri halaman toko (Blade + Alpine, D-053). Area admin tetap memakai app.js.
// Build CSP: logika ada di modul ini, bukan di atribut HTML, supaya CSP kelak tidak perlu unsafe-eval (WEB-10).
import Alpine from '@alpinejs/csp';
import { loadLegacyScripts } from './legacy';
import { accountOrdersPage, accountPage, accountReviewsPage, addressesPage, installApp, privacyCard } from './store/account';
import { authPage } from './store/auth';
import { cartButton, cartStore, initAddButtons } from './store/cart';
import { catalog, product } from './store/catalog';
import { chatWidget } from './store/chat';
import { chatWindows, supportChat } from './store/supportChat';
import header from './store/header';
import bottomNav from './store/bottomNav';
import { initHome } from './store/home';
import { initNewsPopup } from './store/newsPopup';
import { appPush, initNativeApp } from './store/nativeApp';
import { contactPage, gallery, pinnedMap, reels } from './store/pages';
import { refundPage } from './store/refund';
import { cartPage, checkoutPage, lookupPage, orderPage, reviewPage } from './store/shop';
import { initSite, pageData, scrollToHash } from './store/site';
import { accountVouchersPage, vouchersPage } from './store/vouchers';
import { countdown } from './store/promo';
import { tearDirective } from './store/tear';
import { initZoom } from './store/zoom';
import { toastStore } from './store/toast';

const shared = pageData('tf-store-data');
Alpine.directive('tear', tearDirective);
Alpine.store('toast', toastStore(shared.toast));
Alpine.store('chatWindows', chatWindows());
Alpine.store('cart', cartStore(shared.cartCount, shared.cart, Alpine.store('toast')));
Object.entries({
    siteHeader: header, bottomNav, pinnedMap, contactPage, gallery, reels, catalog, product, cartPage, checkoutPage, orderPage, lookupPage, reviewPage, refundPage, authPage, accountPage, accountOrdersPage, accountReviewsPage, addressesPage, installApp, privacyCard, chatWidget, supportChat, vouchersPage, accountVouchersPage, countdown, cartButton, appPush,
}).forEach(([name, component]) => Alpine.data(name, component));

window.Alpine = Alpine;
Alpine.start();

initSite();
initNativeApp(shared.app);
initAddButtons(Alpine.store('cart'));
initHome();
initNewsPopup();
initZoom(shared.zoom);
if (window.tufferoLegacy === false) {
    // Halaman tanpa animasi templat (layout menandai 'legacy' => false): jQuery dan GSAP tidak dimuat, jadi loader dilepas di sini.
    window.dispatchEvent(new Event('tuffero:app-ready'));
    setTimeout(scrollToHash, 0);
} else {
    // Skrip template mengubah tinggi bagian (SplitText, Swiper), jadi jangkar dihitung ulang setelahnya.
    loadLegacyScripts().then(() => setTimeout(scrollToHash, 200));
}
