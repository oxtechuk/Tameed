<?php

declare(strict_types=1);

namespace App\Modules\AiAssistant\Models;

use App\Models\Employee;
use App\Models\Lead;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AssistantConversation extends Model
{
    /** Storefront, WhatsApp and the admin playground (Gemini, customer rules). */
    public const AUDIENCE_CUSTOMER = 'customer';

    /** An employee talking to the internal assistant (سالم). */
    public const AUDIENCE_INTERNAL = 'internal';

    protected $table = 'ai_conversations';

    protected $fillable = [
        'session_id', 'channel', 'audience', 'locale', 'page_context', 'profile', 'lead_id', 'employee_id', 'title',
        'provider', 'model', 'messages_count', 'tokens_in', 'tokens_out', 'ip_hash', 'last_activity_at',
    ];

    protected $attributes = [
        'audience' => self::AUDIENCE_CUSTOMER,
    ];

    protected $casts = [
        'page_context' => 'array',
        'profile' => 'array',
        'last_activity_at' => 'datetime',
    ];

    public function messages(): HasMany
    {
        return $this->hasMany(AssistantMessage::class, 'conversation_id')->orderBy('id');
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeCustomer(Builder $query): Builder
    {
        return $query->where('audience', self::AUDIENCE_CUSTOMER);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeInternal(Builder $query): Builder
    {
        return $query->where('audience', self::AUDIENCE_INTERNAL);
    }

    public function isInternal(): bool
    {
        return $this->audience === self::AUDIENCE_INTERNAL;
    }
}
