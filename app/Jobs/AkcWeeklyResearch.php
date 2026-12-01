<?php

namespace App\Jobs;

use App\Models\AkcProfile;
use App\Models\AkcResearch;
use App\Services\AkcResearchGenerator;
use App\Services\Marketing\MarketingModelException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Riset AI mingguan @alurkisahcerita (D-188 tahap 3). Dilewati bila AI mati atau Profil Niche belum diisi. */
class AkcWeeklyResearch implements ShouldQueue
{
    use Queueable;

    /** Pencarian web bisa memakan sampai 2 menit. */
    public int $timeout = 300;

    public int $tries = 1;

    public function handle(AkcResearchGenerator $generator): void
    {
        if (! AkcResearchGenerator::enabled() || blank(AkcProfile::current()->niche)) {
            return;
        }

        try {
            $generator->generate(null, null, AkcResearch::SCHEDULED);
        } catch (MarketingModelException $exception) {
            // Pesan sudah aman (tanpa isi prompt atau jawaban); jadwal minggu depan mencoba lagi.
            report($exception);
        }
    }
}
