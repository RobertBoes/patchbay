<?php

namespace RobertBoes\Patchbay\Filament\Resources;

use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontFamily;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;
use RobertBoes\Patchbay\ApplicationFactory;
use RobertBoes\Patchbay\Contracts\AppSource;
use RobertBoes\Patchbay\Filament\PatchbayPlugin;
use RobertBoes\Patchbay\Filament\Resources\AppResource\Pages;
use RobertBoes\Patchbay\Filament\Widgets;
use RobertBoes\Patchbay\Snippets;
use RobertBoes\Patchbay\Models\App;
use RobertBoes\Patchbay\Server\AppMetrics;
use RobertBoes\Patchbay\Server\ServerApi;

class AppResource extends Resource
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-signal';

    protected static ?string $recordTitleAttribute = 'name';

    public static function getModel(): string
    {
        return config('patchbay.model', App::class);
    }

    public static function getModelLabel(): string
    {
        return __('application');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Application'))
                ->columns(2)
                ->schema([
                    TextInput::make('name')
                        ->required()
                        ->maxLength(255)
                        ->default(fn() => App::suggestName())
                        ->columnSpanFull(),

                    Toggle::make('active')
                        ->default(true)
                        ->helperText(__('Turning this off disconnects the application\'s clients.'))
                        ->columnSpanFull(),

                    TagsInput::make('allowed_origins')
                        ->placeholder('example.com')
                        ->helperText(__('Hostnames that may connect, such as example.com or *.example.com. Leave empty to allow any.'))
                        ->columnSpanFull(),
                ]),

            Section::make(__('Connection'))
                ->description(__('Left empty, the defaults from your Patchbay config are used.'))
                ->collapsed()
                ->columns(2)
                ->schema([
                    TextInput::make('ping_interval')
                        ->numeric()
                        ->minValue(1)
                        ->suffix(__('seconds'))
                        ->placeholder(config('patchbay.defaults.ping_interval')),

                    TextInput::make('activity_timeout')
                        ->numeric()
                        ->minValue(1)
                        ->suffix(__('seconds'))
                        ->placeholder(config('patchbay.defaults.activity_timeout')),

                    TextInput::make('max_message_size')
                        ->numeric()
                        ->minValue(1)
                        ->suffix(__('bytes'))
                        ->placeholder(config('patchbay.defaults.max_message_size')),

                    TextInput::make('max_connections')
                        ->numeric()
                        ->minValue(1)
                        ->maxValue(fn(?Model $record) => static::connectionLimit($record))
                        ->placeholder(fn(?Model $record) => static::connectionLimit($record) ?? __('unlimited'))
                        ->helperText(fn(?Model $record) => static::connectionLimit($record) === null
                            ? null
                            : __('Up to :limit.', ['limit' => static::connectionLimit($record)])),

                    Select::make('accept_client_events_from')
                        ->options([
                            'members' => __('Members of the channel'),
                            'all' => __('Any connected client'),
                            'none' => __('Nobody'),
                        ])
                        ->default('members')
                        ->helperText(__('Who may send events directly from the browser.'))
                        ->columnSpanFull(),
                ]),

            Section::make(__('Rate limit'))
                ->description(__('How many messages one client may send.'))
                ->collapsed()
                ->columns(2)
                ->visible(fn(?Model $record) => static::managesRateLimits($record))
                ->schema([
                    Radio::make('rate_limit')
                        ->hiddenLabel()
                        ->options(fn() => [
                            'default' => static::describeRateLimit(null),
                            'off' => __('Off for this application'),
                            'custom' => __('Custom'),
                        ])
                        ->required()
                        ->live()
                        ->afterStateHydrated(fn(Radio $component, ?Model $record) => $component->state(static::rateLimitMode($record?->rate_limiting)))
                        ->columnSpanFull(),

                    TextInput::make('rate_limiting.max_attempts')
                        ->label(__('Messages'))
                        ->integer()
                        ->minValue(1)
                        ->required()
                        ->placeholder(fn() => static::defaultRateLimit()['max_attempts'])
                        ->visible(fn(Get $get) => $get('rate_limit') === 'custom'),

                    TextInput::make('rate_limiting.decay_seconds')
                        ->label(__('Per'))
                        ->integer()
                        ->minValue(1)
                        ->required()
                        ->suffix(__('seconds'))
                        ->placeholder(fn() => static::defaultRateLimit()['decay_seconds'])
                        ->visible(fn(Get $get) => $get('rate_limit') === 'custom'),

                    Toggle::make('rate_limiting.terminate_on_limit')
                        ->label(__('Disconnect a client that goes over'))
                        ->visible(fn(Get $get) => $get('rate_limit') === 'custom')
                        ->columnSpanFull(),
                ]),
        ]);
    }

    /**
     * What the form's rate limit choice stores. Applied on save as well as
     * hidden on the form: without permission the stored limit is left alone,
     * whatever the request carries.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function applyRateLimit(array $data, ?Model $record): array
    {
        $mode = $data['rate_limit'] ?? null;
        $limits = $data['rate_limiting'] ?? [];

        unset($data['rate_limit'], $data['rate_limiting']);

        if (! static::managesRateLimits($record)) {
            return $data;
        }

        return match ($mode) {
            // Null falls back to the server default; the factory reads it there.
            'default' => [...$data, 'rate_limiting' => null],
            // Stored rather than null, so a server default that is on is overridden.
            'off' => [...$data, 'rate_limiting' => ['enabled' => false]],
            'custom' => [...$data, 'rate_limiting' => [
                'enabled' => true,
                'max_attempts' => (int) $limits['max_attempts'],
                'decay_seconds' => (int) $limits['decay_seconds'],
                'terminate_on_limit' => (bool) ($limits['terminate_on_limit'] ?? false),
            ]],
            default => $data,
        };
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Credentials'))
                ->columns(2)
                ->schema([
                    TextEntry::make('id')
                        ->label(__('App ID'))
                        ->fontFamily(FontFamily::Mono)
                        ->copyable(),

                    TextEntry::make('key')
                        ->label(__('App key'))
                        ->fontFamily(FontFamily::Mono)
                        ->copyable(),

                    TextEntry::make('secret')
                        ->label(__('App secret'))
                        ->fontFamily(FontFamily::Mono)
                        ->columnSpanFull()
                        ->state(fn(Model $record, $livewire) => static::reveals($livewire, $record)
                            ? $record->secret
                            : str_repeat('•', 40))
                        ->copyable(fn(Model $record, $livewire) => static::reveals($livewire, $record)),
                ]),

            Section::make(__('Limits'))
                ->schema([
                    TextEntry::make('rate_limit')
                        ->label(__('Rate limit'))
                        ->state(fn(Model $record) => static::describeRateLimit($record->rate_limiting)),
                ]),

            Section::make(__('Connect'))
                ->description(__('Paste into whatever connects. Reverb speaks the Pusher protocol, so any Pusher client works.'))
                ->schema([
                    Tabs::make()
                        ->contained(false)
                        ->tabs([
                            Tab::make(__('Laravel'))->schema([
                                static::snippetEntry('env', fn(Model $record) => app(Snippets::class)->env($record), holdsSecret: true),
                            ]),
                            Tab::make(__('Browser'))->schema([
                                static::snippetEntry('browser', fn(Model $record) => app(Snippets::class)->browser($record), holdsSecret: false),
                            ]),
                            Tab::make(__('Server'))->schema([
                                static::snippetEntry('server', fn(Model $record) => app(Snippets::class)->server($record), holdsSecret: true),
                            ]),
                        ]),
                ]),

            Section::make(__('Live'))
                ->description(__('Read from the running server.'))
                ->columns(2)
                ->schema([
                    TextEntry::make('connections')
                        ->label(__('Connections'))
                        ->state(fn(Model $record) => static::describe(
                            $record,
                            fn(AppMetrics $metrics) => (string) $metrics->connections,
                        )),

                    TextEntry::make('channels')
                        ->label(__('Open channels'))
                        ->listWithLineBreaks()
                        ->state(fn(Model $record) => static::describeChannels($record)),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->emptyStateIcon('heroicon-o-signal')
            ->emptyStateHeading(__('No applications yet'))
            ->emptyStateDescription(__('An application is a key and secret for the WebSocket server. Create one and you can connect straight away.'))
            ->emptyStateActions([
                Action::make('create')
                    ->label(__('New application'))
                    ->url(fn() => static::getUrl('create'))
                    ->visible(fn() => static::canCreate()),
            ])
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('key')
                    ->label(__('App key'))
                    ->fontFamily(FontFamily::Mono)
                    // Enough to recognise, not enough to use.
                    ->formatStateUsing(fn(string $state) => substr($state, 0, 6) . str_repeat('•', 8)),

                IconColumn::make('active')
                    ->label(__('Active'))
                    ->boolean(),

                TextColumn::make('created_at')
                    ->label(__('Created'))
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                TernaryFilter::make('active')
                    ->label(__('Status'))
                    ->placeholder(__('All'))
                    ->trueLabel(__('Active only'))
                    ->falseLabel(__('Inactive only')),
            ])
            ->recordActions([
                ActionGroup::make([
                    ViewAction::make(),
                    EditAction::make(),
                    static::activationAction(),
                    DeleteAction::make(),
                ]),
            ])
            ->bulkActions([
                BulkAction::make('deactivate')
                    ->authorizeIndividualRecords(fn(Model $record) => static::canEdit($record))
                    ->label(__('Deactivate selected'))
                    ->icon('heroicon-m-pause-circle')
                    ->color('warning')
                    ->requiresConfirmation()
                    ->modalDescription(static::revokeWarning())
                    ->action(fn(Collection $records) => $records->each->update(['active' => false]))
                    ->deselectRecordsAfterCompletion(),

                DeleteBulkAction::make(),
            ]);
    }

    protected static function activationAction(): Action
    {
        return Action::make('activation')
            ->authorize(fn(Model $record) => static::canEdit($record))
            ->label(fn(Model $record) => $record->active ? __('Deactivate') : __('Activate'))
            ->icon(fn(Model $record) => $record->active ? 'heroicon-m-pause-circle' : 'heroicon-m-play-circle')
            ->color(fn(Model $record) => $record->active ? 'warning' : 'success')
            ->requiresConfirmation(fn(Model $record) => (bool) $record->active)
            ->modalDescription(fn(Model $record) => $record->active ? static::revokeWarning() : null)
            ->action(fn(Model $record) => $record->update(['active' => ! $record->active]));
    }

    public static function revokeWarning(): string
    {
        return __('Connected clients are disconnected and new connections are refused.');
    }

    public static function getWidgets(): array
    {
        return [Widgets\ServerStatus::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListApps::route('/'),
            'create' => Pages\CreateApp::route('/create'),
            'view' => Pages\ViewApp::route('/{record}'),
            'edit' => Pages\EditApp::route('/{record}/edit'),
        ];
    }

    /**
     * @param  Closure(Model): string  $snippet
     */
    protected static function snippetEntry(string $name, Closure $snippet, bool $holdsSecret): TextEntry
    {
        $hidden = fn($livewire, Model $record) => $holdsSecret && ! static::reveals($livewire, $record);

        return TextEntry::make($name)
            ->hiddenLabel()
            ->fontFamily(FontFamily::Mono)
            ->state(fn(Model $record, $livewire) => $hidden($livewire, $record)
                ? (static::canEdit($record)
                    ? __('Reveal the secret to see this snippet.')
                    : __('You need permission to edit this application to see this snippet.'))
                : $snippet($record))
            // A <pre> of its own: line breaks and indentation are the content,
            // and the entry's template whitespace must stay outside it.
            ->formatStateUsing(fn(string $state, Model $record, $livewire) => $hidden($livewire, $record)
                ? $state
                : new HtmlString('<pre style="margin: 0; overflow-x: auto;">' . e($state) . '</pre>'))
            ->copyable(fn(Model $record, $livewire) => ! $hidden($livewire, $record))
            ->copyableState(fn(Model $record) => $snippet($record));
    }

    protected static function connectionLimit(?Model $record): ?int
    {
        return PatchbayPlugin::current()?->getConnectionLimit($record);
    }

    protected static function managesRateLimits(?Model $record): bool
    {
        return PatchbayPlugin::current()?->managesRateLimits($record) ?? false;
    }

    /**
     * The three states the column can be in, judged the way the factory
     * judges them: empty is the server default, anything else that does not
     * enable a limit is off.
     */
    protected static function rateLimitMode(mixed $stored): string
    {
        if (blank($stored)) {
            return 'default';
        }

        return app(ApplicationFactory::class)->rateLimiting(['rate_limiting' => $stored]) === null ? 'off' : 'custom';
    }

    /** @return array{max_attempts: mixed, decay_seconds: mixed} */
    protected static function defaultRateLimit(): array
    {
        return (array) config('patchbay.defaults.rate_limiting') + ['max_attempts' => null, 'decay_seconds' => null];
    }

    /** As Reverb will receive it, so the description cannot drift from the limit. */
    protected static function describeRateLimit(mixed $stored): string
    {
        $limits = app(ApplicationFactory::class)->rateLimiting(['rate_limiting' => $stored]);

        $description = $limits === null
            ? __('Off')
            : trans_choice('{1} 1 message|[2,*] :count messages', $limits['max_attempts'], ['count' => $limits['max_attempts']])
                . ' ' . trans_choice('{1} per second|[2,*] per :count seconds', $limits['decay_seconds'], ['count' => $limits['decay_seconds']])
                . ($limits['terminate_on_limit'] ? ', ' . __('then disconnected') : '');

        return blank($stored)
            ? __('Server default: :limit', ['limit' => lcfirst($description)])
            : $description;
    }

    /**
     * Checked where the secret is shown and not only on the button: a browser
     * can set the page's property itself.
     */
    protected static function reveals(mixed $livewire, Model $record): bool
    {
        return $livewire instanceof Pages\ViewApp && $livewire->secretRevealed && static::canEdit($record);
    }

    /**
     * Each open channel with the number on it. Presence channels count the
     * people in them and the rest count sockets, so the wording follows the
     * kind rather than pretending they measure the same thing.
     *
     * Always a list: the entry renders one, and a bare string reaches it as
     * an empty one.
     *
     * @return array<int, string>
     */
    protected static function describeChannels(Model $record): array
    {
        $summary = null;

        $state = static::describe($record, function (AppMetrics $metrics) use (&$summary) {
            $summary = $metrics->channelSummary();

            return '';
        });

        if ($summary === null) {
            return [$state];
        }

        if ($summary === []) {
            return [__('None')];
        }

        return array_map(function (array $channel) {
            if ($channel['subscribers'] === null) {
                return $channel['name'];
            }

            return $channel['name'] . ' — ' . ($channel['presence']
                ? trans_choice('{1} 1 member|[2,*] :count members', $channel['subscribers'], ['count' => $channel['subscribers']])
                : trans_choice('{1} 1 subscriber|[2,*] :count subscribers', $channel['subscribers'], ['count' => $channel['subscribers']]));
        }, $summary);
    }

    /**
     * @param  callable(AppMetrics): string  $present
     */
    protected static function describe(Model $record, callable $present): string
    {
        if (! $record->active) {
            return __('Inactive');
        }

        $application = app(AppSource::class)->loadById($record->getKey());

        if (! $application) {
            return __('Inactive');
        }

        $metrics = app(ServerApi::class)->metrics($application);

        if (! $metrics->available) {
            return __('Server unreachable');
        }

        return $present($metrics);
    }
}
