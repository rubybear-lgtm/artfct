<?php

use App\Http\Middleware\AuthenticateOrgToken;
use App\Http\Middleware\McpRateLimit;
use App\Http\Middleware\ValidateMcpJsonRpcEnvelope;
use App\Mcp\Servers\ArtfctServer;
use Laravel\Mcp\Facades\Mcp;

Mcp::web('/mcp', ArtfctServer::class)
    ->middleware([
        AuthenticateOrgToken::class,
        McpRateLimit::class,
        ValidateMcpJsonRpcEnvelope::class,
    ]);

Mcp::web('/mcp/chatgpt', ArtfctServer::class)
    ->middleware([
        AuthenticateOrgToken::class.':chatgpt',
        McpRateLimit::class,
        ValidateMcpJsonRpcEnvelope::class,
    ]);
