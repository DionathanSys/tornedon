<?php

namespace App\Models;

use App\Casts\MoneyCast;
use Illuminate\Database\Eloquent\Model;

class AcquisitionCostAdjustment extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'amount' => MoneyCast::class,
        'inventory_amount' => MoneyCast::class,
        'consumed_amount' => MoneyCast::class,
    ];

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('O complemento de custo é imutável.'));
        static::deleting(fn () => throw new \LogicException('O complemento de custo é imutável.'));
    }
}
