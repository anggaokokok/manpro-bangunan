<?php

namespace App\Domains\HSE\Filament\Resources;

use App\Domains\Contract\Models\Project;
use App\Domains\HSE\Filament\Resources\Pages\CreateToolboxMeeting;
use App\Domains\HSE\Filament\Resources\Pages\ListToolboxMeetings;
use App\Domains\HSE\Filament\Resources\Pages\ViewToolboxMeeting;
use App\Domains\HSE\Models\ToolboxMeeting;
use App\Domains\Master\Models\User;
use BackedEnum;
use DateTimeInterface;
use DomainException;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * Resource toolbox meeting: form create (proyek
 * mengecualikan Closed, tanggal pertemuan, pemimpin
 * se-company opsional, topik, catatan cek APD, catatan
 * daftar hadir naratif) memanggil
 * ToolboxMeetingService::create. TIDAK ADA halaman edit dan
 * tidak ada aksi lifecycle lain: record fakta selesai saat
 * dibuat.
 *
 * Daftar mengikuti semantik baca lenient entitas baru:
 * aktor platform tanpa filter; aktor terikat hanya
 * company-nya, dan bila terikat cabang hanya baris
 * branch-nya sendiri atau baris level company (branch
 * null). Record proyek Closed tetap terbaca sebagai
 * histori; service tetap memeriksa ulang scope strict +
 * Closed + periode sebelum tulis.
 */
class ToolboxMeetingResource extends Resource
{
    protected static ?string $model = ToolboxMeeting::class;

    protected static string|UnitEnum|null $navigationGroup = 'Mutu, K3 & SDM';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleLeftEllipsis;

    protected static ?int $navigationSort = 7;

    protected static ?string $recordTitleAttribute = 'topic';

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();
        $actor = auth()->user();

        if ($actor instanceof User && $actor->company_id !== null) {
            $query->where('company_id', (int) $actor->company_id);

            if ($actor->branch_id !== null) {
                $branchId = (int) $actor->branch_id;

                $query->where(static function (Builder $query) use ($branchId): void {
                    $query->whereNull('branch_id')
                        ->orWhere('branch_id', $branchId);
                });
            }
        }

