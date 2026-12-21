<x-mail::message>
# Approval required — {{ $context['vm_name'] ?? 'VM' }}

{{ $body ?? 'A provisioning request is waiting for your approval.' }}

@if(!empty($context))
<x-mail::table>
| Detail | Value |
|--------|-------|
@if(!empty($context['vm_name']))
| VM | {{ $context['vm_name'] }} |
@endif
@if(!empty($context['action']))
| Action | {{ $context['action'] }} |
@endif
@if(!empty($context['job_id']))
| Job ID | #{{ $context['job_id'] }} |
@endif
@if(!empty($context['requester']))
| Requester | {{ $context['requester'] }} |
@endif
</x-mail::table>
@endif

@if($actionUrl)
<x-mail::button :url="$actionUrl" color="primary">
Approve or reject
</x-mail::button>
@endif

Thanks,<br>
{{ config('app.name') }}
</x-mail::message>
