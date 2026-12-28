<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Complaint;
use App\Models\Order;
use App\Models\SupportChat;
use App\Models\SupportChatMessage;
use App\Models\User;
use App\Notifications\StaffEvent;
use App\Support\StoreSite;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Chat pelanggan dengan CS di website (D-283). Member dikenali dari akunnya, tamu dari token di cookie HttpOnly (hanya hash yang
 * disimpan). Percakapan berakhir bila salah satu pihak mengakhirinya atau 3 hari tanpa pesan; menulis lagi membuka percakapan baru
 * dan riwayat lama tetap tampil sampai dihapus 75 hari setelah ditutup.
 */
class SupportChatService
{
    public const IDLE_DAYS = 3;

    public const RETENTION_DAYS = 75;

    public const REMIND_MINUTES = 10;

    /** Foto terbanyak per percakapan, supaya pengunjung tanpa akun tidak bisa memenuhi disk. */
    public const PHOTO_LIMIT = 20;

    /** Aturan unggah foto chat; isi berkas diperiksa lagi oleh ImageService. Dimensi dibatasi supaya gambar raksasa tidak menghabiskan memori. */
    public const PHOTO_RULES = ['file', 'mimes:jpg,jpeg,png', 'max:8192', 'dimensions:max_width=8000,max_height=8000'];

    /** Pesan terbanyak yang dikirim sekali muat. */
    private const PAGE = 100;

    public function __construct(private StaffNotifier $notifier, private ComplaintService $complaints, private StoreSite $site, private ImageService $images) {}

