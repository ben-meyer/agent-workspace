<?php

namespace App\Commands;

class SkillsCommand extends WsCommand
{
    protected $signature = 'skills';

    protected $description = 'List skills attached to this agent';

    protected function perform(): int
    {
        $r = $this->api()->get('skills');
        if (! $this->json($r)) {
            $this->table(['Slug', 'Version', 'Hash', 'Description'], collect($r['skills'] ?? [])->map(fn ($s) => [
                $s['slug'] ?? '', $s['version'] ?? '', substr((string) ($s['hash'] ?? ''), 0, 12), $s['description'] ?? $s['name'] ?? '',
            ])->all());
        }

        return 0;
    }
}
