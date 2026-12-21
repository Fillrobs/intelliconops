@extends('layouts.app')
@section('title', 'Set password')
@section('content')
<div class="login-shell">
    <div class="card border-0 shadow-lg login-card">
        <div class="card-body p-4 p-lg-5">
            <div class="brand-mark brand-mark-lg mb-4"><i class="bi bi-key"></i></div>
            <div class="eyebrow mb-2">ACCOUNT SECURITY</div>
            <h1 class="h3 fw-bold">Set your password</h1>
            <p class="text-secondary mb-4">Choose a new password for your local IntelliconOps account.</p>

            <form method="post" action="{{ route('password.update') }}">
                @csrf
                <input type="hidden" name="token" value="{{ $token }}">
                <div class="mb-3">
                    <label class="form-label">Email</label>
                    <input class="form-control form-control-lg" type="email" name="email" value="{{ old('email', $email) }}" required autocomplete="email">
                </div>
                <div class="mb-3">
                    <label class="form-label">New password</label>
                    <input class="form-control form-control-lg" type="password" name="password" required autocomplete="new-password">
                </div>
                <div class="mb-4">
                    <label class="form-label">Confirm password</label>
                    <input class="form-control form-control-lg" type="password" name="password_confirmation" required autocomplete="new-password">
                </div>
                <button class="btn btn-primary btn-lg w-100">Set password</button>
            </form>
        </div>
    </div>
</div>
@endsection
