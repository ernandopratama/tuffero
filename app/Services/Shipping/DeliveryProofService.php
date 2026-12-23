<?php

namespace App\Services\Shipping;

use App\Models\Shipment;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Foto bukti terima dari kurir (D-234). Webhook Biteship tidak membawa foto, jadi setelah paket delivered order dibaca lagi
 * (GET /v1/orders/{id}) dan gambar bertipe `proof_of_delivery` di riwayat kurir disalin ke disk privat `local`.
 * Hanya https dari host di BITESHIP_PROOF_HOSTS, pengalihan hanya ke host yang sama-sama diizinkan, dengan batas ukuran; gambar digambar ulang menjadi WebP
 * supaya EXIF (termasuk GPS) dan muatan tersembunyi terbuang. Hanya staf pemegang orders.view yang bisa membukanya.
 */
class DeliveryProofService
{
    public const MAX_BYTES = 5 * 1024 * 1024;

    private const MAX_PHOTOS = 4;

    /**
     * pending = Biteship belum punya foto (job mencoba lagi); none = ada tautan tetapi tidak satu pun bisa disimpan.
     *
     * @return 'stored'|'pending'|'none'|'skipped'
     *
     * @throws RuntimeException|ConnectionException Biteship gagal dihubungi; job mencoba lagi.
     */
    public function fetch(Shipment $shipment): string
    {
        if ($shipment->provider !== 'biteship' || $shipment->status !== 'delivered' || ! $shipment->provider_order_id || $shipment->delivery_proofs) {
            return 'skipped';
        }

        $response = Http::baseUrl((string) config('services.biteship.base_url'))
            ->withHeaders(['Authorization' => (string) config('services.biteship.key')])
            ->acceptJson()
            ->timeout(20)
            ->connectTimeout(5)
            ->get('/v1/orders/'.rawurlencode((string) $shipment->provider_order_id));

        if (! $response->successful() || $response->json('success') === false) {
            throw new RuntimeException('Biteship order tidak terbaca ('.$response->status().')');
        }

        $urls = collect($response->json('courier.history', []))
            ->flatMap(fn ($event) => is_array($event) ? (array) ($event['images'] ?? []) : [])
            ->filter(fn ($group) => is_array($group) && ($group['type'] ?? null) === 'proof_of_delivery')
            ->flatMap(fn (array $group) => (array) ($group['images_urls'] ?? []))
            ->filter(fn ($url) => is_string($url))
            ->unique()
            ->take(self::MAX_PHOTOS)
            ->values();

        if ($urls->isEmpty()) {
            return 'pending';
        }

        $paths = [];
        foreach ($urls as $url) {
            try {
                $webp = $this->normalize($this->download($url));
            } catch (RuntimeException|ConnectionException $e) {
                // Tanpa URL lengkap di log (berisi token gambar kurir): cukup host dan alasan.
                Log::warning('Foto bukti kurir dilewati.', ['shipment' => $shipment->id, 'host' => parse_url($url, PHP_URL_HOST), 'reason' => $e instanceof ConnectionException ? 'koneksi' : $e->getMessage()]);

                continue;
            }

            // Nama acak 160 bit, satu folder per pengiriman supaya mudah dibersihkan.
            $path = "delivery-proofs/{$shipment->id}/".bin2hex(random_bytes(20)).'.webp';
            Storage::disk('local')->put($path, $webp);
            $paths[] = $path;
        }

        if ($paths === []) {
            return 'none';
        }

        $saved = DB::transaction(function () use ($shipment, $paths) {
            $locked = Shipment::whereKey($shipment->id)->lockForUpdate()->firstOrFail();

            if ($locked->delivery_proofs) {
                return false;
            }

            $locked->forceFill(['delivery_proofs' => $paths])->save();

            return true;
        });

        // Job lain sudah menyimpan lebih dulu: berkas salinan kedua dibuang.
        if (! $saved) {
            Storage::disk('local')->delete($paths);

            return 'skipped';
        }

        return 'stored';
    }

    /** Mengosongkan kolom dan menghapus berkasnya (permintaan hapus data pelanggan). Berkas baru dihapus setelah transaksi selesai. */
    public function forget(Shipment $shipment): void
    {
        $paths = (array) $shipment->delivery_proofs;

        if ($paths === []) {
            return;
        }

        $shipment->forceFill(['delivery_proofs' => null])->save();
        DB::afterCommit(fn () => rescue(fn () => Storage::disk('local')->delete($paths), report: false));
    }

    private function download(string $url): string
    {
        $hosts = array_filter(array_map('trim', explode(',', (string) config('services.biteship.proof_hosts'))));

        // J&T mengalihkan tautan foto ke host berkasnya: pengalihan diikuti manual supaya tiap tujuan diperiksa.
        for ($hop = 0; ; $hop++) {
            $parts = parse_url($url);

            if (($parts['scheme'] ?? '') !== 'https' || ! in_array($parts['host'] ?? '', $hosts, true) || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
                throw new RuntimeException('Host gambar tidak diizinkan');
            }

            $response = Http::timeout(10)->connectTimeout(5)->withoutRedirecting()->withOptions(['stream' => true])->get($url);

            if (! $response->redirect() || $hop >= 2) {
                break;
            }

            $url = (string) UriResolver::resolve(new Uri($url), new Uri($response->header('Location')));
        }

        if (! $response->successful() || (int) $response->header('Content-Length') > self::MAX_BYTES) {
            throw new RuntimeException('Gambar tidak tersedia atau terlalu besar');
        }

        $body = $response->toPsrResponse()->getBody();
        $data = '';
        while (! $body->eof() && strlen($data) <= self::MAX_BYTES) {
            $data .= $body->read(65536);
        }

        if ($data === '' || strlen($data) > self::MAX_BYTES) {
            throw new RuntimeException('Gambar kosong atau terlalu besar');
        }

        return $data;
    }

    /** Memeriksa lalu menggambar ulang menjadi WebP (sisi terpanjang 1600 px). */
    private function normalize(string $binary): string
    {
        $info = @getimagesizefromstring($binary);
        if (! $info || ! in_array($info['mime'], ['image/jpeg', 'image/png', 'image/webp'], true)) {
            throw new RuntimeException('Bukan gambar JPEG, PNG, atau WebP');
        }

        [$width, $height] = $info;
        if ($width < 50 || $height < 50 || $width > 8000 || $height > 8000) {
            throw new RuntimeException('Dimensi gambar di luar batas');
        }

        $source = @imagecreatefromstring($binary);
        if (! $source) {
            throw new RuntimeException('Gambar tidak dapat dibaca');
        }

        $scale = min(1, 1600 / max($width, $height));
        $w = max(1, (int) round($width * $scale));
        $h = max(1, (int) round($height * $scale));
        $canvas = imagecreatetruecolor($w, $h);
        imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $w, $h, $width, $height);

        ob_start();
        imagewebp($canvas, null, 82);
        $webp = (string) ob_get_clean();

        if ($webp === '') {
            throw new RuntimeException('Gambar gagal diubah');
        }

        return $webp;
    }
}
