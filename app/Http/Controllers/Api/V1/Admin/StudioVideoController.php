<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Api\V1\VideoWorkerController;
use App\Http\Requests\Admin\StudioVideoRequest;
use App\Models\AuditLog;
use App\Models\MarketingDraft;
use App\Models\MarketingVideoJob;
use App\Models\StudioVideo;
use App\Models\StudioVideoAsset;
use App\Models\StudioVideoLink;
use App\Models\StudioVideoLinkComment;
use App\Models\StudioVideoShare;
use App\Models\User;
use App\Notifications\StaffEvent;
use App\Services\RoleService;
use App\Services\StaffNotifier;
use App\Services\StudioAccess;
use App\Services\StudioVideoLinkService;
use App\Services\VideoProductionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Studio Video (D-167): pembuat (`studio.manage`) membuat video bebas dari prompt (tidak harus tentang Tuffero). MFA wajib; tiap video
 * dijaga StudioVideoPolicy (D-183: pembuat, Super Admin, atau penerima bagikan lihat/edit). Produksi (mulai, revisi, setujui, batal, caption, preview, unduh) sama dengan draf Marketing lewat metode
 * bersama VideoProductionController. Tidak ada auto post (BR-19).
 */
class StudioVideoController extends VideoProductionController
{
    private const LIST = 100;

    /**
     * Daftar video yang terlihat akun ini (D-183): milik sendiri + yang dibagikan; Super Admin melihat semua. Filter `owner`
     * (public_id pembuat) dan urutan `sort` = newest (bawaan) atau oldest.
     */
    public function index(Request $request, StudioAccess $access): JsonResponse
    {
        $user = $request->user();
        abort_unless($access->canOpen($user), 403);
        $filters = $request->validate(['owner' => ['nullable', 'string', 'max:26'], 'sort' => ['nullable', 'in:newest,oldest'], 'workspace' => ['nullable', 'in:'.implode(',', array_keys(StudioVideo::WORKSPACES))]]);
        $visible = $access->visible($user)->when($filters['workspace'] ?? null, fn ($q, string $workspace) => $q->where('workspace', $workspace));
        $owners = User::whereIn('id', (clone $visible)->select('created_by_user_id'))->orderBy('name')->get(['id', 'public_id', 'name']);
        $owner = isset($filters['owner']) ? $owners->firstWhere('public_id', $filters['owner']) : null;

        $items = $visible->with(['creator:id,name,public_id', 'videoJobs.requester:id,name', 'captionGeneration', 'videoApprover:id,name', 'assets'])
            ->when($owner, fn ($q) => $q->where('created_by_user_id', $owner->id))
            ->orderBy('id', ($filters['sort'] ?? 'newest') === 'oldest' ? 'asc' : 'desc')->limit(self::LIST)->get();

        return $this->success('Studio videos retrieved.', [
            'tools' => StudioVideo::tools(),
            'languages' => config('marketing.studio_languages'),
            'voices' => config('marketing.voices'),
            'voice_default' => config('marketing.voice_default'),
            'elevenlabs' => app(VideoProductionService::class)->elevenLabs(),
            'platforms' => MarketingDraft::PLATFORMS,
            'brands' => StudioVideo::BRANDS,
            'aspect_ratios' => StudioVideo::ASPECT_RATIOS,
            // D-210: Marketing hanya membuat video brand; formulir tidak menawarkan "tanpa brand".
            'brand_required' => $access->mustUseBrand($user),
            'prompt_max' => (int) config('marketing.studio_prompt_max'),
            'can_create' => $access->creatableWorkspaces($user) !== [],
            // D-188: ruang kerja yang boleh dipilih saat membuat video, dan labelnya.
            'create_workspaces' => $access->creatableWorkspaces($user),
            'workspaces' => StudioVideo::WORKSPACES,
            'owners' => $owners->map(fn (User $u) => ['id' => $u->public_id, 'name' => $u->id === $user->id ? "{$u->name} (saya)" : $u->name])->values(),
            'items' => $items->map(fn (StudioVideo $studio) => self::presentStudio($studio))->values(),
        ]);
    }

