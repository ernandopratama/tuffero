<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ReplyTemplateRequest;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\OrderCancellationRequest;
use App\Models\Refund;
use App\Models\ReplyTemplate;
use App\Services\ReplyTemplateService;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReplyTemplateController extends Controller
{
    use ApiResponse;

    public function __construct(private ReplyTemplateService $templates) {}

    public function index(): JsonResponse
    {
        $items = ReplyTemplate::orderBy('sort_order')->orderBy('id')->get()->map(fn (ReplyTemplate $template) => $this->present($template));

        return $this->success('Templates retrieved.', ['items' => $items, 'variables' => ReplyTemplate::VARIABLES]);
    }

    public function store(ReplyTemplateRequest $request): JsonResponse
    {
        return $this->success('Template created.', $this->present($this->templates->create($request->validated(), $request->user())), 201);
    }

    public function update(ReplyTemplateRequest $request, ReplyTemplate $template): JsonResponse
    {
        return $this->success('Template updated.', $this->present($this->templates->update($template, $request->validated(), $request->user())));
    }

    /** Template aktif dengan variabel sudah terisi dari data pesanan; izin lihat pesanan dijaga di route. */
    public function forOrder(Order $order): JsonResponse
    {
        return $this->success('Templates rendered.', $this->payload($order));
    }

    public function forRefund(Refund $refund): JsonResponse
    {
        return $this->success('Templates rendered.', $this->payload($refund));
    }

    public function forCancellation(OrderCancellationRequest $cancellation): JsonResponse
    {
        return $this->success('Templates rendered.', $this->payload($cancellation));
    }

    /**
     * CS menandai bahwa pelanggan sudah dikabari manual lewat WhatsApp (D-160). Tamu hanya menerima empat pesan otomatis;
     * kabar lainnya dikirim CS, jadi penandanya dicatat di audit log supaya terlihat siapa dan kapan. Tidak ada pesan yang terkirim.
     */
    public function markInformed(Request $request): JsonResponse
    {
        $validated = $request->validate([
            // Judul templat yang dipakai; satu baris saja.
            'template' => ['required', 'string', 'max:150', 'regex:/^[^\r\n]+$/'],
        ], ['template.required' => 'Pilih template yang dipakai.', 'template.max' => 'Judul template maksimal 150 karakter.', 'template.regex' => 'Judul template harus satu baris.']);

        $target = $this->target($request);
        AuditLog::record('customer.informed_manually', $target, ['via' => 'whatsapp', 'template' => $validated['template']], $request->user()->id);

        return $this->success('Customer marked as informed.', ['informed' => $this->informed($target)], 201);
    }

    private function target(Request $request): Order|Refund|OrderCancellationRequest
    {
        return $request->route('order') ?? $request->route('refund') ?? $request->route('cancellation');
    }

    /** @return array<string, mixed> */
    private function payload(Order|Refund|OrderCancellationRequest $target): array
    {
        return ['items' => $this->templates->renderFor($target), 'whatsapp' => $this->templates->whatsappNumber($target), 'informed' => $this->informed($target)];
    }

    /** Tanda "sudah dikabari" terakhir untuk data ini (paling banyak 5). @return list<array<string, mixed>> */
    private function informed(Order|Refund|OrderCancellationRequest $target): array
    {
        return AuditLog::query()->where('action', 'customer.informed_manually')->where('auditable_type', $target::class)->where('auditable_id', $target->getKey())
            ->with('actor:id,name')->latest('id')->limit(5)->get()
            ->map(fn (AuditLog $log) => ['template' => (string) ($log->changes['template'] ?? ''), 'by' => $log->actor?->name, 'at' => $log->created_at])->all();
    }

    /** @return array<string, mixed> */
    private function present(ReplyTemplate $template): array
    {
        return ['id' => $template->public_id] + $template->only(['title', 'body', 'scope', 'sort_order', 'is_active']);
    }
}
