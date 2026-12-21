<?php

namespace App\Http\Controllers;

use App\Services\Knowledge\LocalSearchContextMode;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class SearchContextController extends Controller
{
    public function index(Request $request, LocalSearchContextMode $mode): View
    {
        $this->authorizeLocalAdministrator($request);

        return view('search-context.index', [
            'currentMode' => $mode->currentMode($request),
            'configuredMode' => $mode->configuredMode(),
            'hasOverride' => $mode->override($request) !== null,
            'queryServiceEnabled' => (bool) config('knowledge-retrieval.query_service_enabled', false),
            'hybridReadiness' => $mode->hybridReadiness(),
        ]);
    }

    public function update(Request $request, LocalSearchContextMode $mode): RedirectResponse
    {
        $this->authorizeLocalAdministrator($request);

        $data = $request->validate([
            'mode' => ['required', 'in:configured,lexical,hybrid'],
        ]);

        if ($data['mode'] !== 'configured' && ! (bool) config('knowledge-retrieval.query_service_enabled', false)) {
            throw ValidationException::withMessages([
                'mode' => 'Enable the Phase 3 query service before selecting a retrieval mode.',
            ]);
        }

        if ($data['mode'] === 'hybrid') {
            $readiness = $mode->hybridReadiness();
            if (! $readiness['ready']) {
                throw ValidationException::withMessages([
                    'mode' => implode(' ', $readiness['blockers']),
                ]);
            }
        }

        $mode->setForSession($request, $data['mode'] === 'configured' ? null : $data['mode']);

        return redirect()
            ->route('search-context.index')
            ->with('success', $data['mode'] === 'configured'
                ? 'Search Context now follows the local configuration default.'
                : 'Search Context updated for this browser session.');
    }

    private function authorizeLocalAdministrator(Request $request): void
    {
        abort_unless(app()->environment('local'), 404);
        abort_unless($request->user()?->hasPermission('*') ?? false, 403);
    }
}
