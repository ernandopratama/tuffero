<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\SupportChat;
use App\Models\SupportChatMessage;
use App\Services\ReplyTemplateService;
use App\Services\SupportChatService;
use App\Traits\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Chat Pelanggan (D-283), `chats.manage`: Customer Service dan Super Admin. Daftarnya tanpa cuplikan isi; isi percakapan hanya lewat
 * `show`, yang selalu dicatat di audit log.
 */
class SupportChatController extends Controller
{
    use ApiResponse;

    public function __construct(private SupportChatService $chats) {}

    public function index(Request $request): JsonResponse
    {
        $search = $request->string('search')->trim()->toString();
        $tab = $request->string('status')->toString();

        $page = $this->tab($this->chats->listed(), $tab)
            ->with('user:id,name', 'order:id,order_number')
            ->withCount(['messages as unread' => fn (Builder $query) => $query->where('sender', SupportChatMessage::CUSTOMER)->whereColumn('support_chat_messages.id', '>', 'support_chats.staff_read_id')])
            ->when(in_array($request->string('topic')->toString(), SupportChat::TOPICS, true), fn (Builder $query) => $query->where('topic', $request->string('topic')->toString()))
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $inner) => $inner
                ->where('guest_name', 'like', "%{$search}%")
                ->orWhereHas('user', fn (Builder $user) => $user->where('name', 'like', "%{$search}%"))
                ->orWhereHas('order', fn (Builder $order) => $order->where('order_number', 'like', "%{$search}%"))))
            // Yang paling lama menunggu di atas; tab lain dari yang terbaru.
            ->when($tab === 'waiting', fn (Builder $query) => $query->orderBy('waiting_since'))
            ->orderByDesc('last_message_at')
            ->paginate($this->perPage($request));

        return $this->success('Chats retrieved.', [
            'items' => collect($page->items())->map(fn (SupportChat $chat) => [
                'id' => $chat->public_id,
                'name' => $chat->customerName(),
                'is_member' => $chat->user_id !== null,
                'order_number' => $chat->order?->order_number,
                ...$chat->only(['status', 'topic', 'refund_requested_at', 'unread', 'waiting_since', 'last_message_at', 'closed_by']),
            ])->values(),
            'meta' => [
                'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(),
                'counts' => collect(['waiting', 'answered', 'closed'])->mapWithKeys(fn (string $key) => [$key => $this->tab($this->chats->listed(), $key)->count()]),
            ],
        ]);
    }

    /** Angka lencana "Pesan pembeli" di bilah atas. */
    public function unanswered(): JsonResponse
    {
        return $this->success('Unanswered count retrieved.', ['unanswered' => $this->chats->unanswered()]);
    }

    public function show(Request $request, SupportChat $chat): JsonResponse
    {
        AuditLog::record('chat.viewed', $chat, ['order' => $chat->order?->order_number], $request->user()->id);
        Cache::put($this->openedKey($request, $chat), true, now()->addHours(12));

        return $this->success('Chat retrieved.', $this->state($chat, 0));
    }

    /** Polling percakapan yang sedang terbuka. Tanpa `show` lebih dulu ditolak, supaya isi chat tidak bisa dibaca tanpa tercatat. */
    public function messages(Request $request, SupportChat $chat): JsonResponse
    {
        if (! Cache::has($this->openedKey($request, $chat))) {
            return $this->error('Buka percakapan ini dulu.', [], 409);
        }

        return $this->success('Messages retrieved.', $this->state($chat, max(0, $request->integer('after'))));
    }

    public function reply(Request $request, SupportChat $chat): JsonResponse
    {
        $validated = $request->validate(
            ['body' => ['required_without:photo', 'string', 'max:1000'], 'photo' => SupportChatService::PHOTO_RULES],
            ['body.required_without' => 'Tulis balasan dulu.', 'body.max' => 'Balasan maksimal 1000 karakter.', 'photo.*' => 'Foto harus JPG atau PNG, paling besar 8 MB.'],
        );
        if ($photo = $request->file('photo')) {
            $this->chats->withPhoto($chat, $photo, fn (string $path) => $this->chats->fromStaff($chat, $request->user(), 'text', null, $path));
        } else {
            $this->chats->fromStaff($chat, $request->user(), 'text', trim($validated['body']));
        }

        return $this->success('Reply sent.', [], 201);
    }

    /** Template balasan yang sudah diisi data percakapan ini. Berisi nama pelanggan, jadi hanya setelah percakapannya dibuka. */
    public function templates(Request $request, SupportChat $chat, ReplyTemplateService $templates): JsonResponse
    {
        abort_unless(Cache::has($this->openedKey($request, $chat)), 404);

        return $this->success('Templates rendered.', ['items' => $templates->renderForChat($chat->load('user:id,name', 'order'))]);
    }

    /** Sama seperti pesan: hanya setelah percakapannya dibuka, supaya isi chat tidak bisa dilihat tanpa tercatat. */
    public function photo(Request $request, SupportChat $chat, SupportChatMessage $message): StreamedResponse
    {
        abort_unless($message->support_chat_id === $chat->id && Cache::has($this->openedKey($request, $chat)), 404);

        return $this->chats->photoResponse($message);
    }

    /** Bantuan CS (D-295). Memuat pesanan pelanggan, jadi hanya setelah percakapannya dibuka. */
    public function suggestions(Request $request, SupportChat $chat): JsonResponse
    {
        abort_unless(Cache::has($this->openedKey($request, $chat)), 404);

        return $this->success('Suggestions retrieved.', $this->chats->suggestions($chat->load('user', 'order')));
    }

    public function sendOrder(Request $request, SupportChat $chat): JsonResponse
    {
        $validated = $request->validate(['order_number' => ['required', 'string', 'max:20']]);
        $this->chats->sendOrder($chat, $validated['order_number'], $request->user());

        return $this->success('Order sent.', [], 201);
    }

    public function sendProduct(Request $request, SupportChat $chat): JsonResponse
    {
        $validated = $request->validate(['sku' => ['required', 'string', 'max:64']]);
        $this->chats->sendProduct($chat, $validated['sku'], $request->user());

        return $this->success('Product sent.', [], 201);
    }

    public function linkOrder(Request $request, SupportChat $chat): JsonResponse
    {
        $validated = $request->validate(['order_number' => ['required', 'string', 'max:20']], ['order_number.required' => 'Isi nomor pesanan.']);

        return $this->success('Order linked.', ['order_number' => $this->chats->linkOrder($chat, $validated['order_number'], $request->user())->order_number]);
    }

    public function refundForm(Request $request, SupportChat $chat): JsonResponse
    {
        abort_unless($request->user()->can('refunds.process'), 403);
        $this->chats->sendRefundForm($chat, $request->user());

        return $this->success('Refund form sent.', [], 201);
    }

    /** CS memutuskan permintaan refund/retur ini tidak bisa diajukan (D-293). */
    public function declineRefund(Request $request, SupportChat $chat): JsonResponse
    {
        abort_unless($request->user()->can('refunds.process'), 403);
        $validated = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']], ['reason.*' => 'Tulis alasan untuk pelanggan, 5 sampai 500 karakter.']);
        $this->chats->declineRefund($chat, trim($validated['reason']), $request->user());

        return $this->success('Refund request declined.', [], 201);
    }

    public function whatsapp(Request $request, SupportChat $chat): JsonResponse
    {
        $this->chats->sendWhatsapp($chat, $request->user());

        return $this->success('WhatsApp card sent.', [], 201);
    }

    public function close(Request $request, SupportChat $chat): JsonResponse
    {
        $this->chats->close($chat, 'staff', $request->user());

        return $this->success('Chat closed.');
    }

    /**
     * @param  Builder<SupportChat>  $query
     * @return Builder<SupportChat>
     */
    private function tab(Builder $query, string $tab): Builder
    {
        return match ($tab) {
            'waiting' => $query->where('status', SupportChat::OPEN)->whereNotNull('waiting_since'),
            'answered' => $query->where('status', SupportChat::OPEN)->whereNull('waiting_since'),
            'closed' => $query->where('status', SupportChat::CLOSED),
            default => $query,
        };
    }

    private function openedKey(Request $request, SupportChat $chat): string
    {
        return "support-chat-opened:{$request->user()->id}:{$chat->id}";
    }

    /** @return array<string, mixed> */
    private function state(SupportChat $chat, int $after): array
    {
        $chat->load('user:id,name,email,phone', 'order');
        $messages = $this->chats->messages([$chat->id], $after);
        $messages->load('user:id,name');

        // Dibuka staf berarti dibaca: pelanggan melihat "Dibaca CS".
        $last = (int) $messages->max('id');
        if ($last > $chat->staff_read_id) {
            SupportChat::whereKey($chat->id)->where('staff_read_id', '<', $last)->update(['staff_read_id' => $last]);
        }

        return [
            'chat' => [
                'id' => $chat->public_id,
                'name' => $chat->customerName(),
                'is_member' => $chat->user_id !== null,
                'contact' => $chat->user_id ? collect([$chat->user?->phone, $chat->user?->email])->filter()->implode(' · ') : $chat->guest_contact,
                ...$chat->only(['status', 'topic', 'refund_requested_at', 'waiting_since', 'closed_at', 'closed_by', 'customer_read_id', 'created_at']),
                'order' => $chat->order?->only(['order_number', 'status', 'total']),
            ],
            'messages' => $messages->map(fn (SupportChatMessage $message) => [
                ...$message->only(['id', 'sender', 'type', 'created_at']),
                'body' => $this->chats->bodyText($message, 'id'),
                'replaces' => $message->replacedId(),
                'staff' => $message->user?->name,
                'photo' => $message->photo_path ? "/api/v1/admin/support-chats/{$chat->public_id}/photos/{$message->id}" : null,
            ]),
        ];
    }
}
