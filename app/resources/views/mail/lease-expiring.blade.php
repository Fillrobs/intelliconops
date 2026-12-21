<x-mail::message>
# Lease expiring — {{ $context['vm_name'] ?? 'VM' }}

{{ $body ?? 'The lease for this virtual machine is about to expire. Action may be required to extend it or the VM may be stopped.' }}

@if(!empty($context))
<x-mail::table>
| Detail | Value |
|--------|-------|
@if(!empty($context['vm_name']))
| VM | {{ $context['vm_name'] }} |
@endif
@if(!empty($context['expires_at']))
| Expires | {{ $context['expires_at'] }} |
@endif
@if(!empty($context['days_remaining']))
| Remaining | {{ $context['days_remaining'] }} day(s) |
@endif
</x-mail::table>
@endif

@if($actionUrl)
<x-mail::button :url="$actionUrl" color="warning">
Manage lease
</x-mail::button>
@endif

Thanks,<br>
{{ config('app.name') }}
</x-mail::message>
