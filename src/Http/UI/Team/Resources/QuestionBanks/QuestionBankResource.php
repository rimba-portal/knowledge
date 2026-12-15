<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Http\UI\Team\Resources\QuestionBanks;

use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Rimba\Knowledge\Enums\QuestionBankStatus;
use Rimba\Knowledge\Enums\QuestionType;
use Rimba\Knowledge\Enums\RevisionStatus;
use Rimba\Knowledge\Http\UI\Team\Resources\QuestionBanks\Pages\EditQuestionBank;
use Rimba\Knowledge\Http\UI\Team\Resources\QuestionBanks\Pages\ViewQuestionBank;
use Rimba\Knowledge\Models\QuestionBank;
use Rimba\PictureDatabase\Forms\Components\PicturePicker;

class QuestionBankResource extends Resource
{
    protected static bool $shouldRegisterNavigation = false;

    public static function canViewAny(): bool
    {
        return false;
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canView(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    protected static ?string $model = QuestionBank::class;

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Question bank')
                ->schema([
                    TextInput::make('name')->required()->maxLength(255),
                    Select::make('status')
                        ->options(QuestionBankStatus::class)
                        ->default(QuestionBankStatus::Draft->value)
                        ->required(),
                    DateTimePicker::make('reviewed_at')->label('Reviewed at'),
                ])
                ->columns(2),
            Repeater::make('questions')
                ->defaultItems(0)
                ->schema([
                    Hidden::make('id')->default(fn (): string => (string) Str::uuid())->required(),
                    Hidden::make('metadata'),
                    Hidden::make('sequence'),
                    Hidden::make('created_at'),
                    Hidden::make('updated_at'),
                    Select::make('type')->options(QuestionType::class)->required(),
                    TextInput::make('points')->numeric()->minValue(0.01)->default(1)->required(),
                    Toggle::make('is_active')->label('Active')->default(true),
                    Textarea::make('prompt')->label('Question')->required()->rows(3)->columnSpanFull(),
                    PicturePicker::make('image')->columnSpanFull(),
                    Textarea::make('explanation')->rows(3)->columnSpanFull(),
                    Repeater::make('options')
                        ->label('Answers')
                        ->schema([
                            Hidden::make('id')->default(fn (): string => (string) Str::uuid())->required(),
                            Hidden::make('sequence'),
                            Hidden::make('created_at'),
                            Hidden::make('updated_at'),
                            Textarea::make('answer')->required()->rows(2),
                            Toggle::make('is_correct')->label('Correct')->default(false),
                        ])
                        ->columns(2)
                        ->minItems(2)
                        ->addActionLabel('Add answer')
                        ->collapsible()
                        ->columnSpanFull(),
                ])
                ->columns(3)
                ->itemLabel(fn (array $state): ?string => $state['prompt'] ?? null)
                ->addActionLabel('Add question')
                ->collapsible()
                ->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('documentRevision.document.code')->label('Document'),
                TextColumn::make('documentRevision.revision_code')->label('Revision')->badge(),
                TextColumn::make('name')->searchable(),
                TextColumn::make('status')->badge(),
                TextColumn::make('questions_count')->state(fn (QuestionBank $record): int => count($record->questions ?? []))->label('Questions'),
            ])
            ->recordActions([ViewAction::make(), EditAction::make()]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Question bank')
                ->schema([
                    TextEntry::make('documentRevision.document.code')->label('Document'),
                    TextEntry::make('documentRevision.revision_code')->label('Revision')->badge(),
                    TextEntry::make('name'),
                    TextEntry::make('status')->badge(),
                    TextEntry::make('reviewed_at')->dateTime()->placeholder('—'),
                    TextEntry::make('reviewer.name')->label('Reviewed by')->placeholder('—'),
                ])
                ->columns(3),
            RepeatableEntry::make('questions')->schema([
                TextEntry::make('prompt')->label('Question'),
                TextEntry::make('type')->badge(),
                TextEntry::make('points'),
                ImageEntry::make('image')->disk(config('picture-database.disk'))->hidden(fn ($state): bool => blank($state)),
                TextEntry::make('explanation')->placeholder('—'),
                RepeatableEntry::make('options')->label('Answers')->schema([
                    TextEntry::make('answer'),
                    TextEntry::make('is_correct')->label('Correct')->formatStateUsing(fn ($state): string => $state ? 'Yes' : 'No'),
                ])->columns(2)->columnSpanFull(),
            ])->columns(3)->columnSpanFull(),
        ]);
    }

    public static function canEdit(Model $record): bool
    {
        return parent::canEdit($record)
            && in_array($record->documentRevision->status, [RevisionStatus::Draft, RevisionStatus::Rejected], true);
    }

    public static function canDelete(Model $record): bool
    {
        return parent::canDelete($record)
            && in_array($record->documentRevision->status, [RevisionStatus::Draft, RevisionStatus::Rejected], true);
    }

    public static function getPages(): array
    {
        return [
            'view' => ViewQuestionBank::route('/{record}'),
            'edit' => EditQuestionBank::route('/{record}/edit'),
        ];
    }
}
