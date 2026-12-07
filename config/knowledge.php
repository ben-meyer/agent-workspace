<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Embeddings
    |--------------------------------------------------------------------------
    | driver: "auto" uses the Laravel AI SDK when the provider has an API key and falls back to a
    | deterministic local hashed bag-of-words embedder otherwise (dev, CI, offline). "local" forces
    | the fallback, "provider" forces the SDK. Provider/model default to config('ai.default_for_embeddings')
    | and the provider's default embeddings model. Also reachable as config('workspace.knowledge.*').
    */
    'embeddings' => [
        'driver' => env('KNOWLEDGE_EMBEDDINGS', 'auto'),
        'provider' => env('KNOWLEDGE_EMBEDDINGS_PROVIDER'),
        'model' => env('KNOWLEDGE_EMBEDDINGS_MODEL'),
        'dimensions' => env('KNOWLEDGE_EMBEDDINGS_DIMENSIONS') ? (int) env('KNOWLEDGE_EMBEDDINGS_DIMENSIONS') : null,
        'fallback_dimensions' => 256,
        'batch_size' => 32,
    ],

    /*
    | Chunking: roughly 4 characters per token.
    */
    'chunk' => [
        'tokens' => 800,
        'overlap_tokens' => 100,
    ],

    'search' => [
        'default_limit' => 8,
        'max_limit' => 25,
        'excerpt_chars' => 320,
    ],

    'uploads' => [
        'disk' => env('KNOWLEDGE_DISK', 'local'),
        'max_kb' => (int) env('KNOWLEDGE_MAX_UPLOAD_KB', 10240),
        'max_files' => 20,
        'extensions' => ['txt', 'md', 'markdown', 'csv', 'json', 'html', 'htm', 'pdf', 'docx'],
        // Longest extracted text stored on the item.
        'max_text_chars' => 2_000_000,
    ],

    'skills' => [
        'max_files' => 50,
        'max_file_kb' => 512,
        'script_extensions' => ['sh', 'bash', 'zsh', 'py', 'js', 'mjs', 'cjs', 'ts', 'rb', 'ps1', 'pl', 'php'],
    ],

];
