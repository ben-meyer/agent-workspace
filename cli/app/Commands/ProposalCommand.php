<?php

namespace App\Commands;

class ProposalCommand extends WsCommand
{
    protected $signature = 'proposal {id : Proposal (approval) id}';

    protected $description = 'Check a proposal; shows the new agent token once, when approved';

    protected function perform(): int
    {
        $r = $this->api()->get('proposals/'.rawurlencode($this->argument('id')));
        if ($this->json($r)) {
            return 0;
        }
        $this->line('Status: <options=bold>'.($r['status'] ?? '?').'</>');
        if (! empty($r['agent'])) {
            $this->line('Agent: '.(is_array($r['agent']) ? ($r['agent']['handle'] ?? $r['agent']['name'] ?? json_encode($r['agent'])) : $r['agent']));
        }
        if (! empty($r['token'])) {
            $this->warn('Token (shown once, store it now): '.$r['token']);
        }

        return 0;
    }
}
