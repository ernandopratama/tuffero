import { ref } from 'vue';
import api from './api';

// Pesan pelanggan yang belum dibalas: angka di tombol "Pesan pembeli"; disegarkan juga setelah CS membalas.
export const unansweredChats = ref(0);

export async function loadUnansweredChats() {
    if (document.hidden) return;
    try {
        const { data: body } = await api.get('/admin/support-chats/unanswered');
        unansweredChats.value = body.data.unanswered;
    } catch {
        // Lencana hanya pelengkap: halaman tetap jalan bila gagal.
    }
}
