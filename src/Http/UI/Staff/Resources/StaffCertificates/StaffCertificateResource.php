<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Http\UI\Staff\Resources\StaffCertificates;

use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Rimba\AssessmentMaker\Support\CurrentStaff;
use Rimba\Knowledge\Http\UI\Staff\Resources\StaffCertificates\Pages\ListStaffCertificates;
use Rimba\Knowledge\Models\StaffCertification;

class StaffCertificateResource extends Resource
{
    protected static ?string $model = StaffCertification::class;

    protected static ?string $navigationLabel = 'My certificates';

    protected static string|\BackedEnum|null $navigationIcon =
        'bites-lms-certificate';

    protected static string|\UnitEnum|null $navigationGroup =
        'Learning';

    protected static ?int $navigationSort = 50;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('scheme.code')->label('Certificate code'),
            TextColumn::make('scheme.name')->label('Certificate'),
            TextColumn::make('status')->badge(),
            TextColumn::make('issued_at')->dateTime(),
            TextColumn::make('expires_at')->dateTime(),
            TextColumn::make('valid_now')->label('Current')->state(fn (StaffCertification $record): string => $record->isCurrent() ? 'Yes' : 'No'),
        ])->defaultSort('created_at', 'desc');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('staff_id', app(CurrentStaff::class)->resolve()->getKey())->with('scheme');
    }

    public static function getPages(): array
    {
        return ['index' => ListStaffCertificates::route('/')];
    }
}
