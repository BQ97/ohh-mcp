<?php

namespace App\Mcp\Tools;

use App\Mcp\Database\DbConnectionResolver;
use App\Mcp\Responses\ErrorResponse;
use App\Mcp\Responses\JsonResponse;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('db_schema_projects')]
#[IsReadOnly]
class DbSchemaProjects extends Tool
{
    /**
     * Tool 描述
     */
    protected string $description = <<<'MARKDOWN'
        List the database connections (projects) this server can query, then use one of the returned
        identifiers as the `project` parameter of db_schema_tables, db_schema_table_detail and db_select_query.

        Always call this tool first. Never guess project identifiers.

        Optional:
        - keyword: case-insensitive filter across project name, description and database name
        - check_connection: when true, each connection is tested and its status is reported (default false)

        Example: {"keyword": "house"}
    MARKDOWN;

    /**
     * 输入 Schema
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'keyword' => $schema->string()
                ->description('Optional filter. Every whitespace/comma separated term must appear in the project name, description or database name.'),
            'check_connection' => $schema->boolean()
                ->description('Whether to test each connection. Defaults to false to keep the listing fast.')
                ->default(false),
        ];
    }

    /**
     * 执行 Tool
     */
    public function handle(Request $request): Response
    {
        $keyword = trim($request->string('keyword')->toString());
        $checkConnection = $request->boolean('check_connection', false);

        try {
            $projects = DbConnectionResolver::describeAvailableProjects(
                $keyword !== '' ? $keyword : null,
                $checkConnection,
            );
        } catch (\Throwable $e) {
            return ErrorResponse::generic('Failed to list database connections: '.$e->getMessage(), 'Database Error');
        }

        $payload = [
            'count' => count($projects),
            'projects' => $projects,
        ];

        if ($projects === []) {
            $payload['hint'] = $keyword !== ''
                ? "No project matched the keyword '{$keyword}'. Call this tool without a keyword to list every project."
                : 'No database connections are configured. Add connections to config/mcp_projects.php.';
        }

        return JsonResponse::make($payload);
    }
}
