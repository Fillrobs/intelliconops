<?php

namespace App\Enums;

enum JobStatus: string
{
    case PendingApproval = 'pending_approval';
    case Queued = 'queued';
    case Running = 'running';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';
}