        return $query;
    }

    /**
     * Petakan kode exception domain ToolboxMeetingService
     * menjadi error field form agar kegagalan bisnis tampil
     * sebagai validation error, bukan HTTP 500 (pola
     * SafetyInspectionResource).
     */
    public static function mapDomainExceptionToValidation(DomainException $e): ValidationException
    {
        $field = match ($e->getMessage()) {
            'PERIOD_CLOSED', 'PERIOD_NOT_DEFINED' => 'meeting_date',
            default => 'project_id',
        };

        $messages = [
            'PROJECT_CLOSED' => 'Toolbox meeting tidak dapat dibuat untuk proyek Closed.',
            'PERIOD_CLOSED' => 'Periode tanggal sudah Closed; transaksi ditolak.',
            'PERIOD_NOT_DEFINED' => 'Periode tanggal belum terdefinisi; transaksi ditolak.',
        ];

        return ValidationException::withMessages([
            $field => [$messages[$e->getMessage()] ?? 'Data toolbox meeting tidak valid.'],
        ]);
    }

    /**
     * Normalisasi nilai tanggal form (DatePicker dapat
     * menyajikan string Y-m-d maupun instance DateTime)
     * menjadi string Y-m-d untuk service; kosong menjadi null.
     */
    public static function normalizeFormDate(mixed $value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        if ($value === null || $value === '') {
            return null;
        }

        return trim((string) $value);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('project_id')
                    ->label('Proyek')
                    ->relationship('project', 'name', static function (Builder $query): Builder {
                        // Opsi hanya proyek tidak Closed dalam scope
                        // lenient aktor (platform tanpa filter).
                        // Service tetap memeriksa ulang scope strict
                        // + Closed + periode sebelum tulis apa pun.
                        $query->where('status', '!=', Project::STATUS_CLOSED);

                        $actor = auth()->user();

                        if ($actor instanceof User && $actor->company_id !== null) {
                            $query->where('company_id', (int) $actor->company_id);

                            if ($actor->branch_id !== null) {
                                $actorBranchId = (int) $actor->branch_id;

                                $query->where(static function (Builder $query) use ($actorBranchId): void {
                                    $query->whereNull('branch_id')
                                        ->orWhere('branch_id', $actorBranchId);
                                });
                            }
                        }

                        return $query;
                    })
                    ->required()
                    ->searchable()
                    ->preload()
                    ->live()
                    ->helperText('Hanya proyek yang belum Closed di scope Anda. Company/cabang pertemuan mengikuti proyek.'),
                DatePicker::make('meeting_date')
                    ->label('Tanggal pertemuan')
                    ->required()
                    ->helperText('Format Y-m-d; periode tanggal ini diperiksa.'),
                Select::make('led_by')
                    ->label('Pemimpin')
                    ->options(static fn (Get $get): array => self::userOptionsForProject($get('project_id')))
                    ->nullable()
                    ->searchable()
                    ->preload()
                    ->helperText('Kosong = Anda sendiri (aktor). Hanya pengguna se-company dengan proyek.'),
                TextInput::make('topic')
                    ->label('Topik')
                    ->required()
                    ->columnSpanFull(),
                Textarea::make('ppe_check_notes')
                    ->label('Catatan cek APD')
                    ->nullable()
                    ->columnSpanFull(),
                Textarea::make('attendees_notes')
                    ->label('Daftar hadir')
                    ->nullable()
                    ->helperText('Teks naratif peserta pertemuan.')
                    ->columnSpanFull(),
                Textarea::make('notes')
                    ->label('Catatan')
                    ->nullable()
                    ->columnSpanFull(),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextEntry::make('project.code')
                    ->label('Proyek')
                    ->placeholder('-'),
                TextEntry::make('company.name')
                    ->label('Company')
                    ->placeholder('-'),
                TextEntry::make('branch.code')
                    ->label('Branch')
                    ->placeholder('Level company'),
                TextEntry::make('meeting_date')
                    ->label('Tanggal pertemuan')
                    ->date()
                    ->placeholder('-'),
                TextEntry::make('leader.name')
                    ->label('Pemimpin')
                    ->placeholder('-'),
                TextEntry::make('topic')
                    ->label('Topik')
                    ->placeholder('-')
                    ->columnSpanFull(),
                TextEntry::make('ppe_check_notes')
                    ->label('Catatan cek APD')
                    ->placeholder('-')
                    ->columnSpanFull(),
                TextEntry::make('attendees_notes')
                    ->label('Daftar hadir')
                    ->placeholder('-')
                    ->columnSpanFull(),
                TextEntry::make('notes')
                    ->label('Catatan')
                    ->placeholder('-')
                    ->columnSpanFull(),
                TextEntry::make('created_at')
                    ->label('Dibuat pada')
                    ->dateTime()
                    ->placeholder('-'),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('company.name')
                    ->label('Company')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('branch.code')
                    ->label('Branch')
                    ->placeholder('Level company')
                    ->searchable(),
                TextColumn::make('project.code')
                    ->label('Proyek')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('meeting_date')
                    ->label('Tanggal pertemuan')
                    ->date()
                    ->sortable(),
                TextColumn::make('leader.name')
                    ->label('Pemimpin')
                    ->searchable()
                    ->placeholder('-'),
                TextColumn::make('topic')
                    ->label('Topik')
                    ->searchable()
                    ->placeholder('-'),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                //
            ])
            ->actions([
                ViewAction::make(),
            ])
            ->bulkActions([
                //
            ]);
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function canForceDelete(Model $record): bool
    {
        return false;
    }

    /**
     * @return array<string, PageRegistration>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListToolboxMeetings::route('/'),
            'create' => CreateToolboxMeeting::route('/create'),
            'view' => ViewToolboxMeeting::route('/{record}'),
        ];
    }

    /**
     * Opsi pemimpin se-company dengan proyek terpilih (tanpa
     * proyek terpilih: company aktor; platform tanpa filter).
     * Service tetap memeriksa ulang se-company proyek sebelum
     * tulis.
     *
     * @return array<int, string>
     */
    private static function userOptionsForProject(mixed $projectId): array
    {
        $project = is_numeric($projectId) && (int) $projectId > 0
            ? Project::query()->withoutGlobalScopes()->whereNull('deleted_at')->find((int) $projectId)
            : null;
        $actor = auth()->user();

        $companyId = $project !== null
            ? (int) $project->company_id
            : ($actor instanceof User && $actor->company_id !== null ? (int) $actor->company_id : null);

        $query = User::query()
            ->withoutGlobalScopes()
            ->orderBy('name')
            ->orderBy('id');

        if ($companyId !== null) {
            $query->where('company_id', $companyId);
        }

        return $query->get()
            ->mapWithKeys(static fn (User $user): array => [
                (int) $user->id => trim((string) $user->name) !== '' ? trim((string) $user->name) : (string) $user->email,
            ])
            ->all();
    }
}
