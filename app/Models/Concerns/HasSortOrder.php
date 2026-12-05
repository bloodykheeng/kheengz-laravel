<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * A position the people who keep a list choose (from Letshego, 30 Nov 2026; coding-notes
 * laravel/sort-order-move-up-down.md: "setup lists need a position so one can put what shows first, in dropdowns,
 * lists and the app"), as GiftNest's gifts: a new row goes last; Up and Down swap a
 * row with its neighbour across the whole list, so it works on a list shown five at a time. Every read of the list
 * sorts by it, then by name ([scopeInListOrder]); a model without a name column says so ([sortNameColumn]), and its
 * ties fall to the key.
 *
 * A model ordered within a parent (a category within its parent category, a section within its shop) names the parent
 * column ([sortParentColumn]) and how the parents themselves are ordered ([sortParentPositions]): a list of them across
 * parents is grouped by the parents' order, then each row's own.
 */
trait HasSortOrder
{
    public static function bootHasSortOrder(): void
    {
        static::creating(function (self $model) {
            if (! $model->sort_order) {
                $model->sort_order = (int) $model->sortSiblings()->max('sort_order') + 1;
            }
        });
    }

    /** The column naming the parent it is ordered within; null when the whole table is one list. */
    public function sortParentColumn(): ?string
    {
        return null;
    }

    /**
     * The column that breaks ties between equal positions, before the key; null for a model that has no name (a
     * homepage block). Never a column the table lacks: MySQL refuses it, and SQLite silently reads an unknown quoted
     * name as a string, so tests on SQLite would not notice.
     */
    public function sortNameColumn(): ?string
    {
        return 'name';
    }

    /**
     * Subqueries giving the parents' position and name, outermost first, read for each row: a list across parents is
     * grouped by them.
     *
     * @return list<Builder<Model>>
     */
    public function sortParentPositions(): array
    {
        return [];
    }

    /**
     * The rows this one is ordered among.
     *
     * @return Builder<static>
     */
    public function sortSiblings(): Builder
    {
        $parent = $this->sortParentColumn();

        return $parent === null ? static::query() : static::query()->where($parent, $this->getAttribute($parent));
    }

    /**
     * The list's own order: its parents' order (when it has any), then position, then name, then key.
     *
     * @param  Builder<static>  $query
     */
    public function scopeInListOrder(Builder $query, bool $descending = false): void
    {
        $direction = $descending ? 'desc' : 'asc';
        foreach ($this->sortParentPositions() as $parent) {
            $query->orderBy($parent, $direction);
        }
        $name = $this->sortNameColumn();
        $query->orderBy($query->qualifyColumn('sort_order'), $direction)
            ->when($name !== null, fn ($q) => $q->orderBy($query->qualifyColumn((string) $name), $direction))
            ->orderBy($query->qualifyColumn($this->getKeyName()), $direction);
    }

    /**
     * Adds `order_is_first` and `order_is_last` to each row: whether it is first or last among its own siblings, so
     * the dashboard's Up and Down grey out at the ends of each parent's list, not only of the page.
     *
     * @param  Builder<static>  $query
     */
    public function scopeWithOrderEnds(Builder $query): void
    {
        if ($query->getQuery()->columns === null) {
            $query->select($query->qualifyColumn('*'));
        }
        foreach (['order_is_first' => '<', 'order_is_last' => '>'] as $alias => $op) {
            $sub = $this->orderNeighbours($op);
            $query->selectRaw('not exists ('.$sub->toSql().') as '.$alias, $sub->getBindings());
        }
    }

    /** Siblings before ('<') or after ('>') the outer row, in the same order as [moveInOrder]. */
    private function orderNeighbours(string $op): \Illuminate\Database\Query\Builder
    {
        $table = $this->getTable();
        $key = $this->getKeyName();
        $parent = $this->sortParentColumn();
        $name = $this->sortNameColumn();
        $byKey = fn ($q) => $q->whereColumn("sibling.{$key}", $op, "{$table}.{$key}");
        $tie = $name === null ? $byKey : fn ($q) => $q
            ->whereColumn("sibling.{$name}", $op, "{$table}.{$name}")
            ->orWhere(fn ($q) => $byKey($q->whereColumn("sibling.{$name}", "{$table}.{$name}")));

        return DB::table("{$table} as sibling")->selectRaw('1')
            ->when($parent !== null, fn ($q) => $q->whereColumn("sibling.{$parent}", "{$table}.{$parent}"))
            ->where(fn ($q) => $q
                ->whereColumn('sibling.sort_order', $op, "{$table}.sort_order")
                ->orWhere(fn ($q) => $q
                    ->whereColumn('sibling.sort_order', "{$table}.sort_order")
                    ->where($tie)));
    }

    /**
     * One place up or down among its siblings. False when it is already first or last.
     */
    public function moveInOrder(string $direction): bool
    {
        return DB::transaction(function () use ($direction) {
            // A clean 1..n first, so ties from old rows cannot block a swap.
            $name = $this->sortNameColumn();
            $ordered = $this->sortSiblings()->orderBy('sort_order')
                ->when($name !== null, fn ($q) => $q->orderBy((string) $name))
                ->orderBy($this->getKeyName())
                ->lockForUpdate()->get([$this->getKeyName(), 'sort_order']);
            foreach ($ordered->values() as $i => $row) {
                if ((int) $row->sort_order !== $i + 1) {
                    static::query()->whereKey($row->getKey())->update(['sort_order' => $i + 1]);
                }
            }
            $ids = $ordered->pluck($this->getKeyName())->values();
            $from = $ids->search($this->getKey());
            $to = $direction === 'up' ? $from - 1 : $from + 1;
            if ($from === false || $to < 0 || $to >= $ids->count()) {
                return false;
            }
            static::query()->whereKey($ids[$to])->update(['sort_order' => $from + 1]);
            static::query()->whereKey($this->getKey())->update(['sort_order' => $to + 1]);

            return true;
        });
    }
}
