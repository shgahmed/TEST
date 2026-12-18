<?php

namespace EstateOS\IAM\Http\Controllers;

use EstateOS\IAM\Contracts\ScopeResolver;
use EstateOS\IAM\Exceptions\DomainRuleException;
use EstateOS\IAM\Models\RoleAssignment;
use EstateOS\IAM\Services\Queries;
use EstateOS\IAM\Services\RoleService;
use EstateOS\IAM\Services\ScopeService;
use Illuminate\Http\Request;

class DataAccessController extends Controller
{
    public function index(Request $request, ScopeService $scopes)
    {
        $selected = null;
        $assignments = [];
        if ($id = $request->integer('user')) {
            $m = $this->authz()->membershipTarget($id, 'iam.users.view');
            $selected = ['id' => $m->id, 'name' => $m->user->name, 'email' => $m->user->email, 'self' => (int) $m->id === (int) $this->me()->id];
            $assignments = $m->roleAssignments()->activeNow()->with('role')->get()
                ->filter(fn ($a) => $a->role->code !== RoleService::SELF_SERVICE)
                ->map(fn ($a) => [
                    'id' => $a->id, 'role' => $a->role->name,
                    'scope' => $scopes->describe($this->org(), (int) $a->scope_set_id),
                    'expires_at' => $a->expires_at?->toIso8601String(),
                ])->values();
        }

        return $this->page('data-access', [
            'users' => app(Queries::class)->usersQuery($this->me(), [])->orderBy('u.name')->limit(300)->get(['m.id', 'u.name', 'u.email']),
            'selected' => $selected,
            'assignments' => $assignments,
            'options' => ['scope' => $this->scopeRoots()],
            'dimensions' => [
                'supported' => app(ScopeResolver::class)->resourceTypes(),
                // Dimensions from the sitemap that the demo host hierarchy does not provide yet.
                'not_provided_by_host' => array_values(array_diff(['company', 'branch', 'property', 'building', 'floor', 'unit', 'department', 'cost_center', 'project'], app(ScopeResolver::class)->resourceTypes())),
            ],
        ]);
    }

    /** Lazy-load authorized children of a hierarchy node for ScopeTree. */
    public function children(Request $request, ScopeResolver $resolver)
    {
        if (! collect(['iam.data-access.view', 'iam.users.create', 'iam.users.edit', 'iam.roles.assign', 'iam.users.view'])->contains(fn ($k) => $this->authz()->can($k))) {
            abort(403);
        }
        $type = $request->input('type');
        $id = $request->integer('id') ?: null;
        if ($type !== null && (! in_array($type, $resolver->resourceTypes(), true) || ! $resolver->exists($this->org(), $type, (int) $id))) {
            abort(404);
        }

        return response()->json(['nodes' => $resolver->children($this->org(), $type, $id)]);
    }

    /** target = role assignment id; replaces its scope entries. */
    public function assign(Request $r, int $target, RoleService $roles)
    {
        $data = $r->validate([
            'scope' => ['required', 'array', 'min:1', 'max:50'], 'scope.*.type' => ['required', 'string'], 'scope.*.id' => ['required', 'integer'],
            'scope.*.include_descendants' => ['boolean'],
        ] + $this->reasonRules());
        $a = RoleAssignment::where('organization_id', $this->org())->findOrFail($target);
        $this->authz()->membershipTarget((int) $a->membership_id, 'iam.users.view', 'iam.data-access.assign');
        $roles->updateAssignmentScope($a, $data['scope'], $data['reason']);

        return $this->done('Data access updated.');
    }

    /** target = role assignment id; removes one scope entry. */
    public function revoke(Request $r, int $target, RoleService $roles, ScopeService $scopes)
    {
        $data = $r->validate(['type' => ['required', 'string'], 'id' => ['required', 'integer']] + $this->reasonRules());
        $a = RoleAssignment::where('organization_id', $this->org())->findOrFail($target);
        $this->authz()->membershipTarget((int) $a->membership_id, 'iam.users.view', 'iam.data-access.revoke');
        $remaining = array_values(array_filter($scopes->describe($this->org(), (int) $a->scope_set_id),
            fn ($e) => ! ($e['type'] === $data['type'] && $e['id'] === (int) $data['id'])));
        if (! $remaining) {
            throw new DomainRuleException('This is the last scope of the assignment. Unassign the role instead.', 'scope');
        }
        $roles->updateAssignmentScope($a, $remaining, $data['reason']);

        return $this->done('Data access revoked.');
    }
}
