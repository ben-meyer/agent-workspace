<?php

namespace App\Commands;

class WhoamiCommand extends WsCommand
{
    protected $signature = 'whoami';

    protected $description = 'Show the agent, its principal, scopes and budget';

    protected function perform(): int
    {
        $me = $this->api()->get('me');
        if ($this->json($me)) {
            return 0;
        }
        // The API puts the name and handle on `member`; older fixtures put them on `agent`.
        $a = ($me['member'] ?? []) + ($me['agent'] ?? []);
        $role = $me['agent']['role'] ?? null;
        $this->line('<options=bold>'.($a['name'] ?? '?').'</> '.(isset($a['handle']) ? '@'.ltrim($a['handle'], '@') : '').($role ? " · {$role}" : ''));
        foreach (['manager' => 'Manager'] as $k => $label) {
            if (! empty($me[$k])) {
                $v = $me[$k];
                $this->line("{$label}: ".(is_array($v) ? ($v['name'] ?? json_encode($v)) : $v));
            }
        }
        if (! empty($me['scopes'])) {
            $this->line('Scopes: '.implode(', ', (array) $me['scopes']));
        }
        foreach (['budget' => 'Budget', 'limits' => 'Limits'] as $k => $label) {
            if (! empty($me[$k]) && is_array($me[$k])) {
                $this->line("{$label}: ".collect($me[$k])->map(fn ($v, $key) => $key.'='.(is_scalar($v) ? $v : json_encode($v)))->implode(', '));
            }
        }

        return 0;
    }
}
