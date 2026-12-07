<?php

namespace App\Commands;

/** Base for the run lifecycle commands that POST to /runs/{run}/... */
abstract class RunCommand extends WsCommand
{
    protected function runPath(string $suffix): string
    {
        return 'runs/'.rawurlencode($this->argument('run')).'/'.$suffix;
    }

    protected function done(array $r, string $message): int
    {
        if (! $this->json($r)) {
            $this->info($message);
        }

        return 0;
    }
}
