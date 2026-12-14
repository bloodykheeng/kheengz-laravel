<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\SyncKinds;
use Carbon\CarbonImmutable;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Validation\Rule;

/**
 * The phone app's download, to work offline (D45; docs/phone-app.md), copied from Letshego's (coding notes
 * `architecture/offline-first-sync-at-scale.md`): a probe says which kinds changed since the phone's cursor, on the
 * server's clock; each kind comes in pages ordered by (updated_at, id) with a keyset cursor, never OFFSET; the ids
 * still in reach let the phone forget what left it and fetch what entered it. Everything is the person's own reach,
 * through `SyncKinds`.
 */
#[Group('Sync', 'The phone app\'s download for offline work.', weight: 5)]
final class SyncController extends Controller
{
    /** Rows per page: about 0.5 to 1.5 MB of JSON, the size that held on MRDRS's load test. */
    private const PAGE = 2000;

    /** Ids asked for by name in one request. */
    private const IDS_PER_REQUEST = 500;

    /**
     * Which kinds changed since `since` (an instant the server gave, `server_time`): one cheap request when nothing did.
     * Without `since` (a first download) every kind the person may download is listed, with `counts` (rows per kind).
     */
    public function changes(Request $request): JsonResponse
    {
        $request->validate(['since' => ['nullable', 'date']]);
        /** @var User $user */
        $user = $request->user();
        // Taken before reading, so a row written while this runs is picked up by the next probe.
        $serverTime = CarbonImmutable::now()->utc();
        $since = $request->filled('since') ? CarbonImmutable::parse((string) $request->input('since'))->utc() : null;

        $kinds = SyncKinds::allowedFor($user);
        $changed = array_values(array_filter($kinds, function (string $name) use ($user, $since) {
            if ($since === null) {
                return true;
            }
            $query = (SyncKinds::all()[$name]['query'])($user);

            return $query->where($query->qualifyColumn('updated_at'), '>=', $since)->exists();
        }));

        // A first download (no `since`) also says how many rows each kind has, so the phone shows "how much of how much".
        $counts = $since !== null ? null : collect($kinds)
            ->mapWithKeys(fn (string $name) => [$name => (SyncKinds::all()[$name]['query'])($user)->toBase()->getCountForPagination()])
            ->all();

        return response()->json([
            'server_time' => $serverTime->toIso8601ZuluString(),
            'kinds' => $kinds,
            'changed' => $changed,
            ...($counts !== null ? ['counts' => $counts] : []),
        ]);
    }

    /**
     * One page of a kind: rows changed since `since`, after the cursor `after` (the `next` of the page before), at most
     * `limit` (2,000). Or, with `ids[]`, those rows by id (at most 500), the ones the phone found missing.
     */
    public function pull(Request $request, string $kind): JsonResponse
    {
        $definition = $this->definition($request, $kind);
        $validated = $request->validate([
            'since' => ['nullable', 'date'],
            'after' => ['nullable', 'string', 'max:80', 'regex:/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\|[0-9a-z]{26}$/i'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.self::PAGE],
            'ids' => ['nullable', 'array', 'max:'.self::IDS_PER_REQUEST],
            'ids.*' => ['string', 'size:26'],
        ], ['after.regex' => 'That is not a cursor this API gave.']);
        /** @var User $user */
        $user = $request->user();
        $serverTime = CarbonImmutable::now()->utc();
        $query = ($definition['query'])($user);
        $resource = $definition['resource'];

        if (! empty($validated['ids'])) {
            $rows = $query->whereIn($query->qualifyColumn('id'), array_map('strtolower', $validated['ids']))->with($definition['with'])->get();

            return response()->json(['data' => $resource::collection($rows), 'next' => null, 'server_time' => $serverTime->toIso8601ZuluString()]);
        }

        $updatedAt = $query->qualifyColumn('updated_at');
        $id = $query->qualifyColumn('id');
        if (! empty($validated['since'])) {
            $query->where($updatedAt, '>=', CarbonImmutable::parse($validated['since'])->utc());
        }
        if (! empty($validated['after'])) {
            [$at, $afterId] = explode('|', $validated['after'], 2);
            $query->where(fn (Builder $q) => $q->where($updatedAt, '>', $at)
                ->orWhere(fn (Builder $same) => $same->where($updatedAt, $at)->where($id, '>', strtolower($afterId))));
        }

        $limit = (int) ($validated['limit'] ?? self::PAGE);
        $rows = $query->reorder()->orderBy($updatedAt)->orderBy($id)->limit($limit + 1)->with($definition['with'])->get();
        $more = $rows->count() > $limit;
        $rows = $rows->take($limit);
        $last = $rows->last();

        return response()->json([
            'data' => $resource::collection($rows),
            // The next page starts after the last row sent; null when this was the last.
            'next' => $more && $last ? CarbonImmutable::parse($last->getAttribute('updated_at'))->utc()->format('Y-m-d H:i:s').'|'.$last->getKey() : null,
            'server_time' => $serverTime->toIso8601ZuluString(),
        ]);
    }

    /**
     * Every id of a kind still in this person's reach: the phone forgets its rows not listed (a shop the person left)
     * and asks for the ones it lacks by id.
     */
    public function ids(Request $request, string $kind): JsonResponse
    {
        $definition = $this->definition($request, $kind);
        /** @var User $user */
        $user = $request->user();
        $query = ($definition['query'])($user);
        $id = $query->qualifyColumn('id');

        return response()->json([
            'ids' => $query->reorder()->select($id)->orderBy($id)->pluck($query->getModel()->getKeyName())->all(),
            'server_time' => CarbonImmutable::now()->utc()->toIso8601ZuluString(),
        ]);
    }

    /**
     * The kind asked for, refused when unknown (422) or not this person's to download (403).
     *
     * @return array{allowed: \Closure, query: \Closure, with: array<int|string, mixed>, resource: class-string<JsonResource>}
     */
    private function definition(Request $request, string $kind): array
    {
        $all = SyncKinds::all();
        validator(['kind' => $kind], ['kind' => [Rule::in(array_keys($all))]], ['kind.in' => 'There is no such kind to download.'])->validate();
        /** @var User $user */
        $user = $request->user();
        abort_unless(($all[$kind]['allowed'])($user), 403, 'You cannot download this.');

        return $all[$kind];
    }
}
