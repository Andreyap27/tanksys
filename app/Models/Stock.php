<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Stock extends Model
{
    use HasUuids, SoftDeletes;

    protected $fillable = [
        'kapal_id',
        'date',
        'type',
        'reference_id',
        'reference_type',
        'party',
        'warna',
        'qty_in',
        'qty_out',
        'balance',
        'deleted_by',
    ];

    protected function casts(): array
    {
        return [
            'date'    => 'date',
            'qty_in'  => 'decimal:2',
            'qty_out' => 'decimal:2',
            'balance' => 'decimal:2',
        ];
    }

    public function reference()
    {
        return $this->morphTo();
    }

    public function deleter()
    {
        return $this->belongsTo(User::class, 'deleted_by');
    }

    public static function currentBalance(?string $kapalId = null, ?string $warna = null): float
    {
        $query = static::query();
        if ($kapalId) $query->where('kapal_id', $kapalId);
        if ($warna)   $query->where('warna', $warna);
        return (float) ($query->sum('qty_in') - $query->sum('qty_out'));
    }

    /**
     * Soft-delete every active stock row of a reference (not only the first),
     * so leftover duplicates are cleaned up too. Runs model events to fill deleted_by.
     */
    public static function removeFor(Model $reference): void
    {
        static::where('reference_type', $reference::class)
            ->where('reference_id', $reference->getKey())
            ->get()
            ->each->delete();
    }

    protected static function booted()
    {
        static::deleting(function ($model) {
            if ($model->isForceDeleting()) return;
            $model->update(['deleted_by' => auth()->id()]);
        });
    }
}
