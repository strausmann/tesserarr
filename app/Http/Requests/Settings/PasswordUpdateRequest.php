<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Concerns\PasswordValidationRules;
use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class PasswordUpdateRequest extends FormRequest
{
    use PasswordValidationRules;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        // An account without a password (made with a passkey) sets its first
        // one without a current password: the fresh confirmation of the
        // change (change_password, a passkey or TOTP) is the proof (task
        // review M4, Spec "Bestätigung von Sicherheitsänderungen").
        $user = $this->user();
        $hasPassword = $user instanceof User && $user->hasPassword();

        return [
            'current_password' => $hasPassword ? $this->currentPasswordRules() : ['prohibited'],
            'password' => $this->passwordRules(),
        ];
    }
}
