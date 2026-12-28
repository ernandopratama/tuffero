import './bootstrap';
// Pendengar beforeinstallprompt harus terpasang sejak awal (D-144).
import './pwaInstall';
import { createApp } from 'vue';
import { createPinia } from 'pinia';
import router from './router';
import { bindTheme } from './composables/useTheme';
import App from './App.vue';
import { vZoom } from './composables/useMediaViewer';
import { useAuthStore } from './stores/auth';
import { loadContact } from './utils/site';

const app = createApp(App);
const pinia = createPinia();

app.use(pinia);
app.use(router);
app.directive('zoom', vZoom);
bindTheme(router);

const authStore = useAuthStore(pinia);
app.config.globalProperties.$can = (permission) => authStore.can(permission);
app.config.globalProperties.$hasRole = (role) => authStore.hasRole(role);

loadContact();
app.mount('#app');
