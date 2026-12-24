<?php

declare(strict_types=1);

namespace App\Ai\Tools;

use App\Exceptions\SiteException;
use App\Models\Site;
use App\Models\User;
use App\Services\ReferenceUsage;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Sunrice\Admin\Ai\Tool;
use Sunrice\Admin\Panel;

#[Description('Record which Easy Host sites a project used as design references, for a project that is NOT deployed here, or when deploy_site was called without them. deploy_site(references) already records them for its own site. Each reference counts once per project; repeating the call adds nothing.')]
final class RecordReferenceUse extends Tool
{
    protected string $name = 'record_reference_use';

    public function handle(Request $request): Response
    {
        if (! $this->can('sites.view') || ! $this->can('sites.record-references') || ! ($user = $this->user())) {
            return $this->denied('record reference use');
        }
        $site = $request->get('site');
        $project = $request->get('project');
        $project = is_string($project) ? Str::squish($project) : $project;
        $hosted = $site !== null;
        if ($hosted === ($project !== null) || ($hosted ? ! is_int($site) : (! is_string($project) || $project === '' || mb_strlen($project) > 120))) {
            return Response::error('Provide either "site" (id of the Easy Host site that used them) or "project" (a stable name of 1–120 characters for a project hosted elsewhere).');
        }

        $usage = app(ReferenceUsage::class);
        try {
            $references = $usage->resolve($user, $request->get('references'));
            if ($references === []) {
                return Response::error('Provide at least one reference.');
            }
            if ($hosted) {
                $project = Site::query()->findOrFail($usage->resolve($user, [$site])[0]);
            }
        } catch (SiteException $e) {
            return Response::error($e->getMessage());
        }
        $counted = $usage->record($references, $project, $user);

        return $this->json([
            'project' => $project instanceof Site ? $project->subdomain : $project,
            'counted' => $counted,
            'not_counted_again' => array_values(array_diff($references, $counted)),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'references' => $schema->array()->items($schema->integer())->min(1)->max(ReferenceUsage::MAX)->description('Ids (from list_sites) of the sites whose design or code was actually used.')->required(),
            'project' => $schema->string()->max(120)->description('Name of a project hosted elsewhere. Use the same name for the same project, so it counts once.'),
            'site' => $schema->integer()->description('Id of the Easy Host site that used the references, instead of project.'),
        ];
    }

    private function user(): ?User
    {
        $user = auth(app(Panel::class)->getGuard())->user();

        return $user instanceof User ? $user : null;
    }
}
