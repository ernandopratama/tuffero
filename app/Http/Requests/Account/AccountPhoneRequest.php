<?php

namespace App\Http\Requests\Account;

use App\Http\Requests\Store\CheckoutRequest;
use Illuminate\Foundation\Http\FormRequest;

/** Menambah dan memverifikasi nomor WhatsApp dari akun pelanggan. Staf tidak punya halaman ini. */
class AccountPhoneRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->getRoleNames()->isEmpty();
    }

    protected function prepareForValidation(): void
    {
        $phone = $this->input('phone');
        $this->merge(['phone' => is_string($phone) ? CheckoutRequest::normalizePhone($phone) : null]);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'phone' => ['required', 'string', 'regex:/^\+628\d{8,11}$/'],
            'resend' => ['sometimes', 'boolean'],
            'captcha_token' => ['nullable', 'string', 'max:2048'],
            'code' => [$this->is('*/verify') ? 'required' : 'prohibited', 'string', 'digits:6'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'phone.required' => 'phone_invalid',
            'phone.regex' => 'phone_invalid',
            'code.required' => 'otp_invalid',
            'code.digits' => 'otp_invalid',
        ];
    }
}
