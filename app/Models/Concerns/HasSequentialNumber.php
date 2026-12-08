<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

trait HasSequentialNumber
{
    /**
     * The number column and its prefix, e.g. ['pr_number', 'PR'].
     * These must be code constants, never user input.
     *
     * @return array{0: string, 1: string}
     */
    abstract protected static function sequentialNumber(): array;

    /**
     * Allocate the number and insert the row in one transaction that holds a
     * per-table advisory lock, so two requests creating different records cannot
     * pick the same number. The lock is released when the transaction ends.
     * The UNIQUE index stays as the final guard.
     */
    protected function performInsert(Builder $query)
    {
        [$column, $prefix] = static::sequentialNumber();

        // A number set on purpose (for example by a seeder) is kept as it is.
        if (! empty($this->{$column})) {
            return parent::performInsert($query);
        }

        return DB::transaction(function () use ($query, $column, $prefix) {
            DB::select('select pg_advisory_xact_lock(hashtext(?))', ['sequential-number:'.$this->getTable()]);

            $this->{$column} = static::nextNumber($column, $prefix);

            return parent::performInsert($query);
        });
    }

    /**
     * Next human-readable number such as PR-2026-0001.
     * $column and $prefix must be code constants, never user input.
     */
    protected static function nextNumber(string $column, string $prefix): string
    {
        $prefix = $prefix.'-'.now()->year.'-';

        $last = static::query()
            ->withoutGlobalScopes() // include soft-deleted rows
            ->where($column, 'like', $prefix.'%')
            ->orderByRaw("length({$column}) desc")
            ->orderByDesc($column)
            ->value($column);

        $next = $last ? ((int) substr($last, strlen($prefix))) + 1 : 1;

        return $prefix.str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }
}