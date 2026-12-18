<?php

namespace Tests\Feature;

use App\Models\MarketingVideoJob;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * D-211: Rekaman staf lewat tahap storyboard. Pekerja menyusun storyboard (dengan bingkai klip asli) lalu berhenti; hanya pembuat
 * video yang menyetujui; render membawa salinan storyboard yang disetujui. Preview tidak bisa diunggah sebelum storyboard disetujui.
 */
class StudioVideoStoryboardTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/admin/studio-videos';

    private const WORKER = '/api/v1/integrations/video-worker/jobs';

    private const TOKEN = 'token-pekerja-video-uji-yang-panjangnya-lebih-dari-32';

    private const FORM = ['title' => 'Butter Wijsman', 'prompt' => 'Kenapa butter tidak diganti.', 'video_tool' => 'staff', 'narration' => true, 'narration_language' => 'id', 'platform' => 'instagram', 'brand' => 'tuffero'];

    private const STORYBOARD = ['musik' => 'santai/just-chill', 'adegan' => [
        ['teks' => 'Sebenarnya kalau mau menekan biaya,', 'bahan' => 'klip-4.mp4', 'mulai_klip' => 0, 'gerak' => 'punch-in', 'transisi' => 'potong', 'efek' => 'transisi/cinematic-whoosh-fast-transition', 'rahasia' => 'dibuang'],
        ['teks' => 'Kita pakai Wijsman.', 'bahan' => 'klip-2.mp4', 'mulai_klip' => 1.5, 'teks_layar' => 'WIJSMAN 82%', 'gerak' => 'zoom-in', 'transisi' => 'crossfade'],
    ]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        config(['services.video_worker.token' => self::TOKEN, 'marketing.studio_tools.staff.enabled' => true]);
        Storage::fake('local');
        Queue::fake();
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create(['mfa_totp_confirmed_at' => now()]);
        $user->assignRole($role);

        return $user;
    }

    /** @return array<string, string> */
    private function worker(): array
    {
        return ['Authorization' => 'Bearer '.self::TOKEN, 'Accept' => 'application/json'];
    }

    private function mp4(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('v.mp4', "\x00\x00\x00\x18ftypisom\x00\x00\x02\x00isomiso2mp41".str_repeat("\x00", 64))->mimeType('video/mp4');
    }

    /** Video Rekaman staf dimulai dan diambil pekerja; mengembalikan [id video, id job]. */
    private function claimed(User $creator): array
    {
        $id = $this->actingAs($creator)->postJson(self::URL, self::FORM)->assertCreated()->json('data.item.id');
        $this->actingAs($creator)->post(self::URL."/{$id}/assets", ['file' => $this->mp4()])->assertCreated();
        $this->actingAs($creator)->postJson(self::URL."/{$id}/video/start")->assertCreated();
        $job = $this->postJson(self::WORKER.'/claim', [], $this->worker())->assertOk();
        $this->assertSame('buat', $job->json('data.staff_storyboard.phase'));

        return [$id, $job->json('data.id')];
    }

    private function sendStoryboard(string $job): TestResponse
    {
        return $this->post(self::WORKER."/{$job}/storyboard", [
            'storyboard' => json_encode(self::STORYBOARD),
            'frames' => [UploadedFile::fake()->image('1.jpg', 360, 640), UploadedFile::fake()->image('2.jpg', 360, 640)],
        ], $this->worker());
    }

    public function test_storyboard_must_be_approved_by_creator_before_render(): void
    {
        $creator = $this->staff('marketing');
        $colleague = $this->staff('marketing');
        $owner = $this->staff('owner');
        [$id, $job] = $this->claimed($creator);

        // Preview sebelum storyboard ditolak.
        $this->post(self::WORKER."/{$job}/preview", ['video' => $this->mp4()], $this->worker())->assertUnprocessable();

        $this->sendStoryboard($job)->assertOk()->assertJsonPath('data.status', MarketingVideoJob::STORYBOARD);
        $item = $this->actingAs($creator)->getJson(self::URL."/{$id}")->assertOk()->json('data.item');
        $this->assertSame('storyboard', $item['video']['state']);
        $this->assertTrue($item['can_approve_storyboard']);
        $scene = $item['video']['jobs'][0]['storyboard']['adegan'][0];
        $this->assertArrayNotHasKey('rahasia', $scene);
        $this->assertArrayNotHasKey('bingkai', $scene);
        $this->actingAs($creator)->get($scene['frame_url'])->assertOk()->assertHeader('Content-Type', 'image/webp');

        // Rekan tim dan Pemilik bisa mengedit video brand, tapi storyboard hanya disetujui pembuat.
        $this->actingAs($colleague)->postJson(self::URL."/{$id}/video/storyboard/approve")->assertForbidden();
        $this->actingAs($owner)->postJson(self::URL."/{$id}/video/storyboard/approve")->assertForbidden();
        $this->actingAs($creator)->postJson(self::URL."/{$id}/video/storyboard/approve")->assertOk()->assertJsonPath('data.video.state', 'queued');

        $render = $this->postJson(self::WORKER.'/claim', [], $this->worker())->assertOk();
        $this->assertSame('pakai', $render->json('data.staff_storyboard.phase'));
        $this->assertSame('Kita pakai Wijsman.', $render->json('data.staff_storyboard.storyboard.adegan.1.teks'));
        $this->assertArrayNotHasKey('bingkai', $render->json('data.staff_storyboard.storyboard.adegan.0'));
        $this->post(self::WORKER.'/'.$render->json('data.id').'/preview', ['video' => $this->mp4()], $this->worker())->assertOk();

        // Revisi setelah preview langsung render, tanpa storyboard lagi.
        $this->actingAs($creator)->postJson(self::URL."/{$id}/video/revise", ['prompt' => 'Musik lebih pelan.'])->assertSuccessful();
        $this->assertNull($this->postJson(self::WORKER.'/claim', [], $this->worker())->json('data.staff_storyboard.phase'));
    }

    public function test_storyboard_revision_and_cancel_return_to_review(): void
    {
        $creator = $this->staff('marketing');
        [$id, $job] = $this->claimed($creator);
        $this->sendStoryboard($job)->assertOk();

        // Revisi storyboard = versi baru yang menyusun storyboard lagi, dengan storyboard lama sebagai acuan.
        $this->actingAs($creator)->postJson(self::URL."/{$id}/video/revise", ['prompt' => 'Adegan 2: pakai klip close-up.'])->assertSuccessful();
        $again = $this->postJson(self::WORKER.'/claim', [], $this->worker())->assertOk();
        $this->assertSame('buat', $again->json('data.staff_storyboard.phase'));
        $this->assertSame('klip-2.mp4', $again->json('data.staff_storyboard.storyboard.adegan.1.bahan'));
        $this->sendStoryboard($again->json('data.id'))->assertOk();

        // Render dibatalkan: storyboard kembali menunggu persetujuan.
        $this->actingAs($creator)->postJson(self::URL."/{$id}/video/storyboard/approve")->assertOk();
        $render = MarketingVideoJob::latest('id')->first();
        $this->actingAs($creator)->postJson(self::URL."/{$id}/video/jobs/{$render->public_id}/cancel")->assertOk()->assertJsonPath('data.video.state', 'storyboard');
    }

    /** D-219: Veo lewat tahap storyboard yang sama; gambar AI jadi bingkai, prompt klip ikut tersimpan untuk tahap pakai. */
    public function test_veo_storyboard_with_clip_prompt_before_render(): void
    {
        $creator = $this->staff('marketing');
        $id = $this->actingAs($creator)->postJson(self::URL, [...self::FORM, 'video_tool' => 'veo', 'video_style' => ''])->assertCreated()->json('data.item.id');
        $this->actingAs($creator)->postJson(self::URL."/{$id}/video/start")->assertCreated();
        $job = $this->postJson(self::WORKER.'/claim', [], $this->worker())->assertOk();
        $this->assertSame('buat', $job->json('data.staff_storyboard.phase'));
        $this->post(self::WORKER.'/'.$job->json('data.id').'/preview', ['video' => $this->mp4()], $this->worker())->assertUnprocessable();

        $board = ['adegan' => [['teks' => 'Nastar keluar dari oven.', 'bahan' => 'gambar/adegan-01.png', 'detik' => 4, 'prompt' => 'Slow push-in on golden nastar cookies. Avoid: text.',
            'layar' => '03-produk.png', 'fokus' => [0.78, 0.96], 'kotak' => [0.45, 0.94, 0.14, 0.04]]]];
        // Titik ketuk video panduan harus dua angka 0-1.
        $bad = $board;
        $bad['adegan'][0]['fokus'] = [1.5, 0.2];
        $this->post(self::WORKER.'/'.$job->json('data.id').'/storyboard', ['storyboard' => json_encode($bad)], $this->worker())->assertUnprocessable();
        $bad = $board;
        $bad['adegan'][0]['kotak'] = [0.1, 0.2, 0.3];
        $this->post(self::WORKER.'/'.$job->json('data.id').'/storyboard', ['storyboard' => json_encode($bad)], $this->worker())->assertUnprocessable();
        $this->post(self::WORKER.'/'.$job->json('data.id').'/storyboard', ['storyboard' => json_encode($board), 'frames' => [UploadedFile::fake()->image('1.png', 360, 640)]], $this->worker())
            ->assertOk()->assertJsonPath('data.status', MarketingVideoJob::STORYBOARD);
        $scene = $this->actingAs($creator)->getJson(self::URL."/{$id}")->assertOk()->json('data.item.video.jobs.0.storyboard.adegan.0');
        $this->assertSame('Slow push-in on golden nastar cookies. Avoid: text.', $scene['prompt']);
        $this->assertSame('03-produk.png', $scene['layar']);
        $this->assertSame([0.78, 0.96], $scene['fokus']);
        $this->assertSame([0.45, 0.94, 0.14, 0.04], $scene['kotak']);
        $this->assertNotNull($scene['frame_url']);

        $this->actingAs($creator)->postJson(self::URL."/{$id}/video/storyboard/approve")->assertOk();
        $render = $this->postJson(self::WORKER.'/claim', [], $this->worker())->assertOk();
        $this->assertSame('pakai', $render->json('data.staff_storyboard.phase'));
        $this->assertSame('Slow push-in on golden nastar cookies. Avoid: text.', $render->json('data.staff_storyboard.storyboard.adegan.0.prompt'));
        $this->post(self::WORKER.'/'.$render->json('data.id').'/preview', ['video' => $this->mp4()], $this->worker())->assertOk();
    }

    /** Audio storyboard (18 Des 2026): titik mulai lagu, suasana, dan dinamika musik dari pekerja tampil apa adanya; tim mengubahnya sebelum disetujui. */
    public function test_storyboard_audio_from_worker_and_dashboard_reaches_render(): void
    {
        $creator = $this->staff('marketing');
        $colleague = $this->staff('marketing');
        [$id, $job] = $this->claimed($creator);
        $board = self::STORYBOARD;
        $board['musik_mulai'] = 12.5;
        $board['adegan'][0] += ['suasana' => 'cuaca/es-rain-tin_roof', 'musik' => 'jeda'];
        $board['adegan'][1]['efek'] = 'transisi/es-whoosh_1';
        $this->post(self::WORKER."/{$job}/storyboard", ['storyboard' => json_encode($board)], $this->worker())->assertOk();
        $shown = $this->actingAs($creator)->getJson(self::URL."/{$id}")->assertOk()->json('data.item.video.jobs.0.storyboard');
        $this->assertEquals(12.5, $shown['musik_mulai']);
        $this->assertSame('cuaca/es-rain-tin_roof', $shown['adegan'][0]['suasana']);
        $this->assertSame('jeda', $shown['adegan'][0]['musik']);

        // Nilai di luar daftar, angka di luar 0-600, atau jumlah adegan yang tidak cocok ditolak.
        $url = self::URL."/{$id}/video/storyboard/audio";
        $this->actingAs($colleague)->postJson($url, ['adegan' => [['suasana' => 'ruang/../../.env'], []]])->assertUnprocessable();
        $this->actingAs($colleague)->postJson($url, ['adegan' => [['musik' => 'keras'], []]])->assertUnprocessable();
        $this->actingAs($colleague)->postJson($url, ['musik_mulai' => 601, 'adegan' => [[], []]])->assertUnprocessable();
        $this->actingAs($colleague)->postJson($url, ['adegan' => [[]]])->assertUnprocessable();

        // Rekan tim mengubah audio; kosong menghapus nilai dari pekerja.
        $this->actingAs($colleague)->postJson($url, ['musik_mulai' => 8, 'adegan' => [['suasana' => null, 'musik' => 'turun'], ['suasana' => 'ruang/es-room_tone-quiet', 'musik' => 'naik']]])
            ->assertOk()->assertJsonPath('data.video.jobs.0.storyboard.musik_mulai', 8)
            ->assertJsonPath('data.video.jobs.0.storyboard.adegan.0.suasana', null)
            ->assertJsonPath('data.video.jobs.0.storyboard.adegan.1.suasana', 'ruang/es-room_tone-quiet');

        $this->actingAs($creator)->postJson(self::URL."/{$id}/video/storyboard/approve")->assertOk();
        $render = $this->postJson(self::WORKER.'/claim', [], $this->worker())->assertOk();
        $this->assertSame(8, $render->json('data.staff_storyboard.storyboard.musik_mulai'));
        $this->assertSame('turun', $render->json('data.staff_storyboard.storyboard.adegan.0.musik'));
        $this->assertSame('naik', $render->json('data.staff_storyboard.storyboard.adegan.1.musik'));
        $this->assertSame('transisi/es-whoosh_1', $render->json('data.staff_storyboard.storyboard.adegan.1.efek'));

        // Setelah disetujui, audio tidak bisa diubah lagi.
        $this->actingAs($colleague)->postJson($url, ['adegan' => [[], []]])->assertUnprocessable();
    }

    /** Audio di form video baru (18 Des 2026): bawaan storyboard pekerja, hanya untuk Rekaman staf dan Veo. */
    public function test_video_form_audio_fills_worker_storyboard_defaults(): void
    {
        $creator = $this->staff('marketing');
        $this->actingAs($creator)->postJson(self::URL, [...self::FORM, 'suasana' => 'hujan'])->assertUnprocessable()->assertJsonValidationErrors('suasana');
        $this->actingAs($creator)->postJson(self::URL, [...self::FORM, 'musik_mulai' => 601])->assertUnprocessable()->assertJsonValidationErrors('musik_mulai');
        // Alat tanpa storyboard tidak menyimpan audio.
        $this->actingAs($creator)->postJson(self::URL, [...self::FORM, 'video_tool' => 'lemo', 'video_style' => 'caption-news', 'musik_mulai' => 5, 'suasana' => 'ruang/es-fridge-hum'])
            ->assertCreated()->assertJsonPath('data.item.musik_mulai', null)->assertJsonPath('data.item.suasana', null);

        $id = $this->actingAs($creator)->postJson(self::URL, [...self::FORM, 'musik_mulai' => 6.5, 'suasana' => 'ruang/es-fridge-hum'])
            ->assertCreated()->assertJsonPath('data.item.musik_mulai', 6.5)->assertJsonPath('data.item.suasana', 'ruang/es-fridge-hum')->json('data.item.id');
        $this->actingAs($creator)->post(self::URL."/{$id}/assets", ['file' => $this->mp4()])->assertCreated();
        $this->actingAs($creator)->postJson(self::URL."/{$id}/video/start")->assertCreated();
        $claim = $this->postJson(self::WORKER.'/claim', [], $this->worker())->assertOk();
        $this->assertEquals(6.5, $claim->json('data.draft.musik_mulai'));
        $this->assertSame('ruang/es-fridge-hum', $claim->json('data.draft.suasana'));

        // Pekerja tidak mengisi: bawaan form dipakai; adegan yang diisi pekerja tetap.
        $board = self::STORYBOARD;
        $board['adegan'][1]['suasana'] = 'cuaca/es-rain-window';
        $this->post(self::WORKER.'/'.$claim->json('data.id').'/storyboard', ['storyboard' => json_encode($board)], $this->worker())->assertOk();
        $shown = $this->actingAs($creator)->getJson(self::URL."/{$id}")->assertOk()->json('data.item.video.jobs.0.storyboard');
        $this->assertEquals(6.5, $shown['musik_mulai']);
        $this->assertSame('ruang/es-fridge-hum', $shown['adegan'][0]['suasana']);
        $this->assertSame('cuaca/es-rain-window', $shown['adegan'][1]['suasana']);
    }

    public function test_invalid_storyboard_and_other_tools_are_rejected(): void
    {
        $creator = $this->staff('marketing');
        [, $job] = $this->claimed($creator);
        $bad = self::STORYBOARD;
        $bad['adegan'][0]['gerak'] = 'putar-360';
        $this->post(self::WORKER."/{$job}/storyboard", ['storyboard' => json_encode($bad)], $this->worker())->assertUnprocessable();
        $bad = self::STORYBOARD;
        $bad['musik'] = '../../.env';
        $this->post(self::WORKER."/{$job}/storyboard", ['storyboard' => json_encode($bad)], $this->worker())->assertUnprocessable();
        foreach ([['musik_mulai', -1], ['musik_mulai', 601], ['adegan.0.suasana', 'hujan'], ['adegan.0.musik', 'keras']] as [$key, $value]) {
            $bad = self::STORYBOARD;
            data_set($bad, $key, $value);
            $this->post(self::WORKER."/{$job}/storyboard", ['storyboard' => json_encode($bad)], $this->worker())->assertUnprocessable();
        }

        // Alat lain tidak punya tahap storyboard.
        $this->post(self::WORKER."/{$job}/fail", ['error' => 'x'], $this->worker())->assertOk();
        $lemo = $this->actingAs($creator)->postJson(self::URL, [...self::FORM, 'video_tool' => 'lemo', 'video_style' => 'caption-news'])->assertCreated()->json('data.item.id');
        $this->actingAs($creator)->postJson(self::URL."/{$lemo}/video/start")->assertCreated();
        $other = $this->postJson(self::WORKER.'/claim', [], $this->worker())->assertOk();
        $this->assertNull($other->json('data.staff_storyboard'));
        $this->sendStoryboard($other->json('data.id'))->assertUnprocessable();
    }
}