    /** Satu video untuk halaman detail, plus daftar alat dan bahasa untuk label. */
    public function show(StudioVideo $studio): JsonResponse
    {
        $studio->load(['creator:id,name,public_id', 'videoJobs.requester:id,name', 'captionGeneration', 'videoApprover:id,name', 'assets']);

        return $this->success('Studio video retrieved.', [
            'tools' => StudioVideo::tools(),
            'languages' => config('marketing.studio_languages'),
            'voices' => config('marketing.voices'),
            'voice_default' => config('marketing.voice_default'),
            'elevenlabs' => app(VideoProductionService::class)->elevenLabs(),
            'platforms' => MarketingDraft::PLATFORMS,
            'brands' => StudioVideo::BRANDS,
            'aspect_ratios' => StudioVideo::ASPECT_RATIOS,
            'item' => self::presentStudio($studio),
            // Video AKC tidak dibagikan: seluruh tim AKC, Pemilik, dan Super Admin sudah melihatnya (D-188).
            'shares' => $studio->workspace === StudioVideo::TUFFERO && app(StudioAccess::class)->can(request()->user(), $studio, 'owner') ? self::sharesFor($studio) : null,
            'links' => self::linksFor($studio, self::canManageLinks(request()->user(), $studio)),
        ]);
    }

    // ---------------------------------------------------------------- link preview (5 Des 2026)

    /** Membuat dan mencabut link: akun yang boleh membuat video di ruang kerja ini dan punya hak edit atas video ini. */
    private static function canManageLinks(User $user, StudioVideo $studio): bool
    {
        $access = app(StudioAccess::class);

        return in_array($studio->workspace, $access->creatableWorkspaces($user), true) && $access->can($user, $studio, 'edit');
    }

    public function storeLink(Request $request, StudioVideo $studio, StudioVideoLinkService $links): JsonResponse
    {
        abort_unless(self::canManageLinks($request->user(), $studio), 403);
        $links->create($studio, $request->user());

        return $this->success('Preview link created.', ['links' => self::linksFor($studio, true)], 201);
    }

    public function destroyLink(Request $request, StudioVideo $studio, StudioVideoLink $link, StudioVideoLinkService $links): JsonResponse
    {
        abort_unless(self::canManageLinks($request->user(), $studio) && (int) $link->studio_video_id === (int) $studio->id, 403);
        $links->revoke($link, $request->user());

        return $this->success('Preview link revoked.', ['links' => self::linksFor($studio, true)]);
    }

