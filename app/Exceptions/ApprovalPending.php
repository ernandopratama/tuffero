<?php

namespace App\Exceptions;

use App\Models\ApprovalRequest;
use Exception;
use Illuminate\Http\JsonResponse;

/**
 * D-186: perubahan ditahan menunggu persetujuan. Dijawab 202 (diterima, belum dijalankan); frontend admin menampilkan pesannya.
 */
class ApprovalPending extends Exception
{
    public function __construct(public readonly ApprovalRequest $approval)
    {
        parent::__construct('Perubahan ini butuh persetujuan Pemilik atau Super Admin lain. Permintaan sudah dikirim ke menu Persetujuan.');
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => $this->getMessage(),
            'data' => ['approval_pending' => true, 'approval' => ['id' => $this->approval->public_id, 'summary' => $this->approval->summary]],
        ], 202);
    }
}
