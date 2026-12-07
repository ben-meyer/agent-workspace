<?php

/**
 * Model price table used to turn the exact token counts reported by the AI SDK into cost.
 * USD per 1 million tokens: ['provider' => ['model' => ['input' => x, 'output' => y]]].
 * Unknown models cost 0 (tokens are still counted and shown).
 */
return [
    'models' => [
        'greenpt' => [
            'green-l' => ['input' => 0.60, 'output' => 2.40],
            'green-s' => ['input' => 0.15, 'output' => 0.60],
        ],
        'anthropic' => [
            'claude-sonnet-4-5' => ['input' => 3.00, 'output' => 15.00],
            'claude-haiku-4-5' => ['input' => 1.00, 'output' => 5.00],
        ],
        'openai' => [
            'gpt-4o' => ['input' => 2.50, 'output' => 10.00],
            'gpt-4o-mini' => ['input' => 0.15, 'output' => 0.60],
        ],
    ],

    /** Providers that keep data in the EU; everything else shows the "data leaves the EU" notice. */
    'eu_providers' => ['greenpt'],

    /** Providers an owner may enable per native agent (must exist in config/ai.php). */
    'selectable_providers' => ['greenpt', 'anthropic', 'openai', 'mistral', 'gemini'],
];
