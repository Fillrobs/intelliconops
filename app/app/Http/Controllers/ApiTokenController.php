<?php

namespace App\Http\Controllers;

use App\Models\ApiToken;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class ApiTokenController extends Controller
{
    public function index(Request $request)
    {
        $tokens = $request->user()->apiTokens()->latest()->get();

        return view('api-tokens.index', compact('tokens'));
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:128'],
            'permissions' => ['required', 'array', 'min:1'],
            'permissions.*' => ['string'],
            'expires_at' => ['nullable', 'date', 'after:today'],
        ]);

        $raw = Str::random(48);
        $token = $request->user()->apiTokens()->create([
            'name' => $data['name'],
            'token' => ApiToken::hashToken($raw),
            'permissions' => $data['permissions'],
            'expires_at' => $data['expires_at'] ?? null,
        ]);

        // Show the raw token once — it cannot be retrieved later
        return back()->with('new_token', [
            'name' => $token->name,
            'token' => $raw,
        ]);
    }

    public function destroy(ApiToken $apiToken)
    {
        abort_unless($apiToken->user_id === request()->user()->id, 403);
        $apiToken->delete();

        return back()->with('success', "Token '{$apiToken->name}' revoked.");
    }
}
