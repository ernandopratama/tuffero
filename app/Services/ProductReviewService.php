<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductReview;
use App\Models\ProductReviewPhoto;
use App\Models\Refund;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Ulasan produk dari pembeli beserta fotonya. Foto disimpan ulang sebagai WebP lewat ImageService (isi berkas diperiksa, EXIF dan
 * lokasi dibuang, nama acak) dalam dua ukuran. Berkas foto selalu ikut terhapus bersama ulasannya.
 */
class ProductReviewService
{
    public const MAX_PHOTOS = 3;

    /** Aturan unggah foto ulasan; dipakai endpoint ulasan toko. */
    public const PHOTO_RULES = ['file', ImageService::MIMES, 'max:5120', 'dimensions:max_width=6000,max_height=6000'];

    private const FULL_SIDE = 1280;

    private const THUMB_SIDE = 320;

    /** Pengingat dikirim setelah pesanan Selesai selama jendela ini (jam). Batas atas mencegah email massal ke pesanan lama saat rilis. */
    public const REMIND_AFTER_HOURS = 24;

    public const REMIND_UNTIL_DAYS = 7;

    /** Batas menilai sebelum bintang 5 otomatis dibuat (D-241). Batas atas memberi waktu menyusul bila penjadwal sempat mati. */
    public const AUTO_AFTER_DAYS = 3;

    public const AUTO_UNTIL_DAYS = 10;

    public function __construct(private ImageService $images, private CustomerNotifier $notifier) {}

    /**
     * Pengingat memberi ulasan lewat email untuk pesanan yang Selesai 1 sampai 7 hari lalu dan masih punya barang belum dinilai.
     * Sekali per pesanan (CustomerNotifier::reviewReminder memakai kunci unik customer_notifications).
     *
     * @return int jumlah email yang masuk antrean
     */
    public function remindDue(): int
    {
        $sent = 0;

        Order::where('status', Order::COMPLETED)
            ->where('customer_email', '!=', '')
            ->whereHas('histories', fn ($history) => $history->where('status_type', 'order')->where('to_status', Order::COMPLETED)
                ->whereBetween('created_at', [now()->subDays(self::REMIND_UNTIL_DAYS), now()->subHours(self::REMIND_AFTER_HOURS)]))
            ->whereHas('items', fn ($item) => $item->whereDoesntHave('review'))
            ->chunkById(100, function ($orders) use (&$sent) {
                foreach ($orders as $order) {
                    $sent += (int) $this->notifier->reviewReminder($order);
                }
            });

        return $sent;
    }

    /**
     * Bintang 5 otomatis untuk barang yang belum dinilai 3 hari setelah pesanan Selesai (D-241). Barisnya `is_auto` dan tidak tayang:
     * hanya terlihat staf dan pelanggannya sendiri, sampai pelanggan mengirim penilaiannya lewat create(). Dilewati: pesanan yang Selesai
     * sebelum rilis, yang punya refund atau retur selain yang ditolak, dan yang datanya sudah dihapus atas permintaan pelanggan.
     *
     * @return int jumlah penilaian yang dibuat
     */
    public function autoRateDue(): int
    {
        $since = Setting::where('key', 'reviews.auto_since')->value('value');
        if (! $since) {
            return 0;
        }

        $created = 0;

        Order::where('status', Order::COMPLETED)
            ->where('customer_name', '!=', PrivacyService::ERASED_NAME)
            ->whereHas('histories', fn ($history) => $history->where('status_type', 'order')->where('to_status', Order::COMPLETED)
                ->where('created_at', '>=', $since)
                ->whereBetween('created_at', [now()->subDays(self::AUTO_UNTIL_DAYS), now()->subDays(self::AUTO_AFTER_DAYS)]))
            ->whereDoesntHave('refunds', fn ($refund) => $refund->where('status', '!=', Refund::REJECTED))
            ->whereHas('items', fn ($item) => $item->whereDoesntHave('review'))
            ->with(['items' => fn ($item) => $item->whereDoesntHave('review')->with('variant')])
            ->chunkById(100, function ($orders) use (&$created) {
                foreach ($orders as $order) {
                    foreach ($order->items as $item) {
                        if ($item->variant === null) {
                            continue;
                        }
                        // createOrFirst: ulasan pelanggan yang masuk bersamaan menang lewat kunci unik order_item_id.
                        $created += (int) ProductReview::createOrFirst(['order_item_id' => $item->id], [
                            'product_id' => $item->variant->product_id,
                            'author_name' => self::authorName($order->customer_name),
                            'rating' => 5,
                            'is_published' => false,
                            'is_auto' => true,
                        ])->wasRecentlyCreated;
                    }
                }
            });

        return $created;
    }

