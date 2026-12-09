<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Controllers\McpOAuthController;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enriches 401 responses on the MCP endpoint with the RFC 9728
 * `resource_metadata` parameter so OAuth-capable MCP clients automatically
 * discover the authorization server without touching sunrice/admin.
 */
final class AddMcpOAuthChallenge
{
    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($response->getStatusCode() !== 401 || config('sunrice-admin.ai.enabled', true) === false) {
            return $response;
        }

        $mcpPath = ltrim((string) config('sunrice-admin.ai.path', 'mcp'), '/');
        if (! $request->is($mcpPath)) {
            return $response;
        }

        $metadataUrl = url('/.well-known/oauth-protected-resource/'.$mcpPath);

        $response->headers->set(
            'WWW-Authenticate',
            sprintf('Bearer resource_metadata="%s", scope="%s"', $metadataUrl, McpOAuthController::SCOPE),
        );

        return $response;
    }
}
