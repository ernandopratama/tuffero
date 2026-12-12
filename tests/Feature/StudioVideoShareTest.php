<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\StaffEvent;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * D-183: daftar Studio Video hanya milik sendiri + yang dibagikan (Super Admin melihat semua, bisa filter per akun dan urut),
 * bagikan per video atau semua video dengan hak lihat atau edit; hapus dan mengatur bagikan hanya pembuat atau Super Admin.
 */
class StudioVideoShareTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/admin/studio-videos';

    private const FORM = ['title' => 'Video', 'prompt' => 'Jelaskan cara kerja roket dengan animasi sederhana.', 'video_tool' => 'lemo', 'video_style' => 'caption-news', 'narration' => false, 'platform' => 'tiktok'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        Storage::fake('local');
        Queue::fake();
    }

    private function staff(string $role, string $name = 'Staf'): User
    {
        $user = User::factory()->create(['name' => $name, 'mfa_totp_confirmed_at' => now()]);
        $user->assignRole($role);

        return $user;
    }

    private function create(User $user, string $title): string
    {
        return $this->actingAs($user)->postJson(self::URL, [...self::FORM, 'title' => $title])->assertCreated()->json('data.item.id');
    }

    private function titles(User $user, array $query = []): array
    {
        return array_column($this->actingAs($user)->getJson(self::URL.'?'.http_build_query($query))->assertOk()->json('data.items'), 'title');
    }

    public function test_each_account_sees_only_its_own_videos_and_super_admin_sees_all_with_filter_and_sort(): void
    {
        $ani = $this->staff('owner', 'Ani');
        $budi = $this->staff('owner', 'Budi');
        $super = $this->staff('super-admin', 'Super');
        $this->create($ani, 'A1');
        $this->create($budi, 'B1');
        $this->create($ani, 'A2');

        $this->assertSame(['A2', 'A1'], $this->titles($ani));
        $this->assertSame(['B1'], $this->titles($budi));
        $this->assertSame(['A2', 'B1', 'A1'], $this->titles($super));
        $this->assertSame(['A1', 'B1', 'A2'], $this->titles($super, ['sort' => 'oldest']));
        $this->assertSame(['A2', 'A1'], $this->titles($super, ['owner' => $ani->public_id]));
        $this->actingAs($super)->getJson(self::URL)->assertJsonCount(2, 'data.owners');

        // Video orang lain tidak bisa dibuka lewat alamatnya.
        $b1 = $this->actingAs($budi)->getJson(self::URL)->json('data.items.0.id');
        $this->actingAs($ani)->getJson(self::URL."/{$b1}")->assertForbidden();
        $this->actingAs($super)->getJson(self::URL."/{$b1}")->assertOk()->assertJsonPath('data.item.access', 'owner');
    }

    public function test_share_one_video_as_view_then_edit_but_never_delete_or_reshare(): void
    {
        $ani = $this->staff('owner', 'Ani');
        // D-210: Marketing kini membuka Studio untuk video brand, jadi contoh penerima bagikan memakai Customer Service.
        $mar = $this->staff('customer-service', 'Mar');
        $a1 = $this->create($ani, 'A1');
        $this->create($ani, 'A2');

        // Sebelum dibagikan: Customer Service tidak punya Studio Video.
        $this->actingAs($mar)->getJson(self::URL)->assertForbidden();
        $this->actingAs($mar)->getJson('/api/v1/auth/user')->assertJsonMissing(['studio.shared']);

        $this->actingAs($ani)->getJson(self::URL.'/share-targets')->assertOk()->assertJsonFragment(['id' => $mar->public_id]);
        $this->actingAs($ani)->postJson(self::URL.'/shares', ['user' => $mar->public_id, 'can_edit' => false, 'studio' => $a1])->assertCreated();
        $this->assertTrue(AuditLog::where('action', 'studio_video.shared')->exists());

        $this->assertSame(['A1'], $this->titles($mar));
        $this->actingAs($mar)->getJson(self::URL)->assertJsonPath('data.items.0.access', 'view')->assertJsonPath('data.can_create', false);
        $this->actingAs($mar)->getJson('/api/v1/auth/user')->assertJsonFragment(['studio.shared']);
        $this->actingAs($mar)->getJson(self::URL."/{$a1}")->assertOk()->assertJsonPath('data.shares', null);
        $this->actingAs($mar)->patchJson(self::URL."/{$a1}", [...self::FORM, 'title' => 'Diubah'])->assertForbidden();
        $this->actingAs($mar)->postJson(self::URL."/{$a1}/video/start")->assertForbidden();
        $this->actingAs($mar)->postJson(self::URL, self::FORM)->assertForbidden();

        // Ubah ke edit: kirim ulang ke user yang sama, bukan baris baru.
        $this->actingAs($ani)->postJson(self::URL.'/shares', ['user' => $mar->public_id, 'can_edit' => true, 'studio' => $a1])->assertCreated();
        $shares = $this->actingAs($ani)->getJson(self::URL."/{$a1}")->assertJsonCount(1, 'data.shares')->json('data.shares');
        $this->actingAs($mar)->patchJson(self::URL."/{$a1}", [...self::FORM, 'title' => 'Diubah'])->assertOk();
        $this->actingAs($mar)->deleteJson(self::URL."/{$a1}")->assertForbidden();
        $this->actingAs($mar)->postJson(self::URL.'/shares', ['user' => $ani->public_id, 'can_edit' => true, 'studio' => $a1])->assertForbidden();
        $this->actingAs($mar)->deleteJson(self::URL."/shares/{$shares[0]['id']}")->assertNotFound();

        // Pembuat mencabut bagikan: akses hilang.
        $this->actingAs($ani)->deleteJson(self::URL."/shares/{$shares[0]['id']}")->assertOk();
        $this->actingAs($mar)->getJson(self::URL)->assertForbidden();
    }

    public function test_share_all_my_videos_includes_videos_created_later(): void
    {
        $ani = $this->staff('owner', 'Ani');
        $budi = $this->staff('owner', 'Budi');
        $cs = $this->staff('customer-service', 'Cici');
        $this->create($ani, 'A1');
        $this->create($budi, 'B1');

        $this->actingAs($ani)->postJson(self::URL.'/shares', ['user' => $cs->public_id, 'can_edit' => false])->assertCreated();
        $this->actingAs($cs)->postJson(self::URL.'/shares', ['user' => $budi->public_id, 'can_edit' => false])->assertForbidden();
        $this->create($ani, 'A2');

        $this->assertSame(['A2', 'A1'], $this->titles($cs));
        $this->actingAs($ani)->getJson(self::URL.'/shares')->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.scope', 'semua');
        $this->actingAs($cs)->getJson(self::URL)->assertJsonPath('data.items.0.access', 'view');
    }

    public function test_recipient_is_notified_on_new_share_and_on_access_change_only(): void
    {
        Notification::fake();
        $ani = $this->staff('owner', 'Ani');
        $mar = $this->staff('marketing', 'Mar');
        $a1 = $this->create($ani, 'Roket');
        $share = fn (bool $edit) => $this->actingAs($ani)->postJson(self::URL.'/shares', ['user' => $mar->public_id, 'can_edit' => $edit, 'studio' => $a1])->assertCreated();

        $share(false);
        Notification::assertSentTo($mar, StaffEvent::class, fn (StaffEvent $e) => $e->event() === 'studio_video_shared'
            && str_contains($e->toArray($mar)['title'], 'Ani membagikan video "Roket"') && str_contains($e->toArray($mar)['title'], 'Lihat'));
        Notification::assertNotSentTo($ani, StaffEvent::class);

        $share(false); // kirim ulang tanpa perubahan: tidak ada notifikasi baru
        Notification::assertSentToTimes($mar, StaffEvent::class, 1);

        $share(true);
        Notification::assertSentToTimes($mar, StaffEvent::class, 2);

        // Pencabutan akses juga diberitahukan.
        $id = $this->actingAs($ani)->getJson(self::URL."/{$a1}")->json('data.shares.0.id');
        $this->actingAs($ani)->deleteJson(self::URL."/shares/{$id}")->assertOk();
        Notification::assertSentTo($mar, StaffEvent::class, fn (StaffEvent $e) => str_contains($e->toArray($mar)['title'], 'Ani mencabut akses Anda ke video "Roket"'));
        Notification::assertSentToTimes($mar, StaffEvent::class, 3);

        // Penerima yang mematikan notifikasi ini tidak dikirimi.
        $mar->forceFill(['notification_muted' => ['studio_video_shared']])->save();
        $share(false);
        Notification::assertSentToTimes($mar, StaffEvent::class, 3);
    }

    public function test_revoke_note_mentions_remaining_access_from_the_other_share(): void
    {
        Notification::fake();
        $ani = $this->staff('owner', 'Ani');
        $mar = $this->staff('marketing', 'Mar');
        $a1 = $this->create($ani, 'Roket');
        $this->actingAs($ani)->postJson(self::URL.'/shares', ['user' => $mar->public_id, 'can_edit' => false, 'studio' => $a1])->assertCreated();
        $this->actingAs($ani)->postJson(self::URL.'/shares', ['user' => $mar->public_id, 'can_edit' => true])->assertCreated();
        $excerpt = fn () => Notification::sent($mar, StaffEvent::class)->last()->toArray($mar)['excerpt'];

        // Cabut bagikan satu video: masih terlihat lewat bagikan semua video.
        $video = collect($this->actingAs($ani)->getJson(self::URL."/{$a1}")->json('data.shares'))->firstWhere('scope', 'video');
        $this->actingAs($ani)->deleteJson(self::URL."/shares/{$video['id']}")->assertOk();
        $this->assertStringContainsString('masih bisa Anda buka lewat bagikan semua video (hak Edit)', $excerpt());
        $this->assertSame(['Roket'], $this->titles($mar));

        // Bagikan satu video lagi, lalu cabut bagikan semua video: satu video tetap terlihat.
        $this->actingAs($ani)->postJson(self::URL.'/shares', ['user' => $mar->public_id, 'can_edit' => false, 'studio' => $a1])->assertCreated();
        $all = $this->actingAs($ani)->getJson(self::URL.'/shares')->json('data.items.0.id');
        $this->actingAs($ani)->deleteJson(self::URL."/shares/{$all}")->assertOk();
        $this->assertStringContainsString('1 video yang dibagikan satu per satu tetap terlihat', $excerpt());
    }
}
