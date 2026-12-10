<?php

declare(strict_types=1);

namespace App\Http\Requests\Rsi\CommLink;

use Illuminate\Foundation\Http\FormRequest;

class ReverseImageLinkSearchRequest extends FormRequest
{
    /**
     * @return bool
     */
    public function authorize()
    {
        return true;
    }

    /**
     * @return array
     */
    public function rules()
    {
        return [
            'url' => [
                'required',
                'url',
                'regex:/https?:\/\/(?:media\.)?robertsspaceindustries.com\/.*/',
            ],
        ];
    }
}
