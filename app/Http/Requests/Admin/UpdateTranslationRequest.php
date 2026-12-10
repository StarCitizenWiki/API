<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\System\Language;
use Illuminate\Foundation\Http\FormRequest;

class UpdateTranslationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'translations' => ['required', 'array'],
            'translations.'.Language::ENGLISH => ['nullable', 'string'],
            'translations.'.Language::GERMAN => ['nullable', 'string'],
            'translations.'.Language::CHINESE => ['nullable', 'string'],
            'translations.'.Language::FRENCH => ['nullable', 'string'],
        ];
    }

    public function messages(): array
    {
        return [
            'translations.required' => 'Translations data is required.',
            'translations.array' => 'Translations must be an array.',
        ];
    }
}
