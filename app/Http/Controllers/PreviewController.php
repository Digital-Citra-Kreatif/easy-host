<?php

namespace App\Http\Controllers;

use App\Services\SiteStorage;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Local-development preview server (enabled only when EASYHOST_SERVE_PREVIEWS=true).
 * In production, Caddy serves /srv/easyhost/sites/{subdomain}/current directly.
 */
class PreviewController extends Controller
{
    public function __construct(private SiteStorage $storage) {}

    public function show(Request $request, string $subdomain, string $path = ''): Response
    {
        $headers = [
            'X-Robots-Tag' => 'noindex, nofollow, noarchive',
        ];

        $cleanPath = ltrim($path, '/');

        // Always block crawlers, overriding any uploaded robots.txt.
        if ($cleanPath === 'robots.txt') {
            return response("User-agent: *\nDisallow: /\n", 200, [
                ...$headers,
                'Content-Type' => 'text/plain; charset=utf-8',
            ]);
        }

        $root = $this->storage->servedDir(strtolower($subdomain));
        if ($root === null) {
            return $this->offline($headers);
        }

        $realRoot = realpath($root);
        if ($realRoot === false) {
            return $this->offline($headers);
        }

        $candidates = $cleanPath === ''
            ? ['index.html']
            : [$cleanPath, $cleanPath.'.html', rtrim($cleanPath, '/').'/index.html'];

        foreach ($candidates as $candidate) {
            $full = realpath($realRoot.'/'.$candidate);
            if ($full !== false && is_file($full) && str_starts_with($full, $realRoot.DIRECTORY_SEPARATOR)) {
                return response()->file($full, $headers);
            }
        }

        $custom404 = realpath($realRoot.'/404.html');
        if ($custom404 !== false && is_file($custom404) && str_starts_with($custom404, $realRoot.DIRECTORY_SEPARATOR)) {
            return response(file_get_contents($custom404), 404, [
                ...$headers,
                'Content-Type' => 'text/html; charset=utf-8',
            ]);
        }

        return $this->offline($headers);
    }

    /** @param array<string, string> $headers */
    private function offline(array $headers): Response
    {
        $offline = base_path('deploy/offline.html');
        $html = is_file($offline)
            ? file_get_contents($offline)
            : '<!doctype html><meta name="robots" content="noindex"><title>Preview offline</title><h1>This preview is offline.</h1>';

        return response($html, 404, [
            ...$headers,
            'Content-Type' => 'text/html; charset=utf-8',
        ]);
    }
}
