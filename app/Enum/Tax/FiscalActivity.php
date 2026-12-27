<?php

namespace App\Enum\Tax;

enum FiscalActivity: string
{
    case RESALE = 'resale';
    case MANUFACTURING = 'manufacturing';
    case CUSTOM_MANUFACTURING = 'custom_manufacturing';
    case SERVICE = 'service';

    public function label(): string
    {
        return match ($this) {
            self::RESALE => 'Revenda de mercadorias',
            self::MANUFACTURING => 'Fabricação própria',
            self::CUSTOM_MANUFACTURING => 'Fabricação sob encomenda',
            self::SERVICE => 'Prestação de serviços',
        };
    }

    public function itemType(): string
    {
        return $this === self::SERVICE ? 'service' : 'product';
    }

    public function profileField(): string
    {
        return 'default_'.$this->value.'_category_id';
    }

    public static function options(string $type): array
    {
        return collect(self::cases())->filter(fn ($activity) => $activity->itemType() === $type)
            ->mapWithKeys(fn ($activity) => [$activity->value => $activity->label()])->all();
    }
}
