<?php

namespace App\Http\Controllers\Api\V1\Store;

use App\Http\Controllers\Controller;
use App\Models\Refund;
use App\Models\Setting;
use App\Services\RefundReturnService;
use App\Services\RefundService;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Pengajuan refund dan retur oleh pelanggan, tanpa akun: kepemilikan dibuktikan nomor pesanan dan email atau HP (D-031).
 * Harga, jumlah, dan batas waktu selalu dihitung server dari database.
 */
class RefundController extends Controller
{
    use ApiResponse;

    public function lookup(Request $request, RefundService $refunds): JsonResponse
    {
        $validated = $request->validate([
            'order_number' => ['required', 'string', 'max:20'],
            'contact' => ['required', 'string', 'max:190'],
        ]);

        return $this->success('Order found.', $refunds->lookup($validated['order_number'], $validated['contact']));
    }

    /** Kurir dan ongkir untuk mengirim balik barang (D-239). Dipanggil lewat tombol, karena tiap panggilan bisa memotong saldo Biteship. */
    public function returnRates(Request $request, RefundService $refunds): JsonResponse
    {
        return $this->success('Return rates retrieved.', $refunds->returnRates($this->selection($request)));
    }

    /** Perkiraan dana kembali untuk barang yang dipilih (D-280). Pemilik dibuktikan seperti lookup; angkanya dihitung server. */
    public function estimate(Request $request, RefundService $refunds): JsonResponse
    {
        return $this->success('Refund estimated.', $refunds->estimate($this->selection($request)));
    }

