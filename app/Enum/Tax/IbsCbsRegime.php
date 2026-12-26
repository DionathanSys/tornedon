<?php

namespace App\Enum\Tax;

enum IbsCbsRegime: string
{
    case SIMPLES_DAS = 'simples_das';
    case IBS_REGULAR_CBS_DAS = 'ibs_regular_cbs_das';
    case REGULAR = 'regular';

    public function description(): string
    {
        return match ($this) {
            self::SIMPLES_DAS => 'IBS e CBS no Simples Nacional (DAS)',
            self::IBS_REGULAR_CBS_DAS => 'IBS no regime regular e CBS no DAS',
            self::REGULAR => 'IBS e CBS no regime regular',
        };
    }

    public static function optionsFor(?TaxRegime $regime): array
    {
        $choices = match ($regime) {
            TaxRegime::SIMPLES_NACIONAL => self::cases(),
            TaxRegime::LUCRO_REAL, TaxRegime::LUCRO_PRESUMIDO => [self::REGULAR],
            default => [],
        };

        return collect($choices)->mapWithKeys(fn (self $option) => [$option->value => $option->description()])->all();
    }
}
