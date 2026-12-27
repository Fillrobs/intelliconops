@extends('layouts.app')
@section('title', 'Blueprint change reviews')
@section('content')
<h1 class="page-title">Blueprint change reviews</h1>
<p class="text-secondary">Inspect submitted revisions and their independent decisions.</p>
<div class="card panel-card">
    <div class="table-responsive">
        <table class="table align-middle mb-0">
            <thead><tr><th>Blueprint</th><th>Revision</th><th>Submitted by</th><th>Status</th><th>Submitted</th><th></th></tr></thead>
            <tbody>
            @forelse($reviews as $review)
                <tr>
                    <td>{{ $review->blueprint->label }} · v{{ $review->version }}</td>
                    <td>{{ $review->revision }}</td>
                    <td>{{ $review->decisions->first()?->actor_snapshot['name'] ?? 'Unknown' }}</td>
                    <td><span class="badge bg-{{ $review->status === 'approved' ? 'success' : ($review->status === 'pending' ? 'warning text-dark' : 'secondary') }}">{{ ucfirst($review->status) }}</span></td>
                    <td>{{ $review->created_at->format('d M Y H:i') }}</td>
                    <td><a href="{{ route('blueprints.reviews.show', $review) }}" class="btn btn-outline-primary btn-sm">Inspect</a></td>
                </tr>
            @empty
                <tr><td colspan="6" class="text-center text-secondary py-4">No change reviews yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>
<div class="mt-3">{{ $reviews->links() }}</div>
@endsection
