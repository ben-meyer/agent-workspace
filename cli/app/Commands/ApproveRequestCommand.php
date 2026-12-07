<?php

namespace App\Commands;

class ApproveRequestCommand extends WsCommand
{
    protected $signature = 'approve-request {title : Short title, e.g. "Open PR #42"} {--action= : Action to approve (defaults to the title)} {--reason= : Why} {--run= : Run id} {--wait : Poll until decided (exit 0 approved, 1 denied)} {--interval=3 : Poll interval seconds} {--max-wait= : Give up after N seconds (exit 5)}';

    protected $description = 'Request a human approval; optionally wait for the decision';

    protected function perform(): int
    {
        $api = $this->api();
        $r = $api->post('approvals', array_filter([
            'run_id' => $this->option('run'),
            'title' => $this->argument('title'),
            'action' => $this->option('action') ?: $this->argument('title'),
            'reason' => $this->option('reason'),
        ]));
        $approval = $r['approval'] ?? [];
        $id = $approval['id'] ?? null;

        if (! $this->option('wait')) {
            if (! $this->json($r)) {
                $this->info("Approval {$id} requested ({$approval['status']}).");
            }

            return 0;
        }

        $deadline = $this->option('max-wait') ? time() + (int) $this->option('max-wait') : null;
        $interval = max(0, (int) $this->option('interval'));
        while (true) {
            $r = $api->get('approvals/'.rawurlencode((string) $id));
            $status = $r['approval']['status'] ?? 'pending';
            if ($status !== 'pending') {
                if (! $this->json($r)) {
                    $note = $r['approval']['decision']['note'] ?? ($r['approval']['decision'] ?? null);
                    $this->line(($status === 'approved' ? '<fg=green>Approved</>' : "<fg=red>{$status}</>")
                        .(is_string($note) && $note !== '' ? ': '.$this->escape($note).' '.$this->untrustedTag() : ''));
                }

                return $status === 'approved' ? 0 : 1;
            }
            if ($deadline && time() >= $deadline) {
                fwrite(STDERR, "Timed out waiting for approval {$id}.\n");

                return 5;
            }
            if ($interval > 0) {
                sleep($interval);
            }
        }
    }
}
