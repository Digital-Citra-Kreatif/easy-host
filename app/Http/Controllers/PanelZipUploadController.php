<?php

namespace App\Http\Controllers;

use App\Admin\SiteResource;
use App\Exceptions\SiteException;
use App\Models\Site;
use App\Models\User;
use App\Services\PreviewSync;
use App\Services\SiteManager;
use App\Services\StagedBuild;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Sunrice\Admin\Actions\Resources\SaveRecord;
use Sunrice\Admin\Activity\ActivityLog;
use Sunrice\Admin\Panel;
use Sunrice\Admin\Resources\RegisteredResource;

/**
 * ZIP uploads from the dashboard: with a new site, or as a site's next deployment.
 * The upload is unpacked and checked before anything is saved; the preview
 * switches after the save commits (keeping the site's Published setting).
 */
final class PanelZipUploadController extends Controller
{
    public function __construct(
        private Panel $panel,
        private SiteManager $sites,
        private PreviewSync $previews,
    ) {}

    public function store(Request $request, SaveRecord $save, ActivityLog $activity): RedirectResponse
    {
        $resource = $this->panel->getResources()['sites'];
        $user = $this->authorize($request, $resource, 'create');
        $request->validate(['workspace' => ['required', 'integer']]);
        $build = $this->stage($request);

        try {
            $site = DB::transaction(function () use ($request, $resource, $save, $activity, $user, $build): Site {
                /** @var Site $site */
                $site = SiteResource::newRecord();
                $save->handle($resource, $site, $request->only('name', 'subdomain', 'workspace', 'published', 'description', 'visual_style', 'recommended'), 'create');
                $activity->record('created', $resource->key(), $site, $site->name);
                $this->sites->install($site, $build, $user, source: 'dashboard', publish: false);

                return $site;
            });
        } finally {
            $this->sites->discard($build);
        }

        return $this->uploaded($site, 'Site created and ZIP uploaded.');
    }

    public function update(Request $request, string $site): RedirectResponse
    {
        $resource = $this->panel->getResources()['sites'];
        $user = $this->authorize($request, $resource, 'update');
        /** @var Site $record */
        $record = SiteResource::query()->findOrFail($site);
        abort_unless($resource->allows($user, 'update', $record), 403);
        $build = $this->stage($request);

        try {
            $this->sites->install($record, $build, $user, source: 'dashboard', publish: false,
                // Again on the locked row: the site may have moved to another workspace meanwhile.
                check: fn (Site $locked) => abort_unless($resource->allows($user, 'update', $locked), 403));
        } finally {
            $this->sites->discard($build);
        }

        return $this->uploaded($record, 'New deployment uploaded.');
    }

    private function authorize(Request $request, RegisteredResource $resource, string $ability): User
    {
        $user = $request->user($this->panel->getGuard());
        abort_unless($user instanceof User && $user->can('sites.deploy') && $resource->allows($user, $ability), 403);

        return $user;
    }

    /** Validate the file, then unpack and check it: nothing is saved for a bad upload. */
    private function stage(Request $request): StagedBuild
    {
        $maxMb = (int) config('easyhost.max_upload_mb');
        $zip = $request->validate([
            'zip' => ['bail', 'required', 'file', 'extensions:zip', 'max:'.($maxMb * 1024)],
        ], [
            'zip.extensions' => 'Choose a .zip file.',
            'zip.max' => "The ZIP must not exceed {$maxMb} MB.",
        ])['zip'];

        try {
            return $this->sites->stage($zip->getPathname());
        } catch (SiteException $e) {
            throw ValidationException::withMessages(['zip' => $e->getMessage()]);
        }
    }

    private function uploaded(Site $site, string $message): RedirectResponse
    {
        $site->refresh();
        $edit = redirect()->route('sunrice.admin.sites.edit', $site);

        // Saved either way; a preview that couldn't switch yet is retried every minute.
        return $this->previews->isCurrent($site)
            ? $edit->with('success', $message)
            : $edit->with('error', "Deployment #{$site->current_deployment_id} was saved, but the preview hasn't switched to it yet. Easy Host retries every minute.");
    }
}
