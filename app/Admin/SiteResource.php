<?php

namespace App\Admin;

use App\Exceptions\SiteException;
use App\Http\Middleware\UseEasyHostAdminShell;
use App\Models\Deployment;
use App\Models\Site;
use App\Models\SiteReference;
use App\Models\User;
use App\Models\Workspace;
use App\Services\SiteManager;
use App\Services\Subdomains;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Sunrice\Admin\Panel;
use Sunrice\Admin\Resources\Forms\BelongsToSelect;
use Sunrice\Admin\Resources\Forms\Form;
use Sunrice\Admin\Resources\Forms\NumberInput;
use Sunrice\Admin\Resources\Forms\Section;
use Sunrice\Admin\Resources\Forms\Select;
use Sunrice\Admin\Resources\Forms\Textarea;
use Sunrice\Admin\Resources\Forms\TextInput;
use Sunrice\Admin\Resources\Forms\Toggle;
use Sunrice\Admin\Resources\Resource;
use Sunrice\Admin\Resources\Tables\Action;
use Sunrice\Admin\Resources\Tables\ActionFailed;
use Sunrice\Admin\Resources\Tables\Column;
use Sunrice\Admin\Resources\Tables\Filter;
use Sunrice\Admin\Resources\Tables\Table;
use Sunrice\Admin\Support\Card;

final class SiteResource extends Resource
{
    protected static string $model = Site::class;

    public static function navigationIcon(): string
    {
        return 'globe';
    }

    public static function navigationSort(): int
    {
        return 1;
    }

    /** Only sites in the user's workspaces (super admins: all). */
    public static function query(): Builder
    {
        $query = parent::query()->with(['workspace', 'currentDeployment', 'creator:id,name']);
        $ids = self::user()?->workspaceIds();

        return $ids === null ? $query : $query->whereIn('workspace_id', $ids);
    }

    public static function newRecord(): Model
    {
        $site = new Site;
        $site->created_by = self::user()?->id;
        $site->published = true;

        return $site;
    }

