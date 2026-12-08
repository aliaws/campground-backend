<?php

namespace App\Http\Requests;

use App\Support\SiteType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreServiceCategoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'is_active' => ['nullable', 'boolean'],
            // Voice agent site type; local only (never sent to Lead Connector).
            'site_type' => ['nullable', Rule::in(SiteType::all())],
        ];
    }
}
