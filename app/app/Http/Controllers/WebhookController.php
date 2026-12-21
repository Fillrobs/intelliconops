<?php

namespace App\Http\Controllers;

use App\Models\Webhook;
use App\Services\WebhookService;
use Illuminate\Http\Request;

class WebhookController extends Controller
{
    public function index()
    {
        abort_unless(request()->user()->hasPermission('*'), 403);
        $webhooks = Webhook::with(['latestDelivery', 'creator'])->withCount('deliveries')->latest()->get();

        return view('webhooks.index', compact('webhooks'));
    }

    public function create()
    {
        abort_unless(request()->user()->hasPermission('*'), 403);

        return view('webhooks.create');
    }

    public function store(Request $request)
    {
        abort_unless(request()->user()->hasPermission('*'), 403);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:128'],
            'url' => ['required', 'url', 'max:2000'],
            'secret' => ['required', 'string', 'min:16'],
            'events' => ['required', 'array', 'min:1'],
            'events.*' => ['string', 'in:job.completed,job.failed,lease.expiring,approval.required,vm.created,vm.deleted,discovery.completed'],
            'description' => ['nullable', 'string', 'max:2000'],
        ]);

        Webhook::create([
            'name' => $data['name'],
            'url' => $data['url'],
            'secret' => $data['secret'],
            'events' => $data['events'],
            'active' => true,
            'created_by' => $request->user()->id,
            'description' => $data['description'] ?? null,
        ]);

        return redirect()->route('webhooks.index')->with('success', "Webhook '{$data['name']}' created.");
    }

    public function show(Webhook $webhook)
    {
        abort_unless(request()->user()->hasPermission('*'), 403);
        $webhook->load('creator');
        $deliveries = $webhook->deliveries()->latest()->paginate(30);

        return view('webhooks.show', compact('webhook', 'deliveries'));
    }

    public function toggle(Webhook $webhook)
    {
        abort_unless(request()->user()->hasPermission('*'), 403);
        $webhook->update(['active' => ! $webhook->active]);

        return back()->with('success', $webhook->active
            ? "Webhook '{$webhook->name}' activated."
            : "Webhook '{$webhook->name}' deactivated.");
    }

    public function destroy(Webhook $webhook)
    {
        abort_unless(request()->user()->hasPermission('*'), 403);
        $webhook->delete();

        return redirect()->route('webhooks.index')->with('success', "Webhook '{$webhook->name}' deleted.");
    }

    /**
     * Send a test payload to verify connectivity.
     */
    public function test(Webhook $webhook, WebhookService $service)
    {
        abort_unless(request()->user()->hasPermission('*'), 403);
        $service->dispatch(
            'job.completed',
            [
                'test' => true,
                'vm_name' => 'test-vm',
                'job_id' => 0,
                'action' => 'test',
                'message' => "This is a test payload from IntelliconOps for webhook '{$webhook->name}'.",
            ]
        );

        return back()->with('success', "Test payload sent to '{$webhook->name}'. Check the delivery log.");
    }
}
