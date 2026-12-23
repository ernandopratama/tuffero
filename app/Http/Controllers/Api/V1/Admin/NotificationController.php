<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;

/**
 * Notifikasi milik staf yang sedang masuk. Semua kueri lewat relasi `$user->notifications()`, jadi tidak ada akses
 * ke notifikasi orang lain.
 */
class NotificationController extends Controller
{
    use ApiResponse;

    /** Lonceng menampilkan 5 per halaman. */
    private const PER_PAGE = 5;

    /** Jumlah notifikasi belum dibaca terbaru yang diperiksa lonceng untuk nada. */
    private const RECENT = 50;

    /** Jenis yang nadanya diulang di dashboard sampai dibaca: hanya server dan sistem (D-258). Jenis lain berbunyi sekali. */
    public const REPEATING_KINDS = ['system'];

    public function index(Request $request): JsonResponse
    {
        $user = $this->staff($request);
        $page = $user->notifications()->paginate(self::PER_PAGE);
        $latest = $user->unreadNotifications()->first();

        return $this->success('Notifications retrieved.', [
            'unread_count' => $user->unreadNotifications()->count(),
            // Yang terbaru belum dibaca, terbaru dulu: lonceng membunyikan setiap yang belum pernah berbunyi di perangkat itu (D-268).
            'recent_unread' => $user->unreadNotifications()->limit(self::RECENT)->get()
                ->map(fn (DatabaseNotification $n) => ['id' => $n->id, 'created_at' => $n->created_at, 'kind' => $n->data['kind'] ?? null, 'event' => $n->data['event'] ?? null]),
            // Dua kunci berikut hanya untuk tab admin lama yang belum dimuat ulang sejak D-268.
            // Waktu notifikasi belum dibaca terbaru: frontend membandingkannya untuk tahu ada yang baru, di halaman mana pun.
            'latest_unread_at' => $latest?->created_at,
            // Jenisnya menentukan nada lonceng: Studio Video, peringatan keamanan/sistem, atau nada bawaan.
            'latest_unread' => $latest ? ['id' => $latest->id, 'kind' => $latest->data['kind'] ?? null, 'event' => $latest->data['event'] ?? null] : null,
            'unread_alerts' => $user->unreadNotifications()->whereIn('data->kind', self::REPEATING_KINDS)->count(),
            'items' => collect($page->items())->map(fn (DatabaseNotification $n) => [
                'id' => $n->id,
                'read_at' => $n->read_at,
                'created_at' => $n->created_at,
                ...$n->data,
            ]),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    /** Mengembalikan jenis dan label, supaya notifikasi HP yang diklik (D-202) bisa membuka halaman tujuan. */
    public function read(Request $request, string $id): JsonResponse
    {
        $notification = $this->staff($request)->notifications()->whereKey($id)->firstOrFail();
        $notification->markAsRead();

        return $this->success('Notification read.', ['kind' => $notification->data['kind'] ?? null, 'label' => $notification->data['label'] ?? null]);
    }

    public function readAll(Request $request): JsonResponse
    {
        $this->staff($request)->unreadNotifications()->update(['read_at' => now()]);

        return $this->success('Notifications read.');
    }

    private function staff(Request $request): User
    {
        abort_unless($request->user()->getRoleNames()->isNotEmpty(), 403);

        return $request->user();
    }
}
