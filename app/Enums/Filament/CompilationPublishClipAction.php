<?php

declare(strict_types=1);

namespace App\Enums\Filament;

use App\Enums\Traits\HasTranslatedLabel;
use BackedEnum;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;
use Illuminate\Contracts\Support\Htmlable;

enum CompilationPublishClipAction: string implements HasColor, HasIcon, HasLabel
{
    use HasTranslatedLabel;

    case None = 'none';
    case Move = 'move';
    case Remove = 'remove';

    public function getColor(): string|array|null
    {
        return match ($this) {
            CompilationPublishClipAction::None => 'gray',
            CompilationPublishClipAction::Move => 'warning',
            CompilationPublishClipAction::Remove => 'danger',
        };
    }

    public function getIcon(): string|BackedEnum|Htmlable|null
    {
        return match ($this) {
            CompilationPublishClipAction::None => LucideIcon::SquareOff,
            CompilationPublishClipAction::Move => LucideIcon::ArrowRightToLine,
            CompilationPublishClipAction::Remove => LucideIcon::Trash,
        };
    }
}
