<x-mail::message>
# {{ $context['vm_name'] ?? 'VM' }} — Job failed

{{ $body ?? 'The provisioning job has failed. Please review and retry or correct the parameters.' }}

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
@if(!empty($context['error']))
| Error | {{ $context['error'] }} |
@endif
</x-mail::table>
@endif

@if($actionUrl)
<x-mail::button :url="$actionUrl" color="error">
View job
</x-mail::button>
@endif

Thanks,<br>
{{ config('app.name') }}
</x-mail::message>
