<?php

namespace App\Http\Controllers;

use App\Models\AiDay2Artifact;
use App\Services\AiDay2ArtifactService;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class AiDay2ArtifactController extends Controller
{
    public function __construct(private AiDay2ArtifactService $artifacts) {}

    public function show(AiDay2Artifact $artifact): JsonResponse
    {
        $artifact->loadMissing('virtualMachine.group.members');
        $this->authorize('view', $artifact->virtualMachine);
        abort_if($artifact->expires_at?->isPast(), 410, 'This artifact has expired.');

        $content = $this->artifacts->content($artifact);
        Audit::record('ai_day2.artifact_viewed', $artifact, null, ['sha256' => $artifact->sha256]);

        return response()->json([
            'id' => $artifact->id,
            'display_name' => $artifact->display_name,
            'kind' => $artifact->kind,
            'schema_version' => $artifact->schema_version,
            'size_bytes' => $artifact->size_bytes,
            'sha256' => $artifact->sha256,
            'collected_at' => $artifact->collected_at?->toIso8601String(),
            'expires_at' => $artifact->expires_at?->toIso8601String(),
            'content' => json_decode($content, true, 512, JSON_THROW_ON_ERROR),
        ])->header('Cache-Control', 'no-store');
    }

    public function download(AiDay2Artifact $artifact): Response
    {
        $artifact->loadMissing('virtualMachine.group.members');
        $this->authorize('view', $artifact->virtualMachine);
        abort_if($artifact->expires_at?->isPast(), 410, 'This artifact has expired.');

        $content = $this->artifacts->content($artifact);
        Audit::record('ai_day2.artifact_downloaded', $artifact, null, ['sha256' => $artifact->sha256]);

        return response($content, 200, [
            'Content-Type' => 'application/json; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$artifact->display_name.'"',
            'Content-Length' => (string) strlen($content),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
