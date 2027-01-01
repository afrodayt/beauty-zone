<?php

namespace App\Http\Requests\Admin;

use App\Enums\UserRole;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UserStoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage-user-accounts') ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'role' => ['required', Rule::in(UserRole::values())],
            // Same rules as the beauty:admin command. bcrypt ignores everything past 72 bytes.
            'password' => ['bail', 'required', 'string', static function (string $attribute, mixed $value, Closure $fail): void {
                if (! mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0")) {
                    $fail('Пароль содержит недопустимые символы.');
                } elseif (preg_match('/^\s*$/u', $value) === 1) {
                    $fail('Пароль не может состоять только из пробелов.');
                } elseif (mb_strlen($value, 'UTF-8') < 12) {
                    $fail('Пароль должен быть не короче 12 символов.');
                } elseif (strlen($value) > 72) {
                    $fail('Пароль должен быть не длиннее 72 байт.');
                }
            }],
        ];
    }
}
