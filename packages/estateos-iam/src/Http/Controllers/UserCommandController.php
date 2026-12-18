<?php

namespace EstateOS\IAM\Http\Controllers;

use EstateOS\IAM\Authorization\FieldPolicy;
use EstateOS\IAM\Exceptions\DomainRuleException;
use EstateOS\IAM\Http\Requests\UserRequest;
use EstateOS\IAM\Models\Membership;
use EstateOS\IAM\Services\ExportService;
use EstateOS\IAM\Services\Idempotency;
use EstateOS\IAM\Services\RoleService;
use EstateOS\IAM\Services\ScopeService;
use EstateOS\IAM\Services\UserLifecycleService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class UserCommandController extends Controller
{
    public function __construct(private readonly UserLifecycleService $users) {}

    public function create(UserRequest $request, FieldPolicy $fields)
    {
        $data = $request->validated();
        $fields->assertWritable($this->me(), array_filter([
            'iam.user.employee_id' => isset($data['employee_id']) ? 'employee_id' : null,
            'iam.user.phone' => isset($data['phone']) ? 'phone' : null,
            'iam.user.remarks' => isset($data['remarks']) ? 'remarks' : null,
            'iam.user.manager' => isset($data['manager_user_id']) ? 'manager_user_id' : null,
        ]));
        $data['email'] = $request->input('email');
        [$m, $url] = $this->users->create($data);
        session()->flash('invite_url_dev', app()->isLocal() ? $url : null);

        return $this->done('User created'.($url ? ' and invitation sent.' : '.'), 'iam.users.detail', ['user' => $m->id]);
    }

    public function edit(UserRequest $request, int $target)
    {
        $m = $this->authz()->membershipTarget($target, 'iam.users.view', 'iam.users.edit');
        $this->users->update($m, $request->validated(), (int) $request->input('version'));

        return $this->done('User updated.', 'iam.users.detail', ['user' => $m->id]);
    }

    public function activate(Request $r, int $target)
    {
        return $this->status($r, $target, 'activate', 'iam.users.activate', 'User activated.');
    }

    public function deactivate(Request $r, int $target)
    {
        return $this->status($r, $target, 'deactivate', 'iam.users.deactivate', 'User deactivated and signed out.');
    }

    public function suspend(Request $r, int $target)
    {
        return $this->status($r, $target, 'suspend', 'iam.users.suspend', 'User suspended and signed out.');
    }

    public function archive(Request $r, int $target)
    {
        return $this->status($r, $target, 'archive', 'iam.users.archive', 'User archived. History is preserved.');
    }

    public function lock(Request $r, int $target)
    {
        $data = $r->validate($this->reasonRules() + ['until' => ['nullable', 'date', 'after:now']]);
        $m = $this->authz()->membershipTarget($target, 'iam.users.view', 'iam.users.lock');
        $this->users->lock($m, $data['reason'], $data['until'] ?? null);

        return $this->done('Account locked and sessions revoked.');
    }

    public function unlock(Request $r, int $target)
    {
        $data = $r->validate($this->reasonRules());
        $m = $this->authz()->membershipTarget($target, 'iam.users.view', 'iam.users.unlock');
        $this->users->unlock($m, $data['reason']);

        return $this->done('Account unlocked.');
    }

    public function invite(int $target)
    {
        $m = $this->authz()->membershipTarget($target, 'iam.users.view', 'iam.users.invite');
        if ($m->status !== 'pending') {
            throw new \EstateOS\IAM\Exceptions\DomainRuleException('Invitations can only be resent to pending users. Use "Send password reset" for active users.', 'status');
        }
        $url = DB::transaction(fn () => $this->users->issueInvitation($m));
        session()->flash('invite_url_dev', app()->isLocal() ? $url : null);

        return $this->done('A new single-use invitation link was sent.');
    }

    public function resetPassword(int $target)
    {
        $m = $this->authz()->membershipTarget($target, 'iam.users.view', 'iam.users.reset-password');
        $this->users->adminResetPassword($m);

        return $this->done('Sessions revoked and a secure reset link was emailed to the user.');
    }

    public function revokeSessions(Request $r, int $target)
    {
        $data = $r->validate($this->reasonRules(false));
        $m = $this->authz()->membershipTarget($target, 'iam.users.view', 'iam.users.revoke-sessions');
        $n = $this->users->revokeSessions($m, $data['reason'] ?? 'Administrative revocation');

        return $this->done("$n session(s) revoked.");
    }

    public function clone(UserRequest $request, int $target)
    {
        $source = $this->authz()->membershipTarget($target, 'iam.users.view', 'iam.users.clone');
        $this->authz()->ensure('iam.users.create');
        $data = $request->validated();
        $data['email'] = $request->input('email');
        unset($data['roles']);
        [$m, $url] = $this->users->cloneFrom($source, $data);
        session()->flash('invite_url_dev', app()->isLocal() ? $url : null);

        return $this->done('User cloned with permitted roles and scopes (no credentials, MFA or sessions copied).', 'iam.users.detail', ['user' => $m->id]);
    }

    public function export(Request $r, ExportService $exports)
    {
        $filters = $r->only(UserController::FILTERS);
        unset($filters['page'], $filters['per_page']);
        $export = $exports->request('users', $filters);

        return $this->done('Export queued. It will appear under Exports when ready.')->with('export_id', $export->id);
    }

    /** Bulk activate/deactivate/suspend with per-row results and idempotency key. */
    public function bulkStatus(Request $r, Idempotency $idem)
    {
        $data = $r->validate([
            'ids' => ['required', 'array', 'min:1', 'max:100'], 'ids.*' => ['integer'],
            'action' => ['required', 'in:activate,deactivate,suspend'],
            'idempotency_key' => ['required', 'string', 'max:100'],
        ] + $this->reasonRules());
        $perm = 'iam.users.'.$data['action'];

        $result = $idem->once('users.bulk-status', $data['idempotency_key'], function () use ($data, $perm) {
            $ok = 0;
            $errors = [];
            foreach (array_unique($data['ids']) as $id) {
                try {
                    $m = $this->authz()->membershipTarget((int) $id, 'iam.users.view', $perm);
                    $this->users->transition($m, $data['action'], $data['reason']);
                    $ok++;
                } catch (DomainRuleException $e) {
                    $errors[] = ['id' => $id, 'error' => $e->getMessage()];
                } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                    $errors[] = ['id' => $id, 'error' => $e->getStatusCode() === 404 ? 'Not found' : 'Not permitted'];
                }
            }

            return ['ok' => $ok, 'errors' => $errors];
        });

        return back()->with('success', "{$result['ok']} user(s) updated.")->with('bulk_errors', $result['errors']);
    }

    public function bulkAssign(Request $r, Idempotency $idem, RoleService $roles)
    {
        $data = $r->validate([
            'ids' => ['required', 'array', 'min:1', 'max:100'], 'ids.*' => ['integer'],
            'role_id' => ['required', 'integer'],
            'scope' => ['required', 'array', 'min:1'], 'scope.*.type' => ['required', 'string'], 'scope.*.id' => ['required', 'integer'],
            'expires_at' => ['nullable', 'date', 'after:now'],
            'idempotency_key' => ['required', 'string', 'max:100'],
        ] + $this->reasonRules());
        $this->authz()->ensure('iam.roles.assign');

        $result = $idem->once('users.bulk-assign', $data['idempotency_key'], function () use ($data, $roles) {
            $ok = 0;
            $errors = [];
            foreach (array_unique($data['ids']) as $id) {
                try {
                    $m = $this->authz()->membershipTarget((int) $id, 'iam.users.view', 'iam.roles.assign');
                    $roles->assign($m, (int) $data['role_id'], $data['scope'], null, $data['expires_at'] ?? null, $data['reason']);
                    $ok++;
                } catch (DomainRuleException $e) {
                    $errors[] = ['id' => $id, 'error' => $e->getMessage()];
                } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                    $errors[] = ['id' => $id, 'error' => $e->getStatusCode() === 404 ? 'Not found' : 'Not permitted'];
                }
            }

            return ['ok' => $ok, 'errors' => $errors];
        });

        return back()->with('success', "Role assigned to {$result['ok']} user(s).")->with('bulk_errors', $result['errors']);
    }

    private function status(Request $r, int $target, string $action, string $perm, string $message)
    {
        $data = $r->validate($this->reasonRules($action !== 'activate') + ['version' => ['nullable', 'integer']]);
        $m = $this->authz()->membershipTarget($target, 'iam.users.view', $perm);
        $this->users->transition($m, $action, $data['reason'] ?? null, isset($data['version']) ? (int) $data['version'] : null);

        return $this->done($message);
    }
}
