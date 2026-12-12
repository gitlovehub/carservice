<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Str;
use Normalizer;

#[Fillable(['name', 'normalized_name', 'is_active'])]
class Specialty extends Model
{
    protected $hidden = ['normalized_name'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public static function normalizeName(string $name): string
    {
        $name = Str::squish($name);

        return Normalizer::normalize($name, Normalizer::FORM_C) ?: $name;
    }

    public static function nameKey(string $name): string
    {
        return hash('sha256', Str::lower(self::normalizeName($name)));
    }

    public function technicians(): BelongsToMany
    {
        return $this->belongsToMany(TechnicianProfile::class)->withPivot('level');
    }

    public function services(): BelongsToMany
    {
        return $this->belongsToMany(Service::class)->withPivot('minimum_level');
    }
}
