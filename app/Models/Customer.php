<?php

namespace App\Models;

use App\Enums\StoryStatus;
use App\Models\Quote;
use App\Models\Deadline;
use Exception;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Support\Facades\Log;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class Customer extends Model implements HasMedia
{
    use HasFactory, InteractsWithMedia;

    /**
     * Days threshold for contracts to be considered "expiring soon"
     */
    public const EXPIRING_SOON_DAYS = 30;

    //Casts of the model dates
    protected $casts = [
        'subscription_last_payment' => 'date',
        'contract_expiration_date' => 'date'
    ];


    protected $fillable = [
        'name',
        'description',
        'wmpm_id',
        'notes',
        'hs_id',
        'domain_name',
        'full_name',
        'acronym',
        'has_subscription',
        'subscription_amount',
        'subscription_last_payment',
        'subscription_last_covered_year',
        'subscription_last_invoice',
        'score_cash',
        'score_pain',
        'score_business',
        'contract_expiration_date',
        'contract_value',
        'status',
        'phone',
        'mobile_phone',
        'user_id',
        'associated_user_id',
        'vat',
        'address',
    ];

    /**
     * Normalize phone string: Unicode spaces to normal space, strip zero-width/invisible chars.
     * Public so it can be reused by App\Nova\Customer for pre-save validation
     * (validation runs on the raw submitted value, before this mutator applies).
     */
    public static function normalizePhoneString(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return $value;
        }
        $value = preg_replace('/[\x{200B}\x{200C}\x{200D}\x{200E}\x{200F}\x{FEFF}]/u', '', $value);
        $value = preg_replace('/\p{Z}/u', ' ', $value);
        return trim(preg_replace('/\s+/', ' ', $value));
    }

    /**
     * Set the phone attribute (normalize copy-paste characters).
     */
    public function setPhoneAttribute(?string $value): void
    {
        $this->attributes['phone'] = static::normalizePhoneString($value);
    }

    /**
     * Set the mobile_phone attribute (normalize copy-paste characters).
     */
    public function setMobilePhoneAttribute(?string $value): void
    {
        $this->attributes['mobile_phone'] = static::normalizePhoneString($value);
    }

    /**
     * Contact emails as a structured array. `email` is free text (no cast,
     * not validated) — same split logic already used by the Nova resource
     * for display, kept identical for API/Nova consistency.
     */
    public function getContactEmailsAttribute(): array
    {
        if (empty($this->attributes['email'])) {
            return [];
        }

        return collect(preg_split('/[\s,]+/', trim($this->attributes['email'])))
            ->filter()
            ->values()
            ->all();
    }

    /**
     * Owner: the user who manages this customer (Admin or Manager).
     */
    public function owner()
    {
        return $this->belongsTo(User::class, 'user_id');
    }


    public function associatedUser()
    {
        return $this->belongsTo(User::class, 'associated_user_id');
    }

    /**
     * Utenti che appartengono a questo cliente (oc:9187, R1).
     */
    public function members(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /**
     * Id degli utenti che appartengono a questo cliente.
     *
     * @return array<int, int>
     */
    public function memberIds(): array
    {
        return $this->members()->pluck('id')->all();
    }

    public function projects()
    {
        return $this->hasMany(Project::class);
    }

    public function quotes()
    {
        return $this->hasMany(Quote::class);
    }

    public function deadlines(): HasMany
    {
        return $this->hasMany(Deadline::class);
    }

    /**
     * Open tickets (non-completed) created by the associated user (user with Customer role) of this customer.
     */
    public function openTickets(): HasManyThrough
    {
        // I ticket del cliente sono quelli aperti da un qualsiasi suo utente, non dal solo
        // referente principale (oc:9187, R3): la relazione passa dagli utenti del cliente.
        return $this->hasManyThrough(
            Story::class,
            User::class,
            'customer_id', // users.customer_id
            'creator_id',  // stories.creator_id
            'id',          // customers.id
            'id'           // users.id
        )
            ->whereNotIn('stories.status', [StoryStatus::Done->value])
            ->orderByDesc('stories.updated_at');
    }

    /**
     * Get all the tags for the project.
     */
    public function tags()
    {
        return $this->morphMany(Tag::class, 'taggable');
    }

    /**
     * Register media collections (documents: PDF only).
     *
     * @return void
     */
    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('documents')->acceptsMimeTypes(['application/pdf']);
    }

    protected static function booted()
    {
        static::created(function (Customer $entity) {
            try {
                $tag = Tag::firstOrCreate([
                    'name' => $entity->name,
                    'taggable_id' => $entity->id,
                    'taggable_type' => get_class($entity)
                ]);
                if ($tag && $entity) {
                    $entity->tags()->saveQuietly($tag);
                }
            } catch (Exception $e) {
                // Logga l'errore con maggiori dettagli
                Log::error('Error saving tags: ' . $e->getMessage(), [
                    'entity' => $entity,
                    'tag' => isset($tag) ? $tag : null,
                ]);
            }
        });
    }
}
