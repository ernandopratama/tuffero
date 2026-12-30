<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Order;
use App\Models\Refund;
use App\Models\SupportChat;
use App\Models\SupportChatMessage;
use App\Models\User;
use App\Notifications\StaffEvent;
use App\Support\StoreSite;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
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

    /** Pesanan terbaru yang ditawarkan ke CS untuk dikirim ke chat. */
    private const ORDER_LIMIT = 5;

    /** Pesan terbanyak yang dikirim sekali muat. */
    private const PAGE = 100;

    public function __construct(private StaffNotifier $notifier, private RefundService $refunds, private StoreSite $site, private ImageService $images, private ComplaintService $complaints, private StoreCatalogService $catalog) {}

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

    /**
     * Percakapan yang isinya masih boleh dilihat pelanggan: hanya yang sedang berjalan.
     *
     * @param  Collection<int, SupportChat>  $threads
     * @return Collection<int, SupportChat>
     */
    public function current(Collection $threads): Collection
    {
        return $threads->slice(-1)->where('status', SupportChat::OPEN)->values();
    }

    /** ID pesan pertama yang tampil ke pelanggan. Chat yang berakhir hanya menyisakan pesan terakhirnya, yaitu keterangan "Chat diakhiri". */
    public function visibleFrom(?SupportChat $last): int
    {
        return (int) ($last?->status === SupportChat::CLOSED ? $last->messages()->max('id') : $last?->messages()->min('id'));
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Percakapan yang sedang berjalan, atau yang baru. Tamu mengisi nama dan kontak di setiap chat baru.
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
                'guest_name' => $guest['name'] ?? null,
                'guest_contact' => $guest['contact'] ?? null,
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

    /**
     * Perihal chat (D-293), boleh dengan pesanan yang disematkan. Refund/retur dengan pesanan yang cocok langsung menunggu keputusan CS;
     * perihal lain menunggu pesan pertama.
     *
     * @param  string|null  $contact  bukti pemilik bila chat ini memakai kontak lain dari pesanannya
     */
    public function setTopic(SupportChat $chat, string $topic, ?string $number, ?string $contact): void
    {
        DB::transaction(function () use ($chat, $topic, $number, $contact) {
            $locked = $this->lockOpen($chat);
            $order = filled($number)
                ? $locked->ownOrder($number) ?? (filled($contact) ? Order::findForContact($number, $contact) : null) ?? throw ValidationException::withMessages(['order_number' => 'order_not_found'])
                : null;

            if (! $order || $topic !== SupportChat::REFUND) {
                $locked->messages()->create(['sender' => SupportChatMessage::SYSTEM, 'type' => SupportChatMessage::TOPIC, 'body' => trim("{$topic} {$order?->order_number}")]);
                $locked->update([
                    'topic' => $topic, 'last_message_at' => now(),
                    // Permintaan refund yang menunggu hanya berlaku untuk pesanannya sendiri.
                    ...($order && $order->id !== $locked->order_id ? ['order_id' => $order->id, 'refund_requested_at' => null] : []),
                ]);

                return;
            }

            // Tombol ditekan lagi selama CS belum memutuskan: satu permintaan saja, dan waktunya tetap yang pertama.
            if ($locked->order_id === $order->id && $locked->refund_requested_at) {
                return;
            }

            // shortcut: satu permintaan per chat; permintaan pesanan lain yang belum diputuskan diganti. Tambah tabel sendiri bila sering terjadi.
            $requested = $this->refunds->requestState($order) === 'open';
            $message = $locked->messages()->create(['sender' => SupportChatMessage::CUSTOMER, 'type' => SupportChatMessage::TOPIC, 'body' => "{$topic} {$order->order_number}"]);
            $locked->update([
                'topic' => $topic, 'order_id' => $order->id, 'refund_requested_at' => $requested ? now() : null,
                'last_message_at' => now(), 'waiting_since' => $locked->waiting_since ?? now(), 'customer_read_id' => $message->id,
            ]);
            $this->notifyMessage($locked, 'Permintaan refund/retur dari ');
        }, 3);
    }

    /**
     * Perihal refund yang dipilih tanpa nomor pesanan: begitu pesanannya diketahui, permintaannya dihitung sejak perihal itu dipilih.
     *
     * @return array{refund_requested_at?: CarbonInterface}
     */
    private function requestFor(SupportChat $chat, Order $order): array
    {
        $at = $chat->topic === SupportChat::REFUND ? $chat->messages()->where('type', SupportChatMessage::TOPIC)->latest('id')->first()?->created_at : null;

        return $at && $this->refunds->requestState($order, $at) === 'open' ? ['refund_requested_at' => $at] : [];
    }

    /** Pelanggan harus memilih perihal: belum ada chat berjalan, atau chat baru yang belum ditulisi. */
    public function needsTopic(?SupportChat $chat): bool
    {
        return $chat?->status !== SupportChat::OPEN
            || ($chat->topic === null && $chat->messages()->where('sender', SupportChatMessage::CUSTOMER)->doesntExist());
    }

    public function fromCustomer(SupportChat $chat, string $body, ?string $photo = null): SupportChatMessage
    {
        return DB::transaction(function () use ($chat, $body, $photo) {
            $locked = $this->lockOpen($chat);
            $message = $locked->messages()->create(['sender' => SupportChatMessage::CUSTOMER, ...$this->content($body, $photo)]);
            $locked->update(['last_message_at' => now(), 'waiting_since' => $locked->waiting_since ?? now(), 'customer_read_id' => $message->id]);

            // Nomor pesanan yang ditulis pelanggan disambungkan bila cocok dengan akun atau kontaknya. Yang tidak cocok diabaikan diam-diam.
            if (! $locked->order_id && preg_match('/\bTF\d{4}-\d{6}\b/i', $body, $found) && $order = $locked->ownOrder($found[0])) {
                $locked->update(['order_id' => $order->id, ...$this->requestFor($locked, $order)]);
            }

            $this->notifyMessage($locked, 'Pesan chat baru dari ');

            return $message;
        }, 3);
    }

    /** Tiap pesan berbunyi. Notifikasi lama percakapan ini yang belum dibaca diganti, supaya lonceng tidak penuh. */
    private function notifyMessage(SupportChat $chat, string $title): void
    {
        DatabaseNotification::where('type', StaffEvent::class)->whereNull('read_at')->where('data->event', 'chat_message')->where('data->label', $chat->public_id)->delete();
        $this->notifier->toRoles(['customer-service', 'super-admin'], $this->event('chat_message', $chat, $title.Str::limit($chat->customerName(), 40)));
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

    /** CS mengizinkan pengajuan (D-293): form pesanan ini terbuka 3 hari dan kartunya dikirim ke chat. */
    public function sendRefundForm(SupportChat $chat, User $actor): SupportChatMessage
    {
        $order = $chat->order_id ? Order::find($chat->order_id) : null;
        $problem = $order ? match ($this->refunds->requestState($order)) {
            'open', 'waiting', 'opened' => null,
            'claimed' => 'Semua barang di pesanan ini sudah diajukan.',
            'closed' => 'Batas klaim pesanan ini sudah lewat. Bila pelanggan melapor sebelum batasnya, catat dulu di halaman Laporan Pelanggan.',
            default => 'Pesanan ini belum tercatat diterima.',
        } : 'Sambungkan nomor pesanan dulu.';

        if ($problem) {
            throw ValidationException::withMessages(['card' => $problem]);
        }

        return DB::transaction(function () use ($chat, $actor, $order) {
            $requestedAt = SupportChat::whereKey($chat->id)->lockForUpdate()->firstOrFail()->refund_requested_at;
            $this->complaints->allowFromChat($order, $requestedAt ?? now(), $actor);
            SupportChat::whereKey($chat->id)->update(['refund_requested_at' => null]);
            AuditLog::record('chat.refund_form_sent', $chat, ['order' => $order->order_number], $actor->id);

            return $this->fromStaff($chat, $actor, SupportChatMessage::REFUND_FORM, $order->order_number);
        });
    }

    /** CS memutuskan permintaan refund/retur di chat tidak bisa diajukan (D-293). Alasannya dikirim ke pelanggan sebagai balasan. */
    public function declineRefund(SupportChat $chat, string $reason, User $actor): SupportChatMessage
    {
        return DB::transaction(function () use ($chat, $reason, $actor) {
            $locked = $this->lockOpen($chat);

            if (! $locked->refund_requested_at) {
                throw ValidationException::withMessages(['reason' => 'Permintaan ini sudah diputuskan. Muat ulang halaman.']);
            }

            $locked->update(['refund_requested_at' => null]);
            $order = (string) $locked->order?->order_number;
            AuditLog::record('chat.refund_declined', $locked, ['order' => $order, 'reason' => $reason], $actor->id);

            return $this->fromStaff($locked, $actor, 'text', __('store.customerService.cs.refundDeclined', ['order' => $order, 'reason' => $reason], $locked->locale));
        }, 3);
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

        // Pesanan yang tersambung mengirim nomornya ke chat lewat form refund, penolakan, dan kabar pengajuan.
        if (! $this->ownerProven($chat)) {
            throw ValidationException::withMessages(['order_number' => 'Minta pelanggan menyebut salah satu nomor pesanannya dulu.']);
        }

        $chat->update(['order_id' => $order->id, ...$this->requestFor($chat, $order)]);
        AuditLog::record('chat.order_linked', $chat, ['order' => $order->order_number], $actor->id);

        return $order;
    }

    /**
     * Tamu mengetik kontaknya sendiri tanpa verifikasi. Ia dianggap pemilik setelah menyebut nomor salah satu pesanan dengan kontak itu,
     * syarat yang sama dengan Cek Pesanan; nomor yang disambungkan CS tidak dihitung. Hanya nomor pertama di tiap pesan yang diperiksa.
     */
    public function ownerProven(SupportChat $chat): bool
    {
        if ($chat->user_id !== null) {
            return true;
        }

        $said = $chat->messages()->where(fn (Builder $query) => $query->where('sender', SupportChatMessage::CUSTOMER)->orWhere('type', SupportChatMessage::TOPIC))
            ->pluck('body')->map(fn (?string $body) => preg_match('/\bTF[A-Z0-9-]+/i', (string) $body, $found) ? strtoupper(rtrim($found[0], '-')) : null)->filter()->unique();

        return $said->isNotEmpty() && $chat->ownOrders()->whereIn('order_number', $said)->exists();
    }

    /**
     * Bantuan untuk CS (D-295): pesanan pelanggan ini dan balasan yang cocok dengan keadaannya. Tidak ada yang terkirim sendiri.
     *
     * @return array<string, mixed>
     */
    public function suggestions(SupportChat $chat): array
    {
        $orders = $chat->ownOrders()->with('items')->latest('id')->limit(self::ORDER_LIMIT)->get();
        $proven = $this->ownerProven($chat);
        $order = $chat->order?->loadMissing('shipment');
        $replies = [];
        $add = function (string $key, string $title, array $values = []) use (&$replies, $chat) {
            $replies[] = ['key' => $key, 'title' => $title, 'text' => __("store.customerService.cs.replies.{$key}", $values, $chat->locale)];
        };

        if ($chat->messages()->where('sender', SupportChatMessage::STAFF)->doesntExist()) {
            $add('greet', 'Salam pembuka', ['name' => $chat->customerName()]);
        }
        if (! $order && $chat->topic !== 'product' && ($orders->isEmpty() || ! $proven)) {
            $add('askOrder', 'Minta nomor pesanan');
        }
        if ($order) {
            $add('status', 'Kabar status pesanan', ['order' => $order->order_number, 'status' => $this->statusText($order, $chat->locale)]);
            if ($order->shipment?->waybill_id) {
                $add('waybill', 'Nomor resi', ['order' => $order->order_number, 'waybill' => $order->shipment->waybill_id]);
            }
            if ($order->status === Order::PENDING_PAYMENT) {
                $add('payment', 'Cara membayar', ['order' => $order->order_number, 'total' => $this->site->rupiah($order->total)]);
            }
        }

        return [
            'proven' => $proven,
            'orders' => $orders->map(fn (Order $row) => [...$row->only(['order_number', 'status', 'total', 'created_at']), 'items' => $this->itemsText($row, 'id')]),
            'replies' => $replies,
        ];
    }

    /** Kartu pesanan ke chat. Pesanan itu ikut tersambung bila chat belum punya pesanan. */
    public function sendOrder(SupportChat $chat, string $number, User $actor): SupportChatMessage
    {
        $order = $chat->ownOrder($number) ?? throw ValidationException::withMessages(['order_number' => 'Nomor pesanan tidak cocok dengan akun atau kontak pelanggan ini.']);

        if (! $this->ownerProven($chat)) {
            throw ValidationException::withMessages(['order_number' => 'Minta pelanggan menyebut salah satu nomor pesanannya dulu.']);
        }

        return DB::transaction(function () use ($chat, $order, $actor) {
            $message = $this->fromStaff($chat, $actor, SupportChatMessage::ORDER, $order->order_number);
            AuditLog::record('chat.order_sent', $chat, ['order' => $order->order_number], $actor->id);
            if ($chat->order_id === null) {
                $this->linkOrder($chat, $order->order_number, $actor);
            }

            return $message;
        });
    }

    public function sendProduct(SupportChat $chat, string $sku, User $actor): SupportChatMessage
    {
        $card = $this->catalog->card($sku, 'id') ?? throw ValidationException::withMessages(['sku' => 'Produk ini tidak tayang di toko.']);

        return DB::transaction(function () use ($chat, $card, $actor) {
            AuditLog::record('chat.product_sent', $chat, ['sku' => $card['sku']], $actor->id);

            return $this->fromStaff($chat, $actor, SupportChatMessage::PRODUCT, $card['sku']);
        });
    }

    /**
     * Foto, harga, dan stok dibaca saat kartu dimuat, jadi selalu mengikuti katalog.
     *
     * @return array<string, mixed>|null
     */
    public function productCard(SupportChatMessage $message, string $locale): ?array
    {
        return $message->type === SupportChatMessage::PRODUCT ? $this->catalog->card((string) $message->body, $locale) : null;
    }

    private function statusText(Order $order, string $locale): string
    {
        return (string) __("store.pages.order.status.{$order->status}.0", [], $locale);
    }

    private function itemsText(Order $order, string $locale): string
    {
        $more = $order->items->count() - 1;

        return $order->items->first()?->product_name_snapshot.($more > 0 ? ' '.__('store.customerService.cs.orderMore', ['count' => $more], $locale) : '');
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
                'status' => SupportChat::CLOSED, 'refund_requested_at' => null, 'closed_at' => now(), 'closed_by' => $by,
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
        return $threads->isEmpty() ? 0 : SupportChatMessage::where(fn (Builder $query) => $query->where('sender', SupportChatMessage::STAFF)->orWhere('type', SupportChatMessage::REFUND_UPDATE))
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
            SupportChatMessage::REFUND_UPDATE => $this->updateUrl($message, $locale),
            SupportChatMessage::ORDER => $this->orderUrl($message, $locale),
            SupportChatMessage::PRODUCT => $this->productCard($message, $locale)['path'] ?? null,
            SupportChatMessage::WHATSAPP => $this->site->whatsappUrl(__('store.customerService.cs.waText', [], $locale)),
            default => null,
        };
    }

    /** Member ke halaman retur pesanannya; tamu lewat tautan bertanda tangan (D-272), karena aksesnya bergantung sesi. */
    private function updateUrl(SupportChatMessage $message, string $locale): ?string
    {
        $order = Refund::with('order')->where('refund_number', Str::before((string) $message->body, ' '))->first()?->order;

        return $order ? ($order->user_id !== null ? "/pesanan/{$order->public_ref}/retur" : $order->statusUrl($locale)) : null;
    }

    /** Pemilik akunnya langsung ke rincian pesanan; selain itu lewat tautan bertanda tangan (D-272). */
    private function orderUrl(SupportChatMessage $message, string $locale): ?string
    {
        $order = Order::where('order_number', $message->body)->first();

        return $order && $order->user_id !== null && $order->user_id === $message->chat?->user_id ? "/pesanan/{$order->public_ref}" : $order?->statusUrl($locale);
    }

    /** Status dan totalnya dibaca saat kartu dimuat, jadi kartu lama tidak menyebut status lama. */
    private function orderText(string $number, string $locale): string
    {
        $order = Order::with('items')->where('order_number', $number)->first();

        return $order ? __('store.customerService.cs.orderCard', ['order' => $number, 'items' => $this->itemsText($order, $locale), 'status' => $this->statusText($order, $locale), 'total' => $this->site->rupiah($order->total)], $locale) : $number;
    }

    /** Isi pesan untuk dibaca. Perihal dan kabar pengajuan disimpan sebagai kode, jadi kalimatnya mengikuti bahasa pembaca. */
    public function bodyText(SupportChatMessage $message, string $locale): ?string
    {
        [$first, $second] = [...explode(' ', (string) $message->body), ''];

        return match ($message->type) {
            SupportChatMessage::TOPIC => __('store.customerService.cs.topicLine', ['topic' => __("store.customerService.cs.topics.{$first}", [], $locale)], $locale).($second === '' ? '' : ' ('.$second.')'),
            SupportChatMessage::ORDER => $this->orderText((string) $message->body, $locale),
            SupportChatMessage::PRODUCT => $this->productCard($message, $locale)['name'] ?? __('store.customerService.cs.productGone', [], $locale),
            // Judul pesan otomatis ke pelanggan untuk kejadian yang sama.
            SupportChatMessage::REFUND_UPDATE => $second === SupportChatMessage::SUBMITTED_LABEL ? __('store.customerService.cs.submittedLabel', ['ref' => $first], $locale) : __("customer_mail.messages.{$second}.subject", ['ref' => $first], $locale),
            default => $message->body,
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

    /**
     * Kartu form refund yang sudah dipakai: ada pengajuan untuk pesanannya sejak kartu dikirim. Kartu baru dari CS aktif lagi.
     *
     * @param  array<int, int>  $chatIds
     * @return array<int, int>
     */
    public function usedForms(array $chatIds): array
    {
        return SupportChatMessage::whereIn('support_chat_id', $chatIds)->where('type', SupportChatMessage::REFUND_FORM)
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('refunds')->join('orders', 'orders.id', '=', 'refunds.order_id')
                ->whereColumn('orders.order_number', 'support_chat_messages.body')
                ->whereColumn('refunds.created_at', '>=', 'support_chat_messages.created_at'))
            ->pluck('id')->all();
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
