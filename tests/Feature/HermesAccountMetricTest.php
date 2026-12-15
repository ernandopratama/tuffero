<?php

namespace Tests\Feature;

use App\Models\SocialAccountMetric;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Endpoint baca metrik akun untuk Hermes (D-151): token baca khusus, hanya baca, tanpa catatan tes atau catatan internal. */
class HermesAccountMetricTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/integrations/hermes/account-metrics';

    private const READ = 'hermes-read-token-hermes-read-token-123456';

    private const INGEST = 'hermes-test-token-hermes-test-token-1234';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        config(['services.hermes.read_token' => self::READ, 'services.hermes.token' => self::INGEST]);
        $this->travelTo(now('Asia/Jakarta')->setDate(2026, 11, 23));
    }

    /** @param  array<string, mixed>  $extra */
    private function record(string $platform = 'instagram', string $end = '2026-11-22', array $extra = []): SocialAccountMetric
    {
        $metric = new SocialAccountMetric(['platform' => $platform, 'period_days' => 7, 'period_end' => $end, 'measured_on' => $end, 'followers_total' => 44400, 'views' => 1200, 'note' => 'Catatan internal rahasia', ...$extra]);
        $metric->recorded_by_user_id = User::factory()->create(['name' => 'Pencatat Rahasia'])->id;
        $metric->save();

        return $metric;
    }

    private function read(string $query = '', ?string $token = self::READ)
    {
        return $this->withHeaders($token === null ? [] : ['Authorization' => 'Bearer '.$token])->getJson(self::URL.$query);
    }

    public function test_read_token_returns_platform_fields_without_internal_data(): void
    {
        $this->record('instagram', '2026-11-22', ['link_taps' => 9]);
        $this->record('tiktok', '2026-11-21', ['followers_total' => 258100, 'likes' => 300]);

        $rows = $this->read()->assertOk()->assertJsonCount(2, 'data')->json('data');

        $this->assertSame(['platform', 'period_days', 'period_end', ...SocialAccountMetric::fieldsFor('instagram')], array_keys($rows[0]));
        $this->assertSame(['platform', 'period_days', 'period_end', ...SocialAccountMetric::fieldsFor('tiktok')], array_keys($rows[1]));
        $this->assertSame(9, $rows[0]['link_taps']);
        $this->assertNull($rows[0]['profile_visits']);
        $json = json_encode($rows);
        $this->assertStringNotContainsString('rahasia', strtolower($json));
        $this->assertStringNotContainsString('Rahasia', $json);
    }

    public function test_test_records_and_old_records_are_excluded_and_days_is_validated(): void
    {
        $this->record('instagram', '2026-11-22', ['is_test' => true]);
        $this->record('instagram', '2026-06-01');

        $this->read()->assertOk()->assertJsonCount(0, 'data');
        $this->read('?days=365')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.period_end', '2026-06-01');
        $this->read('?days=0')->assertUnprocessable();
        $this->read('?days=366')->assertUnprocessable();
    }

    public function test_token_is_required_separate_from_ingest_token_and_endpoint_is_read_only(): void
    {
        $this->record();

        $this->read('', null)->assertUnauthorized();
        $this->read('', self::INGEST)->assertUnauthorized();
        $user = User::factory()->create(['mfa_totp_confirmed_at' => now()]);
        $user->assignRole('super-admin');
        $this->actingAs($user)->getJson(self::URL)->assertUnauthorized();

        config(['services.hermes.read_token' => null]);
        $this->read()->assertNotFound();

        config(['services.hermes.read_token' => self::READ]);
        $this->withHeader('Authorization', 'Bearer '.self::READ)->postJson(self::URL, [])->assertStatus(405);
    }
}
