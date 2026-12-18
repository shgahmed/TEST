<?php

namespace App\Iam;

use EstateOS\IAM\Contracts\ScopeResolver;
use Illuminate\Support\Facades\DB;

/** Host adapter: exposes the host's location hierarchy to the IAM package. Tenant-filtered on every call. */
class LocationScopeResolver implements ScopeResolver
{
    public const TYPES = ['company', 'property', 'building', 'floor', 'unit'];

    private array $memo = [];

    public function resourceTypes(): array
    {
        return self::TYPES;
    }

    public function exists(int $organizationId, string $type, int $id): bool
    {
        return $this->node($organizationId, $type, $id) !== null;
    }

    public function ancestors(int $organizationId, string $type, int $id): array
    {
        $node = $this->node($organizationId, $type, $id);
        if (! $node) {
            return [];
        }
        $ids = array_filter(explode('/', trim($node->path, '/')));
        if (! $ids) {
            return [];
        }
        $rows = DB::table('locations')->where('organization_id', $organizationId)->whereIn('id', $ids)->get(['id', 'type'])->keyBy('id');

        return array_values(array_map(fn ($aid) => ['type' => $rows[$aid]->type, 'id' => (int) $aid], array_reverse(array_filter($ids, fn ($i) => isset($rows[$i])))));
    }

    public function children(int $organizationId, ?string $type, ?int $id): array
    {
        $q = DB::table('locations as l')->where('l.organization_id', $organizationId);
        if ($type === null) {
            $q->whereNull('l.parent_id');
        } else {
            $parent = $this->node($organizationId, $type, (int) $id);
            if (! $parent) {
                return [];
            }
            $q->where('l.parent_id', $parent->id);
        }

        return $q->orderBy('l.name')
            ->selectRaw('l.id, l.type, l.name, EXISTS(SELECT 1 FROM locations c WHERE c.parent_id = l.id) AS has_children')
            ->get()->map(fn ($r) => ['type' => $r->type, 'id' => (int) $r->id, 'name' => $r->name, 'has_children' => (bool) $r->has_children])->all();
    }

    public function descendants(int $organizationId, string $type, int $id): array
    {
        $node = $this->node($organizationId, $type, $id);
        if (! $node) {
            return [];
        }
        $prefix = $node->path.$node->id.'/';

        return DB::table('locations')->where('organization_id', $organizationId)
            ->where(fn ($w) => $w->where('id', $node->id)->orWhere('path', 'like', $prefix.'%'))
            ->get(['id', 'type'])->map(fn ($r) => ['type' => $r->type, 'id' => (int) $r->id])->all();
    }

    public function label(int $organizationId, string $type, int $id): ?string
    {
        return $this->node($organizationId, $type, $id)?->name;
    }

    private function node(int $org, string $type, int $id): ?object
    {
        if (! in_array($type, self::TYPES, true)) {
            return null;
        }

        return $this->memo["$org|$type|$id"] ??= DB::table('locations')->where('organization_id', $org)->where('type', $type)->where('id', $id)->first(['id', 'type', 'name', 'path']) ?: null;
    }
}
