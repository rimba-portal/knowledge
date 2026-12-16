<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Http\UI\Staff\Resources\LearningModules\RelationManagers;

use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Rimba\Knowledge\Models\ModuleDocument;

class MaterialsRelationManager extends RelationManager
{
    protected static string $relationship = 'moduleDocuments';

    protected static ?string $title = 'Learning materials';

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('document_id')
                ->label('Document')
                ->relationship('document', 'name')
                ->getOptionLabelFromRecordUsing(fn ($record): string => "{$record->code} — {$record->name}")
                ->searchable(['code', 'name'])
                ->preload()
                ->required(),
            Select::make('completion_rule')->label('Completion')->options([
                'view' => 'View',
                'acknowledge' => 'Acknowledge',
            ])->default('view')->required(),
            TextInput::make('sequence')->numeric()->minValue(0)->default(0)->required(),
            Toggle::make('is_required')->label('Required')->default(true),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('sequence')->label('#')->sortable(),
            TextColumn::make('document.code')->label('Document')->searchable(),
            TextColumn::make('document.currentRevision.title')->label('Current approved title')->wrap()
                ->url(fn (ModuleDocument $record): ?string => $record->document?->currentRevision?->contentUrl())
                ->openUrlInNewTab()->placeholder('No approved revision'),
            TextColumn::make('document.currentRevision.revision_code')->label('Current approved revision')->badge()->placeholder('—'),
            TextColumn::make('completion_rule')->label('Completion')->badge(),
            IconColumn::make('is_required')->label('Required')->boolean(),
        ])->headerActions([
            CreateAction::make()->label('Add material'),
        ])->recordActions([
            EditAction::make(),
            DeleteAction::make(),
        ])->reorderable('sequence')->defaultSort('sequence');
    }
}
