<?php

namespace EstateOS\IAM\Http\Controllers;

use EstateOS\IAM\Authorization\Authorizer;
use EstateOS\IAM\Contracts\ScopeResolver;
use EstateOS\IAM\Models\Membership;
use EstateOS\IAM\Models\Role;
use EstateOS\IAM\Services\RoleService;
use EstateOS\IAM\Support\IamContext;
use EstateOS\IAM\Support\Manifest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Routing\Controller as BaseController;
use Inertia\Inertia;
use Inertia\Response;

abstract class Controller extends BaseController
{
    protected function ctx(): IamContext
    {
        return app(IamContext::class);
    }

    protected function me(): Membership
    {
        return $this->ctx()->membership();
    }

    protected function org(): int
    {
        return $this->ctx()->organizationId();
    }

    protected function authz(): Authorizer
    {
        return app(Authorizer::class);
    }

    /** Render a sitemap page with its manifest metadata and server-computed action flags. */
    protected function page(string $pageId, array $props = [], ?string $component = null): Response
    {
        $page = app(Manifest::class)->page($pageId);
        $actions = [];
        foreach ($page['actions'] as $a) {
            $actions[$a['id']] = $this->authz()->can($a['permission']);
        }

        return Inertia::render($component ?? preg_replace('/\.vue$/', '', $page['component']), $props + [
            'page' => [
                'id' => $pageId, 'title' => $page['label'], 'group' => $page['group'], 'priority' => $page['priority'],
                'actions' => $actions,
            ],
        ]);
    }

    protected function done(string $message, ?string $route = null, array $params = []): RedirectResponse
    {
        $r = $route ? redirect()->route($route, $params) : back();

        return $r->with('success', $message);
    }

    protected function reasonRules(bool $required = true): array
    {
        return ['reason' => [$required ? 'required' : 'nullable', 'string', 'min:3', 'max:500']];
    }

    /** Roles the current admin may pick (never self-service; super admin only for super admins). */
    protected function assignableRoles(): array
    {
        return Role::forOrganization($this->org())->where('status', 'active')
            ->where('code', '!=', RoleService::SELF_SERVICE)
            ->when($this->me()->user_type !== 'super_admin', fn ($q) => $q->where('code', '!=', RoleService::SUPER_ADMIN))
            ->orderByRaw('organization_id IS NULL DESC')->orderBy('name')
            ->get(['id', 'name', 'code', 'is_protected', 'organization_id'])
            ->map(fn ($r) => ['id' => $r->id, 'name' => $r->name, 'code' => $r->code, 'protected' => $r->is_protected || ! $r->organization_id])->all();
    }

    protected function scopeRoots(): array
    {
        $resolver = app(ScopeResolver::class);

        return [
            'types' => $resolver->resourceTypes(),
            'nodes' => $resolver->children($this->org(), null, null),
            'organization' => ['type' => 'organization', 'id' => $this->org(), 'name' => 'Entire organization'],
        ];
    }

    protected function userTypes(): array
    {
        $labels = app(\EstateOS\IAM\Services\SecurityPolicyService::class)->get($this->org(), 'user_types');
        $out = [];
        foreach (Membership::TYPES as $t) {
            if ($t === 'super_admin' && $this->me()->user_type !== 'super_admin') {
                continue;
            }
            $out[] = ['value' => $t, 'label' => $labels[$t]['label'] ?? $t];
        }

        return $out;
    }
}
