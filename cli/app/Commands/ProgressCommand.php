<?php

namespace App\Commands;

class ProgressCommand extends RunCommand
{
    protected $signature = 'progress {run : Run id} {label : Step label} {--detail= : Longer detail}';

    protected $description = 'Report a progress step for a run';

    protected function perform(): int
    {
        $r = $this->api()->post($this->runPath('progress'), array_filter([
            'label' => $this->argument('label'),
            'detail' => $this->option('detail'),
        ]));

        return $this->done($r, 'Progress recorded.');
    }
}
