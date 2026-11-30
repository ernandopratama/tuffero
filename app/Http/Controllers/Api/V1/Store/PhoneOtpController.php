<?php

namespace App\Http\Controllers\Api\V1\Store;

use App\Http\Controllers\Controller;
use App\Http\Requests\Store\PhoneOtpRequest;
use App\Notifications\StaffEvent;
use App\Services\PhoneOtpService;
use App\Services\StaffNotifier;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * Verifikasi nomor WhatsApp tamu (D-051, D-093). Tanpa cadangan email (D-160): bila kode WhatsApp gagal terkirim, tamu diarahkan
 * menghubungi CS dan CS serta Super Admin diberi tahu.
 */
class PhoneOtpController extends Controller
{
    use ApiResponse;

    public function __construct(private PhoneOtpService $otp) {}

    public function send(PhoneOtpRequest $request, StaffNotifier $notifier): JsonResponse
    {
        // Mengikuti saklar WHATSAPP_OTP_REQUIRED: saat mati, tidak ada pesan WhatsApp berbiaya yang bisa diminta lewat endpoint ini.
        abort_unless(config('services.whatsapp.otp_required'), 404);

        $phone = $request->validated('phone');

        try {
            return $this->success('Phone OTP processed.', $this->otp->request(
                $phone,
                (string) $request->ip(),
                $request->boolean('resend'),
                $request->validated('captcha_token'),
                $request->cookie(PhoneOtpService::DEVICE_COOKIE),
                $request->boolean('probe'),
            ));
        } catch (ValidationException $e) {
            if (($e->errors()['phone'][0] ?? null) !== 'otp_unavailable') {
                throw $e;
            }

            // Checkout tamu terblokir selama kode WhatsApp gagal. CS dan Super Admin diberi tahu, paling sering sekali per 30 menit.
            if (Cache::add('phone-otp-outage-notified', true, 1800)) {
                rescue(fn () => $notifier->toRoles(['customer-service', 'super-admin'], new StaffEvent(
                    'otp_outage', 'security', 'OTP WhatsApp',
                    'Kode WhatsApp checkout gagal terkirim, jadi tamu tidak bisa checkout dan diarahkan menghubungi CS. Periksa akun Meta dan token WhatsApp',
                )), report: false);
            }

            throw $e;
        }
    }

    public function verify(PhoneOtpRequest $request): JsonResponse
    {
        abort_unless(config('services.whatsapp.otp_required'), 404);

        $phone = $request->validated('phone');

        if (! $this->otp->verify($phone, (string) $request->validated('code'))) {
            throw ValidationException::withMessages(['code' => 'otp_invalid']);
        }

        return $this->success('Phone verified.', ['verified' => true])->withCookie($this->otp->deviceCookie($phone));
    }
}
