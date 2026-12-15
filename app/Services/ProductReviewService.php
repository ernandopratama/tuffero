<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductReview;
use App\Models\ProductReviewPhoto;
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
     * Simpan ulasan satu barang pesanan. Foto diproses sebelum transaksi; bila penyimpanan gagal (termasuk ulasan ganda),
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
                $review = ProductReview::create([
                    'product_id' => $productId,
                    'order_item_id' => $item->id,
                    'author_name' => mb_substr($author, 0, 100),
                    'rating' => $rating,
                    'body' => $body,
                ]);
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
