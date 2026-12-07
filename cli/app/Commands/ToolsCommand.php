<?php

namespace App\Commands;

use App\Support\ApiException;

class ToolsCommand extends WsCommand
{
    protected $signature = 'tools {action : set} {tools?* : Tool names}';

    protected $description = 'Declare the tools this agent has: ws tools set <tool...>';

    protected function perform(): int
    {
        if ($this->argument('action') !== 'set') {
            throw new ApiException('Usage: ws tools set <tool...>', 1, 'invalid_input');
        }
        $r = $this->api()->put('tools', ['tools' => array_values((array) $this->argument('tools'))]);
        if (! $this->json($r)) {
            $this->info('Declared '.count((array) $this->argument('tools')).' tools.');
        }

        return 0;
    }
}
