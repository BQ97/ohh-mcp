<?php

namespace App\Mcp\Responses;

use Laravel\Mcp\Response;

/**
 * 生成携带 JSON 文本的 MCP 响应。
 *
 * 用于替代 Laravel\Mcp\Response 中标记为 @internal 的 json() 方法。
 */
class JsonResponse
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public static function make(array $payload): Response
    {
        return Response::text(json_encode(
            $payload,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        ));
    }
}
