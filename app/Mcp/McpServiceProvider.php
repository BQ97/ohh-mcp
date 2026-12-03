<?php

namespace App\Mcp;

use Illuminate\Support\ServiceProvider;
use Laravel\Mcp\Facades\Mcp;

class McpServiceProvider extends ServiceProvider
{
    /**
     * Register MCP services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap MCP services.
     */
    public function boot(): void
    {
        // stdio 模式：php artisan mcp:start database
        Mcp::local('database', DatabaseServer::class);

        // HTTP/SSE 模式在 routes/ai.php 中通过 Mcp::web() 注册
    }
}
