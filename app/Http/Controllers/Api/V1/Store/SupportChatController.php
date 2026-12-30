<?php

namespace App\Http\Controllers\Api\V1\Store;

use App\Http\Controllers\Controller;
use App\Http\Middleware\SetStoreContext;
use App\Http\Requests\Store\CheckoutRequest;
use App\Models\SupportChat;
use App\Models\SupportChatMessage;
use App\Services\SupportChatService;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Chat dengan CS dari toko (D-283). Tidak menerima ID percakapan dari browser: pemiliknya selalu dari sesi akun atau cookie tamu,
 * jadi percakapan orang lain tidak bisa diminta. Nama staf tidak pernah dikirim ke pelanggan.
 */
class SupportChatController extends Controller
{
    use ApiResponse;

    public const COOKIE = 'tuffero_chat';

    private const COOKIE_MINUTES = 60 * 24 * 90;

    public function __construct(private SupportChatService $chats) {}

    public function show(Request $request): JsonResponse
    {
        return $this->success('Chat retrieved.', $this->state($request, $this->threads($request)));
    }

    public function start(Request $request): JsonResponse
    {
        $user = $request->user();
        $ask = $request->validate(['topic' => ['nullable', Rule::in(SupportChat::TOPICS)], 'order_number' => ['nullable', 'string', 'max:20'], 'order_contact' => ['nullable', 'string', 'max:190']]);
        // Sesi tamu hanya seumur satu chat: selama chat berjalan cukup memilih perihal, sesudahnya nama dan kontak diisi lagi dengan token baru.
        $open = $this->chats->current($this->threads($request))->isNotEmpty();
        $guest = $user || ($open && $request->isNotFilled('contact')) ? [] : $this->guest($request);
        $token = ($user || $open ? $this->token($request) : null) ?? Str::random(64);

        // Satu transaksi: nomor pesanan yang tidak cocok tidak meninggalkan chat kosong.
        DB::transaction(function () use ($user, $token, $guest, $request, $ask) {
            $chat = $this->chats->open($user, $token, $guest, $this->locale($request));

            if (isset($ask['topic'])) {
                $this->chats->setTopic($chat, $ask['topic'], $ask['order_number'] ?? null, $ask['order_contact'] ?? null);
            }
        });

        $response = $this->success('Chat started.', $this->state($request, $this->chats->threads($user, $token)), 201);

        return $user ? $response : $response->withCookie(cookie(self::COOKIE, $token, self::COOKIE_MINUTES, secure: config('session.secure'), httpOnly: true, sameSite: 'lax'));
    }

    public function send(Request $request): JsonResponse
    {
        $validated = $request->validate(['body' => ['required_without:photo', 'string', 'max:1000'], 'photo' => SupportChatService::PHOTO_RULES], ['photo.*' => 'photo_invalid']);
        // Percakapan yang sudah ditutup: member yang menulis lagi membuka yang baru, tamu harus mengisi form dulu.
        $chat = $this->chats->open($request->user(), $this->token($request), [], $this->locale($request));
        if ($photo = $request->file('photo')) {
            $this->chats->withPhoto($chat, $photo, fn (string $path) => $this->chats->fromCustomer($chat, '', $path));
        } else {
            $this->chats->fromCustomer($chat, trim($validated['body']));
        }

        return $this->success('Message sent.', $this->state($request, $this->threads($request)), 201);
    }

    /** Foto hanya untuk pemilik percakapannya selama chat berjalan; ID milik orang lain dijawab 404. */
    public function photo(Request $request, SupportChatMessage $message): StreamedResponse
    {
        abort_unless($this->chats->current($this->threads($request))->contains('id', $message->support_chat_id), 404);

        return $this->chats->photoResponse($message);
    }

    public function read(Request $request): JsonResponse
    {
        $validated = $request->validate(['last_id' => ['required', 'integer', 'min:1']]);

        SupportChat::whereIn('id', $this->threads($request)->pluck('id'))->where('customer_read_id', '<', $validated['last_id'])
            // Tidak melewati pesan yang benar-benar ada, supaya balasan berikutnya tetap terhitung belum dibaca.
            ->update(['customer_read_id' => min($validated['last_id'], (int) SupportChatMessage::max('id'))]);

        return $this->success('Chat read.');
    }

    public function end(Request $request): JsonResponse
    {
        $chat = $this->threads($request)->last();

        if ($chat) {
            $this->chats->close($chat, 'customer');
        }

        $response = $this->success('Chat ended.', $this->state($request, $this->threads($request)));

        // Browser tidak lagi dikenali sebagai tamu ini, supaya orang berikutnya di perangkat yang sama tidak memakai identitasnya.
        return $chat && $chat->user_id === null ? $response->withoutCookie(self::COOKIE) : $response;
    }

    /** @return Collection<int, SupportChat> */
    private function threads(Request $request): Collection
    {
        return $this->chats->threads($request->user(), $this->token($request));
    }

    private function token(Request $request): ?string
    {
        $token = $request->cookie(self::COOKIE);

        return is_string($token) && strlen($token) === 64 ? $token : null;
    }

    private function locale(Request $request): string
    {
        return $request->cookie(SetStoreContext::COOKIE) === 'en' ? 'en' : 'id';
    }

    /** @return array{name: string, contact: string} */
    private function guest(Request $request): array
    {
        $contact = trim($request->string('contact')->toString());
        $request->merge(['contact' => str_contains($contact, '@') || $contact === '' ? strtolower($contact) : CheckoutRequest::normalizePhone($contact)]);

        return $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'contact' => ['required', 'string', 'max:190', function (string $attribute, mixed $value, \Closure $fail) {
                if (! filter_var($value, FILTER_VALIDATE_EMAIL) && ! preg_match('/^\+628\d{8,11}$/', (string) $value)) {
                    $fail('contact_invalid');
                }
            }],
        ], ['name.required' => 'name_required', 'contact.required' => 'contact_required']);
    }

    /**
     * @param  Collection<int, SupportChat>  $threads
     * @return array<string, mixed>
     */
    private function state(Request $request, Collection $threads): array
    {
        $last = $threads->last();
        $locale = $this->locale($request);
        // Chat yang sudah diakhiri disembunyikan dari pelanggan, juga setelah ia memulai chat baru; staf tetap membacanya.
        $current = $this->chats->current($threads);
        $from = $this->chats->visibleFrom($last);

        return [
            'status' => $last->status ?? 'none',
            'needs_topic' => $this->chats->needsTopic($last),
            'unread' => $this->chats->unreadForCustomer($current),
            // Pesan pelanggan sampai ID ini sudah dibuka CS.
            'seen_id' => (int) $threads->max('staff_read_id'),
            // Pesan sebelum ID ini dibuang dari jendela.
            'from_id' => $from,
            // Dikirim di setiap pembacaan, karena pesan lama tidak dikirim ulang.
            'used_forms' => $this->chats->usedForms($current->pluck('id')->all()),
            'messages' => $this->chats->messages($last ? [$last->id] : [], max(0, $from - 1, $request->integer('after')))
                ->map(fn (SupportChatMessage $message) => [
                    ...$message->only(['id', 'sender', 'type']),
                    'body' => $this->chats->bodyText($message, $locale),
                    'replaces' => $message->replacedId(),
                    'at' => $message->created_at->toIso8601String(),
                    'url' => $message->photo_path ? "/api/v1/support-chat/photos/{$message->id}" : $this->chats->cardUrl($message, $locale),
                    'product' => $this->chats->productCard($message, $locale),
                    'contact' => $this->chats->cardContact($message, $threads->firstWhere('id', $message->support_chat_id)),
                ]),
        ];
    }
}
