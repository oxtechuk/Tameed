<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class Task extends Model
{
    use HasFactory, LogsActivity;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['title', 'status', 'priority', 'assigned_to', 'due_date'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }

    protected $fillable = [
        'title', 'description', 'status', 'priority',
        'assigned_to', 'due_date', 'created_by', 'booking_id',
    ];

    protected $casts = [
        'due_date' => 'date',
    ];

    protected static function booted(): void
    {
        static::saved(function (Task $task) {
            if ($task->booking_id) {
                $task->booking?->touch();
            }
        });

        static::deleted(function (Task $task) {
            if ($task->booking_id) {
                $task->booking?->touch();
            }
        });
    }

    public function assignedTo(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'assigned_to');
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'created_by');
    }

    public function getPriorityLabelAttribute(): string
    {
        return match ($this->priority) {
            'high' => 'عالية',
            'medium' => 'متوسطة',
            'low' => 'منخفضة',
            default => $this->priority,
        };
    }

    public function getStatusLabelAttribute(): string
    {
        return match ($this->status) {
            'new' => 'جديدة',
            'in_progress' => 'قيد التنفيذ',
            'done' => 'مكتملة',
            default => $this->status,
        };
    }

    public function getIsLateAttribute(): bool
    {
        return $this->status !== 'done' && $this->due_date !== null && $this->due_date->isPast();
    }

    public function getDisplayStatusLabelAttribute(): string
    {
        if ($this->status === 'done') {
            return 'مكتملة';
        }

        return $this->is_late ? 'متأخرة' : 'قيد التنفيذ';
    }

    public function getPriorityColorAttribute(): string
    {
        return match ($this->priority) {
            'high' => 'danger',
            'medium' => 'warning',
            'low' => 'success',
            default => 'secondary',
        };
    }
}
