<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Http\UI\Team\Resources\CertificationSchemes;

use Filament\Actions\EditAction;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Rimba\AssessmentMaker\Models\Assessment;
use Rimba\Knowledge\Enums\LearningStatus;
use Rimba\Knowledge\Http\UI\Team\Resources\CertificationSchemes\Pages\CreateCertificationScheme;
use Rimba\Knowledge\Http\UI\Team\Resources\CertificationSchemes\Pages\EditCertificationScheme;
use Rimba\Knowledge\Http\UI\Team\Resources\CertificationSchemes\Pages\ListCertificationSchemes;
use Rimba\Knowledge\Models\CertificationScheme;

class CertificationSchemeResource extends Resource
{
    protected static ?string $model = CertificationScheme::class;

    protected static string|\UnitEnum|null $navigationGroup = 'Knowledge';

    protected static ?string $navigationLabel = 'Certificates';

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Certificate bundle')->schema([
                TextInput::make('code')->required()->unique(ignoreRecord: true),
                TextInput::make('name')->required(),
                Textarea::make('description')->columnSpanFull(),
                Select::make('org_unit_id')->relationship('orgUnit', 'name')->required(),
                Select::make('org_team_id')->relationship('orgTeam', 'name'),
                Select::make('status')->options(LearningStatus::class)->required()->default(LearningStatus::Draft->value),
                Repeater::make('requirements')->relationship()->schema([
                    TextInput::make('name')->required(),
                    Select::make('assessment_code')->label('Assessment badge code')->options(
                        fn (): array => Assessment::query()->where('is_active', true)->orderBy('code')->pluck('code', 'code')->all()
                    )->searchable()->required()->distinct()
                        ->rule('exists:assessment_maker_assessments,code'),
                    TextInput::make('sequence')->numeric()->default(0)->required(),
                    Hidden::make('type')->default('assessment_badge'),
                    Hidden::make('is_required')->default(true),
                ])->required()->minItems(1)->reorderable()->columnSpanFull(),
            ])->columns(2),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('code')->searchable(),
            TextColumn::make('name')->searchable(),
            TextColumn::make('status')->badge(),
            TextColumn::make('requirements_count')->counts('requirements')->label('Required badges'),
        ])->recordActions([EditAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCertificationSchemes::route('/'),
            'create' => CreateCertificationScheme::route('/create'),
            'edit' => EditCertificationScheme::route('/{record}/edit'),
        ];
    }
}
