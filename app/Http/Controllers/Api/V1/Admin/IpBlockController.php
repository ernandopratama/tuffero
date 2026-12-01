<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\IpBlock;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Blokir IP (D-185): hanya Super Admin (`security.ip_block`). Berlaku untuk login, checkout, dan kode WhatsApp; dicatat di Audit Log.
 */
class IpBlockController extends Controller
{
    use ApiResponse;

    private const DURATIONS = ['1' => 1, '7' => 7, '30' => 30, 'permanent' => null];

    public function index(): JsonResponse
    {
        return $this->success('IP blocks retrieved.', ['items' => IpBlock::active()->with('creator:id,name')->latest()->get()->map(fn (IpBlock $b) => $this->row($b))]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ip' => ['required', 'ip'],
            'reason' => ['required', 'string', 'min:3', 'max:255'],
            'duration' => ['required', 'in:'.implode(',', array_keys(self::DURATIONS))],
        ]);

        if ($data['ip'] === $request->ip()) {
            throw ValidationException::withMessages(['ip' => 'Ini IP yang sedang Anda pakai. Blokir dibatalkan supaya Anda tidak terkunci.']);
        }

        $days = self::DURATIONS[$data['duration']];
        $block = DB::transaction(function () use ($data, $days, $request) {
            $block = IpBlock::updateOrCreate(['ip' => $data['ip']], [
                'reason' => $data['reason'],
                'expires_at' => $days ? now()->addDays($days) : null,
                'created_by_user_id' => $request->user()->id,
            ]);
            AuditLog::record('ip.blocked', $block, ['ip' => $block->ip, 'reason' => $block->reason, 'expires_at' => $block->expires_at?->toIso8601String()], $request->user()->id);

            return $block;
        });
        IpBlock::forgetCache();

        return $this->success('IP blocked.', $this->row($block->load('creator:id,name')), 201);
    }

    public function destroy(Request $request, IpBlock $ipBlock): JsonResponse
    {
        DB::transaction(function () use ($ipBlock, $request) {
            AuditLog::record('ip.unblocked', $ipBlock, ['ip' => $ipBlock->ip], $request->user()->id);
            $ipBlock->delete();
        });
        IpBlock::forgetCache();

        return $this->success('IP unblocked.');
    }

    /** @return array<string, mixed> */
    private function row(IpBlock $block): array
    {
        return [
            'id' => $block->id,
            'ip' => $block->ip,
            'reason' => $block->reason,
            'expires_at' => $block->expires_at?->toIso8601String(),
            'created_by' => $block->creator?->name,
            'created_at' => $block->created_at?->toIso8601String(),
        ];
    }
}
