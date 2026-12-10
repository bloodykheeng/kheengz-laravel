<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Where each row of a tree table sits, for a page of rows at a time (D42: trees are paged and searched, never sent
 * whole). Reads the ancestors one level per query (a category is at most 4 deep, a place 7), so a page of twenty
 * costs a handful of queries whatever the tree's size, and sets on each row, for its response only (never saved):
 * `tree_depth` (1 at the top), `tree_path` ("Household › Kitchen › Basins") and `tree_ancestors` ([{id, name}],
 * top first, for breadcrumbs).
 *
 * The table needs `id`, `parent_id` and `name`.
 */
final class TreeLineage
{
    /**
     * @template TModel of Model
     *
     * @param  iterable<TModel>  $rows
     * @param  class-string<TModel>  $model
     */
    public static function apply(iterable $rows, string $model, int $maxDepth, string $separator = ' › '): void
    {
        $rows = collect($rows);
        if ($rows->isEmpty()) {
            return;
        }

        /** @var Collection<string, object{id: string, parent_id: ?string, name: string}> $known */
        $known = $rows->mapWithKeys(fn (Model $row) => [(string) $row->getKey() => (object) ['id' => (string) $row->getKey(), 'parent_id' => $row->getAttribute('parent_id'), 'name' => (string) $row->getAttribute('name')]]);

        for ($level = 0; $level < $maxDepth; $level++) {
            $missing = $known->pluck('parent_id')->filter()->unique()->reject(fn (string $id) => $known->has($id))->values();
            if ($missing->isEmpty()) {
                break;
            }
            $model::query()->whereKey($missing->all())->get(['id', 'parent_id', 'name'])
                ->each(function (Model $parent) use ($known) {
                    $known->put((string) $parent->getKey(), (object) ['id' => (string) $parent->getKey(), 'parent_id' => $parent->getAttribute('parent_id'), 'name' => (string) $parent->getAttribute('name')]);
                });
        }

        foreach ($rows as $row) {
            $chain = [];
            $node = $known->get((string) $row->getKey());
            for ($guard = 0; $node !== null && $guard <= $maxDepth; $guard++) {
                array_unshift($chain, $node);
                $node = $node->parent_id !== null ? $known->get($node->parent_id) : null;
            }
            $row->setAttribute('tree_depth', count($chain));
            $row->setAttribute('tree_path', collect($chain)->pluck('name')->implode($separator));
            $row->setAttribute('tree_ancestors', collect($chain)->slice(0, -1)->map(fn (object $n) => ['id' => $n->id, 'name' => $n->name])->values()->all());
        }
    }

    /**
     * The ids of everything under the given rows (not the rows themselves), one level per query.
     *
     * @param  class-string<Model>  $model
     * @param  list<string>  $ids
     * @return list<string>
     */
    public static function descendantIds(string $model, array $ids, int $maxDepth): array
    {
        $found = [];
        $level = $ids;
        for ($i = 0; $i < $maxDepth && $level !== []; $i++) {
            $level = $model::query()->whereIn('parent_id', $level)->pluck('id')->map(fn ($id) => (string) $id)->all();
            array_push($found, ...$level);
        }

        return $found;
    }
}
