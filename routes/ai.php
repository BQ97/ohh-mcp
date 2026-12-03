<?php

use App\Mcp\DatabaseServer;
use Laravel\Mcp\Facades\Mcp;

/*
|--------------------------------------------------------------------------
| MCP Server Routes
|--------------------------------------------------------------------------
|
| 这里注册 MCP Server 的 HTTP 路由
| 使用 Mcp::web() 方法可以通过 HTTP 访问 MCP Server
| stdio 模式的服务器已在 App\Mcp\McpServiceProvider 中通过 Mcp::local() 注册
|
*/

// 注册数据库 MCP Server 的 HTTP 端点
// 访问地址: POST http://your-domain/mcp/database
Mcp::web('/mcp/database', DatabaseServer::class);
