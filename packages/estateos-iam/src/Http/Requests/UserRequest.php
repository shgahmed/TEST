<?php

namespace EstateOS\IAM\Http\Requests;

use EstateOS\IAM\Models\Membership;
use EstateOS\IAM\Support\IamContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Validation for create and edit user commands (authorization is done by the controller/policy layer). */
class UserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // permission + target scope enforced by route middleware and Authorizer
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('email')) {
            $this->merge(['email' => mb_strtolower(trim((string) $this->input('email')))]);
        }
        foreach (['username', 'employee_id', 'phone', 'designation', 'department', 'remarks', 'expires_at', 'manager_user_id'] as $f) {
            if ($this->input($f) === '') {
                $this->merge([$f => null]);
            }
        }
    }

    public function rules(): array
    {
        $creating = $this->routeIs('iam.cmd.users.create.create', 'iam.cmd.users.detail.clone');
        $org = app(IamContext::class)->organizationId();

        $rules = [
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'username' => ['nullable', 'string', 'min:3', 'max:64', 'regex:/^[a-z0-9._-]+$/i'],
            'employee_id' => ['nullable', 'string', 'max:64'],
            'phone' => ['nullable', 'string', 'max:32', 'regex:/^\+?[0-9 ()-]{6,32}$/'],
            'designation' => ['nullable', 'string', 'max:120'],
            'department' => ['nullable', 'string', 'max:120'],
            'remarks' => ['nullable', 'string', 'max:1000'],
            'manager_user_id' => ['nullable', 'integer', Rule::exists('iam_memberships', 'user_id')->where('organization_id', $org)],
            'user_type' => ['required', Rule::in(Membership::TYPES)],
            'starts_at' => ['required', 'date'],
            'expires_at' => ['nullable', 'date', 'after:starts_at'],
            'reason' => ['nullable', 'string', 'max:500'],
        ];
        if ($creating) {
            $rules += [
                'email' => ['required', 'string', 'email:rfc', 'max:190'],
                'timezone' => ['nullable', 'timezone:all'],
                'locale' => ['nullable', Rule::in(['en', 'bn'])],
                'send_invite' => ['boolean'],
                'roles' => [$this->routeIs('iam.cmd.users.detail.clone') ? 'nullable' : 'required', 'array', 'min:1', 'max:10'],
                'roles.*.role_id' => ['required', 'integer'],
                'roles.*.scope' => ['required', 'array', 'min:1', 'max:50'],
                'roles.*.scope.*.type' => ['required', 'string', 'max:40'],
                'roles.*.scope.*.id' => ['required', 'integer'],
                'roles.*.scope.*.include_descendants' => ['boolean'],
                'roles.*.expires_at' => ['nullable', 'date', 'after:starts_at'],
            ];
        } else {
            $rules += ['version' => ['required', 'integer']];
        }

        return $rules;
    }

    public function messages(): array
    {
        return [
            'roles.required' => 'Assign at least one role with a data scope.',
            'expires_at.after' => 'Expiry date must be after the effective date.',
            'manager_user_id.exists' => 'Select a manager from this organization.',
        ];
    }
}
