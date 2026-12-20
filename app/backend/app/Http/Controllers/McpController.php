<?php

namespace App\Http\Controllers;

use App\Mcp\Definition;
use App\Mcp\OAuth;
use App\Mcp\Server;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** MCP の入口 (POST /api/mcp) と、保護されたリソースのメタデータ (README の 11.9 節) */
class McpController extends Controller
{
    public function __invoke(Request $request): Response
    {
        return Server::handle($request, $request->attributes->get('mcp_principal'));
    }

    /** GET・DELETE は使わない (セッションも SSE も持たない) */
    public function methodNotAllowed(): Response
    {
        if (! config('mcp.enabled')) {
            return response()->json(['message' => 'Not Found'], 404);
        }

        return response()->json(['message' => 'Method Not Allowed'], 405, ['Allow' => 'POST']);
    }

    /** RFC 9728。MCP_OAUTH_ISSUER を設定したときだけ返す (認証は不要) */
    public function protectedResource(): Response
    {
        if (! config('mcp.enabled') || ! OAuth::enabled()) {
            return response()->json(['message' => 'Not Found'], 404);
        }

        return Server::json([
            'resource' => config('mcp.resource_url'),
            'authorization_servers' => [config('mcp.oauth_issuer')],
            'bearer_methods_supported' => ['header'],
            'scopes_supported' => ['openid'],
            'resource_name' => Definition::TITLE,
        ], 200, ['Cache-Control' => 'public, max-age=3600']);
    }
}
