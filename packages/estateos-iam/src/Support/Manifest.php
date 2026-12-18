<?php

namespace EstateOS\IAM\Support;

use RuntimeException;
use Symfony\Component\Yaml\Yaml;

/**
 * Trusted manifest registry. Pages, routes, navigation and the permission catalog
 * are all derived from the YAML sitemap(s) listed in config('iam.manifests'), so
 * route/catalog/sitemap consistency holds by construction (tested in ManifestTest).
 *
 * Supported manifest shapes:
 *   - IAM sitemap: groups[].pages[] with permission + actions[]
 *   - Host module manifest: module, label, permissions[]: {key, label, sensitive?}
 */
class Manifest
{
    private ?array $pages = null;

    private ?array $groups = null;

    private ?array $permissions = null;

    public function __construct(private readonly array $paths) {}

    /** @return array<string, array> page id => page definition (with 'group') */
    public function pages(): array
    {
        $this->load();

        return $this->pages;
    }

    public function page(string $id): array
    {
        return $this->pages()[$id] ?? throw new RuntimeException("Unknown IAM page [$id].");
    }

    /** @return list<array{label:string,pages:list<string>}> */
    public function groups(): array
    {
        $this->load();

        return $this->groups;
    }

    /** @return array<string, array{key:string,module:string,page:string,action:string,label:string,priority:string,sensitive:bool,source:string}> */
    public function permissions(): array
    {
        $this->load();

        return $this->permissions;
    }

    public function action(string $pageId, string $actionId): array
    {
        foreach ($this->page($pageId)['actions'] ?? [] as $action) {
            if ($action['id'] === $actionId) {
                return $action;
            }
        }
        throw new RuntimeException("Unknown action [$pageId.$actionId].");
    }

    private function load(): void
    {
        if ($this->pages !== null) {
            return;
        }
        $this->pages = [];
        $this->groups = [];
        $this->permissions = [];

        foreach ($this->paths as $path) {
            if (! is_file($path)) {
                throw new RuntimeException("IAM manifest not found: $path");
            }
            $doc = Yaml::parseFile($path);
            $source = $doc['module'] ?? basename($path);

            foreach ($doc['groups'] ?? [] as $group) {
                $ids = [];
                foreach ($group['pages'] ?? [] as $page) {
                    $page['group'] = $group['label'];
                    $page['actions'] ??= [];
                    if (isset($this->pages[$page['id']])) {
                        throw new RuntimeException("Duplicate IAM page id [{$page['id']}].");
                    }
                    $this->pages[$page['id']] = $page;
                    $ids[] = $page['id'];
                    $this->register($page['permission'], $page['label'].' — view', $page['priority'] ?? 'P0', false, $source);
                    foreach ($page['actions'] as $action) {
                        $this->register(
                            $action['permission'],
                            $page['label'].' — '.str_replace('-', ' ', $action['id']),
                            $page['priority'] ?? 'P0',
                            (bool) ($action['audit'] ?? false),
                            $source,
                        );
                    }
                }
                $this->groups[] = ['label' => $group['label'], 'pages' => $ids];
            }

            foreach ($doc['permissions'] ?? [] as $perm) {
                $this->register($perm['key'], $perm['label'], $perm['priority'] ?? 'P0', (bool) ($perm['sensitive'] ?? false), $source);
            }
        }
    }

    private function register(string $key, string $label, string $priority, bool $sensitive, string $source): void
    {
        if (! preg_match('/^[a-z][a-z0-9-]*(\.[a-z0-9-]+){2,}$/', $key)) {
            throw new RuntimeException("Invalid permission key [$key].");
        }
        if (isset($this->permissions[$key])) {
            // Same key may be referenced by a page and an action (e.g. users.create); keep first.
            return;
        }
        $parts = explode('.', $key);
        $action = array_pop($parts);
        $module = array_shift($parts);
        $this->permissions[$key] = [
            'key' => $key,
            'module' => $module,
            'page' => implode('.', $parts),
            'action' => $action,
            'label' => $label,
            'priority' => $priority,
            'sensitive' => $sensitive,
            'source' => $source,
        ];
    }
}
