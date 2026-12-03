<?php

namespace Tests\Feature;

use App\Models\AkcStory;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * D-188 tahap 2: cerita dan profil niche @alurkisahcerita. Admin AKC menyusun dan mengajukan, Pemilik memutuskan,
 * posting tetap manual, role Tuffero lain tidak bisa membuka.
 */
class AkcStoryTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/admin/akc/stories';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create(['mfa_totp_confirmed_at' => now()]);
        $user->assignRole($role);

        return $user;
    }

    /** @return array<string, mixed> */
    private function payload(array $override = []): array
    {
        return [
            'format' => 'carousel',
            'title' => 'Penjaga mercusuar',
            'body' => 'Naskah lengkap cerita.',
            'slides' => ['Slide satu', '  ', 'Slide dua'],
            'caption' => 'Caption cerita.',
            'scheduled_on' => '2026-12-10',
            ...$override,
        ];
    }

    private function create(User $author): string
    {
        return $this->actingAs($author)->postJson(self::URL, $this->payload())->assertCreated()->json('data.id');
    }

    public function test_full_flow_from_draft_to_posted(): void
    {
        $author = $this->staff('admin-akc');
        $owner = $this->staff('owner');

        $created = $this->actingAs($author)->postJson(self::URL, $this->payload())->assertCreated()->json('data');
        $this->assertSame(['Slide satu', 'Slide dua'], $created['slides']);
        $this->assertSame('draft', $created['status']);
        $id = $created['id'];

        // Belum disetujui tidak bisa ditandai diposting.
        $this->actingAs($author)->postJson(self::URL."/{$id}/move", ['action' => 'post'])->assertUnprocessable();

        $this->actingAs($author)->postJson(self::URL."/{$id}/move", ['action' => 'submit'])->assertOk()->assertJsonPath('data.status', 'in_review');
        $this->assertSame(1, $owner->notifications()->count());

        // Sedang ditinjau: tidak bisa disunting.
        $this->actingAs($author)->patchJson(self::URL."/{$id}", $this->payload(['title' => 'Ubah']))->assertUnprocessable();

        $this->actingAs($owner)->postJson(self::URL."/{$id}/decide", ['decision' => 'reject'])->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->actingAs($owner)->postJson(self::URL."/{$id}/decide", ['decision' => 'reject', 'note' => 'Akhir kurang kuat.'])->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->assertSame(1, $author->notifications()->count());

        // Disunting setelah ditolak: kembali draf, alasan penolakan tetap terlihat sampai diajukan lagi.
        $this->actingAs($author)->patchJson(self::URL."/{$id}", $this->payload(['format' => 'reels']))
            ->assertOk()->assertJsonPath('data.status', 'draft')->assertJsonPath('data.review_note', 'Akhir kurang kuat.')->assertJsonPath('data.slides', []);

        $this->actingAs($author)->postJson(self::URL."/{$id}/move", ['action' => 'submit'])->assertOk()->assertJsonPath('data.review_note', null);
        $this->actingAs($owner)->postJson(self::URL."/{$id}/decide", ['decision' => 'approve'])->assertOk()->assertJsonPath('data.status', 'approved');
        $this->actingAs($author)->postJson(self::URL."/{$id}/move", ['action' => 'post'])->assertOk()->assertJsonPath('data.status', 'posted');

        // Hanya draf atau ditolak yang bisa dihapus.
        $this->actingAs($author)->deleteJson(self::URL."/{$id}")->assertUnprocessable();
    }

    public function test_roles_are_kept_apart(): void
    {
        $author = $this->staff('admin-akc');
        $owner = $this->staff('owner');
        $id = $this->create($author);

        // D-196: Pemilik melihat, memutuskan, dan juga boleh menyusun (akc.manage).
        $this->actingAs($owner)->getJson(self::URL)->assertOk()->assertJsonCount(1, 'data.items');
        $this->actingAs($owner)->postJson(self::URL, $this->payload())->assertCreated();
        $this->assertNotSame(403, $this->actingAs($owner)->putJson('/api/v1/admin/akc/profile', ['niche' => 'x'])->status());

        // Admin AKC tidak memutuskan ceritanya sendiri.
        $this->actingAs($author)->postJson(self::URL."/{$id}/move", ['action' => 'submit'])->assertOk();
        $this->actingAs($author)->postJson(self::URL."/{$id}/decide", ['decision' => 'approve'])->assertForbidden();

        // Super Admin boleh menyusun dan memutuskan.
        $this->actingAs($this->staff('super-admin'))->postJson(self::URL."/{$id}/decide", ['decision' => 'approve'])->assertOk();

        // Role Tuffero lain tidak bisa membuka sama sekali.
        foreach (['store-admin', 'customer-service', 'warehouse', 'marketing'] as $role) {
            $user = $this->staff($role);
            $this->actingAs($user)->getJson(self::URL)->assertForbidden();
            $this->actingAs($user)->getJson('/api/v1/admin/akc/profile')->assertForbidden();
            $this->actingAs($user)->postJson(self::URL, $this->payload())->assertForbidden();
        }
    }

    public function test_validation_and_slide_limit(): void
    {
        $author = $this->staff('admin-akc');

        $this->actingAs($author)->postJson(self::URL, $this->payload(['format' => 'tiktok', 'title' => '', 'slides' => array_fill(0, 21, 'x'), 'caption' => str_repeat('a', 2201)]))
            ->assertUnprocessable()->assertJsonValidationErrors(['format', 'title', 'slides', 'caption']);

        // Slide dibuang bila bukan carousel.
        $data = $this->actingAs($author)->postJson(self::URL, $this->payload(['format' => 'long_caption']))->assertCreated()->json('data');
        $this->assertSame([], $data['slides']);
        $this->assertSame(1, AkcStory::max('number'));
    }

    public function test_profile_is_saved_and_audited(): void
    {
        $author = $this->staff('admin-akc');

        $this->actingAs($author)->getJson('/api/v1/admin/akc/profile')->assertOk()->assertJsonPath('data.niche', null);
        $this->actingAs($author)->putJson('/api/v1/admin/akc/profile', ['niche' => 'Cerita misteri pendek', 'audience' => '18-30 tahun', 'tone' => 'Hangat', 'avoid' => 'Kekerasan grafis'])
            ->assertOk()->assertJsonPath('data.niche', 'Cerita misteri pendek')->assertJsonPath('data.editor', $author->name);
        $this->actingAs($author)->putJson('/api/v1/admin/akc/profile', ['niche' => 'Cerita misteri'])->assertOk();

        $this->assertDatabaseCount('akc_profiles', 1);
        $this->assertDatabaseHas('audit_logs', ['action' => 'akc_profile.updated', 'actor_user_id' => $author->id]);
    }
}
