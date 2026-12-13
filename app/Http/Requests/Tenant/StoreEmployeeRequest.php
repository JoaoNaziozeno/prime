<?php

namespace App\Http\Requests\Tenant;

use App\Models\Tenant\Employee;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreEmployeeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $merged = [];

        if ($this->has('cpf')) {
            $merged['cpf'] = Employee::normalizeCpf($this->input('cpf'));
        }

        if ($this->has('funcao') && !$this->has('function')) {
            $merged['function'] = Employee::normalizeFunction($this->input('funcao'));
        } elseif ($this->has('function')) {
            $merged['function'] = Employee::normalizeFunction($this->input('function'));
        }

        if ($this->has('admitido_em') && !$this->has('hired_at')) {
            $merged['hired_at'] = $this->input('admitido_em') ?: null;
        } elseif ($this->has('hired_at') && $this->input('hired_at') === '') {
            $merged['hired_at'] = null;
        }

        if ($this->has('profile') && $this->input('profile') !== null && $this->input('profile') !== '') {
            $merged['profile'] = self::normalizeProfile((string) $this->input('profile'));
        }

        if ($this->has('email') && is_string($this->input('email'))) {
            $email = strtolower(trim($this->input('email')));
            $merged['email'] = $email !== '' ? $email : null;
        }

        if (!empty($merged)) {
            $this->merge($merged);
        }
    }

    public static function normalizeProfile(string $profile): string
    {
        $lower = mb_strtolower(trim($profile), 'UTF-8');

        return match ($lower) {
            'dono', 'owner', 'admin', 'administrador' => 'Dono',
            'balcão', 'balcao', 'counter', 'atendente', 'recepção', 'recepcao' => 'Balcão',
            'mecânico', 'mecanico', 'mechanic', 'eletricista', 'electrician' => 'Mecânico',
            default => $profile,
        };
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'nickname' => ['nullable', 'string', 'max:100'],
            'whatsapp' => ['nullable', 'string', 'max:30'],
            'cpf' => [
                'nullable',
                'string',
                'max:14',
                Rule::unique('tenant.employees', 'cpf'),
            ],
            'function' => [
                'required',
                'string',
                Rule::in(array_keys(Employee::FUNCTIONS)),
            ],
            'status' => [
                'nullable',
                'string',
                Rule::in([Employee::STATUS_ACTIVE, Employee::STATUS_INACTIVE]),
            ],
            'hired_at' => ['nullable', 'date'],
            'color' => ['nullable', 'string', 'max:20'],
            'user_id' => ['nullable', 'integer'],
            'has_system_access' => ['nullable', 'boolean'],
            'email' => [
                'nullable',
                'required_if:has_system_access,true',
                'email',
                'max:255',
            ],
            'profile' => [
                'nullable',
                'required_if:has_system_access,true',
                'string',
                Rule::in(['Dono', 'Balcão', 'Mecânico']),
            ],
        ];
    }
}

