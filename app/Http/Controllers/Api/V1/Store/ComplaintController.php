<?php

namespace App\Http\Controllers\Api\V1\Store;

use App\Http\Controllers\Controller;
use App\Models\Refund;
use App\Services\ComplaintService;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Laporan masalah ke CS sebelum refund/retur (D-282), tanpa akun: kepemilikan dibuktikan nomor pesanan dan email atau HP. */
class ComplaintController extends Controller
{
    use ApiResponse;

    public function store(Request $request, ComplaintService $complaints): JsonResponse
    {
        $validated = $request->validate([
            'order_number' => ['required', 'string', 'max:20'],
            'contact' => ['required', 'string', 'max:190'],
            'reason_type' => ['required', Rule::in(Refund::NEW_REASONS)],
            'message' => ['required', 'string', 'min:10', 'max:1000'],
        ], [
            'reason_type.required' => 'reason_required', 'message.required' => 'description_required',
            'message.min' => 'description_short', 'message.max' => 'description_long',
        ]);
        $validated['message'] = trim(strip_tags($validated['message']));

        ['complaint' => $complaint, 'created' => $created] = $complaints->report($validated, $request->ip());

        return $this->success('Complaint received.', $complaint->forCustomer(), $created ? 201 : 200);
    }
}
