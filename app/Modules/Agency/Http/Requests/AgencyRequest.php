<?php

declare(strict_types=1);

namespace App\Modules\Agency\Http\Requests;

use App\Http\Requests\Api\ApiBaseRequest;
use Illuminate\Validation\Rule;

final class AgencyRequest extends ApiBaseRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:150', Rule::unique('agencies', 'name')->ignore($this->route('agency'))],
            'phone' => ['nullable', 'string', 'max:30'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'اسم التوكيل أو الشركة مطلوب',
            'name.unique' => 'يوجد توكيل أو شركة بنفس الاسم',
        ];
    }
}