    /**
     * Laid out by public/easy-host/site-zip.js: Name and Subdomain in the main column, Workspace and
     * Published in the sidebar (its SIDEBAR_FIELDS). It shows `workspace` as a select of the user's
     * workspaces; another relation field would need Sunrice's stock editor (?standard_editor=1).
     */
    public static function form(Form $form): Form
    {
        return $form->schema([
            Section::make('Site')->columns(2)->schema([
                TextInput::make('name')->required()->maxLength(120),
                TextInput::make('subdomain')
                    ->required()
                    ->slugFrom('name', '-')
                    ->maxLength(63)
                    ->unique()
                    ->rules(['regex:'.Subdomains::PATTERN, Rule::notIn(config('easyhost.reserved_subdomains', []))])
                    ->help('The preview address: subdomain.'.config('easyhost.preview_domain'))
                    ->warnWhenChanged('The old address :old stops working; the site moves to :new.'),
                Textarea::make('description')->label('About this site')->rows(3)->maxLength(600)
                    ->help('What the site offers, who it is for and the main action visitors should take.'),
                Textarea::make('visual_style')->label('Visual style')->rows(3)->maxLength(600)
                    ->help('Describe the colors, typography, layout, imagery and motion. Shared with your workspace and AI agents.'),
                BelongsToSelect::make('workspace')
                    ->title('name')
                    ->required()
                    ->query(fn (Builder $query) => self::scopeWorkspaces($query)),
                Toggle::make('published')
                    ->label('Published')
                    ->help('Unpublished sites show an "offline" page. A site needs a deployment before it can be seen.'),
                Toggle::make('recommended')
                    ->label('Team pick')
                    ->help('Recommend this design to AI agents as a reference.'),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Column::make('name')->searchable()->sortable(),
                Column::make('subdomain')->label('Domain')->searchable()->sortable()
                    ->format(fn (string $slug) => $slug.'.'.config('easyhost.preview_domain')),
                Column::make('creator.name')->label('Author'),
                Column::make('workspace.name')->label('Workspace'),
                Column::make('usage_count')->label('Used')->sortable(),
                Column::make('status')->state(fn (Site $site) => ucfirst($site->status()))->badge(),
                Column::make('updated_at')->label('Updated')->date('j M Y H:i')->sortable(),
            ])
            ->filters([
                Filter::make('workspace_id')->label('Workspace')
                    ->options(fn () => self::workspaceOptions()),
                Filter::make('created_by')->label('Author')
                    ->options(fn () => User::query()
                        ->whereIn('id', self::query()->select('created_by'))
                        ->orderBy('name')->pluck('name', 'id')->all()),
                Filter::make('published')->label('Published')->boolean(),
                Filter::make('recommended')->label('Team pick')->boolean(),
            ])
            ->defaultSort('-updated_at')
            ->actions([
                Action::make('open')->label('Open preview')
                    ->url(fn (Site $site) => $site->url(), newTab: true)
                    ->visible(fn (Site $site) => $site->isLive()),

                Action::make('download')->label('Download ZIP')
                    ->url(fn (Site $site) => route('sunrice.admin.sites.download', $site))
                    ->visible(fn (Site $site) => $site->current_deployment_id !== null)
                    ->authorize(fn (User $user) => $user->can('sites.download')),

                Action::make('publish')->label('Publish')
                    ->visible(fn (Site $site) => ! $site->published && $site->current_deployment_id !== null)
                    ->handle(fn (Site $site) => self::attempt(fn () => app(SiteManager::class)->publish($site), "Published: {$site->url()}")),

                Action::make('unpublish')->label('Unpublish')
                    ->confirm('Take this preview offline? Visitors will see an "offline" page until it\'s published again.')
                    ->visible(fn (Site $site) => $site->published)
                    ->handle(fn (Site $site) => self::attempt(fn () => app(SiteManager::class)->unpublish($site), 'Unpublished.')),

                Action::make('clone')->label('Clone')
                    ->ability('create')
                    ->form(
                        TextInput::make('name')->label('New name')->required()->maxLength(120),
                        TextInput::make('subdomain')->label('New subdomain')->maxLength(63)
                            ->help('Leave empty to make one from the name.')
                            ->rules(['nullable', 'regex:'.Subdomains::PATTERN]),
                        Select::make('workspace_id')->label('Workspace')
                            ->help('Leave empty to keep the same workspace.')
                            ->options(fn () => self::workspaceOptions()),
                    )
                    ->handle(function (Site $site, array $input) {
                        $workspace = isset($input['workspace_id']) && $input['workspace_id'] !== ''
                            ? self::scopeWorkspaces(Workspace::query())->find($input['workspace_id'])
                            : null;
                        $copy = self::attempt(fn () => app(SiteManager::class)->clone($site, $input['name'], $input['subdomain'] ?? null, $workspace, self::user()));

                        return "Cloned to {$copy->url()}";
                    }),

                Action::make('rollback')->label('Roll back')
                    ->visible(fn (Site $site) => $site->current_deployment_id !== null)
                    ->form(
                        NumberInput::make('deployment')->label('Deployment #')->integer()->min(1)
                            ->help('Leave empty for the previous deployment. Deployment numbers are listed on the site\'s page.'),
                    )
                    ->handle(function (Site $site, array $input) {
                        $deployment = isset($input['deployment']) && $input['deployment'] !== null
                            ? $site->deployments()->whereKey($input['deployment'])->first()
                            : $site->deployments()->where('id', '<', $site->current_deployment_id)->first();
                        if ($deployment === null) {
                            throw new ActionFailed('No such deployment to roll back to.');
                        }
                        self::attempt(fn () => app(SiteManager::class)->rollback($site, $deployment));

                        return "Now showing deployment #{$deployment->id}.";
                    }),

                Action::bulk('unpublish-selected')->label('Unpublish')
                    ->confirm('Take the selected previews offline?')
                    ->handle(fn (Collection $sites) => $sites->each(fn (Site $s) => app(SiteManager::class)->unpublish($s))),
            ]);
    }

    public static function can(Authorizable $user, string $ability, ?Model $record = null): bool
    {
        if ($record instanceof Site && $user instanceof User) {
            return $user->belongsToWorkspace($record->workspace_id);
        }

        return true;
    }

    public static function aside(Model $record, Authorizable $user): array
    {
        /** @var Site $record */
        $status = Card::make('Preview')
            ->rows([
                'Address' => $record->url(),
                'Status' => ucfirst($record->status()),
                'Current deployment' => $record->current_deployment_id ? '#'.$record->current_deployment_id : 'None yet',
                'Created by' => $record->creator?->name,
            ]);
        if ($record->isLive()) {
            $status->link('Open preview', route('sunrice.admin.sites.preview', $record, absolute: false));
        } elseif ($record->current_deployment_id === null) {
            $status->notice('Nothing deployed yet.', Card::INFO, $user->can('sites.deploy')
                ? 'Upload a ZIP or deploy this site with an AI agent.'
                : null);
        } else {
            $status->notice('Offline: visitors see an "offline" page.', Card::WARNING);
        }
        if ($record->current_deployment_id !== null && $user->can('sites.download')) {
            $status->link('Download ZIP', route('sunrice.admin.sites.download', $record));
        }

        $usage = self::usageCard($record);

        // The site page (public/easy-host/site-zip.js) lists them itself: choosing an older one rolls back.
        if (UseEasyHostAdminShell::drawsSitePage(request())) {
            return [$status, $usage];
        }

        return [
            $status,
            $usage,
            Card::make('Deployments')
                ->description('Newest first. Use Roll back to show an older one.')
                ->list('Latest', self::deploymentList($record), empty: 'No deployments yet.'),
        ];
    }

    /** How often projects used this site as a reference, and the references it used (those the user may see). */
    private static function usageCard(Site $site): Card
    {
        $info = Site::query()->withUsage()->find($site->getKey())?->usageInfo();
        $ids = self::user()?->workspaceIds();
        $references = $site->references()->with('site')
            ->whereHas('site', fn (Builder $q) => $q->when($ids !== null, fn (Builder $w) => $w->whereIn('workspace_id', $ids)))
            ->orderBy('used_at')->orderBy('id')->get();

        return Card::make('Reference use')
            ->description('Reported by AI agents, once per project.')
            ->rows([
                'Used by' => ($count = $info['usage_count'] ?? 0).' '.str('project')->plural($count),
                'Last 30 days' => (string) ($info['usage_30d'] ?? 0),
                'Last used' => isset($info['last_used_at']) ? Carbon::parse($info['last_used_at']) : null,
            ])
            ->list('References used here', $references->map(fn (SiteReference $r): array => [
                'label' => $r->site->name,
                'meta' => $r->site->subdomain.($r->deployment_id ? " · #{$r->deployment_id}" : ''),
                'at' => $r->used_at,
            ])->all(), empty: 'None reported.');
    }

    /**
     * The site's newest deployments, as the Deployments card lists them (here and on the site page).
     *
     * @return list<array{id: int, label: string, meta: string, at: Carbon, description: ?string, visual_style: ?string, changelog: ?string}>
     */
    public static function deploymentList(Site $site): array
    {
        return $site->deployments()->with('creator')->limit(10)->get()->map(fn (Deployment $d): array => [
            'id' => $d->id,
            'label' => '#'.$d->id.($d->id === $site->current_deployment_id ? ($site->isLive() ? ' (live)' : ' (current)') : ''),
            'meta' => "{$d->humanFileCount()} · {$d->humanSize()} · {$d->source}".($d->creator ? " · {$d->creator->name}" : ''),
            'at' => Carbon::instance($d->created_at),
            ...$d->only('description', 'visual_style', 'changelog'),
        ])->values()->all();
    }

    /**
     * @param  Builder<Workspace>  $query
     * @return Builder<Workspace>
     */
    public static function scopeWorkspaces(Builder $query): Builder
    {
        $ids = self::user()?->workspaceIds();

        return $ids === null ? $query : $query->whereIn('workspaces.id', $ids);
    }

    /** @return array<string, string> */
    private static function workspaceOptions(): array
    {
        return self::scopeWorkspaces(Workspace::query())->orderBy('name')->pluck('name', 'id')
            ->mapWithKeys(fn ($name, $id) => [(string) $id => $name])->all();
    }

    /**
     * Run a site operation, turning its errors into the panel's messages.
     *
     * @template T
     *
     * @param  \Closure(): T  $operation
     * @return T|string
     */
    private static function attempt(\Closure $operation, ?string $message = null): mixed
    {
        try {
            $result = $operation();
        } catch (SiteException $e) {
            throw new ActionFailed($e->getMessage());
        }

        return $message ?? $result;
    }

    private static function user(): ?User
    {
        $user = auth(app(Panel::class)->getGuard())->user();

        return $user instanceof User ? $user : null;
    }
}
