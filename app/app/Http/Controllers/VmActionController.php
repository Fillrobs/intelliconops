<?php

namespace App\Http\Controllers;

use App\Enums\JobStatus;
use App\Jobs\ManageVirtualMachine;
use App\Models\VirtualMachine;
use App\Services\IdempotencyService;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class VmActionController extends Controller
{
    public function __invoke(Request $request, VirtualMachine $virtualMachine, IdempotencyService $idempotency)
    {
        $virtualMachine->load('group.members');
        $this->authorize('manage', $virtualMachine);
        $data = $request->validate([
            'action' => ['required', Rule::in(['start', 'stop', 'restart', 'delete', 'sync'])],
        ]);

        // Idempotency: prevent duplicate day-2 actions for the same VM.
        $inFlight = $idempotency->findInFlight($virtualMachine->id, $data['action']);
        if ($inFlight) {
            return redirect()->route('jobs.show', $inFlight)->with('info', ucfirst($data['action']).' action is already in progress for this VM.');
        }

        $requestFingerprint = [
            'external_id' => $virtualMachine->external_id,
            'action' => $data['action'],
        ];

        [$job, $wasCreated] = $idempotency->firstOrCreate([
            'virtual_machine_id' => $virtualMachine->id,
            'requested_by' => $request->user()->id,
            'approved_by' => $request->user()->id,
            'approved_at' => now(),
            'action' => $data['action'],
            'status' => JobStatus::Queued,
            'request' => ['external_id' => $virtualMachine->external_id],
        ], $requestFingerprint);

        if (! $wasCreated) {
            return redirect()->route('jobs.show', $job)->with('info', ucfirst($data['action']).' action is already queued.');
        }

        $job->events()->create([
            'phase' => 'queue',
            'message' => ucfirst($data['action']).' action queued.',
            'progress' => 5,
            'created_at' => now(),
        ]);
        Audit::record("vm.{$data['action']}.requested", $virtualMachine);
        ManageVirtualMachine::dispatch($job->id);

        return redirect()->route('jobs.show', $job)->with('success', 'VM action queued.');
    }
}
