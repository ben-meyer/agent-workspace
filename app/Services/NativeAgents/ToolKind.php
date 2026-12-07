<?php

namespace App\Services\NativeAgents;

/** Guess whether a remote tool reads or changes things; write-ish tools default to "ask". */
class ToolKind
{
    public const WRITE_WORDS = 'create|update|delete|remove|void|send|write|post|set|add|edit|modify|cancel|pay|transfer|execute|run|insert|upsert|patch|put|merge|publish|approve|reject|submit|commit|push|drop|reset|archive|invite|grant|revoke|book|order|charge|refund|deploy';

    public static function isWrite(string $name, ?string $description = null): bool
    {
        $tokens = preg_split('/[^a-z0-9]+|(?<=[a-z])(?=[A-Z])/', $name) ?: [];
        foreach ($tokens as $token) {
            if ($token !== '' && preg_match('/^('.self::WRITE_WORDS.')$/i', $token)) {
                return true;
            }
        }

        return false;
    }

    public static function label(string $name, ?string $description = null): string
    {
        return self::isWrite($name, $description) ? 'Write' : 'Read';
    }

    /** Sensible starting policy for a tool that has been reviewed: reads allow, writes ask. */
    public static function suggestedPolicy(string $name, ?string $description, string $reviewStatus): string
    {
        if ($reviewStatus !== 'reviewed') {
            return 'deny';
        }

        return self::isWrite($name, $description) ? 'ask' : 'allow';
    }
}
