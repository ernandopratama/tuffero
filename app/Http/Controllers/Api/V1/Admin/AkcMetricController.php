<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\AkcAccountMetric;
use App\Models\AkcStory;
use App\Models\AkcStoryMetric;
use App\Models\AuditLog;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Metrik @alurkisahcerita (D-188 tahap 5a), diisi manual. Lihat: Admin AKC, Pemilik, Super Admin (`akc.metrics`).
 * Catat dan hapus: Admin AKC dan Super Admin (`akc.metrics` + `akc.manage`). Mengirim periode atau tanggal yang sama memperbarui catatannya.
 */
class AkcMetricController extends Controller
{
    use ApiResponse;

    private const NUMBER = ['nullable', 'integer', 'min:0', 'max:9999999999'];

    public function index(Request $request): JsonResponse
    {
        $accounts = AkcAccountMetric::with('recorder:id,name')->orderByDesc('period_end')->orderBy('period_days')->limit(90)->get();
        $stories = AkcStory::where('status', AkcStory::POSTED)->orderByDesc('posted_at')->limit(100)->get(['id', 'public_id', 'number', 'title', 'format', 'posted_at']);
        $latest = AkcStoryMetric::whereIn('akc_story_id', $stories->pluck('id'))->orderByDesc('measured_on')->get()->unique('akc_story_id')->keyBy('akc_story_id');

        return $this->success('Metrics retrieved.', [
            'can_record' => $request->user()->can('akc.manage'),
            'periods' => AkcAccountMetric::PERIODS,
            'accounts' => $accounts->map(fn (AkcAccountMetric $m) => [
                'id' => $m->public_id, 'period_days' => $m->period_days, 'period_end' => $m->period_end->toDateString(),
                ...$m->only(AkcAccountMetric::NUMBERS), 'source' => $m->source, 'recorder' => $m->recorder?->name,
            ])->values(),
            'stories' => $stories->map(fn (AkcStory $s) => [
                'id' => $s->public_id, 'number' => $s->number, 'title' => $s->title, 'format' => $s->format, 'posted_at' => $s->posted_at,
                'latest' => ($m = $latest->get($s->id)) ? ['id' => $m->public_id, 'measured_on' => $m->measured_on->toDateString(), 'post_url' => $m->post_url, ...$m->only(AkcStoryMetric::NUMBERS)] : null,
            ])->values(),
        ]);
    }

    public function storeAccount(Request $request): JsonResponse
    {
        $data = $request->validate([
            'period_days' => ['required', Rule::in(AkcAccountMetric::PERIODS)],
            'period_end' => ['required', 'date', 'before_or_equal:today'],
            'followers_total' => ['required', 'integer', 'min:0', 'max:9999999999'],
            ...array_fill_keys(array_diff(AkcAccountMetric::NUMBERS, ['followers_total']), self::NUMBER),
        ], ['followers_total.required' => 'Isi total followers.', 'period_end.before_or_equal' => 'Tanggal tidak boleh di masa depan.']);

        $metric = DB::transaction(function () use ($data, $request) {
            $metric = AkcAccountMetric::where('period_days', $data['period_days'])->whereDate('period_end', $data['period_end'])->lockForUpdate()->first() ?? new AkcAccountMetric;
            $metric->forceFill(['recorded_by_user_id' => $request->user()->id]);
            AuditLog::saveWithAudit($metric, $data, 'akc_metric.account_saved', $request->user());

            return $metric;
        });

        return $this->success('Account metric saved.', ['id' => $metric->public_id], 201);
    }

    public function destroyAccount(Request $request, AkcAccountMetric $metric): JsonResponse
    {
        AuditLog::record('akc_metric.account_deleted', $metric, ['period_days' => $metric->period_days, 'period_end' => $metric->period_end->toDateString()], $request->user()->id);
        $metric->delete();

        return $this->success('Account metric deleted.');
    }

    public function storeStory(Request $request, AkcStory $story): JsonResponse
    {
        if ($story->status !== AkcStory::POSTED) {
            throw ValidationException::withMessages(['story' => 'Metrik hanya untuk cerita yang sudah diposting.']);
        }
        $data = $request->validate([
            'measured_on' => ['required', 'date', 'before_or_equal:today'],
            // Hanya tautan postingan Instagram, supaya tautan yang ditampilkan ke tim tidak mengarah ke situs lain.
            'post_url' => ['nullable', 'string', 'max:500', 'regex:#^https://(www\.)?instagram\.com/[A-Za-z0-9_./?=&-]+$#'],
            ...array_fill_keys(AkcStoryMetric::NUMBERS, self::NUMBER),
        ], ['post_url.regex' => 'Tautan harus tautan postingan instagram.com.', 'measured_on.before_or_equal' => 'Tanggal tidak boleh di masa depan.']);

        $metric = DB::transaction(function () use ($data, $request, $story) {
            $metric = AkcStoryMetric::where('akc_story_id', $story->id)->whereDate('measured_on', $data['measured_on'])->lockForUpdate()->first() ?? new AkcStoryMetric;
            $metric->forceFill(['akc_story_id' => $story->id, 'recorded_by_user_id' => $request->user()->id]);
            AuditLog::saveWithAudit($metric, $data, 'akc_metric.story_saved', $request->user());

            return $metric;
        });

        return $this->success('Story metric saved.', ['id' => $metric->public_id], 201);
    }

    public function destroyStory(Request $request, AkcStoryMetric $metric): JsonResponse
    {
        AuditLog::record('akc_metric.story_deleted', $metric, ['story_id' => $metric->akc_story_id, 'measured_on' => $metric->measured_on->toDateString()], $request->user()->id);
        $metric->delete();

        return $this->success('Story metric deleted.');
    }
}
