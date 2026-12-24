<?php

return [

    /*
    | Enable after provider credentials and pgvector are verified. When
    | off, `artifact.created` events are recorded but never dispatched.
    */
    'enabled' => (bool) env('INDEXING_ENABLED', false),

    // Calibrated on RUB-442 tuning cases with the existing BGE reranker; not a probability.
    'minimum_search_relevance' => (float) env('SEARCH_MINIMUM_RELEVANCE', 0.05),

    /*
    | Workers AI embedding timeout for search queries only (seconds). Document
    | indexing keeps the longer CloudflareIndexingClient default. A hung query
    | embed falls back to lexical-only retrieval (RUB-516).
    */
    'embed_query_timeout_seconds' => (int) env('SEARCH_EMBED_QUERY_TIMEOUT_SECONDS', 1),

    /*
    | Where embeddings come from. A self-hosted deployment starts with none and
    | searches by full text.
    |
    |   cloudflare  Workers AI, configured in config/services.php
    |   openai      any server that speaks POST /v1/embeddings
    |   disabled    no model
    |
    | The model must return 1024 dimensions. Set `send_dimensions` for a model
    | that returns another size unless it is asked, such as OpenAI's
    | text-embedding-3-large. Run `indexing:backfill {org} --all`
    | after changing the model or turning embeddings on: vectors from
    | different models cannot be compared.
    */
    'embeddings' => [
        'driver' => env('INDEXING_EMBEDDINGS') ?: (env('ARTFCT_SELF_HOSTED', false) ? 'disabled' : 'cloudflare'),
        'url' => env('INDEXING_EMBEDDINGS_URL'),
        'key' => env('INDEXING_EMBEDDINGS_KEY'),
        // Azure OpenAI wants `api-key`.
        'key_header' => env('INDEXING_EMBEDDINGS_KEY_HEADER', 'Authorization'),
        'model' => env('INDEXING_EMBEDDINGS_MODEL'),
        'send_dimensions' => (bool) env('INDEXING_EMBEDDINGS_SEND_DIMENSIONS', false),
        // For Qwen3-Embedding. Set it to an empty value for models that take the bare query.
        'query_instruction' => env('INDEXING_EMBEDDINGS_QUERY_INSTRUCTION', 'Given a web search query, retrieve relevant passages that answer the query'),
    ],

    /*
    | What orders the search results.
    |
    |   cloudflare  Workers AI
    |   tei         Hugging Face Text Embeddings Inference, POST /rerank
    |   cohere      a gateway with Cohere's rerank API, such as LiteLLM
    |   disabled    keep the order of the vector and full-text results
    */
    'reranker' => [
        'driver' => env('INDEXING_RERANKER') ?: (env('ARTFCT_SELF_HOSTED', false) ? 'disabled' : 'cloudflare'),
        'url' => env('INDEXING_RERANKER_URL'),
        'key' => env('INDEXING_RERANKER_KEY'),
        'key_header' => env('INDEXING_RERANKER_KEY_HEADER', 'Authorization'),
        'model' => env('INDEXING_RERANKER_MODEL'),
    ],

    /*
    | What renders pages that have no text until their scripts run: `cloudflare`
    | (Browser Rendering) or `playwright` (the sidecar in scripts/renderer).
    */
    'renderer' => [
        'driver' => env('INDEXING_RENDERER') ?: (env('ARTFCT_SELF_HOSTED', false) ? 'playwright' : 'cloudflare'),
        'url' => env('INDEXING_RENDERER_URL'),
    ],

];
