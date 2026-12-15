<?php

namespace App\Jobs;

use App\Services\VoScriptGenerator;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Merevisi satu naskah VO di belakang layar. Tidak diulang otomatis supaya biaya AI tidak berlipat; tim memakai tombol Coba lagi.
 * Batas waktu di bawah `DB_QUEUE_RETRY_AFTER` (330) supaya pekerja lain tidak mengambil job yang masih berjalan.
 */
class ReviseVoScript implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 280;

    public int $uniqueFor = 600;

    public function __construct(public int $revisionId) {}

    public function uniqueId(): string
    {
        return (string) $this->revisionId;
    }

    public function handle(VoScriptGenerator $generator): void
    {
        $generator->runRevision($this->revisionId);
    }

    public function failed(?Throwable $exception): void
    {
        app(VoScriptGenerator::class)->failRevision($this->revisionId, 'Gagal diproses. Coba lagi.');
    }
}
