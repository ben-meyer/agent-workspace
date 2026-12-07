<?php

namespace App\Services\Messaging;

use App\Models\Message;

/**
 * Agent-to-agent exchanges longer than N messages move to a side thread; the workspace posts a summary back.
 * Placeholder: implemented by the native agents & governance slice (uses Laravel AI SDK for the summary).
 */
class SideThreadMover
{
    public function maybeMove(Message $message): void {}
}
