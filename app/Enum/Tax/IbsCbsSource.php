<?php

namespace App\Enum\Tax;

enum IbsCbsSource: string
{
    case CATEGORY = 'category';
    case REGULAR = 'regular';
    case ORIGINAL = 'original';
    case SPECIFIC = 'specific';
    case NONE = 'none';

    public function label(): string
    {
        return match ($this) {
            self::CATEGORY => 'Enquadramento do item',
            self::REGULAR => 'Parâmetros do regime regular',
            self::ORIGINAL => 'Documento de origem',
            self::SPECIFIC => 'Percentuais específicos da regra',
            self::NONE => 'Sem grupo de cálculo',
        };
    }
}
