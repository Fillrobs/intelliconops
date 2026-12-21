@extends('layouts.app')

@section('title', 'One-time setup link')
@section('content')
<div class="row justify-content-center">
    <div class="col-lg-8 col-xl-7">
        <div class="card panel-card">
            <div class="card-header"><h1 class="h5 mb-0">One-time setup link</h1></div>
            <div class="card-body">
                <div class="alert alert-warning">
                    This link grants access to <strong>{{ $managedUser->email }}</strong>. It is displayed only in this response and expires after {{ $expiresInMinutes }} minutes. Share it through a private channel and close this page when finished.
                </div>

                <label for="invitation_url" class="form-label small">Setup link</label>
                <div class="input-group mb-3">
                    <input id="invitation_url" class="form-control font-monospace" value="{{ $invitationUrl }}" readonly autocomplete="off">
                    <button type="button" class="btn btn-outline-primary" onclick="navigator.clipboard.writeText(document.getElementById('invitation_url').value)">Copy</button>
                </div>

                <a href="{{ route('users.show', $managedUser) }}" class="btn btn-primary btn-sm">Return to user</a>
            </div>
        </div>
    </div>
</div>
@endsection
