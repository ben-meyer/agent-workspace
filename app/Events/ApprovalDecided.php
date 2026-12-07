<?php

namespace App\Events;

use App\Models\Approval;
use Illuminate\Foundation\Events\Dispatchable;

/** Server-side event (not broadcast) so features can react to decisions. */
class ApprovalDecided
{
    use Dispatchable;

    public function __construct(public Approval $approval) {}
}
