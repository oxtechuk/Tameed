<?php

declare(strict_types=1);

namespace App\Modules\Agency\Policies;

use App\Models\Employee;
use App\Modules\Agency\Models\Agency;

class AgencyPolicy
{
    public function viewAny(Employee $employee): bool
    {
        return $employee->isAdmin() || $employee->checkPermissionTo('manage-agencies', 'employee');
    }

    public function view(Employee $employee, Agency $agency): bool
    {
        return $this->viewAny($employee);
    }

    public function create(Employee $employee): bool
    {
        return $this->viewAny($employee);
    }

    public function update(Employee $employee, Agency $agency): bool
    {
        return $this->viewAny($employee);
    }

    public function delete(Employee $employee, Agency $agency): bool
    {
        return $this->viewAny($employee);
    }
}
