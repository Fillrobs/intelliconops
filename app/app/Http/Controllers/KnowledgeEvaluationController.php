<?php

namespace App\Http\Controllers;

use App\Models\KnowledgeEvaluationRun;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class KnowledgeEvaluationController extends Controller
{
    public function index(Request $request): View
    {
        $this->authorizeEvaluation($request);

        return view('automation-knowledge.evaluations.index', [
            'runs' => KnowledgeEvaluationRun::query()->latest()->paginate(25),
        ]);
    }

    public function show(Request $request, KnowledgeEvaluationRun $run): View
    {
        $this->authorizeEvaluation($request);

        return view('automation-knowledge.evaluations.show', ['run' => $run]);
    }

    public function export(Request $request, KnowledgeEvaluationRun $run): StreamedResponse
    {
        $this->authorizeEvaluation($request);

        $payload = [
            'run_id' => $run->id,
            'dataset_version' => $run->dataset_version,
            'split' => $run->split,
            'modes' => $run->modes,
            'configuration_hash' => $run->configuration_hash,
            'configuration_snapshot' => $run->configuration_snapshot,
            'report' => $run->report,
        ];

        return response()->streamDownload(
            static fn () => print json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            "knowledge-evaluation-{$run->id}.json",
            ['Content-Type' => 'application/json'],
        );
    }

    private function authorizeEvaluation(Request $request): void
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->hasPermission('knowledge.evaluate'), 403);
    }
}
