<?php

namespace App\Mcp\Database;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class DbConnectionResolver
{
    /**
     * 运行时连接名称
     */
    private const RUNTIME_CONNECTION = 'mcp_runtime';

    /**
     * 仅供展示、不参与数据库连接的元数据字段
     *
     * @var array<int, string>
     */
    private const METADATA_KEYS = ['label', 'description'];

    /**
     * 解析项目标识符并返回数据库连接名称
     *
     * @param  string  $project  项目标识符
     * @return string 数据库连接名称
     *
     * @throws InvalidArgumentException 当项目不存在时
     */
    public static function resolve(string $project): string
    {
        // 验证 project 参数不为空
        if (empty($project)) {
            throw new InvalidArgumentException('project_missing');
        }

        $config = config("mcp_projects.{$project}");

        if (! $config) {
            throw new InvalidArgumentException("project_not_found:{$project}");
        }

        // 动态注入运行时连接配置（剔除仅供展示的元数据字段）
        config([
            'database.connections.'.self::RUNTIME_CONNECTION => self::connectionConfig($config),
        ]);

        // 清除旧连接，确保使用新配置
        DB::purge(self::RUNTIME_CONNECTION);
        DB::reconnect(self::RUNTIME_CONNECTION);

        return self::RUNTIME_CONNECTION;
    }

    /**
     * 获取运行时连接名称
     */
    public static function getRuntimeConnectionName(): string
    {
        return self::RUNTIME_CONNECTION;
    }

    /**
     * 获取所有可用项目列表
     */
    public static function getAvailableProjects(): array
    {
        return array_keys(config('mcp_projects', []));
    }

    /**
     * 描述所有可用连接（脱敏，不包含账号密码）
     *
     * @return array<int, array<string, mixed>>
     */
    public static function describeAvailableProjects(?string $keyword = null, bool $checkConnection = false): array
    {
        $projects = [];

        foreach (config('mcp_projects', []) as $project => $config) {
            if (! is_array($config)) {
                continue;
            }

            $description = $config['description'] ?? $config['label'] ?? null;
            $database = $config['database'] ?? null;

            if (! self::matchesKeyword((string) $project, $description, $database, $keyword)) {
                continue;
            }

            $summary = [
                'project' => (string) $project,
                'description' => $description,
                'driver' => $config['driver'] ?? null,
                'host' => $config['host'] ?? null,
                'port' => $config['port'] ?? null,
                'database' => $database,
            ];

            if ($checkConnection) {
                $summary += self::connectionStatus((string) $project, $config);
            }

            $projects[] = $summary;
        }

        return $projects;
    }

    /**
     * 判断项目是否匹配关键字，关键字由空白或逗号分隔，全部命中才算匹配
     */
    private static function matchesKeyword(string $project, mixed $description, mixed $database, ?string $keyword): bool
    {
        if ($keyword === null || trim($keyword) === '') {
            return true;
        }

        $haystack = mb_strtolower(implode(' ', array_filter([
            $project,
            is_string($description) ? $description : null,
            is_scalar($database) ? (string) $database : null,
        ], fn ($value) => $value !== null && $value !== '')));

        $terms = preg_split('/[\s,]+/u', mb_strtolower(trim($keyword)), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        foreach ($terms as $term) {
            if (! str_contains($haystack, $term)) {
                return false;
            }
        }

        return true;
    }

    /**
     * 检测连接可用性
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private static function connectionStatus(string $project, array $config): array
    {
        try {
            self::resolve($project);
            DB::connection(self::RUNTIME_CONNECTION)->getPdo();

            return ['status' => 'ok'];
        } catch (\Throwable $e) {
            return [
                'status' => 'failed',
                'error' => self::sanitizeMessage($e->getMessage(), $config),
            ];
        }
    }

    /**
     * 从异常信息中移除可能的敏感字段值
     *
     * @param  array<string, mixed>  $config
     */
    private static function sanitizeMessage(string $message, array $config): string
    {
        foreach (['password', 'username'] as $key) {
            $value = $config[$key] ?? null;

            if (is_string($value) && $value !== '') {
                $message = str_replace($value, '***', $message);
            }
        }

        return $message;
    }

    /**
     * 剔除仅供展示的元数据字段，返回真正的连接配置
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private static function connectionConfig(array $config): array
    {
        foreach (self::METADATA_KEYS as $key) {
            unset($config[$key]);
        }

        return $config;
    }
}