    /**
     * Semua percakapan milik pengunjung ini. Akun didahulukan; token tamu hanya dipakai selama akun itu belum punya percakapan,
     * supaya chat yang dimulai sebelum masuk tidak hilang. Untuk akun, chat tamu itu hanya ikut bila kontaknya sama dengan
     * email atau nomor akun: di perangkat bersama, chat tamu orang lain tidak boleh terbawa ke akun yang masuk sesudahnya.
     *
     * @return Collection<int, SupportChat> terlama lebih dulu
     */
    public function threads(?User $user, ?string $token): Collection
    {
        $own = $user ? SupportChat::where('user_id', $user->id)->orderBy('id')->get() : collect();

        if ($own->isNotEmpty() || blank($token)) {
            return $own;
        }

        return SupportChat::whereNull('user_id')->where('guest_token_hash', self::hash($token))
            ->when($user, fn (EloquentBuilder $query) => $query->whereIn('guest_contact', array_filter([strtolower($user->email), $user->phone])))
            ->orderBy('id')->get();
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Percakapan yang sedang berjalan, atau yang baru. Tamu yang pernah mengisi nama dan kontak tidak mengisinya lagi.
     *
     * @param  array{name?: string|null, contact?: string|null}  $guest
     */
    public function open(?User $user, ?string $token, array $guest, string $locale): SupportChat
    {
        return Cache::lock('support-chat:'.($user ? 'u'.$user->id : self::hash((string) $token)), 10)->block(5, function () use ($user, $token, $guest, $locale) {
            $last = $this->threads($user, $token)->last();

            if ($last?->status === SupportChat::OPEN) {
                return $last;
            }

            $owner = $user ? ['user_id' => $user->id] : [
                'guest_token_hash' => self::hash((string) $token),
                'guest_name' => $guest['name'] ?? $last?->guest_name,
                'guest_contact' => $guest['contact'] ?? $last?->guest_contact,
            ];

            if (! $user && (blank($token) || blank($owner['guest_name']) || blank($owner['guest_contact']))) {
                throw ValidationException::withMessages(['contact' => 'identity_required']);
            }

            return DB::transaction(function () use ($owner, $locale) {
                $chat = SupportChat::create([...$owner, 'locale' => $locale, 'status' => SupportChat::OPEN, 'last_message_at' => now()]);
                $chat->messages()->create(['sender' => SupportChatMessage::SYSTEM, 'type' => 'connected']);

                return $chat;
            });
        });
    }

    public function fromCustomer(SupportChat $chat, string $body, ?string $photo = null): SupportChatMessage
    {
        return DB::transaction(function () use ($chat, $body, $photo) {
            $locked = $this->lockOpen($chat);
            $message = $locked->messages()->create(['sender' => SupportChatMessage::CUSTOMER, ...$this->content($body, $photo)]);
            $locked->update(['last_message_at' => now(), 'waiting_since' => $locked->waiting_since ?? now(), 'customer_read_id' => $message->id]);

            // Nomor pesanan yang ditulis pelanggan disambungkan bila cocok dengan akun atau kontaknya. Yang tidak cocok diabaikan diam-diam.
            if (! $locked->order_id && preg_match('/\bTF\d{4}-\d{6}\b/i', $body, $found) && $order = $locked->ownOrder($found[0])) {
                $locked->update(['order_id' => $order->id]);
            }

            // Tiap pesan berbunyi. Notifikasi lama percakapan ini yang belum dibaca diganti, supaya lonceng tidak penuh.
            DatabaseNotification::where('type', StaffEvent::class)->whereNull('read_at')->where('data->event', 'chat_message')->where('data->label', $locked->public_id)->delete();
            $this->notifier->toRoles(['customer-service', 'super-admin'], $this->event('chat_message', $locked, 'Pesan chat baru dari '.Str::limit($locked->customerName(), 40)));

            return $message;
        }, 3);
    }

    public function fromStaff(SupportChat $chat, User $actor, string $type, ?string $body, ?string $photo = null): SupportChatMessage
    {
        return DB::transaction(function () use ($chat, $actor, $type, $body, $photo) {
            $locked = $this->lockOpen($chat);
            $message = $locked->messages()->create(['sender' => SupportChatMessage::STAFF, 'user_id' => $actor->id, 'type' => $type, 'body' => $body, ...($photo ? $this->content('', $photo) : [])]);
            $locked->update(['last_message_at' => now(), 'waiting_since' => null, 'reminded_at' => null, 'staff_read_id' => $message->id]);
            $this->readNotifications($locked);

            return $message;
        }, 3);
    }

    /**
     * Simpan foto sebagai WebP (metadata dan lokasi GPS ikut terbuang) di disk privat, lalu catat pesannya. Berkas dibuang lagi bila
     * pesannya gagal disimpan.
     *
     * @param  \Closure(string): SupportChatMessage  $send
     */
    public function withPhoto(SupportChat $chat, UploadedFile $file, \Closure $send): SupportChatMessage
    {
        if ($chat->messages()->whereNotNull('photo_path')->count() >= self::PHOTO_LIMIT) {
            throw ValidationException::withMessages(['photo' => 'photo_limit']);
        }

        $path = ImageService::randomPath('chat', 'webp');
        Storage::disk('local')->put($path, $this->images->toWebp($file));

        try {
            return $send($path);
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($path);
            throw $e;
        }
    }

    public function photoResponse(SupportChatMessage $message): StreamedResponse
    {
        abort_unless($message->photo_path && Storage::disk('local')->exists($message->photo_path), 404);

        return Storage::disk('local')->response($message->photo_path, 'foto.webp', ['Content-Type' => 'image/webp', 'Cache-Control' => 'private, max-age=3600', 'X-Content-Type-Options' => 'nosniff']);
    }

    /**
     * Hapus percakapan beserta berkas fotonya; pesan ikut terhapus lewat foreign key.
     *
     * @param  EloquentBuilder<SupportChat>  $chats
     */
    public function purge(EloquentBuilder $chats): int
    {
        $photos = SupportChatMessage::whereIn('support_chat_id', (clone $chats)->select('id'))->whereNotNull('photo_path')->pluck('photo_path')->all();
        // Judul notifikasi memuat nama pelanggan, jadi ikut dihapus bersama chatnya.
        DatabaseNotification::where('type', StaffEvent::class)->whereIn('data->label', (clone $chats)->pluck('public_id'))->delete();
        $count = $chats->delete();
        // Berkas baru dihapus setelah baris benar-benar hilang.
        DB::afterCommit(fn () => Storage::disk('local')->delete($photos));

        return $count;
    }

    /** @return array{type: string, photo_path: string}|array{body: string} */
    private function content(string $body, ?string $photo): array
    {
        return $photo ? ['type' => SupportChatMessage::PHOTO, 'photo_path' => $photo] : ['body' => $body];
    }

    /** Pesan pelanggan yang belum dibalas, di semua percakapan yang masih menunggu. */
    public function unanswered(): int
    {
        return SupportChatMessage::where('sender', SupportChatMessage::CUSTOMER)
            ->whereIn('support_chat_id', SupportChat::where('status', SupportChat::OPEN)->whereNotNull('waiting_since')->select('id'))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('support_chat_messages as reply')
                ->whereColumn('reply.support_chat_id', 'support_chat_messages.support_chat_id')
                ->whereColumn('reply.id', '>', 'support_chat_messages.id')
                ->where('reply.sender', SupportChatMessage::STAFF))
            ->count();
    }

