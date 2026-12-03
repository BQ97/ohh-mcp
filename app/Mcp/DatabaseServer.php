<?php

namespace App\Mcp;

use App\Mcp\Tools\DbSchemaProjects;
use App\Mcp\Tools\DbSchemaTableDetail;
use App\Mcp\Tools\DbSchemaTables;
use App\Mcp\Tools\DbSelectQuery;
use Illuminate\Http\Request as HttpRequest;
use Laravel\Mcp\Enums\ErrorCode;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Transport\JsonRpcResponse;

class DatabaseServer extends Server
{
    /**
     * Server 名称
     */
    protected string $name = 'Laravel Database MCP Server (Project-Aware)';

    /**
     * Server 版本
     */
    protected string $version = '2.1.0';

    /**
     * Server 说明
     */
    protected string $instructions = <<<'MARKDOWN'
        This MCP server provides read-only access to Laravel application databases with project-aware context switching.
        
        ## Project-Aware Architecture
        
        This server supports multiple projects/databases without restarting. Each data tool call requires a `project`
        parameter that dynamically resolves to the appropriate database connection.
        
        ### How to Use
        
        1. **Always call `db_schema_projects` first** to list the available connections
        2. **Pick the project** whose name/description/database matches the user's request
        3. **Pass `project` parameter** in every db_schema_* / db_select_query call
        4. **Never hardcode or guess** project identifiers
        
        Example:
        ```json
        {
          "project": "demo_project",
          "table": "users",
          "select": ["id", "name"],
          "limit": 10
        }
        ```
        
        ## Available Tools
        
        ### 1. db_schema_projects
        List configured database connections that this server can query (no credentials returned).
        - Optional: `keyword` to match project name/description/database name
        - Optional: `check_connection` to report connection status
        
        ### 2. db_schema_tables
        List all database tables with their comments.
        - Required: `project`
        
        ### 3. db_schema_table_detail
        Get detailed schema information for a specific table (columns, indexes, foreign keys).
        - Required: `project`, `table`
        
        ### 4. db_select_query
        Execute structured SELECT queries (read-only, no raw SQL).
        - Required: `project`, `table`
        - Optional: `select`, `where`, `order_by`, `limit`, `offset`
        
        ## Security Restrictions
        
        - ✅ Only SELECT operations allowed
        - ❌ No write operations (INSERT, UPDATE, DELETE, DROP, etc.)
        - ❌ No raw SQL strings accepted
        - ✅ Structured queries only with operator whitelist
        - ✅ Maximum query limit: 100 rows
        - ✅ Automatic table/column validation
        
        ## Multi-Project Support
        
        Projects are configured in `config/mcp_projects.php`. Each project maps to a complete database configuration.
        The server dynamically switches connections at runtime based on the `project` parameter.
    MARKDOWN;

    /**
     * 注册 MCP Tools
     *
     * @var array<int, class-string<Tool>>
     */
    protected array $tools = [
        DbSchemaProjects::class,
        DbSchemaTables::class,
        DbSchemaTableDetail::class,
        DbSelectQuery::class,
    ];

    /**
     * 处理 JSON-RPC 消息，兼容手工调试时常见的请求体差异
     */
    public function handle(string $rawMessage): void
    {
        $message = $this->normalizePayload($rawMessage);

        if ($message === null) {
            $this->transport->send(JsonRpcResponse::error(
                null,
                ErrorCode::PARSE_ERROR->value,
                'Parse error: the request body is empty.',
                [
                    'hint' => 'MCP HTTP 端点需要 POST + application/json 的 JSON-RPC 2.0 请求体；如果使用 Postman/Apifox，请把 Body 切换成 raw/JSON。',
                ],
            )->toJson());

            return;
        }

        parent::handle($message);
    }

    /**
     * 去除 gzip 压缩、UTF-8 BOM、首尾空白，并兼容 form 表单提交的字段
     */
    private function normalizePayload(string $rawMessage): ?string
    {
        if (str_starts_with($rawMessage, "\x1f\x8b")) {
            $decoded = gzdecode($rawMessage);

            if ($decoded !== false) {
                $rawMessage = $decoded;
            }
        }

        if (str_starts_with($rawMessage, "\u{FEFF}")) {
            $rawMessage = substr($rawMessage, 3);
        }

        $rawMessage = trim($rawMessage);

        if ($rawMessage === '') {
            return $this->messageFromFields($this->httpFormFields());
        }

        // form-urlencoded 请求体不是 JSON，但可能携带完整的 JSON-RPC 字段
        if (! str_starts_with($rawMessage, '{') && ! str_starts_with($rawMessage, '[')) {
            parse_str($rawMessage, $fields);

            return $this->messageFromFields($fields) ?? $rawMessage;
        }

        return $rawMessage;
    }

    /**
     * @return array<string, mixed>
     */
    private function httpFormFields(): array
    {
        if (! app()->bound('request')) {
            return [];
        }

        $request = app('request');

        if (! $request instanceof HttpRequest || ! $request->isMethod('POST')) {
            return [];
        }

        return $request->request->all();
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    private function messageFromFields(array $fields): ?string
    {
        $method = $fields['method'] ?? null;

        if (! is_string($method) || $method === '') {
            return null;
        }

        $jsonrpc = $fields['jsonrpc'] ?? '2.0';
        $params = $fields['params'] ?? [];
        $id = $fields['id'] ?? null;

        if (is_string($params)) {
            $params = json_decode($params, true) ?? [];
        }

        $message = [
            'jsonrpc' => is_string($jsonrpc) && $jsonrpc !== '' ? $jsonrpc : '2.0',
            'method' => $method,
        ];

        if (is_int($id) || (is_string($id) && $id !== '')) {
            $message['id'] = $id;
        }

        if (is_array($params) && $params !== []) {
            $message['params'] = $params;
        }

        return json_encode($message, JSON_UNESCAPED_UNICODE) ?: null;
    }
}
