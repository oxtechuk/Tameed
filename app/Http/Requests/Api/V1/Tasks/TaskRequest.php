<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Tasks;

use App\Http\Requests\Api\ApiBaseRequest;
use App\Models\Booking;
use Closure;
use Illuminate\Validation\Rule;

final class TaskRequest extends ApiBaseRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'status' => ['required', Rule::in(['new', 'in_progress', 'done'])],
            'priority' => ['required', Rule::in(['low', 'medium', 'high'])],
            'assigned_to' => ['nullable', 'exists:employees,id'],
            'due_date' => ['nullable', 'date'],
            'booking_id' => ['nullable', 'bail', 'exists:bookings,id', $this->bookingIsAccessible(...)],
        ];
    }

    /**
     * The task response exposes the booking's client, so only bookings the employee may view can be
     * linked. Keeping the booking already on the task is always allowed.
     */
    private function bookingIsAccessible(string $attribute, mixed $value, Closure $fail): void
    {
        if ((int) $this->route('task')?->booking_id === (int) $value) {
            return;
        }

        if (! $this->user('employee')?->can('view', Booking::find($value))) {
            $fail('لا يمكنك ربط المهمة بهذا الحجز');
        }
    }
}
