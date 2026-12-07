<?php

namespace App\Services\NativeAgents\Tools;

/** Built-in workspace tool: key is tool:workspace/<name>. */
abstract class WorkspaceTool extends GovernedTool
{
    public function allowanceKey(): string
    {
        return 'tool:workspace/'.$this->name();
    }
}