    public function showLinkAttachment(StudioVideo $studio, StudioVideoLinkComment $comment): Response
    {
        abort_unless((int) $comment->studio_video_id === (int) $studio->id && $comment->attachment_path && Storage::disk('local')->exists($comment->attachment_path), 404);

        return Storage::disk('local')->response($comment->attachment_path, 'komentar.webp', ['Content-Type' => 'image/webp', 'Cache-Control' => 'private, max-age=600', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** "Jadikan revisi": gambar komentar masuk Bahan, komentar ditandai terpakai; teksnya diisikan ke kotak revisi oleh dashboard. */
    public function useLinkComment(Request $request, StudioVideo $studio, StudioVideoLinkComment $comment): JsonResponse
    {
        $asset = $this->videos->useLinkComment($studio, $comment, $request->user());

        return $this->success('Comment marked for revision.', [
            'asset' => $asset,
            'item' => self::presentStudio($studio->refresh()->load(['videoJobs.requester:id,name', 'captionGeneration', 'videoApprover:id,name', 'assets'])),
            'links' => self::linksFor($studio, self::canManageLinks($request->user(), $studio)),
        ]);
    }

    /** @return array{can_manage: bool, max_comments: int, valid_days: int, items: list<array<string, mixed>>, comments: list<array<string, mixed>>} */
    private static function linksFor(StudioVideo $studio, bool $canManage): array
    {
        $links = StudioVideoLink::where('studio_video_id', $studio->id)->with(['creator:id,name', 'comments.user:id,name'])->orderByDesc('id')->get();
        $number = $links->sortBy('id')->values()->mapWithKeys(fn (StudioVideoLink $link, int $i) => [$link->id => $i + 1]);

        return [
            'can_manage' => $canManage,
            'max_comments' => StudioVideoLink::MAX_COMMENTS,
            'valid_days' => StudioVideoLink::VALID_DAYS,
            'items' => $links->map(fn (StudioVideoLink $link) => [
                'id' => $link->public_id,
                'number' => $number[$link->id],
                // Token hanya untuk yang boleh mengatur link; penonton biasa cukup melihat komentar.
                'url' => $canManage && $link->isActive() ? $link->url() : null,
                'active' => $link->isActive(),
                'expires_at' => $link->expires_at,
                'revoked_at' => $link->revoked_at,
                'creator' => $link->creator?->name,
                'comments' => $link->comments->count(),
                'created_at' => $link->created_at,
            ])->values()->all(),
            'comments' => $links->flatMap(fn (StudioVideoLink $link) => $link->comments->map(fn (StudioVideoLinkComment $c) => [
                'id' => $c->public_id,
                'link' => $number[$link->id],
                'body' => $c->body,
                'at_seconds' => $c->at_seconds,
                'video_label' => $c->video_label,
                'attachment_url' => $c->attachment_path ? "/api/v1/admin/studio-videos/{$studio->public_id}/link-comments/{$c->public_id}/attachment" : null,
                'used_at' => $c->used_at,
                'used_by' => $c->user?->name,
                'created_at' => $c->created_at,
            ]))->sortByDesc('created_at')->values()->all(),
        ];
    }

    // ---------------------------------------------------------------- bagikan (D-183)

    /** Akun admin yang bisa menerima bagikan: punya role, aktif, bukan diri sendiri. */
    public function shareTargets(Request $request, StudioAccess $access): JsonResponse
    {
        // Akun yang hanya Admin AKC tidak membagikan apa pun, jadi tidak perlu melihat daftar staf Tuffero (D-188).
        abort_unless($access->canOpen($request->user()) && $access->seesTuffero($request->user()), 403);
        // Akun yang hanya Admin AKC tidak bisa melihat video Tuffero, jadi tidak ditawarkan (D-188).
        $users = User::whereHas('roles')->where('is_active', true)->whereKeyNot($request->user()->id)->with('roles')->orderBy('name')->get()
            ->filter(fn (User $u) => $access->seesTuffero($u));

        return $this->success('Share targets retrieved.', ['items' => $users->map(fn (User $u) => [
            'id' => $u->public_id, 'name' => $u->name, 'role' => RoleService::roleLabel($u->roles->first()),
        ])->values()]);
    }

    /** Bagikan "semua video saya" yang sudah diberikan. */
    public function listShares(Request $request): JsonResponse
    {
        $shares = StudioVideoShare::with('user:id,public_id,name')->where('owner_user_id', $request->user()->id)->whereNull('studio_video_id')->orderBy('id')->get();

        return $this->success('Shares retrieved.', ['items' => $shares->map(self::presentShare(...))->values()]);
    }

    /**
     * Beri atau ubah bagikan. Dengan `studio`: satu video (hanya pembuat/Super Admin). Tanpa `studio`: semua video saya
     * (butuh studio.manage). Mengirim ulang ke user yang sama mengubah haknya.
     */
    public function storeShare(Request $request, StudioAccess $access, StaffNotifier $notifier): JsonResponse
    {
        $data = $request->validate([
            'user' => ['required', 'string', 'max:26'],
            'can_edit' => ['required', 'boolean'],
            'studio' => ['nullable', 'string', 'max:26'],
        ], ['user.required' => 'Pilih akun penerima.']);
        $me = $request->user();
        $target = User::where('public_id', $data['user'])->whereHas('roles')->where('is_active', true)->first();
        if (! $target || $target->id === $me->id) {
            throw ValidationException::withMessages(['user' => 'Akun penerima tidak ditemukan.']);
        }
        if (! $access->seesTuffero($target)) {
            throw ValidationException::withMessages(['user' => 'Akun Admin AKC tidak bisa menerima video Tuffero.']);
        }
        if (! empty($data['studio'])) {
            $studio = StudioVideo::where('public_id', $data['studio'])->firstOrFail();
            abort_unless($access->can($me, $studio, 'owner'), 403);
            if ($studio->workspace === StudioVideo::AKC) {
                throw ValidationException::withMessages(['studio' => 'Video Alur Kisah Cerita sudah terlihat oleh tim AKC, Pemilik, dan Super Admin. Tidak perlu dibagikan.']);
            }
            if ((int) $studio->created_by_user_id === (int) $target->id) {
                throw ValidationException::withMessages(['user' => 'Akun ini pembuat video.']);
            }
            $key = ['owner_user_id' => $studio->created_by_user_id, 'studio_video_id' => $studio->id, 'user_id' => $target->id];
        } else {
            abort_unless($me->can('studio.manage'), 403);
            $studio = null;
            $key = ['owner_user_id' => $me->id, 'studio_video_id' => null, 'user_id' => $target->id];
        }
        // Kunci baris supaya dua klik bersamaan tidak membuat bagikan ganda (unik MySQL tidak berlaku untuk studio_video_id NULL).
        [$share, $changed] = DB::transaction(function () use ($key, $data) {
            $share = StudioVideoShare::where($key)->lockForUpdate()->first() ?? new StudioVideoShare($key);
            $changed = ! $share->exists || $share->can_edit !== (bool) $data['can_edit'];
            $share->fill(['can_edit' => (bool) $data['can_edit']])->save();

            return [$share, $changed];
        });
        // Beri tahu penerima hanya bila bagikan baru atau haknya berubah (kirim ulang yang sama tidak mengulang notifikasi).
        if ($changed) {
            $right = $share->can_edit ? 'Edit' : 'Lihat';
            $what = $studio ? "video \"{$studio->title}\"" : 'semua videonya';
            $notifier->toUser($target, new StaffEvent('studio_video_shared', 'studio', $studio->title ?? 'Semua video',
                ($share->wasRecentlyCreated ? "{$me->name} membagikan {$what} ke Anda" : "Akses Anda ke {$what} dari {$me->name} diubah").' (hak '.$right.')',
                $right === 'Edit' ? 'Anda bisa melihat, merevisi, menambah bahan, dan menyetujui.' : 'Anda bisa melihat preview, mengunduh hasil, dan menyalin caption.'));
        }
        AuditLog::record('studio_video.shared', $studio ?? $me, ['to' => $target->public_id, 'can_edit' => (bool) $data['can_edit'], 'scope' => $studio ? 'video' : 'semua'], $me->id);

        return $this->success('Share saved.', ['share' => self::presentShare($share->load('user:id,public_id,name'))], 201);
    }

    public function destroyShare(Request $request, StudioVideoShare $share, StudioAccess $access, StaffNotifier $notifier): JsonResponse
    {
        $me = $request->user();
        abort_unless((int) $share->owner_user_id === (int) $me->id || $access->isSuperAdmin($me), 404);
        $share->delete();
        AuditLog::record('studio_video.unshared', $share->studioVideo ?? $me, ['to' => $share->user?->public_id], $me->id);
        // Beri tahu penerima bahwa aksesnya dicabut (peristiwa yang sama dengan bagikan, jadi ikut pengaturan notifikasinya).
        if ($share->user) {
            $what = $share->studioVideo ? "video \"{$share->studioVideo->title}\"" : 'semua video';
            $notifier->toUser($share->user, new StaffEvent('studio_video_shared', 'studio', $share->studioVideo->title ?? 'Semua video',
                "{$me->name} mencabut akses Anda ke {$what}", self::revokeNote($share)));
        }

        return $this->success('Share removed.');
    }

    /**
     * Keterangan pencabutan yang jujur: bila penerima masih punya bagikan lain dari pembuat yang sama (satu video vs semua
     * video), sebutkan bahwa video tetap terlihat lewat bagikan itu.
     */
    private static function revokeNote(StudioVideoShare $share): string
    {
        $rest = StudioVideoShare::where('owner_user_id', $share->owner_user_id)->where('user_id', $share->user_id)->get();
        $all = $rest->firstWhere('studio_video_id', null);
        if ($share->studio_video_id && $all) {
            return 'Video ini masih bisa Anda buka lewat bagikan semua video (hak '.($all->can_edit ? 'Edit' : 'Lihat').').';
        }
        if (! $share->studio_video_id && $rest->isNotEmpty()) {
            return $rest->count().' video yang dibagikan satu per satu tetap terlihat di Studio Video Anda.';
        }

        return $share->studio_video_id ? 'Video ini tidak lagi muncul di Studio Video Anda.' : 'Video-video ini tidak lagi muncul di Studio Video Anda.';
    }

    /** @return array<int, array<string, mixed>> bagikan satu video ini + bagikan "semua video" dari pembuatnya */
    private static function sharesFor(StudioVideo $studio): array
    {
        return StudioVideoShare::with('user:id,public_id,name')->where('owner_user_id', $studio->created_by_user_id)
            ->where(fn ($q) => $q->where('studio_video_id', $studio->id)->orWhereNull('studio_video_id'))->orderBy('id')->get()
            ->map(self::presentShare(...))->values()->all();
    }

    /** @return array<string, mixed> */
    private static function presentShare(StudioVideoShare $share): array
    {
        return ['id' => $share->public_id, 'user' => ['id' => $share->user?->public_id, 'name' => $share->user?->name], 'can_edit' => $share->can_edit, 'scope' => $share->studio_video_id ? 'video' : 'semua'];
    }

    public function store(StudioVideoRequest $request, StudioAccess $access): JsonResponse
    {
        // D-188: ruang kerja dari izin pembuat. Tanpa pilihan: Tuffero bila boleh, selain itu AKC.
        $allowed = $access->creatableWorkspaces($request->user());
        $workspace = $request->validated('workspace') ?? ($allowed[0] ?? null);
        abort_unless($workspace !== null && in_array($workspace, $allowed, true), 403);

        $data = $request->studio();
        self::checkBrand($data['brand'], $workspace, $request->user(), $access);
        self::checkTool($data['video_tool'], $workspace);

        $studio = new StudioVideo($data);
        $studio->forceFill(['created_by_user_id' => $request->user()->id, 'workspace' => $workspace])->save();
        AuditLog::record('studio_video.created', $studio, ['tool' => $studio->video_tool, 'style' => $studio->video_style, 'workspace' => $workspace, 'brand' => $studio->brand], $request->user()->id);

        return $this->success('Studio video created.', ['item' => self::presentStudio($studio)], 201);
    }

    /**
     * Pintu dari Draf Konten (D-210): draf skrip video yang sudah disetujui dibuka sebagai video brand Tuffero di Studio Video. Storyboard
     * dan bahan per adegan draf ikut dikirim ke pekerja lewat `marketing_draft_id`. Satu video per draf; klik ulang membuka yang sudah ada.
     */
    public function fromDraft(Request $request, MarketingDraft $draft, StudioAccess $access): JsonResponse
    {
        $user = $request->user();
        abort_unless(in_array(StudioVideo::TUFFERO, $access->creatableWorkspaces($user), true), 403, 'Akun ini tidak bisa membuat video di Studio Video.');
        if ($draft->type !== 'video_script' || ! in_array($draft->status, [MarketingDraft::APPROVED, MarketingDraft::POSTED], true)) {
            throw ValidationException::withMessages(['studio' => 'Hanya draf skrip video yang sudah disetujui yang bisa dibuat videonya.']);
        }

        [$studio, $created] = DB::transaction(function () use ($draft, $user) {
            $draft = MarketingDraft::lockForUpdate()->findOrFail($draft->id);
            if ($existing = StudioVideo::where('marketing_draft_id', $draft->id)->first()) {
                return [$existing, false];
            }
            $tools = StudioVideo::tools();
            $tool = array_key_exists((string) $draft->video_tool, $tools) ? $draft->video_tool : array_key_first($tools);
            $styles = $tools[$tool]['styles'];
            $style = array_key_exists((string) $draft->video_style, $styles) ? $draft->video_style : (array_key_first($styles) ?? null);
            $narration = (bool) ($draft->narration ?? true);

            $studio = new StudioVideo([
                'title' => Str::limit($draft->title, 150, ''),
                'prompt' => Str::limit(trim($draft->title."\n\n".$draft->body), (int) config('marketing.studio_prompt_max'), ''),
                'video_tool' => $tool,
                'video_style' => $style,
                'narration' => $narration,
                'narration_language' => 'id',
                'voice' => $narration ? $draft->voice : null,
                'platform' => array_key_exists((string) $draft->platform, MarketingDraft::PLATFORMS) ? $draft->platform : 'instagram',
                'brand' => 'tuffero',
                'aspect_ratio' => '9:16',
            ]);
            $studio->forceFill(['created_by_user_id' => $user->id, 'workspace' => StudioVideo::TUFFERO, 'marketing_draft_id' => $draft->id])->save();
            AuditLog::record('studio_video.created', $studio, ['tool' => $tool, 'style' => $style, 'workspace' => StudioVideo::TUFFERO, 'brand' => 'tuffero', 'draft' => $draft->public_id], $user->id);

            return [$studio, true];
        });

        return $this->success($created ? 'Studio video created from draft.' : 'Studio video already exists.', ['item' => self::presentStudio($studio)], $created ? 201 : 200);
    }

    /** Isian hanya bisa diubah sebelum produksi dimulai atau setelah gagal; selebihnya lewat revisi prompt. */
    public function update(StudioVideoRequest $request, StudioVideo $studio, StudioAccess $access): JsonResponse
    {
        if (! in_array($studio->videoState(), ['idle', 'failed'], true)) {
            throw ValidationException::withMessages(['video' => 'Video sedang atau sudah diproduksi. Ubah lewat revisi prompt.']);
        }
        $data = $request->studio();
        self::checkBrand($data['brand'], $studio->workspace, $request->user(), $access);
        self::checkTool($data['video_tool'], $studio->workspace);
        $studio->update($data);
        AuditLog::record('studio_video.updated', $studio, ['tool' => $studio->video_tool, 'style' => $studio->video_style], $request->user()->id);

        return $this->success('Studio video updated.', ['item' => self::presentStudio($studio->refresh())]);
    }

    private static function checkTool(string $tool, string $workspace): void
    {
        if ($workspace !== StudioVideo::TUFFERO && in_array($tool, StudioVideo::TUFFERO_ONLY_TOOLS, true)) {
            throw ValidationException::withMessages(['video_tool' => 'Alat ini hanya untuk video ruang Tuffero.']);
        }
    }

    /**
     * D-210: brand hanya di ruang Tuffero. Akun Marketing (tanpa `studio.manage`) wajib memilih brand, jadi videonya selalu melewati
     * persetujuan; video bebas tanpa brand hanya untuk pemegang `studio.manage`.
     */
    private static function checkBrand(?string $brand, string $workspace, User $user, StudioAccess $access): void
    {
        if ($brand !== null && $workspace !== StudioVideo::TUFFERO) {
            throw ValidationException::withMessages(['brand' => 'Brand hanya untuk video ruang Tuffero.']);
        }
        if ($brand === null && $workspace === StudioVideo::TUFFERO && $access->mustUseBrand($user)) {
            throw ValidationException::withMessages(['brand' => 'Pilih brand videonya.']);
        }
        if ($brand !== null && ! $user->can('studio.brand') && ! $user->can('studio.manage')) {
            throw ValidationException::withMessages(['brand' => 'Akun ini tidak bisa membuat video brand.']);
        }
    }

    public function destroy(Request $request, StudioVideo $studio): JsonResponse
    {
        $this->videos->destroyStudio($studio, $request->user());

        return $this->success('Studio video deleted.');
    }

    /** Bahan (D-168): foto, video, PDF, atau catatan teks yang dipakai laptop editor. Jenis diperiksa dari isi berkas di service. */
    public function storeAsset(Request $request, StudioVideo $studio): JsonResponse
    {
        $request->validate(
            ['file' => ['required', 'file', 'max:'.(int) config('marketing.video_max_kb'), 'mimetypes:'.implode(',', array_keys(VideoProductionService::STUDIO_ASSET_TYPES))]],
            ['file.required' => 'Pilih berkas.', 'file.mimetypes' => 'Berkas harus foto JPG/PNG, video MP4/MOV/WebM, suara MP3/WAV/M4A, PDF, atau teks TXT.', 'file.max' => 'Berkas terlalu besar.'],
        );

        return $this->success('Asset added.', ['item' => self::presentStudio($this->videos->addStudioAsset($studio, $request->file('file'), $request->user()))], 201);
    }

    public function showAsset(StudioVideo $studio, StudioVideoAsset $asset): Response
    {
        abort_unless((int) $asset->studio_video_id === (int) $studio->id && Storage::disk('local')->exists($asset->path), 404);

        // Hanya foto, video, dan suara yang ditampilkan langsung; PDF dan teks selalu diunduh.
        return in_array($asset->kind, ['image', 'video', 'audio'], true)
            ? Storage::disk('local')->response($asset->path, $asset->original_name, ['Content-Type' => $asset->mime, 'Cache-Control' => 'private, max-age=600', 'X-Content-Type-Options' => 'nosniff'])
            : Storage::disk('local')->download($asset->path, $asset->original_name, ['Content-Type' => $asset->mime, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function destroyAsset(Request $request, StudioVideo $studio, StudioVideoAsset $asset): JsonResponse
    {
        return $this->success('Asset deleted.', ['item' => self::presentStudio($this->videos->deleteStudioAsset($studio, $asset, $request->user()))]);
    }

    public function startStudio(Request $request, StudioVideo $studio): JsonResponse
    {
        return $this->done('Video production started.', $this->videos->start($studio, $request->user()), 201);
    }

    public function reviseStudio(Request $request, StudioVideo $studio): JsonResponse
    {
        return $this->reviseFor($request, $studio);
    }

    public function approveStudio(Request $request, StudioVideo $studio, StudioAccess $access): JsonResponse
    {
        // D-210: video brand disetujui Pemilik, Admin Toko, atau Super Admin; tim Marketing hanya merevisi.
        abort_unless($access->canApprove($request->user(), $studio), 403, 'Video brand disetujui Pemilik, Admin Toko, atau Super Admin.');

        return $this->done('Video approved.', $this->videos->approve($studio, $request->user()));
    }

    /** D-211: storyboard Rekaman staf (dan Veo, D-219) disetujui pembuat video saja (keputusan pemilik 11 Des 2026). */
    public function approveStoryboard(Request $request, StudioVideo $studio): JsonResponse
    {
        abort_unless((int) $studio->created_by_user_id === (int) $request->user()->id, 403, 'Storyboard disetujui oleh pembuat video.');

        return $this->done('Storyboard approved.', $this->videos->approveStoryboard($studio, $request->user()));
    }

    /** Titik mulai lagu dan suasana serta dinamika musik per adegan pada storyboard yang menunggu persetujuan; nilai sama dengan pekerja. */
    public function storyboardAudio(Request $request, StudioVideo $studio): JsonResponse
    {
        $audio = $request->validate([
            'musik_mulai' => ['nullable', 'numeric', 'min:0', 'max:600'],
            'adegan' => ['present', 'array', 'max:40'],
            'adegan.*' => ['array'],
            ...VideoWorkerController::audioRules(),
        ]);
        // validated() membuang adegan tanpa kunci ({}); jumlah adegan tetap dari input, isinya hanya suasana/musik yang sudah divalidasi.
        $audio['adegan'] = array_values($request->input('adegan'));

        return $this->done('Storyboard audio saved.', $this->videos->storyboardAudio($studio, $audio, $request->user()));
    }

    /** Bingkai storyboard adegan ke-`scene` (mulai 1), WebP di disk privat. */
    public function storyboardFrame(StudioVideo $studio, MarketingVideoJob $job, int $scene): Response
    {
        $path = $job->storyboard['adegan'][$scene - 1]['bingkai'] ?? null;
        abort_unless((int) $job->studio_video_id === (int) $studio->id && is_string($path) && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, null, ['Content-Type' => 'image/webp', 'Cache-Control' => 'private, max-age=600', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function baseStudio(Request $request, StudioVideo $studio): JsonResponse
    {
        return $this->baseFor($request, $studio);
    }

    public function cancelStudio(Request $request, StudioVideo $studio, MarketingVideoJob $job): JsonResponse
    {
        return $this->done('Video job cancelled.', $this->videos->cancel($studio, $job, $request->user()));
    }

    public function captionStudio(Request $request, StudioVideo $studio): JsonResponse
    {
        return $this->done('Caption regenerated.', $this->videos->regenerateCaption($studio, $request->user()));
    }

    public function previewStudio(StudioVideo $studio, MarketingVideoJob $job): BinaryFileResponse
    {
        return $this->previewFor($studio, $job);
    }

    public function fileStudio(Request $request, StudioVideo $studio, string $kind): BinaryFileResponse
    {
        return $this->fileFor($request, $studio, $kind);
    }

    /** @return array<string, mixed> */
    public static function presentStudio(StudioVideo $studio): array
    {
        $studio->loadMissing('creator:id,name,public_id');

        return [
            'id' => $studio->public_id,
            'workspace' => $studio->workspace,
            'title' => $studio->title,
            'prompt' => $studio->prompt,
            'video_tool' => $studio->video_tool,
            'video_style' => $studio->video_style,
            'voice' => $studio->voice,
            'narration' => $studio->narration,
            'narration_language' => $studio->narration_language,
            'mlt_logo' => $studio->mlt_logo,
            'platform' => $studio->platform,
            'brand' => $studio->brand,
            'aspect_ratio' => $studio->aspect_ratio,
            'narration_text' => $studio->narration_text,
            'musik_mulai' => $studio->musik_mulai,
            'suasana' => $studio->suasana,
            'needs_approval' => $studio->needsApproval(),
            'can_approve' => ($user = auth()->user()) ? app(StudioAccess::class)->canApprove($user, $studio) : false,
            // D-211: hanya pembuat video yang menyetujui storyboard Rekaman staf.
            'can_approve_storyboard' => ($user = auth()->user()) && (int) $studio->created_by_user_id === (int) $user->id,
            'source_draft' => $studio->marketing_draft_id ? ['id' => $studio->sourceDraft?->public_id, 'number' => $studio->sourceDraft?->number] : null,
            'creator' => $studio->creator?->name,
            'creator_id' => $studio->creator?->public_id,
            // Level akun yang sedang login: owner, edit, atau view (D-183).
            'access' => ($user = auth()->user()) ? app(StudioAccess::class)->level($user, $studio) : null,
            'created_at' => $studio->created_at,
            'max_assets' => StudioVideoAsset::MAX_PER_VIDEO,
            'assets' => $studio->assets->map(fn (StudioVideoAsset $asset) => [
                'id' => $asset->public_id,
                'kind' => $asset->kind,
                'name' => $asset->original_name,
                'size' => $asset->size_bytes,
                'url' => "/api/v1/admin/studio-videos/{$studio->public_id}/assets/{$asset->public_id}",
            ])->values(),
            // Bahan dihapus otomatis sekian hari setelah final diunggah (D-170).
            'assets_delete_at' => $studio->final_uploaded_at && $studio->assets->isNotEmpty() ? $studio->final_uploaded_at->copy()->addDays((int) config('marketing.asset_keep_days')) : null,
            'video' => self::present($studio),
            // Gambar kecil untuk kartu daftar: cover final, atau preview terakhir (diputar sebagai bingkai pertama).
            'thumb' => $studio->final_cover_path
                ? ['type' => 'image', 'url' => $studio->videoApiBase().'/final/cover']
                : (($job = $studio->videoJobs->whereNotNull('preview_path')->sortByDesc('version')->first())
                    ? ['type' => 'video', 'url' => $studio->videoApiBase()."/jobs/{$job->public_id}/preview"]
                    : null),
        ];
    }
}
