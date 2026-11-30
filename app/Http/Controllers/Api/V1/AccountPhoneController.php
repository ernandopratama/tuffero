<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Account\AccountPhoneRequest;
use App\Models\User;
use App\Services\AccountCompletion;
use App\Services\PhoneOtpService;
use App\Traits\ApiResponse;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

/**
 * Member menambah dan memverifikasi nomor WhatsApp di /akun. Kode memakai PhoneOtpService yang sama dengan checkout
 * (6 digit, 5 menit, 5 percobaan, batas kirim per nomor dan IP, Turnstile). Nomor yang sudah terverifikasi tidak bisa diganti di sini.
 */
class AccountPhoneController extends Controller
{
    use ApiResponse;

    public function __construct(private PhoneOtpService $otp, private AccountCompletion $completion) {}

    public function send(AccountPhoneRequest $request): JsonResponse
    {
        $user = $request->user();
        $phone = $request->validated('phone');
        $this->guard($user, $phone);

        return $this->success('Phone OTP processed.', $this->otp->requestForAccount(
            $phone,
            (string) $request->ip(),
            $request->boolean('resend'),
            $request->validated('captcha_token'),
        ));
    }

    public function verify(AccountPhoneRequest $request): JsonResponse
    {
        $user = $request->user();
        $phone = $request->validated('phone');
        $this->guard($user, $phone);

        if (! $this->otp->verify($phone, (string) $request->validated('code'))) {
            throw ValidationException::withMessages(['code' => 'otp_invalid']);
        }

        try {
            $user->forceFill(['phone' => $phone, 'phone_verified_at' => now()])->save();
        } catch (UniqueConstraintViolationException) {
            // Nomor yang sama didaftarkan akun lain di antara pemeriksaan dan penyimpanan.
            throw ValidationException::withMessages(['phone' => 'phone_taken'])->status(422);
        }

        return $this->success('Phone verified.', ['phone' => $user->phone, 'completion' => $this->completion->status($user)]);
    }

    /** Dijalankan sebelum pesan berbiaya dikirim: nomor akun lain dan akun yang nomornya sudah terverifikasi ditolak. */
    private function guard(User $user, string $phone): void
    {
        if ($user->phone_verified_at !== null) {
            throw ValidationException::withMessages(['phone' => 'phone_already_verified'])->status(422);
        }

        if (User::where('phone', $phone)->whereKeyNot($user->getKey())->exists()) {
            throw ValidationException::withMessages(['phone' => 'phone_taken'])->status(422);
        }
    }
}
