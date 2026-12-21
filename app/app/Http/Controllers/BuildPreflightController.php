<?php

namespace App\Http\Controllers;

use App\Models\Blueprint;
use App\Models\VirtualMachine;
use App\Models\VmGroup;
use App\Services\BlueprintCatalogueAccess;
use App\Services\BuildPreflight;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Throwable;

class BuildPreflightController extends Controller
{
    public function __invoke(Request $request, VmGroup $group, BuildPreflight $preflight, BlueprintCatalogueAccess $catalogueAccess)
    {
        $group->load(['members', 'cloudAccount']);
        $this->authorize('create', [VirtualMachine::class, $group]);

        $provider = $group->cloudAccount->provider;
        $imageRule = match ($provider) {
            'azure' => ['required', 'string', 'max:255', 'regex:/^[^:]+:[^:]+:[^:]+:[^:]+$/'],
            'aws' => ['required', 'string', 'max:255', 'regex:/^(?:ubuntu-24\.04|ami-[a-f0-9]{8,17})$/i'],
            default => ['required', 'string', 'max:255'],
        };

        $data = $request->validate([
            'size' => ['required', 'string', 'max:100'],
            'image' => $imageRule,
            'subnet_id' => [
                Rule::requiredIf($provider === 'azure'),
                'nullable',
                'string',
                'max:1000',
            ],
            'public_ip' => ['nullable', 'boolean'],
            'zone' => ['nullable', 'string', 'max:20', 'regex:/^[a-zA-Z0-9-]+$/'],
            'blueprint_id' => ['nullable', 'exists:blueprints,id'],
        ]);
        $blueprint = isset($data['blueprint_id']) ? Blueprint::findOrFail($data['blueprint_id']) : null;
        if ($blueprint) {
            abort_unless($catalogueAccess->canConsume($blueprint, $group, $request->user()), 403);
        }

        try {
            $result = $preflight->run($group, [
                ...$data,
                'public_ip' => $request->boolean('public_ip'),
                'blueprint_version' => $blueprint?->requestableVersion(),
            ]);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json([
                'message' => strtoupper($provider).' preflight could not be completed. Check the cloud connection and try again.',
            ], 502);
        }

        return response()->json($result);
    }
}
