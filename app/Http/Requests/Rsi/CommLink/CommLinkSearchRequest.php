<?php

declare(strict_types=1);

namespace App\Http\Requests\Rsi\CommLink;

use App\Http\Requests\Api\Game\SearchRequest;

class CommLinkSearchRequest extends SearchRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'keyword' => 'required_without_all:query|string|min:3|max:255',
            'query' => 'required_without_all:keyword|string|min:1|max:255',
        ];
    }
}
