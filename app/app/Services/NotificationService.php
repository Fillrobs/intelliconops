<?php

namespace App\Services;

use App\Mail\ApprovalRequiredMail;
use App\Mail\JobCompletedMail;
use App\Mail\JobFailedMail;
use App\Mail\LeaseExpiringMail;
use App\Models\Notification;
use App\Models\User;
use App\Models\UserNotificationPreference;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;

/**
 * Central notification service.
 *
 * Fires in-app notifications (always, immediately) and
 * email notifications (if the user has not opted out).
 */
class NotificationService
{
    /**
     * Dispatch a notification for a given event.
     *
     * @param  string  $eventType  e.g. 'job.completed', 'job.failed', 'lease.expiring', 'approval.required'
     * @param  User[]|Collection  $recipients
     * @param  array  $context  payload for templates (job_id, vm_name, etc.)
     * @param  string|null  $actionUrl  link to the relevant page
     */
    public function dispatch(
        string $eventType,
        iterable $recipients,
        string $subject,
        ?string $body = null,
        array $context = [],
        ?string $actionUrl = null
    ): void {
        foreach ($recipients as $user) {
            if (! $user instanceof User) {
                continue;
            }

            // In-app notification (always, unless user opted out)
            if (UserNotificationPreference::wantsInApp($user, $eventType)) {
                Notification::create([
                    'user_id' => $user->id,
                    'type' => $eventType,
                    'level' => $this->levelFor($eventType),
                    'subject' => $subject,
                    'body' => $body,
                    'context' => $context,
                    'action_url' => $actionUrl,
                ]);
            }

            // Email notification
            if (UserNotificationPreference::wantsEmail($user, $eventType)) {
                $this->sendEmail($user, $eventType, $subject, $body, $context, $actionUrl);
            }
        }
    }

    protected function sendEmail(User $user, string $eventType, string $subject, ?string $body, array $context, ?string $actionUrl): void
    {
        $mailable = match ($eventType) {
            'job.completed' => new JobCompletedMail($subject, $body, $context, $actionUrl),
            'job.failed' => new JobFailedMail($subject, $body, $context, $actionUrl),
            'lease.expiring' => new LeaseExpiringMail($subject, $body, $context, $actionUrl),
            'approval.required' => new ApprovalRequiredMail($subject, $body, $context, $actionUrl),
            'workflow.approval.approved' => new JobCompletedMail($subject, $body, $context, $actionUrl),
            'workflow.approval.rejected' => new JobFailedMail($subject, $body, $context, $actionUrl),
            default => new JobCompletedMail($subject, $body, $context, $actionUrl),
        };

        try {
            Mail::to($user->email)->queue($mailable);
        } catch (\Throwable $e) {
            // Log but never crash — notifications are best-effort
            logger()->warning("NotificationService: failed to send email to {$user->email} for {$eventType}", [
                'error' => $e->getMessage(),
            ]);
        }
    }

    protected function levelFor(string $eventType): string
    {
        return match ($eventType) {
            'job.completed' => 'success',
            'job.failed' => 'error',
            'lease.expiring' => 'warning',
            'approval.required' => 'warning',
            'workflow.approval.approved' => 'success',
            'workflow.approval.rejected' => 'error',
            default => 'info',
        };
    }
}
