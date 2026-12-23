<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;

trait FiltersSuspendedRecords
{
    public function scopeInSuspensionList(Builder $query, ?bool $suspended): Builder
    {
        if ($suspended === null) {
            return $query;
        }

        if (! $suspended) {
            return $query->where('status', '!=', 'suspended');
        }

        return $query->withTrashed()->where(function (Builder $records): void {
            $records->where('status', 'suspended')->orWhereNotNull('deleted_at');
        });
    }
}
