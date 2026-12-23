<?php

namespace App\Jobs;

use App\Models\Shipment;
use App\Services\Shipping\DeliveryProofService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Mengambil foto bukti terima kurir dari Biteship (D-234). Kurir sering mengunggah foto beberapa saat setelah status delivered,
 * jadi bila foto belum ada job dicoba lagi (1, 5, lalu 30 menit). Hanya id pengiriman yang masuk antrean.
 */
class FetchDeliveryProof implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 4;

    /** @var list<int> */
    public array $backoff = [60, 300, 1800];

    public function __construct(public readonly int $shipmentId) {}

    public function handle(DeliveryProofService $proofs): void
    {
        $shipment = Shipment::find($this->shipmentId);

        if (! $shipment) {
            return;
        }

        // Galat Biteship tidak dilempar: dengan antrean sync (lokal, tes) galat itu akan ikut menggagalkan webhook.
        try {
            $retry = in_array($proofs->fetch($shipment), ['pending', 'none'], true);
        } catch (RuntimeException|ConnectionException $e) {
            Log::info('Foto bukti kurir belum terambil.', ['shipment' => $shipment->id, 'reason' => $e instanceof ConnectionException ? 'koneksi' : $e->getMessage()]);
            $retry = true;
        }

        if ($retry && $this->attempts() < $this->tries) {
            $this->release($this->backoff[$this->attempts() - 1] ?? 1800);
        }
    }
}
