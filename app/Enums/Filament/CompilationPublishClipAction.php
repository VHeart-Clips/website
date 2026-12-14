<?php

namespace App\Enums\Filament;

use App\Enums\Traits\HasTranslatedLabel;
use Filament\Support\Contracts\HasLabel;

enum CompilationPublishClipAction: string implements HasLabel
{
    use HasTranslatedLabel;

    case None = "none";
    case Move = "move";
    case Remove = "remove";
}
