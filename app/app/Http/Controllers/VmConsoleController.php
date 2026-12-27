<?php

namespace App\Http\Controllers;

use App\Models\CommandTemplate;
use App\Models\VirtualMachine;
use App\Services\AzureRemoteConsole;
use App\Services\WorkerExecutionGrantService;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Throwable;

class VmConsoleController extends Controller
{
    public function grant(Request $request, VirtualMachine $virtualMachine, WorkerExecutionGrantService $grants): JsonResponse
    {
        $this->authorize('manage', $virtualMachine);
        abort_unless($request->user()->hasPermission('console.use'), 403);
        abort_unless($virtualMachine->status === 'running'
            && filled($virtualMachine->private_ip)
            && in_array($virtualMachine->provider, ['azure', 'aws', 'gcp'], true), 409, 'The VM is not eligible for the SSH console.');
        $body = $virtualMachine->private_ip."\n".$virtualMachine->provider;
        [$grant, $token] = $grants->issue('/v1/console/ws', $body, null);
        Audit::record('vm.console_grant_issued', $virtualMachine, null, [
            'grant_id' => $grant->id,
            'endpoint' => '/v1/console/ws',
            'expires_at' => $grant->expires_at?->toIso8601String(),
        ]);

        return response()->json([
            'grant' => $token,
            'expires_at' => $grant->expires_at->toIso8601String(),
        ])->header('Cache-Control', 'no-store');
    }

    public function __invoke(
        Request $request,
        VirtualMachine $virtualMachine,
        AzureRemoteConsole $console,
    ): JsonResponse {
        abort_unless($virtualMachine->provider === 'azure', 422, 'Remote console is currently available for Azure VMs only.');
        abort_unless($virtualMachine->status === 'running', 409, 'The VM must be running.');

        $data = $request->validate([
            'command' => ['required_without:template_name', 'string', 'max:4000'],
            'template_name' => ['required_without:command', 'string', 'max:100'],
            'template_params' => ['nullable', 'array'],
            'template_params.*' => ['nullable', 'string', 'max:200'],
            'break_glass' => ['nullable', 'boolean'],
        ]);

        $breakGlass = (bool) ($data['break_glass'] ?? false);

        if ($breakGlass) {
            abort_unless(
                $request->user()->can_use_break_glass,
                403,
                'Break-glass console mode requires a separate permission. Use an approved command template instead.'
            );

            $command = $data['command'] ?? '';
            if (blank($command)) {
                throw ValidationException::withMessages([
                    'command' => 'A command is required in break-glass mode.',
                ]);
            }

            $mode = 'break_glass';
        } else {
            $template = CommandTemplate::approved()
                ->where('name', $data['template_name'] ?? '')
                ->first();

            if (! $template) {
                throw ValidationException::withMessages([
                    'template_name' => 'Please select an approved command template.',
                ]);
            }

            $params = $data['template_params'] ?? [];

            foreach ($template->parameterDefinitions() as $key => $def) {
                if (($def['required'] ?? false) && blank($params[$key] ?? null)) {
                    throw ValidationException::withMessages([
                        "template_params.{$key}" => ($def['label'] ?? $key).' is required.',
                    ]);
                }
                if (($def['pattern'] ?? null) && ! blank($params[$key] ?? null)) {
                    if (! preg_match('/'.$def['pattern'].'/', $params[$key])) {
                        throw ValidationException::withMessages([
                            "template_params.{$key}" => ($def['label'] ?? $key).' contains invalid characters.',
                        ]);
                    }
                }
            }

            $command = $template->render($params);
            $mode = 'template';
        }

        Audit::record('vm.console_command', $virtualMachine, null, [
            'command_sha256' => hash('sha256', $command),
            'command_length' => strlen($command),
            'mode' => $mode,
            'template_name' => $data['template_name'] ?? null,
        ]);

        try {
            return response()->json([
                'ok' => true,
                'output' => $console->execute($virtualMachine, $command),
                'mode' => $mode,
            ]);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json([
                'ok' => false,
                'message' => str($exception->getMessage())->limit(2000)->toString(),
            ], 502);
        }
    }

    /**
     * Return approved command templates for the UI.
     */
    public function templates(): JsonResponse
    {
        $templates = CommandTemplate::approved()
            ->orderBy('category')
            ->orderBy('sort_order')
            ->get()
            ->groupBy('category')
            ->map(fn ($group) => $group->map(fn ($t) => [
                'name' => $t->name,
                'label' => $t->label,
                'description' => $t->description,
                'parameters' => $t->parameterDefinitions(),
                'requires_confirmation' => $t->requires_confirmation,
            ]));

        return response()->json([
            'templates' => $templates,
            'can_use_break_glass' => auth()->user()->can_use_break_glass ?? false,
        ]);
    }
}
