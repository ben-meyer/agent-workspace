<?php

namespace App\Commands;

use App\Support\ApiException;

class SkillCommand extends WsCommand
{
    protected $signature = 'skill {slug : Skill slug} {--install-dir=. : Directory to install into (creates <dir>/<slug>/)}';

    protected $description = 'Download the pinned skill package (SKILL.md + files) and print its hash';

    protected function perform(): int
    {
        $slug = $this->argument('slug');
        $r = $this->api()->get('skills/'.rawurlencode($slug));
        $skill = $r['skill'] ?? [];

        $root = rtrim($this->option('install-dir'), '/').'/'.basename($slug);
        $this->write($root, 'SKILL.md', (string) ($skill['skill_md'] ?? ''));

        // files may be a list of {path, content} or a map of path => content
        foreach ((array) ($skill['files'] ?? []) as $k => $f) {
            $path = is_array($f) ? ($f['path'] ?? null) : $k;
            $content = is_array($f) ? ($f['content'] ?? $f['body'] ?? '') : $f;
            if (is_string($path)) {
                $this->write($root, $path, (string) $content);
            }
        }

        if (! $this->json($r + ['installed_to' => $root])) {
            $this->info("Installed {$slug} v".($skill['version'] ?? '?')." to {$root}");
            $this->line('hash: '.($skill['hash'] ?? ''));
        }

        return 0;
    }

    private function write(string $root, string $rel, string $content): void
    {
        $parts = array_filter(explode('/', str_replace('\\', '/', $rel)), fn ($p) => $p !== '' && $p !== '.');
        // Skill content is untrusted: refuse traversal outside the install directory.
        if (! $parts || in_array('..', $parts, true) || str_starts_with($rel, '/')) {
            throw new ApiException("Refusing to write unsafe path: {$rel}", 1, 'unsafe_path');
        }
        $path = $root.'/'.implode('/', $parts);
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }
        file_put_contents($path, $content);
    }
}
