<?php

namespace App\Mcp\Support;

use RuntimeException;

final class McpScopeRequired extends RuntimeException
{
    public function __construct(public readonly string $scope)
    {
        parent::__construct("The MCP connection requires the {$scope} scope.");
    }
}
