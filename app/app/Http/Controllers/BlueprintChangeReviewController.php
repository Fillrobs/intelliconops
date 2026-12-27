<?php

namespace App\Http\Controllers;

use App\Models\Blueprint;
use App\Models\BlueprintChangeReview;
use App\Models\BlueprintVersion;
use App\Services\BlueprintCatalogueAdoption;
use App\Services\BlueprintChangeReviewService;
use App\Services\BlueprintIacProjectionService;
use App\Services\BlueprintSourceRedactor;
use App\Services\BlueprintSourceService;
use App\Services\IacModuleSourceService;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

class BlueprintChangeReviewController extends Controller
{
    public function moduleSource(Request $request, BlueprintChangeReview $review, IacModuleSourceService $modules)
    {
        $this->requirePermission($request, (int) $review->submitted_by === (int) $request->user()->id ? 'blueprints.submit' : 'blueprints.review');
        $data = $request->validate(['module_key' => ['required', 'string', 'max:128'], 'module_version' => ['required', 'string', 'max:32']]);
        $step = collect(IacModuleSourceService::moduleSteps($review->source_bundle['spec']))->first(fn ($step) =>
            $step['config']['module_key'] === $data['module_key'] && $step['config']['module_version'] === $data['module_version']);
        $expected = $step['config']['module_source_checksum'] ?? null;
        abort_unless(IacModuleSourceService::validChecksum($expected), 409, 'Historical module bytes were not pinned for this review.');
        try {
            return response()->json($modules->read($data['module_key'], $data['module_version'], $expected))->header('Cache-Control', 'no-store');
        } catch (\RuntimeException $exception) {
            abort(409, $exception->getMessage());
        }
    }

    public function revoke(Request $request, Blueprint $blueprint, BlueprintVersion $version, BlueprintChangeReviewService $reviews)
    {
        $this->requirePermission($request, 'blueprints.revoke');
        $this->requirePermission($request, 'blueprints.review');
        abort_unless((int) $version->blueprint_id === (int) $blueprint->id, 404);
        $data = $request->validate(['bundle_checksum' => ['required', 'string', 'size:64'], 'reason' => ['required', 'string', 'max:2000']]);
        $review = $reviews->revoke($version, $request->user(), $data['bundle_checksum'], $data['reason']);

        return $request->expectsJson() || $request->is('api/*')
            ? response()->json(['id' => $review->id, 'status' => $review->status, 'version_id' => $version->id])
            : redirect()->route('blueprints.reviews.show', $review)->with('success', 'Version approval revoked. Submit a new reviewed version before further execution.');
    }

    public function adoption(Request $request, BlueprintCatalogueAdoption $adoption)
    {
        $this->requirePermission($request, 'blueprints.view_any');
        $inventory = $adoption->inventory();

        return $request->expectsJson() || $request->is('api/*')
            ? response()->json(['data' => $inventory])
            : view('blueprints.reviews.adoption', compact('inventory'));
    }

    public function submitAdoption(Request $request, BlueprintVersion $version, BlueprintChangeReviewService $reviews)
    {
        foreach (['blueprints.author', 'blueprints.submit', 'blueprints.validate'] as $permission) {
            $this->requirePermission($request, $permission);
        }
        $data = $request->validate([
            'bundle_checksum' => ['required', 'string', 'size:64'],
            'comment' => ['nullable', 'string', 'max:2000'],
        ]);
        try {
            $review = $reviews->submitAdoption($version, $request->user(), $data['bundle_checksum'], $data['comment'] ?? null);
        } catch (HttpException $exception) {
            if ($exception->getStatusCode() === 422 && ! $request->expectsJson() && ! $request->is('api/*')) {
                return back()->with('error', $exception->getMessage());
            }
            throw $exception;
        }

        return $request->expectsJson() || $request->is('api/*')
            ? response()->json(['id' => $review->id, 'status' => $review->status], 201)
            : redirect()->route('blueprints.reviews.show', $review)->with('success', 'Baseline validated and submitted for independent approval.');
    }

