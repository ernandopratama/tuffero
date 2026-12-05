<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Setting;
use App\Models\StudioVideo;
use App\Models\StudioVideoAsset;
use App\Models\StudioVideoLink;
use App\Models\StudioVideoLinkComment;
use App\Models\User;
use App\Services\SiteLock;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Link preview Studio Video (5 Des 2026): link rahasia 7 hari, bisa dicabut, tanpa login, maksimal 5 komentar anonim per link,
 * gambar komentar disimpan sebagai WebP, dan tim memilih komentar yang dijadikan revisi.
 */
class StudioVideoLinkTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/admin/studio-videos';

    private const WORKER = '/api/v1/integrations/video-worker/jobs';

    private const TOKEN = 'token-pekerja-video-uji-yang-panjangnya-lebih-dari-32';

    private const FORM = ['title' => 'Mercusuar', 'prompt' => 'Cerita misteri penjaga mercusuar dalam 30 detik.', 'video_tool' => 'lemo', 'video_style' => 'caption-news', 'narration' => false, 'platform' => 'instagram'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        config(['services.video_worker.token' => self::TOKEN]);
        Storage::fake('local');
        Queue::fake();
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create(['mfa_totp_confirmed_at' => now()]);
        $user->assignRole($role);

        return $user;
    }

    /** Video dengan preview siap ditinjau, lewat antrean pekerja seperti sungguhan. */
    private function reviewVideo(User $user, array $extra = []): string
    {
        $id = $this->actingAs($user)->postJson(self::URL, [...self::FORM, ...$extra])->assertCreated()->json('data.item.id');
        $this->actingAs($user)->postJson(self::URL."/{$id}/video/start")->assertCreated();
        $headers = ['Authorization' => 'Bearer '.self::TOKEN, 'Accept' => 'application/json'];
        $job = $this->postJson(self::WORKER.'/claim', [], $headers)->assertOk()->json('data.id');
        $mp4 = UploadedFile::fake()->createWithContent('v.mp4', "\x00\x00\x00\x18ftypisom\x00\x00\x02\x00isomiso2mp41".str_repeat("\x00", 64))->mimeType('video/mp4');
        $this->post(self::WORKER."/{$job}/preview", ['video' => $mp4], $headers)->assertOk();

        return $id;
    }

    private function link(User $user, string $id): string
    {
        $url = $this->actingAs($user)->postJson(self::URL."/{$id}/links")->assertCreated()->json('data.links.items.0.url');
        $this->assertMatchesRegularExpression('#/lihat/[a-f0-9]{64}$#', $url);

        return parse_url($url, PHP_URL_PATH);
    }

    private function png(): UploadedFile
    {
        return UploadedFile::fake()->image('layar.png', 1200, 800);
    }

    public function test_public_page_plays_the_latest_video_and_accepts_five_anonymous_comments(): void
    {
        $owner = $this->staff('owner');
        $id = $this->reviewVideo($owner);
        $path = $this->link($owner, $id);
        $this->app['auth']->forgetGuards();

        // Token disimpan sebagai hash; teks token tidak ada di kolom pencarian.
        $link = StudioVideoLink::first();
        $this->assertSame(hash('sha256', basename($path)), $link->token_hash);

        $this->get($path)->assertOk()->assertSee('Mercusuar')->assertSee('Versi 1')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')->assertHeader('Referrer-Policy', 'no-referrer');
        $this->get("{$path}/video")->assertOk()->assertHeader('Content-Type', 'video/mp4');

        $first = $this->post("{$path}/komentar", ['body' => 'Teks di awal terlalu cepat.', 'at' => 3.25, 'photo' => $this->png()], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('comment.at', 3.25)->assertJsonPath('comment.video_label', 'Versi 1')->json('comment');
        $comment = StudioVideoLinkComment::first();
        $this->assertStringEndsWith('.webp', $comment->attachment_path);
        $this->assertStringStartsWith('studio-videos/', $comment->attachment_path);
        $this->assertSame('RIFF', substr(Storage::disk('local')->get($comment->attachment_path), 0, 4));
        $this->get(parse_url($first['image'], PHP_URL_PATH))->assertOk()->assertHeader('Content-Type', 'image/webp');

        for ($i = 2; $i <= 5; $i++) {
            $this->postJson("{$path}/komentar", ['body' => "Komentar ke-{$i}"])->assertCreated();
        }
        $this->postJson("{$path}/komentar", ['body' => 'Keenam'])->assertUnprocessable()->assertJsonValidationErrors('body');
        $this->assertSame(5, StudioVideoLinkComment::count());
        $this->assertTrue(AuditLog::where('action', 'studio_video.link_commented')->exists());
    }

    public function test_comment_validation_rejects_bad_input(): void
    {
        $owner = $this->staff('owner');
        $path = $this->link($owner, $this->reviewVideo($owner));
        $this->app['auth']->forgetGuards();

        $this->postJson("{$path}/komentar", ['body' => ''])->assertUnprocessable()->assertJsonValidationErrors('body');
        $this->postJson("{$path}/komentar", ['body' => str_repeat('a', 1001)])->assertUnprocessable()->assertJsonValidationErrors('body');
        $this->post("{$path}/komentar", ['body' => 'Lihat berkas ini', 'photo' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('photo');
        $this->post("{$path}/komentar", ['body' => 'Besar sekali', 'photo' => UploadedFile::fake()->image('besar.png')->size(11000)], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('photo');
        $this->postJson("{$path}/komentar", ['body' => 'Detik aneh', 'at' => -1])->assertUnprocessable()->assertJsonValidationErrors('at');
        $this->assertSame(0, StudioVideoLinkComment::count());
        $this->assertSame([], Storage::disk('local')->allFiles('studio-videos/'.StudioVideo::first()->id.'/komentar'));
    }

    public function test_expired_revoked_and_wrong_links_are_closed(): void
    {
        $owner = $this->staff('owner');
        $id = $this->reviewVideo($owner);
        $path = $this->link($owner, $id);

        $this->get('/lihat/'.str_repeat('a', 64))->assertNotFound()->assertSee('Link ini tidak berlaku');
        $this->get('/lihat/kependekan')->assertNotFound();

        $this->travel(8)->days();
        $this->get($path)->assertNotFound();
        $this->postJson("{$path}/komentar", ['body' => 'Masih bisa?'])->assertNotFound();
        $this->travelBack();

        $this->get($path)->assertOk();
        $linkId = StudioVideoLink::first()->public_id;
        $this->actingAs($owner)->deleteJson(self::URL."/{$id}/links/{$linkId}")->assertOk()->assertJsonPath('data.links.items.0.active', false)
            ->assertJsonPath('data.links.items.0.url', null);
        $this->get($path)->assertNotFound();
        $this->get("{$path}/video")->assertNotFound();
        $this->assertTrue(AuditLog::where('action', 'studio_video.link_revoked')->exists());
    }

    public function test_only_video_creators_of_the_workspace_with_edit_rights_manage_links(): void
    {
        $owner = $this->staff('owner');
        $akc = $this->staff('admin-akc');
        $tuffero = $this->reviewVideo($owner);
        $akcVideo = $this->reviewVideo($akc);

        // Admin AKC tidak melihat video Tuffero; Marketing tidak punya akses Studio.
        $this->actingAs($akc)->postJson(self::URL."/{$tuffero}/links")->assertForbidden();
        $this->actingAs($this->staff('marketing'))->postJson(self::URL."/{$tuffero}/links")->assertForbidden();

        // AKC: pembuat dan sesama Admin AKC boleh, Pemilik juga boleh membuat video AKC (D-196).
        $this->link($akc, $akcVideo);
        $this->link($this->staff('admin-akc'), $akcVideo);
        $this->link($owner, $akcVideo);
        // Pemegang hak lihat saja: komentar terlihat, token tidak.
        $viewer = $this->staff('marketing');
        $viewer->givePermissionTo('akc.view');
        $this->actingAs($viewer)->getJson(self::URL."/{$akcVideo}")->assertOk()->assertJsonPath('data.links.can_manage', false)->assertJsonPath('data.links.items.0.url', null);
        $this->actingAs($viewer)->postJson(self::URL."/{$akcVideo}/links")->assertForbidden();

        // Batas link aktif per video.
        $this->link($akc, $akcVideo);
        $this->link($akc, $akcVideo);
        $this->actingAs($akc)->postJson(self::URL."/{$akcVideo}/links")->assertUnprocessable()->assertJsonValidationErrors('link');
    }

    public function test_team_turns_a_comment_into_revision_material(): void
    {
        $owner = $this->staff('owner');
        $id = $this->reviewVideo($owner);
        $path = $this->link($owner, $id);
        $this->post("{$path}/komentar", ['body' => 'Ganti warna judul.', 'photo' => $this->png()], ['Accept' => 'application/json'])->assertCreated();
        $comment = StudioVideoLinkComment::first();

        $this->actingAs($owner)->getJson(self::URL."/{$id}")->assertOk()->assertJsonPath('data.links.comments.0.body', 'Ganti warna judul.');
        $this->actingAs($owner)->get(self::URL."/{$id}/link-comments/{$comment->public_id}/attachment")->assertOk()->assertHeader('Content-Type', 'image/webp');

        $asset = $this->actingAs($owner)->postJson(self::URL."/{$id}/link-comments/{$comment->public_id}/use")->assertOk()
            ->assertJsonPath('data.links.comments.0.used_by', $owner->name)->json('data.asset');
        $this->assertStringStartsWith('komentar-', $asset);
        $copy = StudioVideoAsset::where('original_name', $asset)->firstOrFail();
        $this->assertSame('image/webp', $copy->mime);
        $this->assertTrue(Storage::disk('local')->exists($copy->path));
        $this->assertNotSame($comment->attachment_path, $copy->path);

        // Komentar video lain tidak bisa dipakai lewat video ini.
        $other = $this->reviewVideo($owner);
        $this->actingAs($owner)->postJson(self::URL."/{$other}/link-comments/{$comment->public_id}/use")->assertNotFound();
    }

    public function test_site_lock_leaves_preview_links_open(): void
    {
        $owner = $this->staff('owner');
        $path = $this->link($owner, $this->reviewVideo($owner));
        $this->app['auth']->forgetGuards();
        Setting::where('key', SiteLock::ENABLED_KEY)->update(['value' => '1']);

        $this->assertNotSame(200, $this->get('/')->getStatusCode());
        $this->get($path)->assertOk();
    }

    public function test_deleting_the_video_removes_links_comments_and_images(): void
    {
        $owner = $this->staff('owner');
        $id = $this->reviewVideo($owner);
        $path = $this->link($owner, $id);
        $this->post("{$path}/komentar", ['body' => 'Bagus.', 'photo' => $this->png()], ['Accept' => 'application/json'])->assertCreated();
        $file = StudioVideoLinkComment::first()->attachment_path;

        $this->actingAs($owner)->deleteJson(self::URL."/{$id}")->assertOk();
        $this->assertSame(0, StudioVideoLink::count());
        $this->assertSame(0, StudioVideoLinkComment::count());
        $this->assertFalse(Storage::disk('local')->exists($file));
        $this->get($path)->assertNotFound();
    }
}
