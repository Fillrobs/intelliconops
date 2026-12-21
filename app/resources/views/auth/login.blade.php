@extends('layouts.app')
@section('title', 'Sign in')
@section('content')
<div class="login-shell">
    <div class="card border-0 shadow-lg login-card">
        <div class="card-body p-4 p-lg-5">
            <div class="brand-mark brand-mark-lg mb-4"><i class="bi bi-cloud"></i></div>
            <div class="eyebrow mb-2">INTELLICONOPS CLOUD MANAGEMENT</div>
            <h1 class="h3 fw-bold">Infrastructure control, without the sprawl.</h1>
            <p class="text-secondary mb-4">Sign in to build and manage authorised virtual machines.</p>

            @if(config('services.oidc.enabled'))
            <a href="{{ route('oidc.redirect') }}" class="btn btn-outline-primary btn-lg w-100 mb-3">
                <i class="bi bi-shield-lock me-2"></i>{{ config('services.oidc.button_label', 'Sign in with SSO') }}
            </a>
            <div class="text-center mb-3">
                <span class="text-secondary small">or sign in with email</span>
                <hr class="mt-1 mb-0">
            </div>
            @endif

            @error('oidc')
            <div class="alert alert-danger py-2 mb-3">{{ $message }}</div>
            @enderror

            <form method="post" action="{{ route('login.store') }}">
                @csrf
                <div class="mb-3"><label class="form-label">Email</label><input autofocus class="form-control form-control-lg" type="email" name="email" value="{{ old('email') }}" required></div>
                <div class="mb-3">
                    <label class="form-label" for="login_password">Password</label>
                    <div class="input-group input-group-lg">
                        <input id="login_password" class="form-control" type="password" name="password" autocomplete="current-password" required>
                        <button
                            id="toggle_login_password"
                            class="btn btn-outline-secondary"
                            type="button"
                            aria-label="Show password"
                            aria-controls="login_password"
                            aria-pressed="false"
                            title="Show password"
                        ><i class="bi bi-eye" aria-hidden="true"></i></button>
                    </div>
                </div>
                <div class="form-check mb-4"><input class="form-check-input" type="checkbox" name="remember" value="1" id="remember"><label class="form-check-label" for="remember">Keep me signed in</label></div>
                <button class="btn btn-primary btn-lg w-100">Sign in <i class="bi bi-arrow-right ms-1"></i></button>
            </form>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', () => {
    const password = document.getElementById('login_password');
    const toggle = document.getElementById('toggle_login_password');
    if (!password || !toggle) return;

    toggle.addEventListener('click', () => {
        const revealing = password.type === 'password';
        password.type = revealing ? 'text' : 'password';
        toggle.setAttribute('aria-pressed', revealing ? 'true' : 'false');
        toggle.setAttribute('aria-label', revealing ? 'Hide password' : 'Show password');
        toggle.setAttribute('title', revealing ? 'Hide password' : 'Show password');

        const icon = toggle.querySelector('i');
        icon?.classList.toggle('bi-eye', !revealing);
        icon?.classList.toggle('bi-eye-slash', revealing);
        password.focus({ preventScroll: true });
    });
});
</script>
@endpush
