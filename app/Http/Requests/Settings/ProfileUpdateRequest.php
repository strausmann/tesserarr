<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Concerns\ProfileValidationRules;
use App\Identity\Rules\Username;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class ProfileUpdateRequest extends FormRequest
{
    use ProfileValidationRules;

    /**
     * One form per name: "Max" and "max", or the composed and decomposed
     * "ë", are the same username (lower case, NFC).
     */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('username'))) {
            // The name the account has already stays as it is stored, also one of before sequences were written over.
            $typed = Username::asTyped($this->input('username'));
            $this->merge(['username' => $typed === $this->user()?->username ? $typed : Username::normalise($typed)]);
        }

        if (is_string($this->input('display_name'))) {
            $this->merge(['display_name' => trim($this->input('display_name'))]);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $rules = $this->profileRules($this->user()?->id);
        // A name the account has already stays savable, whatever a rule for new names says today.
        $user = $this->user();
        if ($user !== null) {
            if ($this->input('username') === $user->username) {
                $rules['username'] = ['required', 'string'];
            }
            if ($this->input('display_name') === $user->display_name) {
                $rules['display_name'] = ['present', 'nullable', 'string'];
            }
        }

        return $rules;
    }
}
