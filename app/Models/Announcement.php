<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Announcement extends Model
{
    public const TYPES = ['feature' => 'Novo recurso', 'improvement' => 'Melhoria', 'rule' => 'Mudança de regra'];

    protected $fillable = ['title', 'summary', 'details', 'type', 'is_published', 'starts_at', 'ends_at'];

    protected function casts(): array
    {
        return ['is_published' => 'boolean', 'starts_at' => 'datetime', 'ends_at' => 'datetime'];
    }

    public function targets(): HasMany
    {
        return $this->hasMany(AnnouncementTarget::class);
    }
}
