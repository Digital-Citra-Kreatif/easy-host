<?php

namespace App\Http\Controllers;

use App\Exceptions\SiteException;
use App\Models\Deployment;
use App\Models\Site;
use App\Models\User;
use App\Services\SiteManager;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Support\Header;
use Sunrice\Admin\Activity\ActivityLog;
use Sunrice\Admin\Panel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

class DownloadController extends Controller
{
    public function __construct(private SiteManager $sites) {}

    /** Session-authenticated download from the admin panel. */
    public function panel(Request $request, Site $site): Response
    {
        $user = auth(app(Panel::class)->getGuard())->user();
        abort_unless($user instanceof User && $user->can('sites.download') && $user->belongsToWorkspace($site->workspace_id), 403);

        // An Inertia visit expects a page, not binary data. Only build the ZIP on the browser's follow-up GET.
        if ($request->header(Header::INERTIA)) {
            return Inertia::location(route('sunrice.admin.sites.download', [
                'site' => $site,
                'deployment' => $request->query('deployment'),
            ], absolute: false));
        }

        return $this->streamZip($request, $site);
    }

    /** Signed-URL download (15-minute link returned by MCP download_site). */
    public function signed(Request $request, Site $site): BinaryFileResponse
    {
        return $this->streamZip($request, $site, viaSignedLink: true);
    }

    /** Download by an access token; SiteApiController has checked it and the site. */
    public function api(Request $request, Site $site): BinaryFileResponse
    {
        return $this->streamZip($request, $site);
    }

    private function streamZip(Request $request, Site $site, bool $viaSignedLink = false): BinaryFileResponse
    {
        $deployment = null;
        if ($request->filled('deployment')) {
            $deployment = Deployment::query()
                ->where('site_id', $site->id)
                ->findOrFail((int) $request->input('deployment'));
        }

        try {
            $zipPath = $this->sites->zip($site, $deployment);
        } catch (SiteException $e) {
            abort(404, $e->getMessage());
        }

        $used = $deployment ?? $site->currentDeployment;
        app(ActivityLog::class)->record('downloaded', 'sites', $site, $site->name, array_filter([
            'note' => ($used ? "Deployment #{$used->id}" : 'Current deployment').($viaSignedLink ? ' (signed link)' : ''),
        ]));

        $response = response()
            ->download($zipPath, $this->sites->downloadName($site, $used), [
                'Content-Type' => 'application/zip',
            ])
            ->deleteFileAfterSend(true);
        // File responses are public by default: a proxy could keep a ZIP that needs a token or a sign-in.
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
