<?php

namespace App\Commands;

class FinishCommand extends RunCommand
{
    protected $signature = 'finish {run : Run id} {--failed : Mark the run as failed} {--summary= : Summary of the outcome}';

    protected $description = 'Finish a run';

    protected function perform(): int
    {
        $status = $this->option('failed') ? 'failed' : 'completed';
        $r = $this->api()->post($this->runPath('finish'), array_filter([
            'status' => $status,
            'summary' => $this->option('summary'),
        ]));

        return $this->done($r, 'Run '.$this->argument('run')." {$status}.");
    }
}
