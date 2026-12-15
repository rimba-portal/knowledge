<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Http\UI\Team\Resources\DocumentRevisions\RelationManagers;

use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Rimba\Knowledge\Enums\RevisionStatus;
use Rimba\Knowledge\Http\UI\Team\Resources\QuestionBanks\QuestionBankResource;
use Rimba\Knowledge\Models\DocumentRevision;
use Rimba\Knowledge\Models\QuestionBank;

class QuestionBanksRelationManager extends RelationManager
{
    protected static string $relationship = 'questionBanks';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return false;
    }

    protected static ?string $recordTitleAttribute = 'name';

    protected static ?string $title = 'Question banks';

    public function form(Schema $schema): Schema
    {
        return QuestionBankResource::form($schema);
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->searchable(),
                TextColumn::make('status')->badge(),
                TextColumn::make('questions_count')->state(fn (QuestionBank $record): int => count($record->questions ?? []))->label('Questions'),
                TextColumn::make('reviewed_at')->date()->placeholder('—'),
            ])
            ->headerActions([
                CreateAction::make()
                    ->visible(fn (): bool => $this->revisionIsEditable()),
            ])
            ->recordActions([
                Action::make('view')
                    ->icon('heroicon-o-eye')
                    ->url(fn (QuestionBank $record): string => QuestionBankResource::getUrl('view', ['record' => $record])),
                EditAction::make()->visible(fn (): bool => $this->revisionIsEditable()),
                DeleteAction::make()->visible(fn (): bool => $this->revisionIsEditable()),
            ]);
    }

    private function revisionIsEditable(): bool
    {
        /** @var DocumentRevision $model */
        $model = $this->getOwnerRecord();

        return in_array($model->status, [RevisionStatus::Draft, RevisionStatus::Rejected], true);
    }
}
