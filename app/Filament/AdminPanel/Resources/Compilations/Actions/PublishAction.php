<?php

declare(strict_types=1);

namespace App\Filament\AdminPanel\Resources\Compilations\Actions;

use App\Enums\Clips\CompilationClipClaimStatus;
use App\Enums\Clips\CompilationStatus;
use App\Enums\Filament\CompilationPublishClipAction;
use App\Enums\Filament\LucideIcon;
use App\Models\Clip\Compilation;
use App\Models\Clip\CompilationClip;
use App\Support\Audit\Auditor;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Wizard\Step;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PhpOption\None;

class PublishAction extends Action
{
    public function setUp(): void
    {
        parent::setUp();
        $this->label('Publish')
            ->icon(LucideIcon::Upload)->steps([
                Step::make('Youtube Link')
                    ->icon(LucideIcon::MonitorPlay)
                    ->schema([
                        TextInput::make('youtube_url')
                            ->label('admin/resources/compilations.form.youtube_url')
                            ->translateLabel()
                            ->url()
                            ->columnSpanFull()
                            ->maxLength(255)
                            ->required(),
                    ]),
                Step::make('Clips')
                    ->icon(LucideIcon::Film)
                    ->live()
                    ->schema([
                        Select::make('clip_action')
                            ->native(false)
                            ->options(CompilationPublishClipAction::class)
                            ->enum(CompilationPublishClipAction::class)
                            ->default('move')
                            ->required(),
                        CheckboxList::make('effected_clip_status')
                            ->options(fn(Compilation $compilation): array => [
                                CompilationClipClaimStatus::Pending->value => $this->getClipCountForStatus($compilation, CompilationClipClaimStatus::Pending),
                                CompilationClipClaimStatus::InProgress->value => $this->getClipCountForStatus($compilation, CompilationClipClaimStatus::InProgress),
                            ])
                            ->hidden(fn(Get $get): bool => ! $get('clip_action') || $get('clip_action') === CompilationPublishClipAction::None)
                            ->required(),
                        Select::make('move_compilation_id')
                            ->label('Compilation')
                            ->searchable()
                            ->options(fn(Compilation $record) => Compilation::query()
                                ->latest()
                                ->whereNot('id', $record->id)
                                ->whereNotIn('compilations.status', CompilationStatus::getVoteDisabledCases())
                                ->whereNot(fn(Builder $builder): Builder => $builder->where('compilations.status', CompilationStatus::Internal)
                                    ->whereNot('compilations.user_id', auth()->id()))
                                ->pluck('title', 'id'))
                            ->preload()
                            ->hidden(fn(Get $get): bool => $get('clip_action') !== CompilationPublishClipAction::Move)
                            ->required(),
                    ]),
                Step::make('Summary')
                    ->icon(LucideIcon::FileText)
                    ->schema([
                        TextInput::make('youtube_url')
                            ->readOnly()
                            ->disabled(),
                        Select::make('clip_action')
                            ->native(false)
                            ->options(CompilationPublishClipAction::class)
                            ->enum(CompilationPublishClipAction::class)
                            ->default('move')
                            ->disabled(),
                        CheckboxList::make('effected_clip_status')
                            ->options(fn(Compilation $compilation): array => [
                                CompilationClipClaimStatus::Pending->value => $this->getClipCountForStatus($compilation, CompilationClipClaimStatus::Pending),
                                CompilationClipClaimStatus::InProgress->value => $this->getClipCountForStatus($compilation, CompilationClipClaimStatus::InProgress),
                            ])
                            ->hidden(fn(Get $get): bool => ! $get('clip_action') || $get('clip_action') === CompilationPublishClipAction::None)
                            ->disabled(),
                        Select::make('move_compilation_id')
                            ->label('Compilation')
                            ->searchable()
                            ->options(fn(Compilation $record) => Compilation::query()
                                ->latest()
                                ->whereNot('id', $record->id)
                                ->whereNotIn('compilations.status', CompilationStatus::getVoteDisabledCases())
                                ->whereNot(fn(Builder $builder): Builder => $builder->where('compilations.status', CompilationStatus::Internal)
                                    ->whereNot('compilations.user_id', auth()->id()))
                                ->pluck('title', 'id'))
                            ->preload()
                            ->hidden(fn(Get $get): bool => $get('clip_action') !== CompilationPublishClipAction::Move)
                            ->disabled(),
                    ]),
            ])
            ->authorize(fn(Compilation $record): bool => auth()->user()->can('update', $record))
            ->fillForm(fn(Compilation $record): array => $record->attributesToArray())
            ->action(function (array $data, Compilation $compilation): void {

                DB::transaction(function () use ($compilation, $data): void {

                    if ($data['clip_action'] != CompilationPublishClipAction::None) {

                        $compilationClips = CompilationClip::query()
                            ->where('compilation_id', $compilation->id)
                            ->whereIn('claim_status', $data['effected_clip_status'])
                            ->with('clip')
                            ->get();

                        switch ($data['clip_action']) {
                            case CompilationPublishClipAction::Remove:
                                foreach ($compilationClips as $compilationClip) {
                                    $compilation->clips()->detach($compilationClip->clip_id);
                                }
                                break;
                            case CompilationPublishClipAction::Move:
                                foreach ($compilationClips as $compilationClip) {
                                    $this->moveClip($compilationClip, $compilation, $data['move_compilation_id']);
                                }
                                break;
                        }
                    }

                    $compilation->update([
                        'youtube_url' => $data['youtube_url'],
                        'status' => CompilationStatus::Published,
                    ]);
                });
            })->successNotificationTitle('Compilation Published');
    }

    private function getClipCountForStatus(Compilation $compilation, CompilationClipClaimStatus $compilationClipClaimStatus): string
    {
        $compilationClipClaimStatusCount = once(fn(): int => CompilationClip::query()
            ->where('compilation_id', $compilation->id)
            ->where('claim_status', $compilationClipClaimStatus)
            ->count());

        return $compilationClipClaimStatus->getLabel() . " ($compilationClipClaimStatusCount Clips)";
    }

    private function moveClip(CompilationClip $compilationClip, Compilation $compilation, int $newCompilationId): void
    {
        $pivotAlreadyExists = CompilationClip::query()
            ->where('compilation_id', $newCompilationId)
            ->where('clip_id', $compilationClip->clip_id)
            ->exists();

        if ($pivotAlreadyExists) {
            Notification::make('clip-already-exists')
                ->title('Clip already Exists in new Compilation')
                ->body("Clip '{$compilationClip->clip->title}' ({$compilationClip->clip->id}) was not moved. Check manually")
                ->danger()
                ->send();

            return;
        }

        $updatedCount = CompilationClip::query()
            ->where('compilation_id', $compilation->id)
            ->where('clip_id', $compilationClip->clip_id)
            ->update([
                'compilation_id' => $newCompilationId,
            ]);

        if ($updatedCount === 0) {
            Notification::make('did-not-update-properly')
                ->title('Could not move Clip')
                ->body('There was an error while moving clip, please contact IT if the issue persists')
                ->danger()
                ->send();

            Log::warning('Did not update CompilationClip properly', [
                'clip_id' => $compilationClip->clip_id,
                'current_compilation_id' => $compilation->id,
                'target_compilation_id' => $newCompilationId,
                'user_id' => auth()->id(),
            ]);

            $this->halt(true);
        }

        Auditor::make()
            ->event('compilation.clip.moved')
            ->old(['compilation_id' => $compilation->id])
            ->new(['compilation_id' => $newCompilationId])
            ->on($compilation)
            ->save();
    }
}