    /** Nama depan + inisial nama belakang ("Budi Uji" menjadi "Budi U.") supaya identitas pembeli tidak tampil penuh. */
    public static function authorName(string $customerName): string
    {
        [$first, $last] = array_pad(preg_split('/\s+/', trim($customerName), 2), 2, null);

        return mb_substr($last ? $first.' '.mb_strtoupper(mb_substr($last, 0, 1)).'.' : $first, 0, 100);
    }

    /**
     * Simpan ulasan satu barang pesanan. Penilaian otomatis yang belum dikonfirmasi diganti di baris yang sama dan langsung tayang (sekali). Foto diproses sebelum transaksi; bila penyimpanan gagal (termasuk ulasan ganda),
     * berkas yang sudah tertulis dihapus lagi dan galatnya diteruskan.
     *
     * @param  list<UploadedFile>  $photos
     */
    public function create(OrderItem $item, int $productId, string $author, int $rating, ?string $body, array $photos): ProductReview
    {
        $stored = [];

        try {
            foreach (array_slice($photos, 0, self::MAX_PHOTOS) as $position => $file) {
                $stored[] = $this->storePhoto($file, $position);
            }

            return DB::transaction(function () use ($item, $productId, $author, $rating, $body, $stored) {
                $review = ProductReview::where('order_item_id', $item->id)->where('is_auto', true)->lockForUpdate()->first() ?? new ProductReview;
                $review->forceFill([
                    'product_id' => $productId,
                    'order_item_id' => $item->id,
                    'author_name' => $author,
                    'rating' => $rating,
                    'body' => $body,
                    'is_published' => true,
                    'is_auto' => false,
                    'created_at' => now(),
                ])->save();
                foreach ($stored as $row) {
                    $review->photos()->create($row);
                }

                return $review;
            });
        } catch (Throwable $e) {
            $this->deleteFiles(collect($stored)->flatMap(fn (array $row) => [$row['path'], $row['thumb_path']])->all());

            throw $e;
        }
    }

    /** Hapus ulasan oleh Super Admin: baris foto ikut terhapus (FK cascade), berkasnya dihapus setelah transaksi commit. */
    public function delete(ProductReview $review, User $actor): void
    {
        DB::transaction(function () use ($review, $actor) {
            $this->deleteReviews(new Collection([$review]));
            AuditLog::record('product_review.deleted', $review, ['product_id' => $review->product_id, 'photos' => $review->photos->count()], $actor->id);
        });
    }

    /**
     * Hapus ulasan beserta berkas fotonya. Dipanggil di dalam transaksi pemanggil; berkas baru dihapus setelah commit supaya
     * transaksi yang dibatalkan tidak meninggalkan ulasan tanpa foto.
     *
     * @param  Collection<int, ProductReview>  $reviews
     */
    public function deleteReviews(Collection $reviews): void
    {
        if ($reviews->isEmpty()) {
            return;
        }

        $reviews->loadMissing('photos');
        $paths = $reviews->flatMap(fn (ProductReview $review) => $review->photos->flatMap(fn (ProductReviewPhoto $photo) => [$photo->path, $photo->thumb_path]))->all();
        ProductReview::whereKey($reviews->modelKeys())->delete();
        DB::afterCommit(fn () => $this->deleteFiles($paths));
    }

    /** @return array{path: string, thumb_path: string, width: int, height: int, position: int} */
    private function storePhoto(UploadedFile $file, int $position): array
    {
        $full = $this->images->toWebp($file, self::FULL_SIDE, 80);
        $thumb = $this->images->toWebp($file, self::THUMB_SIDE, 75);
        $size = getimagesizefromstring($full) ?: [0, 0];

        $path = ImageService::randomPath('reviews', 'webp');
        $thumbPath = ImageService::randomPath('reviews', 'webp');
        Storage::disk('public')->put($path, $full);
        Storage::disk('public')->put($thumbPath, $thumb);

        return ['path' => $path, 'thumb_path' => $thumbPath, 'width' => (int) $size[0], 'height' => (int) $size[1], 'position' => $position];
    }

    /** @param  list<string>  $paths */
    private function deleteFiles(array $paths): void
    {
        if ($paths !== []) {
            rescue(fn () => Storage::disk('public')->delete($paths), report: false);
        }
    }
}
