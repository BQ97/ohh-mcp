<?php

namespace App\Mcp\Tools;

use App\Mcp\Database\DbConnectionResolver;
use App\Mcp\Guards\QueryGuard;
use App\Mcp\Responses\ErrorResponse;
use App\Mcp\Responses\JsonResponse;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('db_select_query')]
#[IsReadOnly]
class DbSelectQuery extends Tool
{
    /**
     * Tool 描述
     */
    protected string $description = <<<'MARKDOWN'
        Execute a structured SELECT query on a database table (read-only, no raw SQL allowed).

        Required: project (string), table (string)
        Optional: select (array of strings, default ["*"]), where (array of conditions), order_by (array), limit (integer, max 100, default 20), offset (integer, default 0)

        IMPORTANT: The 'project' parameter must be resolved from .ai/project.json in the business repository.
        Never hardcode or guess project identifiers.

        Example: {"project": "demo_project", "table": "users", "select": ["id", "name"], "where": [["status", "=", "active"]], "limit": 10}
    MARKDOWN;

    /**
     * 输入 Schema
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'project' => $schema->string()
                ->description('Project identifier configured in config/mcp_projects.php. REQUIRED: Must be provided.')
                ->required(),
            'table' => $schema->string()
                ->description('The name of the table to query')
                ->required(),
            'select' => $schema->array()
                ->description('Array of column names to select. Example: ["id", "name", "email"] or ["*"] for all columns')
                ->items($schema->string())
                ->default(['*']),
            'where' => $schema->array()
                ->description('Array of conditions. Each condition is [column, value] or [column, operator, value]. Allowed operators: =, !=, >, <, >=, <=, like, <>, in, not in, is null, is not null')
                ->items($schema->array()),
            'order_by' => $schema->array()
                ->description('Array of ordering clauses. Each clause is [column] or [column, "asc"|"desc"]')
                ->items($schema->array()->items($schema->string())),
            'limit' => $schema->integer()
                ->description('Maximum number of rows to return (max: 100, default: 20)')
                ->default(20),
            'offset' => $schema->integer()
                ->description('Number of rows to skip (default: 0)')
                ->default(0),
        ];
    }

    /**
     * 执行 Tool
     */
    public function handle(Request $request): Response
    {
        try {
            // 解析项目并获取数据库连接
            $project = $request->string('project')->toString();

            // 如果 project 为空，返回友好的错误信息
            if (empty($project)) {
                $availableProjects = DbConnectionResolver::getAvailableProjects();

                return ErrorResponse::missingProject($availableProjects);
            }

            $connectionName = DbConnectionResolver::resolve($project);
        } catch (\InvalidArgumentException $e) {
            // 处理项目不存在的错误
            $availableProjects = DbConnectionResolver::getAvailableProjects();

            if (str_contains($e->getMessage(), 'project_missing')) {
                return ErrorResponse::missingProject($availableProjects);
            }

            if (str_contains($e->getMessage(), 'project_not_found')) {
                $projectName = str_replace('project_not_found:', '', $e->getMessage());

                return ErrorResponse::projectNotFound($projectName, $availableProjects);
            }

            return ErrorResponse::generic($e->getMessage(), 'Error');
        } catch (\Exception $e) {
            $availableProjects = DbConnectionResolver::getAvailableProjects();

            return ErrorResponse::connectionFailed($request->string('project', 'unknown')->toString(), $e->getMessage());
        }

        // 获取参数
        $input = [
            'table' => $request->string('table')->toString(),
            'select' => $request->array('select') ?: ['*'],
            'where' => $request->array('where'),
            'order_by' => $request->array('order_by'),
            'limit' => $request->integer('limit', 20),
            'offset' => $request->integer('offset', 0),
        ];

        try {
            // 安全验证
            $validationError = QueryGuard::validate($input, $connectionName);
            if ($validationError) {
                $errorType = $validationError['type'] ?? null;

                // 检查验证错误的类型
                if ($errorType === 'table_not_found') {
                    return ErrorResponse::tableNotFound($input['table'], $project);
                }
                if ($errorType === 'column_not_found') {
                    return ErrorResponse::columnNotFound($validationError['column'], $input['table'], $project);
                }
                if ($errorType === 'invalid_operator') {
                    return ErrorResponse::invalidOperator($validationError['operator']);
                }
                if ($errorType === 'limit_exceeded') {
                    return ErrorResponse::limitExceeded($validationError['provided_limit'], $validationError['max_limit']);
                }

                // 其他验证错误
                return JsonResponse::make($validationError);
            }

            // 构建查询
            $query = DB::connection($connectionName)->table($input['table']);

            // SELECT 字段
            $select = $input['select'];
            $query->select($select);

            $this->applyWhere($query, $input['where']);
            $this->applyOrderBy($query, $input['order_by']);

            // LIMIT 和 OFFSET
            $limit = QueryGuard::getSafeLimit($input['limit']);
            $offset = $input['offset'];

            $query->limit($limit);
            if ($offset > 0) {
                $query->offset($offset);
            }

            // 执行查询
            $rows = $query->get()->toArray();

            // 获取总数（用于分页）
            $totalQuery = DB::connection($connectionName)->table($input['table']);
            $this->applyWhere($totalQuery, $input['where']);
            $total = $totalQuery->count();

            $result = [
                'rows' => $rows,
                'meta' => [
                    'project' => $project,
                    'table' => $input['table'],
                    'count' => count($rows),
                    'limit' => $limit,
                    'offset' => $offset,
                    'total' => $total,
                    'has_more' => ($offset + count($rows)) < $total,
                ],
            ];

            return JsonResponse::make($result);
        } catch (\Exception $e) {
            return ErrorResponse::generic(
                "Failed to execute query on table '{$input['table']}': ".$e->getMessage(),
                'Database Error'
            );
        }
    }

    /**
     * 应用 WHERE 条件
     *
     * @param  array<int, mixed>  $conditions
     */
    private function applyWhere(Builder $query, array $conditions): void
    {
        foreach ($conditions as $condition) {
            if (! is_array($condition)) {
                continue;
            }

            if (count($condition) === 2) {
                // [column, value] - 默认使用 = 操作符
                $query->where($condition[0], '=', $condition[1]);
            } elseif (count($condition) === 3) {
                // [column, operator, value]
                $query->where($condition[0], $condition[1], $condition[2]);
            }
        }
    }

    /**
     * 应用 ORDER BY 条件
     *
     * @param  array<int, mixed>  $orders
     */
    private function applyOrderBy(Builder $query, array $orders): void
    {
        foreach ($orders as $order) {
            if (! is_array($order) || empty($order) || ! is_string($order[0])) {
                continue;
            }

            $direction = isset($order[1]) && is_string($order[1]) && strtolower($order[1]) === 'desc'
                ? 'desc'
                : 'asc';

            $query->orderBy($order[0], $direction);
        }
    }
}
