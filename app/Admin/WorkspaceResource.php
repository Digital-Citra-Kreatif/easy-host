<?php

namespace App\Admin;

use App\Models\User;
use App\Models\Workspace;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use Sunrice\Admin\Panel;
use Sunrice\Admin\Resources\Forms\CheckboxList;
use Sunrice\Admin\Resources\Forms\Form;
use Sunrice\Admin\Resources\Forms\Section;
use Sunrice\Admin\Resources\Forms\TextInput;
use Sunrice\Admin\Resources\Resource;
use Sunrice\Admin\Resources\Tables\ActionFailed;
use Sunrice\Admin\Resources\Tables\Column;
use Sunrice\Admin\Resources\Tables\Table;
use Sunrice\Admin\Support\Card;

final class WorkspaceResource extends Resource
{
    protected static string $model = Workspace::class;

    public static function navigationIcon(): string
    {
        return 'users-round';
    }

    public static function navigationSort(): int
    {
        return 2;
    }

    public static function query(): Builder
    {
        $query = parent::query()->withCount(['sites', 'users']);
        $ids = self::user()?->workspaceIds();

        return $ids === null ? $query : $query->whereIn('workspaces.id', $ids);
    }

    public static function form(Form $form): Form
    {
        $userOptions = fn () => User::query()->orderBy('name')->get(['id', 'name', 'email'])
            ->mapWithKeys(fn (User $u) => [(string) $u->id => "{$u->name} ({$u->email})"])->all();

        return $form->schema([
            Section::make('Workspace')->columns(2)->schema([
                TextInput::make('name')->required()->maxLength(120),
                TextInput::make('slug')->required()->slugFrom('name', '-')->maxLength(120)->unique()
                    ->rules(['regex:/^[a-z0-9-]+$/']),
            ]),
            Section::make('People')->schema([
                CheckboxList::make('members')
                    ->label('Members')
                    ->help('Members see and manage this workspace\'s sites, in the dashboard and through AI agents.')
                    ->options($userOptions)
                    ->loadUsing(fn (Workspace $w) => $w->users()->pluck('users.id')->map(fn ($id) => (string) $id)->all())
                    ->saveUsing(function (Workspace $w, ?array $ids) {
                        $w->users()->sync(array_map('intval', $ids ?? []));
                    }),
                CheckboxList::make('owners')
                    ->label('Owners')
                    ->help('Owners may also edit the workspace and its members. Owners must be members too.')
                    ->options($userOptions)
                    ->loadUsing(fn (Workspace $w) => $w->users()->wherePivot('role', 'owner')->pluck('users.id')->map(fn ($id) => (string) $id)->all())
                    ->saveUsing(function (Workspace $w, ?array $ids) {
                        $owners = array_map('intval', $ids ?? []);
                        foreach ($owners as $id) {
                            $w->users()->syncWithoutDetaching([$id => ['role' => 'owner']]);
                        }
                        $w->users()->newPivotStatement()
                            ->where('workspace_id', $w->id)
                            ->whereNotIn('user_id', $owners === [] ? [0] : $owners)
                            ->update(['role' => 'member']);
                    }),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Column::make('name')->searchable()->sortable(),
                Column::make('slug')->searchable(),
                Column::make('sites_count')->label('Sites'),
                Column::make('users_count')->label('Members'),
            ])
            ->defaultSort('name');
    }

    public static function validateRecord(Model $record, array $input, string $operation): void
    {
        $members = array_map('strval', (array) ($input['members'] ?? []));
        $owners = array_map('strval', (array) ($input['owners'] ?? []));
        if (array_key_exists('owners', $input) && array_key_exists('members', $input) && array_diff($owners, $members) !== []) {
            throw ValidationException::withMessages(['owners' => 'Every owner must also be a member.']);
        }
    }

    /** Only owners (and super admins) change a workspace; others just see it. */
    public static function can(Authorizable $user, string $ability, ?Model $record = null): bool
    {
        if (! $user instanceof User) {
            return false;
        }
        if ($record instanceof Workspace) {
            return match ($ability) {
                'view' => $user->belongsToWorkspace($record),
                default => $user->ownsWorkspace($record),
            };
        }

        return true;
    }

    public static function deleteRecord(Model $record): void
    {
        /** @var Workspace $record */
        if ($record->sites()->withTrashed()->exists()) {
            throw new ActionFailed('This workspace still has sites. Move or permanently delete them first.');
        }
        $record->delete();
    }

    public static function aside(Model $record, Authorizable $user): array
    {
        /** @var Workspace $record */
        return [
            Card::make('Sites')
                ->list('Latest', $record->sites()->latest('updated_at')->limit(8)->get()->map(fn ($s) => [
                    'label' => $s->name,
                    'meta' => $s->subdomain.' · '.$s->status(),
                    'at' => $s->updated_at,
                ]), empty: 'No sites yet.')
                ->link('All sites', url(app(Panel::class)->getPath().'/sites?workspace_id='.$record->id)),
        ];
    }

    private static function user(): ?User
    {
        $user = auth(app(Panel::class)->getGuard())->user();

        return $user instanceof User ? $user : null;
    }
}
