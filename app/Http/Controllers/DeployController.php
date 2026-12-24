<?php

namespace App\Http\Controllers;

use App\Exceptions\SiteException;
use App\Models\Site;
use App\Models\User;
use App\Services\ReferenceUsage;
use App\Services\SiteManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Sunrice\Admin\Activity\ActivityLog;

class DeployController extends Controller
{
    public function __construct(private SiteManager $sites) {}

    public static function cacheKey(string $token): string
    {
        return 'easyhost:deploy:'.$token;
    }

    /**
     * Accepts a zip upload (either raw binary body or multipart "file" field)
     * for a single-use deploy token created by the MCP deploy_site tool.
     */
    public function upload(Request $request, string $token): JsonResponse
    {
        $payload = Cache::get(self::cacheKey($token));
        if (! is_array($payload)) {
            return response()->json([
                'error' => 'Deploy link is invalid, expired, or has already been used.',
            ], 404);
        }

        $site = Site::query()->find($payload['site_id'] ?? null);
        if (! $site) {
            return response()->json(['error' => 'Site no longer exists.'], 404);
        }

        $user = isset($payload['user_id']) ? User::query()->find($payload['user_id']) : null;
        $tmpZip = tempnam(sys_get_temp_dir(), 'easyhost-up-').'.zip';

        try {
            $this->receiveZip($request, $tmpZip);

            $run = fn () => $this->sites->deploy(
                site: $site,
                zipPath: $tmpZip,
                user: $user,
                source: (string) ($payload['source'] ?? 'mcp'),
                note: $payload['note'] ?? null,
                context: $payload['context'] ?? null,
            );

            $deployment = ($payload['source'] ?? 'mcp') === 'mcp'
                ? app(ActivityLog::class)->withSource('ai', $payload['via'] ?? 'deploy', $run)
                : $run();

            Cache::forget(self::cacheKey($token));
            // The build is live by now: a failed count is reported, not a failed upload.
            $counted = rescue(fn () => app(ReferenceUsage::class)->record($payload['references'] ?? [], $site, $user), []);

            return response()->json([
                'ok' => true,
                'url' => $site->url(),
                'site_id' => $site->id,
                'subdomain' => $site->subdomain,
                'deployment_id' => $deployment->id,
                ...$deployment->only('description', 'visual_style', 'changelog', 'changes'),
                'references_counted' => $counted,
                'file_count' => $deployment->file_count,
                'size_bytes' => $deployment->size_bytes,
                'size' => $deployment->humanSize(),
            ], 201);
        } catch (SiteException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        } finally {
            @unlink($tmpZip);
        }
    }

    private function receiveZip(Request $request, string $destination): void
    {
        $maxBytes = (int) config('easyhost.max_upload_mb') * 1024 * 1024;

        if ($request->hasFile('file')) {
            $file = $request->file('file');
            if (! $file->isValid()) {
                throw new SiteException('The uploaded file could not be read.');
            }
            if ($file->getSize() > $maxBytes) {
                throw new SiteException('The upload exceeds the '.config('easyhost.max_upload_mb').' MB limit.');
            }
            copy($file->getRealPath(), $destination);

            return;
        }

        // Raw binary body (--data-binary @site.zip)
        $content = $request->getContent();
        if ($content === '') {
            throw new SiteException('Empty upload. Send the zip as the request body (--data-binary @site.zip) or multipart field "file".');
        }
        if (strlen($content) > $maxBytes) {
            throw new SiteException('The upload exceeds the '.config('easyhost.max_upload_mb').' MB limit.');
        }

        file_put_contents($destination, $content);
    }
}
