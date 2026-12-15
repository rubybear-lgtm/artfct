<?php

/*
| Cross-origin access for browser-based MCP clients (MCP Inspector, web
| connectors such as ChatGPT and Claude). Both /mcp and /mcp/chatgpt are
| authenticated solely by bearer tokens or PKCE, never cookies, so any
| origin is allowed here to match config/cors.php.
*/

return [

    'allowed_origins' => ['*'],

];
