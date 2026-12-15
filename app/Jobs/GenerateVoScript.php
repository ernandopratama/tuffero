<?php

namespace App\Jobs;

use App\Services\VoScriptGenerator;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Membuat tiga naskah VO di belakang layar. Tidak diulang otomatis supaya biaya AI tidak berlipat; tim memakai tombol Coba lagi.
 * Batas waktu di bawah `DB_QUEUE_RETRY_AFTER` (330) supaya pekerja lain tidak mengambil job yang masih berjalan.
 */
class GenerateVoScript implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 280;

    public int $uniqueFor = 600;

    public function __construct(public int $generationId) {}

    public function uniqueId(): string
    {
        return (string) $this->generationId;
    }

    public function handle(VoScriptGenerator $generator): void
    {
        $generator->runGeneration($this->generationId);
    }

    public function failed(?Throwable $exception): void
    {
        app(VoScriptGenerator::class)->failGeneration($this->generationId, 'Gagal diproses. Coba lagi.');
    }
}
