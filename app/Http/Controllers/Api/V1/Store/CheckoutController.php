<?php

namespace App\Http\Controllers\Api\V1\Store;

use App\Http\Controllers\Controller;
use App\Http\Middleware\SetStoreContext;
use App\Http\Requests\Store\CheckoutRequest;
use App\Models\Order;
use App\Services\CartService;
use App\Services\CheckoutService;
use App\Services\PhoneOtpService;
use App\Services\Shipping\ShippingProvider;
use App\Services\TurnstileService;
use App\Services\VisitorTracker;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Throwable;

class CheckoutController extends Controller
{
    use ApiResponse;

    public function rates(Request $request, CartService $cart, ShippingProvider $shipping): JsonResponse
    {
        $address = $request->validate([
            'postal_code' => ['required', 'string', 'regex:/^\d{5}$/'],
        ], ['postal_code.required' => 'postal_invalid', 'postal_code.regex' => 'postal_invalid']);

        $weight = $cart->summary()['weight_gram'];

        if ($weight < 1) {
            throw ValidationException::withMessages(['cart' => 'empty']);
        }

        return $this->success('Rates retrieved.', ['rates' => $shipping->rates($address, $weight)]);
    }

    public function store(CheckoutRequest $request, CheckoutService $checkout, PhoneOtpService $otp, TurnstileService $turnstile, VisitorTracker $tracker, CartService $cart): JsonResponse
    {
        $key = (string) $request->header('Idempotency-Key');

        if (! preg_match('/^[A-Za-z0-9-]{16,64}$/', $key)) {
            return $this->error('Idempotency-Key is required.', [], 400);
        }

        $data = $request->validated();
        unset($data['captcha_token']);
        $member = $request->member();
        // Hanya dari session, tidak pernah dari body. Pesanan staf bukan pesanan pelanggan.
        $data['user_id'] = $member?->id;
        // Bukti untuk D-122 (tidak dipakai menolak): IP dari koneksi, bukan dari isian pembeli.
        $data['ip_address'] = $request->ip();
        // Bahasa pesan otomatis ke pelanggan: pilihan bahasa toko (cookie tidak terenkripsi, jadi divalidasi), bawaan id.
        $data['locale'] = in_array($request->cookie(SetStoreContext::COOKIE), ['id', 'en'], true) ? $request->cookie(SetStoreContext::COOKIE) : 'id';

        // Penanda verifikasi untuk pesan otomatis. Member: kontak dari akun yang email dan nomornya terverifikasi (CheckoutRequest).
        // Tamu: bila saklar OTP menyala, wajib OTP WhatsApp (D-160). Bila mati (D-208): Turnstile, nomor member tetap wajib masuk
        // akun, dan tanpa penanda, sehingga kabar pesanan lewat email.
        $data['customer_verification'] = null;
        $data['customer_phone_verified_at'] = null;

        if ($member) {
            $data['customer_verification'] = PhoneOtpService::VIA_ACCOUNT;
            $data['customer_phone_verified_at'] = now();
        } elseif (! Order::where('idempotency_key', $key)->exists()) {
            // Kiriman ulang pesanan yang sudah tersimpan tidak diperiksa lagi (token Turnstile sekali pakai): tidak ada
            // pesanan baru, dan hak aksesnya diperiksa di bawah.
            if (config('services.whatsapp.otp_required')) {
                $data['customer_verification'] = $otp->guestVerification(
                    $request->cookie(PhoneOtpService::DEVICE_COOKIE),
                    $data['customer_phone'],
                );
                $data['customer_phone_verified_at'] = now();
            } else {
                // Turnstile lebih dulu, supaya nomor member tidak bisa ditebak massal oleh bot.
                if (! $turnstile->passes($request->validated('captcha_token'), (string) $request->ip())) {
                    throw ValidationException::withMessages(['captcha' => 'captcha_failed']);
                }

                if ($otp->isMemberPhone($data['customer_phone'])) {
                    throw ValidationException::withMessages(['customer_phone' => 'phone_requires_login']);
                }
            }
        }

        // Label kurir: member boleh mengirim ke penerima lain (alamat tersimpan); tamu selalu dirinya sendiri.
        $recipient = $member ? ($data['address']['recipient_name'] ?? null) ?: $data['customer_name'] : $data['customer_name'];
        $recipientPhone = $member ? ($data['address']['phone'] ?? null) ?: $data['customer_phone'] : $data['customer_phone'];
        unset($data['address']['recipient_name']);
        $data['address'] = [...$data['address'], 'recipient' => $recipient, 'phone' => $recipientPhone];
        // Titik peta disimpan sebagai angka 7 desimal (sekitar 1 cm), atau tidak disimpan sama sekali.
        foreach (['latitude', 'longitude'] as $field) {
            if (isset($data['address'][$field])) {
                $data['address'][$field] = round((float) $data['address'][$field], 7);
            } else {
                unset($data['address'][$field]);
            }
        }

        ['order' => $order, 'token' => $token] = $checkout->place($data, $key);

        // Kiriman ulang tanpa hak akses tidak boleh membuka pesanan orang lain.
        if (! $token && ! $request->session()->get("order_access.{$order->public_ref}")) {
            return $this->error('This request was already used.', [], 409);
        }

        $request->session()->put("order_access.{$order->public_ref}", true);

        // Statistik pengunjung (D-184): langkah corong "pesanan dibuat" dan sisa keranjang pelanggan. Tidak boleh menggagalkan pesanan.
        if ($token) {
            try {
                $tracker->event($request, 'order', $order->id);
                $tracker->snapshotCart($member, $cart->summary());
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $this->success('Order placed.', ['public_ref' => $order->public_ref, 'token' => $token], $token ? 201 : 200);
    }
}