    public function index(Request $request)
    {
        $this->requirePermission($request, 'blueprints.review');
        $reviews = BlueprintChangeReview::with(['blueprint', 'decisions'])->latest('id')->paginate(30);

        return view('blueprints.reviews.index', compact('reviews'));
    }

    public function show(Request $request, BlueprintChangeReview $review, BlueprintSourceRedactor $redactor, BlueprintSourceService $sources, BlueprintIacProjectionService $iacProjection)
    {
        if ((int) $review->submitted_by === (int) $request->user()->id) {
            $this->requirePermission($request, 'blueprints.submit');
        } else {
            $this->requirePermission($request, 'blueprints.review');
        }

        $review->load(['blueprint', 'validationRun', 'decisions', 'approvedVersion']);
        $source = $redactor->redact($review->source_bundle);
        $base = $review->base_source === null ? null : $redactor->redact($review->base_source);
        $openTofuProjection = $iacProjection->forReview($review, $source);
        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json([
                'id' => $review->id, 'blueprint_id' => $review->blueprint_id, 'version' => $review->version,
                'revision' => $review->revision, 'status' => $review->status, 'bundle_checksum' => $review->bundle_checksum,
                'source' => $source, 'base_source' => $base, 'decisions' => $review->decisions,
                'adoption_version_id' => $review->adoption_version_id, 'source_provenance' => $review->source_provenance,
                'approved_version_id' => $review->approvedVersion?->id,
                'open_tofu' => $openTofuProjection,
            ]);
        }

        return view('blueprints.reviews.show', [
            'review' => $review, 'source' => $source,
            'sourceJson' => $sources->pretty($source),
            'baseJson' => $base === null ? null : $sources->pretty($base),
            'openTofuProjection' => $openTofuProjection,
        ]);
    }

    public function store(Request $request, Blueprint $blueprint, BlueprintChangeReviewService $reviews)
    {
        $this->requirePermission($request, 'blueprints.author');
        $this->requirePermission($request, 'blueprints.submit');
        $data = $request->validate([
            'revision' => ['required', 'integer', 'min:1'],
            'bundle_checksum' => ['required', 'string', 'size:64'],
            'comment' => ['nullable', 'string', 'max:2000'],
        ]);
        $review = $reviews->submit($blueprint, $request->user(), (int) $data['revision'], $data['bundle_checksum'], $data['comment'] ?? null);

        return $request->expectsJson() || $request->is('api/*')
            ? response()->json(['id' => $review->id, 'status' => $review->status], 201)
            : redirect()->route('blueprints.reviews.show', $review)->with('success', 'Blueprint revision submitted for independent review.');
    }

    public function decide(Request $request, BlueprintChangeReview $review, string $decision, BlueprintChangeReviewService $reviews)
    {
        $permission = match ($decision) {
            'approved' => 'blueprints.approve',
            'declined' => 'blueprints.reject',
            'withdrawn' => 'blueprints.submit',
            default => abort(404),
        };
        $this->requirePermission($request, $permission);
        if ($decision !== 'withdrawn') {
            $this->requirePermission($request, 'blueprints.review');
        }
        $data = $request->validate([
            'bundle_checksum' => ['required', 'string', 'size:64'],
            'comment' => ['nullable', 'string', 'max:2000'],
        ]);
        $review = $reviews->decide($review, $request->user(), $decision, $data['bundle_checksum'], $data['comment'] ?? null);

        return $request->expectsJson() || $request->is('api/*')
            ? response()->json(['id' => $review->id, 'status' => $review->status, 'approved_version_id' => $review->approvedVersion?->id])
            : redirect()->route('blueprints.reviews.show', $review)->with('success', 'Blueprint change '.$decision.'.');
    }

    private function requirePermission(Request $request, string $permission): void
    {
        abort_unless($request->user()->hasPermission($permission), 403);
        $token = $request->attributes->get('api_token');
        abort_if($token && ! $token->hasPermission($permission), 403);
    }
}
