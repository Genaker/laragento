<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** A form with a new password, typed twice. How strong it must be is in the settings of Magento, see Laragento\Modules\Customers */
class NewPasswordRequest extends FormRequest
{
    public function rules(): array
    {
        return ['password' => ['nullable', 'string', 'confirmed']];
    }

    public function messages(): array
    {
        return ['password.confirmed' => __('Please enter the same value again.')];
    }

    public function password(): string
    {
        return $this->string('password')->toString();
    }
}
