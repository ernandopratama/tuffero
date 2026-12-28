<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Chat pelanggan dengan CS di website (D-283) dan izin `chats.manage` untuk Customer Service dan Super Admin.
 * Jawaban FAQ yang mengarahkan ke tombol WhatsApp di chat diganti, karena tombol itu tidak ada lagi. Data lain tidak disentuh.
 */
return new class extends Migration
{
    private const PERMISSION = 'chats.manage';

    /** Urutan penting: kalimat yang lebih panjang lebih dulu. */
    private const FAQ_TEXT = [
        'answer_id' => [
            'nomor pesanan dan foto kondisi barangnya ke tim kami lewat WhatsApp (tombol di bawah)' => 'nomor pesanan ke tim kami lewat tombol Bicara dengan CS',
            'lewat WhatsApp (tombol di bawah)' => 'lewat tombol Bicara dengan CS',
            'lewat WhatsApp' => 'lewat tombol Bicara dengan CS',
        ],
        'answer_en' => [
            'on WhatsApp (button below) with your order number and a photo of the item' => 'with the Talk to customer service button and send your order number',
            'on WhatsApp (button below)' => 'with the Talk to customer service button',
            'on WhatsApp' => 'with the Talk to customer service button',
        ],
    ];

    public function up(): void
    {
        Schema::create('support_chats', function (Blueprint $table) {
            $table->id();
            $table->char('public_id', 26)->unique();
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            // Tamu: SHA-256 token di cookie HttpOnly. Satu token bisa punya beberapa percakapan berurutan.
            $table->char('guest_token_hash', 64)->nullable()->index();
            $table->string('guest_name', 100)->nullable();
            $table->string('guest_contact', 190)->nullable();
            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $table->string('locale', 2)->default('id');
            $table->string('status', 10)->default('open');
            // Sejak kapan pelanggan menunggu balasan; null = sudah dibalas.
            $table->dateTime('waiting_since')->nullable();
            $table->dateTime('reminded_at')->nullable();
            $table->dateTime('last_message_at');
            $table->dateTime('closed_at')->nullable();
            $table->string('closed_by', 10)->nullable();
            $table->unsignedBigInteger('customer_read_id')->default(0);
            $table->unsignedBigInteger('staff_read_id')->default(0);
            $table->timestamps();

            $table->index(['status', 'waiting_since']);
            $table->index(['status', 'last_message_at']);
        });

        Schema::create('support_chat_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('support_chat_id')->constrained()->cascadeOnDelete();
            $table->string('sender', 10);
            $table->string('type', 20)->default('text');
            $table->text('body')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });

        if (Schema::hasTable('permissions')) {
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            Permission::findOrCreate(self::PERMISSION, 'web');
            Role::whereIn('name', ['customer-service', 'super-admin'])->where('guard_name', 'web')->get()->each->givePermissionTo(self::PERMISSION);
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }

        foreach (DB::table('chat_faqs')->get(['id', 'answer_id', 'answer_en']) as $faq) {
            $changed = array_filter(array_map(fn (array $text, string $column) => $faq->{$column} === null ? null : strtr($faq->{$column}, $text), self::FAQ_TEXT, array_keys(self::FAQ_TEXT)));
            $new = ['answer_id' => $changed[0] ?? $faq->answer_id, 'answer_en' => $changed[1] ?? $faq->answer_en];

            if ($new !== ['answer_id' => $faq->answer_id, 'answer_en' => $faq->answer_en]) {
                DB::table('chat_faqs')->where('id', $faq->id)->update($new);
            }
        }
    }

    /** Teks FAQ tidak dikembalikan. */
    public function down(): void
    {
        Schema::dropIfExists('support_chat_messages');
        Schema::dropIfExists('support_chats');

        if (Schema::hasTable('permissions')) {
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            Permission::where('name', self::PERMISSION)->where('guard_name', 'web')->delete();
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }
};
