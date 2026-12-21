@extends('layouts.app')

@section('title', 'Cost dashboard')
@section('content')
<div class="d-flex justify-content-between align-items-center mb-4">
    <div>
        <div class="eyebrow">FINANCE</div>
        <h1 class="page-title">Cost dashboard</h1>
        <p class="text-secondary mb-0">Actual Azure costs imported from the Cost Management API.</p>
    </div>
    <form method="post" action="{{ route('costs.import') }}" class="d-flex gap-2">
        @csrf
        <input type="hidden" name="account" value="{{ $selectedAccountId }}">
        <input type="number" name="days" value="30" class="form-control form-control-sm" style="width:80px;" min="1" max="90" placeholder="Days">
        <button class="btn btn-outline-primary btn-sm" data-processing-label="Importing…"><i class="bi bi-cloud-download me-1"></i> Import now</button>
    </form>
</div>

{{-- Filters --}}
<div class="card panel-card mb-3">
    <div class="card-body p-3">
        <form method="get" class="row g-2 align-items-end">
            <div class="col-md-4">
                <label class="form-label small">Cloud account</label>
                <select name="account" class="form-select form-select-sm" onchange="this.form.submit()">
                    @foreach($accounts as $acct)
                    <option value="{{ $acct->id }}" @selected($selectedAccountId === $acct->id)>{{ $acct->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label small">From</label>
                <input type="date" name="from" class="form-control form-control-sm" value="{{ $from }}" onchange="this.form.submit()">
            </div>
            <div class="col-md-3">
                <label class="form-label small">To</label>
                <input type="date" name="to" class="form-control form-control-sm" value="{{ $to }}" onchange="this.form.submit()">
            </div>
        </form>
    </div>
</div>

@if($selectedAccountId)
<div class="row g-3 mb-4">
    <div class="col-md-4">
        <div class="card panel-card border-success">
            <div class="card-body text-center p-4">
                <div class="text-secondary small text-uppercase mb-1">Total cost</div>
                <div class="fs-2 fw-bold text-success">${{ number_format($totalCost, 2) }}</div>
                <div class="small text-secondary">{{ $from }} → {{ $to }}</div>
            </div>
        </div>
    </div>
    <div class="col-md-8">
        <div class="card panel-card h-100">
            <div class="card-header"><h2 class="h6 mb-0">By service</h2></div>
            <div class="table-responsive">
                <table class="table table-sm mb-0">
                    <thead><tr><th>Service</th><th class="text-end">Cost</th><th class="text-end">%</th></tr></thead>
                    <tbody>
                        @forelse($byService as $row)
                        <tr>
                            <td>{{ $row['service_name'] }}</td>
                            <td class="text-end fw-semibold">${{ number_format($row['total_cost'], 2) }}</td>
                            <td class="text-end small text-secondary">{{ $totalCost > 0 ? number_format(($row['total_cost'] / $totalCost) * 100, 1) : 0 }}%</td>
                        </tr>
                        @empty
                        <tr><td colspan="3" class="text-center text-secondary py-3">No cost data for this period. Click "Import now" to fetch from Azure.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

{{-- Daily trend --}}
@if(count($dailyTotals) > 0)
<div class="card panel-card">
    <div class="card-header"><h2 class="h6 mb-0">Daily cost trend</h2></div>
    <div class="card-body p-4">
        <div class="table-responsive" style="max-height:400px;overflow-y:auto;">
            <table class="table table-sm mb-0">
                <thead><tr><th>Date</th><th class="text-end">Cost</th></tr></thead>
                <tbody>
                    @foreach($dailyTotals as $day)
                    <tr>
                        <td>{{ $day['usage_date'] }}</td>
                        <td class="text-end fw-semibold">${{ number_format($day['total_cost'], 2) }}</td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
</div>
@endif

@else
<div class="card panel-card">
    <div class="card-body text-center py-5 text-secondary">
        <i class="bi bi-graph-up fs-1 d-block mb-2"></i>
        No Azure cloud accounts available for cost import.
    </div>
</div>
@endif

<div class="small text-secondary mt-2">
    <i class="bi bi-info-circle me-1"></i>
    Cost data is imported daily at 06:00 UTC from the Azure Cost Management API.
    Data typically has a 24–48 hour delay from Azure billing systems.
</div>
@endsection
