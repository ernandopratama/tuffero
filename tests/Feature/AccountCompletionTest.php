<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Otp\OtpSender;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/**
 * Setelah masuk: akun lengkap (email dan WhatsApp terverifikasi, ada alamat) ke beranda, akun belum lengkap ke /akun
 * dengan popup kekurangannya. Member menambah dan memverifikasi nomor WhatsApp dari /akun.
 */
class AccountCompletionTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'sandi-lama-123';

    private const PHONE = '+6281234567890';

    /** @var list<array{phone: string, code: string}> */
    public array $sent = [];

    public bool $failing = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(OtpSender::class, new class($this) implements OtpSender
        {
            public function __construct(private AccountCompletionTest $test) {}

            public function send(string $phone, string $code): void
            {
                if ($this->test->failing) {
                    throw new RuntimeException('down', 500);
                }

                $this->test->sent[] = ['phone' => $phone, 'code' => $code];
            }
        });
    }

    private function member(array $attributes = []): User
    {
        return User::factory()->create(['password' => self::PASSWORD, 'mfa_required' => false, ...$attributes]);
    }

    private function complete(array $attributes = []): User
    {
        $user = $this->member(['phone' => '+628110000011', 'phone_verified_at' => now(), ...$attributes]);
        $this->address($user);

        return $user;
    }

    private function address(User $user): void
    {
        $user->addresses()->create([
            'label' => 'Rumah', 'recipient_name' => 'Budi', 'phone' => '+628110000011', 'street' => 'Jl. Mawar 1',
            'district' => 'Lowokwaru', 'city' => 'Malang', 'province' => 'Jawa Timur', 'postal_code' => '65141',
        ]);
    }

    private function login(User $user)
    {
        return $this->postJson('/api/v1/auth/login', ['login' => $user->email, 'password' => self::PASSWORD]);
    }

    public function test_complete_account_goes_home_after_login_without_prompt(): void
    {
        $user = $this->complete();

        $this->login($user)->assertOk()->assertJsonPath('data.redirect', '/');
        $this->get('/akun')->assertOk()->assertSee('"prompt":false', false);
    }

    public function test_incomplete_account_goes_to_profile_with_prompt_shown_once(): void
    {
        $user = $this->member();

        $this->login($user)->assertOk()->assertJsonPath('data.redirect', '/akun');
        $this->get('/akun')->assertOk()->assertSee('"prompt":true', false);
        // Penanda dipakai sekali: membuka /akun lagi tidak memunculkan popup.
        $this->get('/akun')->assertOk()->assertSee('"prompt":false', false);
    }

    public function test_each_missing_piece_makes_the_account_incomplete(): void
    {
        $noAddress = $this->member(['phone' => '+628110000012', 'phone_verified_at' => now()]);
        $noPhone = $this->member();
        $this->address($noPhone);
        $unverifiedPhone = $this->member(['phone' => '+628110000013']);
        $this->address($unverifiedPhone);
        $unverifiedEmail = $this->member(['phone' => '+628110000014', 'phone_verified_at' => now(), 'email_verified_at' => null]);
        $this->address($unverifiedEmail);

        $cases = [
            [$noAddress, ['email' => true, 'phone' => true, 'address' => false]],
            [$noPhone, ['email' => true, 'phone' => false, 'address' => true]],
            [$unverifiedPhone, ['email' => true, 'phone' => false, 'address' => true]],
            [$unverifiedEmail, ['email' => false, 'phone' => true, 'address' => true]],
        ];

        foreach ($cases as [$user, $expected]) {
            $this->actingAs($user)->getJson('/api/v1/account/profile')->assertOk()
                ->assertJsonPath('data.completion', [...$expected, 'complete' => false]);
        }

        $this->actingAs($this->complete(['email' => 'lengkap@tuffero.test', 'phone' => '+628110000015']))
            ->getJson('/api/v1/account/profile')->assertJsonPath('data.completion.complete', true);
    }

    public function test_signed_in_member_on_sign_in_page_follows_completeness(): void
    {
        $this->actingAs($this->complete())->get('/masuk')->assertRedirect('/');
        auth()->logout();
        $this->actingAs($this->member(['email' => 'belum@tuffero.test']))->get('/masuk')->assertRedirect('/akun');
    }

    public function test_staff_login_is_not_judged_for_completeness(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $staff = $this->member()->assignRole('store-admin');

        $this->withHeader('X-Tuffero-Area', 'admin');
        $this->login($staff)->assertOk()->assertJsonPath('data.redirect', '/');
        $this->assertNull(session('store.complete_prompt'));
    }

    public function test_member_sends_and_verifies_a_whatsapp_code(): void
    {
        $user = $this->member();

        $this->actingAs($user)->postJson('/api/v1/account/phone/send', ['phone' => '0812-3456-7890'])
            ->assertOk()->assertJsonPath('data.status', 'sent');
        $this->assertCount(1, $this->sent);
        $this->assertSame(self::PHONE, $this->sent[0]['phone']);
        $this->assertNull($user->fresh()->phone);

        $this->actingAs($user)->postJson('/api/v1/account/phone/verify', ['phone' => self::PHONE, 'code' => $this->sent[0]['code']])
            ->assertOk()
            ->assertJsonPath('data.phone', self::PHONE)
            ->assertJsonPath('data.completion.phone', true);

        $user->refresh();
        $this->assertSame(self::PHONE, $user->phone);
        $this->assertNotNull($user->phone_verified_at);
    }

    public function test_wrong_code_does_not_verify_and_locks_after_five_tries(): void
    {
        $user = $this->member();
        $this->actingAs($user)->postJson('/api/v1/account/phone/send', ['phone' => self::PHONE])->assertOk();
        $wrong = $this->sent[0]['code'] === '000000' ? '111111' : '000000';

        $this->actingAs($user)->postJson('/api/v1/account/phone/verify', ['phone' => self::PHONE, 'code' => $wrong])
            ->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->assertNull($user->fresh()->phone_verified_at);

        for ($i = 0; $i < 4; $i++) {
            $this->actingAs($user)->postJson('/api/v1/account/phone/verify', ['phone' => self::PHONE, 'code' => $wrong]);
        }

        // Kode yang benar pun ditolak setelah kunci.
        $this->actingAs($user)->postJson('/api/v1/account/phone/verify', ['phone' => self::PHONE, 'code' => $this->sent[0]['code']])
            ->assertUnprocessable();
        $this->assertNull($user->fresh()->phone_verified_at);
    }

    public function test_number_of_another_account_is_rejected_before_any_message_is_sent(): void
    {
        $this->member(['email' => 'pemilik@tuffero.test', 'phone' => self::PHONE, 'phone_verified_at' => now()]);
        $user = $this->member();

        $this->actingAs($user)->postJson('/api/v1/account/phone/send', ['phone' => self::PHONE])
            ->assertUnprocessable()->assertJsonValidationErrors('phone');
        $this->assertSame([], $this->sent);
        $this->assertNull($user->fresh()->phone);
    }

    public function test_verified_number_cannot_be_replaced_from_the_account_page(): void
    {
        $user = $this->member(['phone' => '+628110000011', 'phone_verified_at' => now()]);

        $this->actingAs($user)->postJson('/api/v1/account/phone/send', ['phone' => self::PHONE])->assertUnprocessable();
        $this->assertSame([], $this->sent);
        $this->assertSame('+628110000011', $user->fresh()->phone);
    }

    public function test_phone_endpoints_reject_guests_staff_and_invalid_numbers(): void
    {
        $this->postJson('/api/v1/account/phone/send', ['phone' => self::PHONE])->assertUnauthorized();
        $this->postJson('/api/v1/account/phone/verify', ['phone' => self::PHONE, 'code' => '123456'])->assertUnauthorized();

        $this->seed(RolePermissionSeeder::class);
        $staff = $this->member()->assignRole('store-admin');
        // D-207: sesi toko tidak mengenal staf, jadi bagi endpoint pelanggan staf adalah tamu.
        $this->actingAs($staff)->postJson('/api/v1/account/phone/send', ['phone' => self::PHONE])->assertUnauthorized();

        $this->actingAs($this->member(['email' => 'salah@tuffero.test']))->postJson('/api/v1/account/phone/send', ['phone' => '12345'])
            ->assertUnprocessable()->assertJsonValidationErrors('phone');
        $this->assertSame([], $this->sent);
    }

    public function test_failed_delivery_is_reported_without_saving_the_number(): void
    {
        $this->failing = true;
        $user = $this->member();

        $this->actingAs($user)->postJson('/api/v1/account/phone/send', ['phone' => self::PHONE])->assertStatus(503);
        $this->assertNull($user->fresh()->phone);
    }
}
