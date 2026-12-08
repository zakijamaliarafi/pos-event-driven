<?php

namespace App\Models;

use App\Domain\Catalog\CustomerCatalog;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Category extends Model
{
    use HasFactory, SoftDeletes;

    protected static function booted(): void
    {
        static::saved(static fn () => CustomerCatalog::invalidate());
        static::deleted(static fn () => CustomerCatalog::invalidate());
        static::restored(static fn () => CustomerCatalog::invalidate());
    }

    protected $fillable = ['name', 'slug'];

    protected function casts(): array
    {
        return ['version' => 'integer'];
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }
}
