<?php

namespace App\Commands;

class StartCommand extends RunCommand
{
    protected $signature = 'start {run : Run id}';

    protected $description = 'Acknowledge a wake / start a run';

    protected function perform(): int
    {
        return $this->done($this->api()->post($this->runPath('start')), 'Run '.$this->argument('run').' started.');
    }
}
