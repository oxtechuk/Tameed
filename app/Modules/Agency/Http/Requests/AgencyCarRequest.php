<?php

declare(strict_types=1);

namespace App\Modules\Agency\Http\Requests;

use App\Http\Requests\Api\ApiBaseRequest;

final class AgencyCarRequest extends ApiBaseRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'quantity' => ['required', 'integer', 'min:1', 'max:100000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'quantity.*' => 'العدد يجب أن يكون رقماً صحيحاً من 1 إلى 100000',
        ];
    }
}
