<?php

namespace Tests\Feature;

use App\Models\StudioVideo;
use App\Models\StudioVideoShare;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * D-188 tahap 4: ruang kerja Studio Video. Video AKC terlihat oleh tim AKC, Pemilik, dan Super Admin; akun yang hanya Admin AKC
 * tidak pernah melihat video Tuffero, walau dibagikan; video AKC tidak dibagikan.
 */
class AkcStudioVideoTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/admin/studio-videos';

    private const FORM = ['title' => 'Mercusuar', 'prompt' => 'Cerita misteri penjaga mercusuar dalam 30 detik.', 'video_tool' => 'lemo', 'video_style' => 'caption-news', 'narration' => true, 'narration_language' => 'id', 'platform' => 'instagram'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        Storage::fake('local');
        Queue::fake();
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create(['mfa_totp_confirmed_at' => now()]);
        $user->assignRole($role);

        return $user;
    }

    private function create(User $user, array $extra = []): string
    {
        return $this->actingAs($user)->postJson(self::URL, [...self::FORM, ...$extra])->assertCreated()->json('data.item.id');
    }

    /** @return list<string> */
    private function listed(User $user, array $query = []): array
    {
        return $this->actingAs($user)->getJson(self::URL.'?'.http_build_query($query))->assertOk()->json('data.items.*.id');
    }

    public function test_workspace_follows_the_creator_permissions(): void
    {
        $akc = $this->staff('admin-akc');
        $owner = $this->staff('owner');

        $id = $this->create($akc);
        $this->assertSame(StudioVideo::AKC, StudioVideo::where('public_id', $id)->value('workspace'));
        $this->actingAs($akc)->postJson(self::URL, [...self::FORM, 'workspace' => 'tuffero'])->assertForbidden();

        $tufferoId = $this->create($owner);
        $this->assertSame(StudioVideo::TUFFERO, StudioVideo::where('public_id', $tufferoId)->value('workspace'));
        // D-196: Pemilik boleh membuat video AKC; tanpa pilihan ruang tetap masuk Tuffero.
        $this->assertSame(StudioVideo::AKC, StudioVideo::where('public_id', $this->create($owner, ['workspace' => 'akc']))->value('workspace'));

        $this->create($this->staff('super-admin'), ['workspace' => 'akc']);
        // D-210: Marketing hanya membuat video brand di ruang Tuffero, tidak di AKC.
        $this->actingAs($this->staff('marketing'))->postJson(self::URL, [...self::FORM, 'workspace' => 'akc'])->assertForbidden();
    }

    /** Rekaman staf hanya untuk ruang Tuffero (pemilik 18 Des 2026), saat membuat maupun mengubah video AKC. */
    public function test_staff_recording_tool_is_tuffero_only(): void
    {
        config(['marketing.studio_tools.staff.enabled' => true]);
        $akc = $this->staff('admin-akc');
        $staffTool = ['video_tool' => 'staff', 'video_style' => null];
        $this->actingAs($akc)->postJson(self::URL, [...self::FORM, ...$staffTool])->assertUnprocessable()->assertJsonValidationErrors('video_tool');
        $id = $this->create($akc);
        $this->actingAs($akc)->patchJson(self::URL."/{$id}", [...self::FORM, ...$staffTool])->assertUnprocessable()->assertJsonValidationErrors('video_tool');

        $owner = $this->staff('owner');
        $this->actingAs($owner)->postJson(self::URL, [...self::FORM, ...$staffTool, 'workspace' => 'akc'])->assertUnprocessable();
        $this->create($owner, $staffTool);
    }

    public function test_admin_akc_never_sees_tuffero_videos_even_when_shared(): void
    {
        $owner = $this->staff('owner');
        $akc = $this->staff('admin-akc');
        $tufferoId = $this->create($owner);
        $akcId = $this->create($akc);

        // Bagikan lama yang menunjuk ke akun AKC (dibuat langsung, karena API menolaknya) tetap tidak membuka video Tuffero.
        StudioVideoShare::create(['owner_user_id' => $owner->id, 'studio_video_id' => null, 'user_id' => $akc->id, 'can_edit' => true]);

        $this->assertSame([$akcId], $this->listed($akc));
        $this->actingAs($akc)->getJson(self::URL."/{$tufferoId}")->assertForbidden();
        $this->actingAs($akc)->patchJson(self::URL."/{$tufferoId}", self::FORM)->assertForbidden();

        // Pemilik dan Super Admin melihat keduanya; filter ruang bekerja.
        $this->assertEqualsCanonicalizing([$tufferoId, $akcId], $this->listed($owner));
        $this->assertSame([$akcId], $this->listed($owner, ['workspace' => 'akc']));
        $this->assertEqualsCanonicalizing([$tufferoId, $akcId], $this->listed($this->staff('super-admin')));

        // Role Tuffero lain tanpa izin AKC tidak melihat video AKC.
        $marketing = $this->staff('marketing');
        StudioVideoShare::create(['owner_user_id' => $owner->id, 'studio_video_id' => null, 'user_id' => $marketing->id, 'can_edit' => false]);
        $this->assertSame([$tufferoId], $this->listed($marketing));
        $this->actingAs($marketing)->getJson(self::URL."/{$akcId}")->assertForbidden();
    }

    public function test_akc_team_levels_and_no_sharing(): void
    {
        $author = $this->staff('admin-akc');
        $teammate = $this->staff('admin-akc');
        $owner = $this->staff('owner');
        $id = $this->create($author);

        $this->actingAs($teammate)->getJson(self::URL."/{$id}")->assertOk()->assertJsonPath('data.item.access', 'edit')->assertJsonPath('data.shares', null);
        $this->actingAs($teammate)->patchJson(self::URL."/{$id}", [...self::FORM, 'title' => 'Mercusuar 2'])->assertOk();
        $this->actingAs($teammate)->deleteJson(self::URL."/{$id}")->assertForbidden();
        // D-196: Pemilik memegang akc.manage, jadi setara rekan tim AKC (edit, tidak menghapus).
        $this->actingAs($owner)->getJson(self::URL."/{$id}")->assertOk()->assertJsonPath('data.item.access', 'edit');
        $this->actingAs($owner)->deleteJson(self::URL."/{$id}")->assertForbidden();

        $this->actingAs($author)->postJson(self::URL.'/shares', ['user' => $owner->public_id, 'can_edit' => false, 'studio' => $id])->assertUnprocessable()->assertJsonValidationErrors('studio');
        $this->actingAs($author)->deleteJson(self::URL."/{$id}")->assertOk();
    }

    public function test_tuffero_videos_cannot_be_shared_to_admin_akc(): void
    {
        $owner = $this->staff('owner');
        $akc = $this->staff('admin-akc');
        $id = $this->create($owner);

        $targets = $this->actingAs($owner)->getJson(self::URL.'/share-targets')->assertOk()->json('data.items.*.id');
        $this->assertNotContains($akc->public_id, $targets);
        $this->actingAs($akc)->getJson(self::URL.'/share-targets')->assertForbidden();
        $this->actingAs($owner)->postJson(self::URL.'/shares', ['user' => $akc->public_id, 'can_edit' => true, 'studio' => $id])->assertUnprocessable()->assertJsonValidationErrors('user');
        $this->actingAs($owner)->postJson(self::URL.'/shares', ['user' => $akc->public_id, 'can_edit' => true])->assertUnprocessable();
        $this->assertDatabaseCount('studio_video_shares', 0);
    }

    public function test_worker_payload_marks_the_workspace(): void
    {
        config(['services.video_worker.token' => 'token-pekerja-video-uji-yang-panjangnya-lebih-dari-32']);
        $worker = ['Authorization' => 'Bearer token-pekerja-video-uji-yang-panjangnya-lebih-dari-32', 'Accept' => 'application/json'];
        $owner = $this->staff('owner');

        // Pekerja laptop memisahkan aturan video AKC dari Tuffero lewat penanda ini, bukan dari isi prompt.
        foreach (['akc' => StudioVideo::AKC, 'tuffero' => StudioVideo::TUFFERO] as $workspace => $expected) {
            $id = $this->create($owner, ['workspace' => $workspace]);
            $this->actingAs($owner)->postJson(self::URL."/{$id}/video/start")->assertCreated();
            $this->postJson('/api/v1/integrations/video-worker/jobs/claim', [], $worker)->assertOk()
                ->assertJsonPath('data.subject', 'studio')->assertJsonPath('data.workspace', $expected)->assertJsonPath('data.brand', false);
        }
    }

    /** D-205: logo MLT NEWS bawaan menyala, bisa dimatikan, dan tidak pernah dikirim untuk video Tuffero. */
    public function test_mlt_logo_only_reaches_the_worker_for_akc(): void
    {
        config(['services.video_worker.token' => 'token-pekerja-video-uji-yang-panjangnya-lebih-dari-32']);
        $worker = ['Authorization' => 'Bearer token-pekerja-video-uji-yang-panjangnya-lebih-dari-32', 'Accept' => 'application/json'];
        $owner = $this->staff('owner');

        $cases = [
            [['workspace' => 'akc'], true],
            [['workspace' => 'akc', 'mlt_logo' => false], false],
            [['workspace' => 'tuffero', 'mlt_logo' => true], false],
        ];
        foreach ($cases as [$extra, $expected]) {
            $id = $this->create($owner, $extra);
            $this->actingAs($owner)->getJson(self::URL."/{$id}")->assertOk()->assertJsonPath('data.item.mlt_logo', $extra['mlt_logo'] ?? true);
            $this->actingAs($owner)->postJson(self::URL."/{$id}/video/start")->assertCreated();
            $this->postJson('/api/v1/integrations/video-worker/jobs/claim', [], $worker)->assertOk()->assertJsonPath('data.draft.mlt_logo', $expected);
        }

        $this->actingAs($owner)->postJson(self::URL, [...self::FORM, 'workspace' => 'akc', 'mlt_logo' => 'ya'])->assertUnprocessable()->assertJsonValidationErrors('mlt_logo');
    }
}
