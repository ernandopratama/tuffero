<?php

namespace App\Services;

use App\Models\AkcProfile;
use App\Models\AkcStory;
use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\StaffEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Alur cerita @alurkisahcerita (D-188): draft → in_review → approved atau rejected → posted. Tidak ada posting otomatis.
 * Setiap perpindahan memeriksa status terkini dengan kunci baris, seperti MarketingDraftService.
 */
class AkcStoryService
{
    public function __construct(private StaffNotifier $notifier) {}

    /** Perpindahan oleh Admin AKC (`akc.manage`): aksi => [status asal, status tujuan]. */
    public const MOVES = [
        'submit' => [[AkcStory::DRAFT, AkcStory::REJECTED], AkcStory::IN_REVIEW],
        'withdraw' => [[AkcStory::IN_REVIEW], AkcStory::DRAFT],
        'post' => [[AkcStory::APPROVED], AkcStory::POSTED],
    ];

    /** @param array<string, mixed> $data */
    public function create(array $data, User $actor): AkcStory
    {
        return DB::transaction(function () use ($data, $actor) {
            $story = new AkcStory(self::clean($data));
            // Nomor tertinggi dikunci supaya dua cerita baru bersamaan tidak mendapat nomor yang sama (indeks unik sebagai pengaman).
            $number = (int) AkcStory::withTrashed()->orderByDesc('number')->lockForUpdate()->value('number') + 1;
            $story->forceFill(['number' => $number, 'status' => AkcStory::DRAFT, 'created_by_user_id' => $actor->id])->save();
            AuditLog::record('akc_story.created', $story, ['title' => $story->title, 'format' => $story->format], $actor->id);

            return $story->refresh();
        });
    }

    /** @param array<string, mixed> $data */
    public function update(AkcStory $story, array $data, User $actor): AkcStory
    {
        return DB::transaction(function () use ($story, $data, $actor) {
            $story = $this->lock($story, AkcStory::EDITABLE, 'Cerita yang sedang ditinjau atau sudah disetujui tidak bisa diubah. Tarik kembali dulu.');
            // Cerita ditolak kembali menjadi draf saat disunting; alasan penolakan tetap tampil sampai diajukan lagi.
            if ($story->status === AkcStory::REJECTED) {
                $story->forceFill(['status' => AkcStory::DRAFT]);
            }
            AuditLog::saveWithAudit($story, self::clean($data), 'akc_story.updated', $actor);

            return $story->refresh();
        });
    }

    public function move(AkcStory $story, string $action, User $actor): AkcStory
    {
        [$from, $to] = self::MOVES[$action];

        return DB::transaction(function () use ($story, $action, $from, $to, $actor) {
            $story = $this->lock($story, $from, 'Status cerita sudah berubah. Muat ulang halaman.');

            $fields = ['status' => $to];
            if ($action === 'submit') {
                $fields += ['submitted_at' => now(), 'reviewed_by_user_id' => null, 'reviewed_at' => null, 'review_note' => null];
            }
            if ($action === 'post') {
                $fields += ['posted_at' => now()];
            }

            $story->forceFill($fields)->save();
            AuditLog::record("akc_story.{$action}", $story, ['from' => $from, 'to' => $to], $actor->id);

            if ($action === 'submit') {
                $this->notifier->toRoles(['owner'], new StaffEvent('akc_story_submitted', 'akc', $story->title, 'Cerita Alur Kisah Cerita menunggu keputusan Anda', $story->title), $actor);
            }

            return $story->refresh();
        });
    }

    /** Keputusan Pemilik atau Super Admin (`akc.approve`). */
    public function decide(AkcStory $story, bool $approve, ?string $note, User $actor): AkcStory
    {
        return DB::transaction(function () use ($story, $approve, $note, $actor) {
            $story = $this->lock($story, [AkcStory::IN_REVIEW], 'Cerita ini tidak sedang menunggu keputusan. Muat ulang halaman.');

            $story->forceFill(['status' => $approve ? AkcStory::APPROVED : AkcStory::REJECTED, 'reviewed_by_user_id' => $actor->id, 'reviewed_at' => now(), 'review_note' => $note])->save();
            AuditLog::record($approve ? 'akc_story.approved' : 'akc_story.rejected', $story, ['note' => $note], $actor->id);

            $this->notifier->toRoles(['admin-akc'], new StaffEvent('akc_story_decided', 'akc', $story->title, ($approve ? 'Cerita disetujui: ' : 'Cerita ditolak: ').$story->title, (string) $note), $actor);

            return $story->refresh();
        });
    }

    public function delete(AkcStory $story, User $actor): void
    {
        DB::transaction(function () use ($story, $actor) {
            $story = $this->lock($story, AkcStory::EDITABLE, 'Hanya cerita yang belum diajukan atau yang ditolak bisa dihapus.');
            AuditLog::record('akc_story.deleted', $story, ['title' => $story->title], $actor->id);
            $story->delete();
        });
    }

    /** @param array<string, mixed> $data */
    public function saveProfile(array $data, User $actor): AkcProfile
    {
        return DB::transaction(function () use ($data, $actor) {
            $profile = AkcProfile::query()->orderBy('id')->lockForUpdate()->first() ?? new AkcProfile;
            $profile->forceFill(['updated_by_user_id' => $actor->id]);
            AuditLog::saveWithAudit($profile, $data, 'akc_profile.updated', $actor);

            return $profile->refresh();
        });
    }

    /**
     * Slide hanya untuk carousel; baris kosong dibuang.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function clean(array $data): array
    {
        if (array_key_exists('slides', $data) || array_key_exists('format', $data)) {
            $slides = array_values(array_filter(array_map('trim', $data['slides'] ?? []), fn (string $slide) => $slide !== ''));
            $data['slides'] = ($data['format'] ?? null) === 'carousel' && $slides ? $slides : null;
        }

        return $data;
    }

    /** @param list<string> $allowed */
    private function lock(AkcStory $story, array $allowed, string $message): AkcStory
    {
        $story = AkcStory::lockForUpdate()->findOrFail($story->id);
        if (! in_array($story->status, $allowed, true)) {
            throw ValidationException::withMessages(['status' => $message]);
        }

        return $story;
    }
}
