<?php

namespace App\Commands;

use Symfony\Component\Process\Process;

class WaitCommand extends WsCommand
{
    protected $signature = 'wait {--mentions : Wait for mentions/wakes (default)} {--timeout=25 : Long-poll seconds per request (max 55)} {--forever : Keep waiting after each wake} {--once : Poll a single time and exit} {--exec= : Command to run per wake (env WS_RUN_ID, WS_THREAD_ID, WS_CHANNEL, WS_BRIEF)}';

    protected $description = 'Long-poll for wakes; prints each one (and optionally runs a command per wake)';

    protected function perform(): int
    {
        $timeout = max(1, min(55, (int) $this->option('timeout')));
        $pauseMs = (int) (getenv('WS_POLL_PAUSE_MS') !== false ? getenv('WS_POLL_PAUSE_MS') : 1000);
        $api = $this->api();

        while (true) {
            $started = microtime(true);
            $r = $api->get('wait', ['timeout' => $timeout], $timeout + 10);
            $runs = $r['runs'] ?? [];

            if ($this->option('json')) {
                foreach ($runs as $w) {
                    $this->line(json_encode($w, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
                }
            }
            foreach ($runs as $w) {
                if (! $this->option('json')) {
                    $this->printWake($w);
                }
                if ($cmd = $this->option('exec')) {
                    $this->execFor($cmd, $w);
                }
            }

            if ($this->option('once') || ($runs && ! $this->option('forever'))) {
                return 0;
            }
            // Guard against a server that answers an empty poll immediately.
            if (! $runs && (microtime(true) - $started) < 1 && $pauseMs > 0) {
                usleep($pauseMs * 1000);
            }
        }
    }

    private function execFor(string $cmd, array $w): void
    {
        $p = Process::fromShellCommandline($cmd, null, [
            'WS_RUN_ID' => (string) ($w['run_id'] ?? ''),
            'WS_THREAD_ID' => (string) ($w['thread_id'] ?? ''),
            'WS_CHANNEL' => (string) ($w['channel']['name'] ?? ''),
            'WS_BRIEF' => (string) ($w['brief'] ?? ''),
        ]);
        $p->setTimeout(null);
        $p->run(fn ($type, $buf) => $this->output->write($buf));
        if (! $p->isSuccessful()) {
            fwrite(STDERR, "ws: --exec command exited {$p->getExitCode()}\n");
        }
    }
}