    /** Sudah ditangani: notifikasi pesan percakapan ini dianggap dibaca untuk semua staf. */
    private function readNotifications(SupportChat $chat): void
    {
        DatabaseNotification::where('type', StaffEvent::class)->whereNull('read_at')->where('data->label', $chat->public_id)->update(['read_at' => now()]);
    }

    /** Kartu "Isi form refund": laporan yang masih menunggu dibuka dulu lewat jalur D-282, jadi aturannya tetap satu. */
    public function sendRefundForm(SupportChat $chat, User $actor): SupportChatMessage
    {
        $complaint = $chat->order_id ? Complaint::active()->where('order_id', $chat->order_id)->first() : null;

        if (! $complaint) {
            throw ValidationException::withMessages(['card' => $chat->order_id ? 'Catat laporan masalahnya dulu, baru form refund bisa dibuka.' : 'Sambungkan nomor pesanan dulu.']);
        }

        return DB::transaction(function () use ($chat, $actor, $complaint) {
            if ($complaint->status === Complaint::WAITING) {
                $this->complaints->open($complaint, $actor);
            }
            AuditLog::record('chat.refund_form_sent', $chat, ['complaint' => $complaint->complaint_number], $actor->id);

            return $this->fromStaff($chat, $actor, SupportChatMessage::REFUND_FORM, $complaint->order->order_number);
        });
    }

    public function sendWhatsapp(SupportChat $chat, User $actor): SupportChatMessage
    {
        if (! ConnectionChannels::whatsapp()) {
            throw ValidationException::withMessages(['card' => 'WhatsApp sedang dimatikan di Pengaturan.']);
        }

        return DB::transaction(function () use ($chat, $actor) {
            AuditLog::record('chat.whatsapp_sent', $chat, [], $actor->id);

            return $this->fromStaff($chat, $actor, SupportChatMessage::WHATSAPP, null);
        });
    }

    public function linkOrder(SupportChat $chat, string $number, User $actor): Order
    {
        $order = $chat->ownOrder($number);

        if (! $order) {
            throw ValidationException::withMessages(['order_number' => 'Nomor pesanan tidak cocok dengan akun atau kontak pelanggan ini.']);
        }

        $chat->update(['order_id' => $order->id]);
        AuditLog::record('chat.order_linked', $chat, ['order' => $order->order_number], $actor->id);

        return $order;
    }

    /** @param  'customer'|'staff'|'idle'  $by */
    public function close(SupportChat $chat, string $by, ?User $actor = null): SupportChat
    {
        return DB::transaction(function () use ($chat, $by, $actor) {
            $locked = SupportChat::whereKey($chat->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === SupportChat::CLOSED) {
                return $locked;
            }

            $locked->messages()->create(['sender' => SupportChatMessage::SYSTEM, 'type' => "ended_{$by}"]);
            $locked->update([
                'status' => SupportChat::CLOSED, 'closed_at' => now(), 'closed_by' => $by,
                // Ditutup karena 3 hari sepi: tanda "belum dibalas" dibiarkan supaya CS tahu ada pelanggan yang terlewat.
                'waiting_since' => $by === 'idle' ? $locked->waiting_since : null,
            ]);
            if ($actor) {
                AuditLog::record('chat.closed', $locked, [], $actor->id);
            }
            if ($by !== 'idle') {
                $this->readNotifications($locked);
            }

            return $locked;
        }, 3);
    }

    /**
     * Pesan terbaru dari percakapan ini, atau hanya yang lebih baru dari $after.
     *
     * @param  array<int, int>  $chatIds
     * @return EloquentCollection<int, SupportChatMessage>
     */
    public function messages(array $chatIds, int $after = 0): EloquentCollection
    {
        return SupportChatMessage::whereIn('support_chat_id', $chatIds)->where('id', '>', $after)->orderByDesc('id')->limit(self::PAGE)->get()->reverse()->values();
    }