    /** @return array{order_number: string, contact: string, reason_type: string, items: list<array{id: int, quantity: int}>} */
    private function selection(Request $request): array
    {
        return $request->validate([
            'order_number' => ['required', 'string', 'max:20'],
            'contact' => ['required', 'string', 'max:190'],
            'reason_type' => ['required', Rule::in(Refund::NEW_REASONS)],
            'items' => ['required', 'array', 'min:1', 'max:30'],
            'items.*.id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:999'],
        ]);
    }

    public function store(Request $request, RefundService $refunds): JsonResponse
    {
        $key = (string) $request->header('Idempotency-Key');

        if (strlen($key) < 8 || strlen($key) > 64) {
            return $this->error('Idempotency-Key header is required.', [], 422);
        }

        $validated = $request->validate([
            'order_number' => ['required', 'string', 'max:20'],
            'contact' => ['required', 'string', 'max:190'],
            'reason_type' => ['required', Rule::in(Refund::NEW_REASONS)],
            // Penyelesaian yang diminta pelanggan (D-246); pilihan yang boleh bergantung pada jenis masalah, diperiksa di RefundService.
            'customer_choice' => ['required', Rule::in(Refund::CHOICES)],
            // Bukti wajib minimal satu berkas (D-246). Berkasnya diunggah sesudah pengajuan tersimpan, jadi yang diperiksa di sini jumlah yang
            // disiapkan form; CS tetap memeriksa bukti sebelum Admin Toko memutuskan.
            'evidence_count' => ['required', 'integer', 'min:1', 'max:'.RefundService::EVIDENCE_MAX_FILES],
            // Barang rusak atau tidak layak konsumsi yang dikirim balik: pelanggan menyatakan paham cara membungkusnya (D-246).
            'packing_ack' => ['nullable', 'boolean'],
            'description' => ['required', 'string', 'min:10', 'max:1000'],
            // Dipilih setelah pengajuan tersimpan (langkah 3, D-244); sebelum itu dianggap WhatsApp.
            'contact_preference' => ['sometimes', Rule::in(['whatsapp', 'email'])],
            'items' => ['required', 'array', 'min:1', 'max:30'],
            'items.*.id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:999'],
            'terms' => ['accepted'],
            // Kurir pengembalian (D-239). `return_fee` hanya pembanding: ongkir selalu dihitung ulang server.
            'return_courier' => ['nullable', 'string', 'max:20'],
            'return_service' => ['nullable', 'string', 'max:30'],
            'return_fee' => ['nullable', 'integer', 'min:0'],
        ], [
            'description.required' => 'description_required', 'description.min' => 'description_short', 'description.max' => 'description_long',
            'items.required' => 'items_invalid', 'items.min' => 'items_invalid', 'items.*.quantity.min' => 'items_invalid',
            'terms.accepted' => 'terms_required', 'reason_type.required' => 'reason_required',
            'customer_choice.required' => 'choice_required', 'customer_choice.in' => 'choice_required',
            'evidence_count.required' => 'evidence_required', 'evidence_count.min' => 'evidence_required',
        ]);

        $validated['contact_preference'] ??= 'whatsapp';
        $validated['description'] = trim(strip_tags($validated['description']));

        ['refund' => $refund, 'created' => $created] = $refunds->submit($validated, $key, $request->ip(), $request->userAgent());

        // Kontak pemilik baru saja dicocokkan: hanya sesi ini yang boleh menambah bukti.
        $request->session()->put("refund_evidence.{$refund->public_ref}", true);
        // Bukti kepemilikannya sama dengan Cek Pesanan, jadi tamu bisa langsung membuka rincian pengajuannya.
        $request->session()->put("order_access.{$refund->order->public_ref}", true);

        return $this->success('Refund requested.', [
            'refund_number' => $refund->refund_number,
            'order_number' => $refund->order->order_number,
            'public_ref' => $refund->public_ref,
            'order_ref' => $refund->order->public_ref,
            'reason_type' => $refund->reason_type,
            'requested_amount' => $refund->requested_amount,
            'contact_urls' => $this->contactUrls($refund),
        ], $created ? 201 : 200);
    }

    /** Satu foto atau video bukti (D-244), diunggah per berkas supaya yang gagal bisa diulang tanpa mengajukan lagi. */
    public function evidence(Request $request, string $ref, RefundService $refunds, RefundReturnService $returns): JsonResponse
    {
        $refund = $this->owned($request, $ref);

        $request->validate(
            ['file' => ['required', 'file', 'mimetypes:'.implode(',', array_keys(RefundService::EVIDENCE_TYPES)), 'max:'.intdiv(RefundService::evidenceMaxBytes(), 1024)]],
            ['file.mimetypes' => 'evidence_type', 'file.max' => 'evidence_size', 'file.uploaded' => 'evidence_size'],
        );

        $refund = $refunds->addEvidence($refund, $request->file('file'));

        // D-294: resi retur terbit otomatis setelah bukti pertama tersimpan, jadi pengajuan tanpa bukti tidak mendapat resi.
        $labelled = count($refund->evidence_files ?? []) === 1 && $returns->issueAutomatically($refund);

        return $this->success('Evidence uploaded.', ['count' => count($refund->evidence_files ?? []), 'label_created' => $labelled, 'contact_urls' => $this->contactUrls($refund)], 201);
    }

    /** Jalur CS yang dipilih pelanggan di langkah 3; CS memakainya untuk menghubungi balik. */
    public function contact(Request $request, string $ref): JsonResponse
    {
        $validated = $request->validate(['contact_preference' => ['required', Rule::in(['whatsapp', 'email'])]]);
        $this->owned($request, $ref)->update($validated);

        return $this->success('Contact preference saved.');
    }

    /** Hanya sesi yang mengajukan refund ini; selain itu 404. */
    private function owned(Request $request, string $ref): Refund
    {
        abort_unless($request->session()->get("refund_evidence.{$ref}") === true, 404);

        return Refund::where('public_ref', $ref)->firstOrFail();
    }

    /**
     * Isi awal pesan chat CS (D-283) dan tautan email admin, keduanya memuat nomor pesanan (D-292); email null bila belum diisi di Pengaturan.
     *
     * @return array{chat: string, email: string|null}
     */
    private function contactUrls(Refund $refund): array
    {
        $email = (string) Setting::where('key', 'contact.admin_email')->value('value');
        $text = __('store.refundContact', ['order' => $refund->order->order_number], $refund->order->locale === 'en' ? 'en' : 'id');

        return [
            'chat' => $text,
            'email' => $email !== '' ? "mailto:{$email}?subject=".rawurlencode($text) : null,
        ];
    }
}
