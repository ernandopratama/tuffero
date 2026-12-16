<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use App\Models\VoKnowledgeItem;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\VoKnowledgeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Data pelajaran AI Skrip VO: Marketing melihat; Pemilik, Admin Toko, dan Super Admin mengelola; audit tanpa isi teks. */
class VoKnowledgeTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/admin/vo-knowledge';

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

    /** @param array<string, mixed> $override */
    private function body(array $override = []): array
    {
        return ['brand' => 'tuffero', 'kind' => 'contoh', 'style' => 'edukatif', 'title' => 'Nastar keras', 'body' => 'Kalau nastarmu keras, kemungkinan besar karena satu hal ini.', ...$override];
    }

    public function test_the_initial_data_is_seeded_once_for_both_brands_and_every_style(): void
    {
        $count = VoKnowledgeItem::count();
        $this->assertGreaterThan(0, $count);
        foreach (['tuffero', 'king-abdi'] as $brand) {
            foreach (['gaya', 'dipakai', 'dilarang'] as $kind) {
                $this->assertTrue(VoKnowledgeItem::where(compact('brand', 'kind'))->exists(), "{$brand} {$kind}");
            }
            foreach (['santai', 'edukatif', 'kontroversi', 'promosi', 'playful'] as $style) {
                $this->assertTrue(VoKnowledgeItem::where(['brand' => $brand, 'kind' => 'contoh', 'style' => $style])->exists(), "{$brand} {$style}");
            }
        }
        $this->assertTrue(VoKnowledgeItem::pluck('body')->every(fn (string $body) => mb_strlen($body) <= VoKnowledgeItem::MAX_BODY));

        // Dijalankan lagi saat deploy: suntingan admin tidak ditimpa dan data tidak dobel.
        VoKnowledgeItem::first()->update(['title' => 'Disunting admin']);
        $this->seed(VoKnowledgeSeeder::class);
        $this->assertSame($count, VoKnowledgeItem::count());
        $this->assertTrue(VoKnowledgeItem::where('title', 'Disunting admin')->exists());
    }

    public function test_managers_can_add_and_change_items_and_the_audit_log_has_no_text(): void
    {
        foreach (['owner', 'store-admin', 'super-admin'] as $role) {
            $user = $this->staff($role);
            $id = $this->actingAs($user)->postJson(self::URL, $this->body(['title' => "Judul {$role}"]))->assertCreated()
                ->assertJsonPath('data.style', 'edukatif')->assertJsonPath('data.editor', $user->name)->json('data.id');

            $this->actingAs($user)->patchJson(self::URL."/{$id}", ['body' => 'Isi rahasia baru yang panjang', 'is_active' => false])->assertOk()
                ->assertJsonPath('data.is_active', false)->assertJsonPath('data.body', 'Isi rahasia baru yang panjang');
        }

        $logs = AuditLog::whereIn('action', ['vo_knowledge.created', 'vo_knowledge.updated'])->get();
        $this->assertCount(6, $logs);
        $this->assertSame(['body', 'is_active'], $logs->firstWhere('action', 'vo_knowledge.updated')->changes['fields']);
        foreach ($logs as $log) {
            $this->assertStringNotContainsString('rahasia', json_encode($log->changes));
            $this->assertStringNotContainsString('nastarmu', json_encode($log->changes));
        }
    }

    public function test_marketing_can_only_view_and_other_roles_are_refused(): void
    {
        $this->postJson(self::URL, $this->body())->assertUnauthorized();
        $item = VoKnowledgeItem::first();
        $marketing = $this->staff('marketing');
        $this->actingAs($marketing)->getJson(self::URL)->assertOk()->assertJsonPath('data.can_manage', false)
            ->assertJsonCount(5, 'data.styles')->assertJsonCount(VoKnowledgeItem::count(), 'data.items');
        $this->actingAs($marketing)->postJson(self::URL, $this->body())->assertForbidden();
        $this->actingAs($marketing)->patchJson(self::URL."/{$item->public_id}", ['title' => 'Diubah'])->assertForbidden();

        foreach (['customer-service', 'warehouse', 'admin-akc'] as $role) {
            $user = $this->staff($role);
            $this->actingAs($user)->getJson(self::URL)->assertForbidden();
            $this->actingAs($user)->postJson(self::URL, $this->body())->assertForbidden();
        }
        $this->actingAs($this->staff('owner'))->getJson(self::URL)->assertOk()->assertJsonPath('data.can_manage', true);
        $this->assertNotSame('Diubah', $item->fresh()->title);
    }

    public function test_input_is_validated_and_style_only_belongs_to_examples(): void
    {
        $owner = $this->staff('owner');
        foreach ([['brand' => 'lain'], ['kind' => 'rahasia'], ['style' => null], ['style' => 'galak'], ['title' => ''], ['body' => str_repeat('a', VoKnowledgeItem::MAX_BODY + 1)]] as $bad) {
            $field = array_key_first($bad);
            $this->actingAs($owner)->postJson(self::URL, $this->body($bad))->assertUnprocessable()->assertJsonValidationErrors($field);
        }

        // Gaya bahasa dan daftar kata tidak memakai gaya.
        $id = $this->actingAs($owner)->postJson(self::URL, $this->body(['kind' => 'dilarang', 'style' => 'santai', 'body' => 'sempurna, dijamin']))->assertCreated()
            ->assertJsonPath('data.style', null)->json('data.id');
        $this->actingAs($owner)->patchJson(self::URL."/{$id}", ['kind' => 'contoh'])->assertUnprocessable()->assertJsonValidationErrors('style');
        $this->actingAs($owner)->patchJson(self::URL."/{$id}", ['kind' => 'contoh', 'style' => 'playful'])->assertOk()->assertJsonPath('data.style', 'playful');
    }
}