    /** @param  Collection<int, SupportChat>  $threads */
    public function unreadForCustomer(Collection $threads): int
    {
        return $threads->isEmpty() ? 0 : SupportChatMessage::where('sender', SupportChatMessage::STAFF)
            ->where(function (Builder $query) use ($threads) {
                foreach ($threads as $chat) {
                    $query->orWhere(fn (Builder $one) => $one->where('support_chat_id', $chat->id)->where('id', '>', $chat->customer_read_id));
                }
            })->count();
    }

    /** Tujuan tombol kartu. Dihitung saat dibaca, supaya nomor WhatsApp selalu yang terbaru di Pengaturan. */
    public function cardUrl(SupportChatMessage $message, string $locale): ?string
    {
        return match ($message->type) {
            SupportChatMessage::REFUND_FORM => '/ajukan-refund?order='.rawurlencode((string) $message->body),
            SupportChatMessage::WHATSAPP => $this->site->whatsappUrl(__('store.customerService.cs.waText', [], $locale)),
            default => null,
        };
    }

    /**
     * Kontak untuk mengisi form refund dari kartu, supaya pelanggan langsung ke langkah 3. Tamu hanya menerima kembali kontak yang ia tulis
     * sendiri; form tetap mencocokkannya dengan pesanan di server.
     */
    public function cardContact(SupportChatMessage $message, SupportChat $chat): ?string
    {
        if ($message->type !== SupportChatMessage::REFUND_FORM) {
            return null;
        }

        return $chat->user_id === null ? $chat->guest_contact : $chat->ownOrder((string) $message->body)?->customer_email;
    }

    /** Sekali per tunggu: pesan pelanggan belum dibalas 10 menit pada jam buka toko. */
    public function remindWaiting(): int
    {
        if (! $this->site->openStatus()['open']) {
            return 0;
        }

        $now = CarbonImmutable::now('Asia/Jakarta');
        // Pesan dari luar jam buka baru dihitung sejak toko buka.
        if ($now->lt($now->setTime(StoreSite::OPEN_HOURS[$now->dayOfWeekIso - 1][0], self::REMIND_MINUTES))) {
            return 0;
        }

        $chats = SupportChat::where('status', SupportChat::OPEN)->whereNull('reminded_at')->where('waiting_since', '<=', now()->subMinutes(self::REMIND_MINUTES))->get();
        foreach ($chats as $chat) {
            $chat->update(['reminded_at' => now()]);
            $this->notifier->toRoles(['customer-service', 'super-admin'], $this->event('chat_waiting', $chat, 'Chat pelanggan belum dibalas lebih dari '.self::REMIND_MINUTES.' menit'));
        }

        return $chats->count();
    }

    public function closeIdle(): int
    {
        $count = 0;
        SupportChat::where('status', SupportChat::OPEN)->where('last_message_at', '<', now()->subDays(self::IDLE_DAYS))
            ->eachById(function (SupportChat $chat) use (&$count) {
                $this->close($chat, 'idle');
                $count++;
            });

        return $count;
    }

    public function prune(): int
    {
        return $this->purge(SupportChat::where('status', SupportChat::CLOSED)->where('closed_at', '<', now()->subDays(self::RETENTION_DAYS)));
    }

    /**
     * Percakapan yang pernah ditulisi pelanggan; yang baru dibuka tanpa pesan tidak mengganggu daftar CS.
     *
     * @return EloquentBuilder<SupportChat>
     */
    public function listed(): EloquentBuilder
    {
        return SupportChat::query()->whereHas('messages', fn (Builder $query) => $query->where('sender', SupportChatMessage::CUSTOMER));
    }

    private function lockOpen(SupportChat $chat): SupportChat
    {
        $locked = SupportChat::whereKey($chat->id)->lockForUpdate()->firstOrFail();

        if ($locked->status !== SupportChat::OPEN) {
            throw ValidationException::withMessages(['chat' => 'closed']);
        }

        return $locked;
    }

    /** Tanpa isi pesan. Nama pelanggan hanya di judul notifikasi pesan baru; dihapus bersama chatnya (purge). */
    private function event(string $event, SupportChat $chat, string $title): StaffEvent
    {
        return new StaffEvent($event, 'chat', $chat->public_id, $title, 'Buka Chat Pelanggan untuk membalas.');
    }
}
