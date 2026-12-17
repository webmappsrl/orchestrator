<?php

namespace App\Models;

use App\Actions\StoryTimeService;
use App\Models\Tag;
use App\Models\Epic;
use App\Enums\UserRole;
use App\Enums\StoryType;
use App\Enums\StoryStatus;
use Spatie\MediaLibrary\HasMedia;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use App\Jobs\SendStatusUpdateMailJob;
use App\Mail\CustomerNewStoryCreated;
use Illuminate\Database\Eloquent\Model;
use Spatie\MediaLibrary\InteractsWithMedia;
use Laravel\Nova\Notifications\NovaNotification;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class Story extends Model implements HasMedia
{
    use HasFactory, InteractsWithMedia;

    protected $fillable = [
        'name',
        'status',
        'description',
        'creator_id',
        'tester_id',
        'developer_id',
        'user_id',
        'type',
        'parent_id',
    ];

    public function save(array $options = []): bool
    {
        $isNew = !$this->exists;

        return DB::transaction(function () use ($options, $isNew): bool {
            $result = parent::save($options);

            if ($result && !$isNew) {
                $changes = $this->getChanges();
                unset($changes['updated_at']);

                if (count($changes) > 0) {
                    $user = Auth::user()
                        ?? User::where('email', 'orchestrator_artisan@webmapp.it')->first()
                        ?? User::create([
                            'email'    => 'orchestrator_artisan@webmapp.it',
                            'name'     => 'Orchestrator Artisan',
                            'password' => bcrypt('unused'),
                        ]);

                    $jsonChanges = [];
                    foreach ($changes as $field => $newValue) {
                        $jsonChanges[$field] = $field === 'description' ? 'change description' : $newValue;
                    }

                    StoryLog::create([
                        'story_id'  => $this->id,
                        'user_id'   => $user->id,
                        'viewed_at' => now()->format('Y-m-d H:i'),
                        'changes'   => $jsonChanges,
                    ]);

                    $changesText = implode(', ', array_map(
                        fn($key, $value) => "{$key}: " . (is_string($value) ? $value : json_encode($value)),
                        array_keys($jsonChanges),
                        $jsonChanges
                    ));

                    Log::info(sprintf(
                        '%s (%s) updated story #%d "%s" on %s - Changes: %s',
                        $user->name,
                        $user->email,
                        $this->id,
                        $this->name,
                        now()->format('d-m-Y H:i:s'),
                        $changesText
                    ), [
                        'story_id'   => $this->id,
                        'story_name' => $this->name,
                        'user_id'    => $user->id,
                        'user_name'  => $user->name,
                        'user_email' => $user->email,
                        'changes'    => $jsonChanges,
                        'timestamp'  => now()->format('Y-m-d H:i:s'),
                    ]);

                    if (isset($changes['status'])) {
                        $storyTime = StoryTimeService::make()->getStoryTime($this);
                        if ($storyTime !== false && $storyTime['hours']) {
                            DB::table('stories')->where('id', $this->id)->update(['hours' => $storyTime['hours']]);
                        }
                    }
                }
            }

            return $result;
        });
    }

    public static function boot()
    {
        parent::boot();

        static::saving(function ($story) {
            // Controlla se lo stato è 'New' e se è stato assegnato un developer.
            if ($story->status == StoryStatus::New->value && $story->user_id && $story->isDirty('user_id')) {
                $story->status = StoryStatus::Assigned->value;
            }
            if ($story->status == StoryStatus::New->value && $story->isDirty('status')) {
                $story->user_id = null;
            }
        });
    }

    protected static function booted()
    {
        static::bootCustomerIsolation();

        $customerRole = UserRole::Customer;
        $releasedStatus = StoryStatus::Released->value;
        //update epic status whenever a story is created or updated
        static::saved(function (Story $story) use ($customerRole, $releasedStatus) {
            $sender = Auth::user();
            $currentStatus = is_object($story->status) ? $story->status->value : (string) ($story->status ?? '');

            if (
                isset($story->creator_id)
                && $currentStatus === $releasedStatus
                && $story->wasChanged('status')
            ) {
                $story->sendStatusUpdatedEmail($story, $story->creator_id, [
                    'highlight_latest_response' => $story->wasChanged('customer_request'),
                ]);
            }
            if (!empty($story->epic)) {
                $epic = $story->epic;
                $epic->status = $epic->getStatusFromStories()->value;
                $epic->save();
            }

            if ($story->user_id != $story->tester_id) {
                // Check if user_id or tester_id has changed
                if ($story->wasChanged('user_id') && $story->user_id && (!$sender || $story->user_id != $sender->id)) {
                    // Notify on user assignment only if status is already Assigned/Todo
                    // (i.e. status didn't change in this save; status-change rule covers the combined save).
                    if (
                        !$story->wasChanged('status')
                        && $currentStatus === StoryStatus::Todo->value
                    ) {
                        $story->sendStatusUpdatedEmail($story, $story->user_id);
                    }
                }
                if ($story->wasChanged('tester_id') && $story->tester_id && (!$sender || $story->tester_id != $sender->id)) {
                    // Notify on tester assignment only if status is already Testing (to be tested)
                    if (
                        !$story->wasChanged('status')
                        && $currentStatus === StoryStatus::Test->value
                    ) {
                        $story->sendStatusUpdatedEmail($story, $story->tester_id);
                    }
                }
            }

            // If customer_request changed and the ticket went back to TODO
            // (e.g. customer replied on a released ticket), notify the assignee.
            if (
                $story->user_id
                && $sender
                && $sender->id !== $story->user_id
                && $story->wasChanged('customer_request')
                && $story->wasChanged('status')
                && $currentStatus === StoryStatus::Todo->value
            ) {
                $story->sendStatusUpdatedEmail($story, $story->user_id, [
                    'highlight_latest_response' => true,
                ]);
            }

            // Status-change notifications (these must also work when assignee/tester is already set,
            // and when status + user_id/tester_id are set in the same save).
            if ($story->wasChanged('status')) {
                // 1) Status -> TODO : notify assignee (user_id)
                if (
                    $story->user_id
                    && $sender
                    && $sender->id !== $story->user_id
                    && !$story->wasChanged('customer_request')
                    && $currentStatus === StoryStatus::Todo->value
                ) {
                    $story->sendStatusUpdatedEmail($story, $story->user_id);
                }

                // 2) Status -> TESTING : notify tester (tester_id)
                if (
                    $story->tester_id
                    && $sender
                    && $sender->id !== $story->tester_id
                    && $currentStatus === StoryStatus::Test->value
                ) {
                    $story->sendStatusUpdatedEmail($story, $story->tester_id);
                }

                // 3) Status -> TESTED : notify assignee (user_id)
                if (
                    $story->user_id
                    && $sender
                    && $sender->id !== $story->user_id
                    && $currentStatus === StoryStatus::Tested->value
                ) {
                    $story->sendStatusUpdatedEmail($story, $story->user_id);
                }
            }
        });

        static::created(function (Story $story) {
            $user = auth()->user();
            if ($user) {
                $story->creator_id = $user->id;
                // if the user is a customer, we don't set the tester_id
                if ($user->hasRole(UserRole::Customer)) {
                    $story->tester_id = null;
                } elseif (!isset($story->tester_id)) {
                    $story->tester_id = $user->id;
                }
                if ($user->hasRole(UserRole::Customer) && !isset($story->type)) {
                    $story->type = StoryType::Helpdesk->value;
                }

                $story->save();
                // Scrum tickets are internal planning tasks: no email notification on creation.
                if ($story->type === StoryType::Scrum->value) {
                    return;
                }
                $developers = User::whereJsonContains('roles', UserRole::Developer)->get();
                foreach ($developers as $developer) {
                    try {
                        Mail::to($developer->email)->send(new CustomerNewStoryCreated($story));
                    } catch (\Exception $e) {
                        Log::error($e->getMessage());
                    }
                }
            }
        });

        static::updated(function (Story $story) {
            if (auth()->user()) {
                $storyHasDeveloper = isset($story->user_id);
                $storyHasTester = isset($story->tester_id);
                $hasRoleAssignmentChange = $story->wasChanged('user_id') || $story->wasChanged('tester_id');
                $devIsLoggedIn = $storyHasDeveloper ? auth()->user()->id == $story->user_id : false;
                $testerIsLoggedIn = $storyHasTester ? auth()->user()->id == $story->tester_id : false;

                $status = is_object($story->status) ? $story->status->value : $story->status;

                $devHasUpdatedStatus = $devIsLoggedIn
                    && $story->wasChanged('status')
                    && in_array($status, [StoryStatus::Progress->value, StoryStatus::Test->value], true);

                $testerHasUpdatedStatus = $testerIsLoggedIn
                    && $story->wasChanged('status')
                    && in_array($status, [StoryStatus::Tested->value, StoryStatus::Done->value, StoryStatus::Rejected->value], true);

                $devAndTesterAreTheSamePerson = $story->tester_id == $story->user_id;

                if ($devAndTesterAreTheSamePerson) {
                    return;
                }

                if ($devHasUpdatedStatus && $storyHasTester) {
                    $story->tester->notify(NovaNotification::make()
                        ->type('info')
                        ->message('The status of the story ' . $story->id . ' has been updated to ' . $status . ' by ' . auth()->user()->name)
                        ->action('View story', url('/nova/resources/stories/' . $story->id))
                        ->icon('star'));
                }

                if ($testerHasUpdatedStatus && $storyHasDeveloper) {
                    $story->developer->notify(NovaNotification::make()
                        ->type('info')
                        ->message('The status of the story ' . $story->id . ' has been updated to ' . $status . ' by ' . auth()->user()->name)
                        ->action('View story', url('/nova/resources/stories/' . $story->id))
                        ->icon('star'));
                }
            }
        });
        static::saving(function ($story) {
            if ($story->parent_id && $story->childStories()->exists()) {
                throw ValidationException::withMessages([
                    'parent_id' => __('A ticket that has child tickets cannot itself become a child ticket.'),
                ]);
            }
        });
    }
    public function tags(): MorphToMany
    {
        return $this->morphToMany(Tag::class, 'taggable')
            ->orderByRaw("CASE WHEN tags.name ~ '^[0-9]{2}Q[1-4]$' THEN 0 ELSE 1 END");
    }

    /**
     * Story visibili a un utente cliente (oc:9187, R2).
     *
     * Sono quelle create da un qualsiasi utente del suo cliente. Un utente cliente senza
     * cliente di appartenenza non vede nulla: il filtro non deve mai sparire, altrimenti
     * degraderebbe in «vede tutto».
     */
    /**
     * Isolamento fra clienti su ogni query (oc:9187, R2 e R11).
     *
     * Le Resource Nova derivate da Story sono nove e `viewAny` è `true` per tutti: filtrare
     * un elenco per volta lascia aperte le altre a chi ne scrive l'indirizzo. Il filtro sta
     * quindi sul model, dove nessuna query lo aggira. Si applica solo a un utente cliente
     * autenticato: i job in coda girano senza sessione e devono continuare a vedere tutto.
     */
    protected static function bootCustomerIsolation(): void
    {
        static::addGlobalScope('customerIsolation', function ($query) {
            $user = auth()->user();

            if ($user instanceof User && $user->hasRole(UserRole::Customer)) {
                $query->visibleToCustomerUser($user);
            }
        });
    }

    public function scopeVisibleToCustomerUser($query, User $user)
    {
        $customer = $user->customer;
        $creatorIds = $customer ? $customer->memberIds() : [];

        // Rete di sicurezza per i dati esistenti (oc:9187): al 17/12/2026 ci sono 58 utenti
        // con ruolo cliente, di cui 27 non collegati ad alcun cliente — il backfill della
        // migration associa i soli referenti principali. Senza questa riga quei 27
        // perderebbero l'accesso ai propri stessi ticket al primo deploy.
        // La regola voluta è «un utente cliente ha sempre un cliente»: quando i 27 saranno
        // collegati e una validazione la imporrà, questo ramo diventa codice morto e si toglie.
        if (! in_array($user->id, $creatorIds, true)) {
            $creatorIds[] = $user->id;
        }

        return $query->whereIn('creator_id', $creatorIds);
    }

    public function participants()
    {
        return $this->belongsToMany(User::class, 'story_participants');
    }

    public function storyLogs()
    {
        return $this->hasMany(StoryLog::class);
    }


    /**
     * Destinatari di una notifica del ticket (oc:9187, R6).
     *
     * Agli id di partenza si aggiungono gli altri utenti del cliente che ha aperto il
     * ticket: con più persone per cliente, avvisare il solo creatore lascia fuori i
     * colleghi che quel ticket lo seguono. Per un creatore senza cliente — un dev, un
     * utente non ancora associato — l'elenco resta quello di partenza.
     *
     * @param  array<int>  $baseIds
     * @return array<int>
     */
    public function notificationRecipientIds(array $baseIds = [], ?int $excludeUserId = null): array
    {
        $ids = $baseIds;

        $creator = $this->creator_id ? User::find($this->creator_id) : null;
        $customer = $creator?->customer;

        if ($customer) {
            $ids = array_merge($ids, $customer->memberIds());
        }

        if ($excludeUserId !== null) {
            $ids = array_diff($ids, [$excludeUserId]);
        }

        return array_values(array_unique(array_filter($ids)));
    }

    public function sendStatusUpdatedEmail(Story $story, $userId, array $context = [])
    {
        $recipient = User::find($userId);

        // L'allargamento agli utenti del cliente vale solo quando il destinatario è il
        // cliente stesso (R6). Cinque delle sette chiamate indirizzano a un dev o a un
        // tester: lì il passaggio di stato è comunicazione interna, e mandarla al cliente
        // gli mostrerebbe il lavoro di Webmapp invece del suo ticket.
        $recipientIds = $recipient && $recipient->hasRole(UserRole::Customer)
            ? $story->notificationRecipientIds([$userId])
            : [$userId];

        foreach ($recipientIds as $recipientId) {
            $user = User::find($recipientId);
            if ($user) {
                SendStatusUpdateMailJob::dispatch($story, $user, $context);
            }
        }
    }
    public function projects()
    {
        return $this->belongsToMany(Project::class, 'story_project');
    }

    public function developer()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
    public function creator()
    {
        return $this->belongsTo(User::class, 'creator_id');
    }
    public function tester()
    {
        return $this->belongsTo(User::class, 'tester_id');
    }


    public function project()
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * It returns the corresponding EPIC
     *
     * @return BelongsTo
     */
    public function epic(): BelongsTo
    {
        return $this->belongsTo(Epic::class);
    }

    public function deadlines(): MorphToMany
    {
        return $this->morphToMany(Deadline::class, 'deadlineable');
    }

    // Relazione per ottenere la storia genitore
    public function parentStory()
    {
        return $this->belongsTo(Story::class, 'parent_id');
    }

    /**
     * Ticket figli.
     *
     * Fonte unica: la colonna stories.parent_id.
     * Il pivot story_story e' DEPRECATO (oc:8445) e non va piu' usato: si era
     * disallineato dalla colonna su 15 relazioni su 66 perche' la sua sincronizzazione
     * girava solo con un utente autenticato e solo in update, mai in create.
     */
    public function childStories(): HasMany
    {
        return $this->hasMany(Story::class, 'parent_id');
    }

    /**
     * Dato un insieme di id story, ritorna l'unione con gli id dei loro figli diretti.
     * Query diretta su `parent_id`, non su childStories(): quest'ultima resta pensata per
     * la UI Nova (campo "Ticket correlati", oc:8445) e per quello scopo basta una relazione;
     * qui serve solo l'insieme di id, e la query diretta evita di dipendere da quella relazione.
     */
    public static function idsWithChildren(iterable $storyIds): \Illuminate\Support\Collection
    {
        $ids = collect($storyIds)->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return $ids;
        }
        $childIds = static::whereIn('parent_id', $ids)->pluck('id');
        return $ids->merge($childIds)->unique()->values();
    }

    /**
     * Tempo effettivo (colonna `hours`) di questa story, incluso quello dei suoi figli diretti.
     * Story senza figli: ritorna `hours` cosi com'e (incluso null), nessun cambio di comportamento.
     * Story con figli: somma hours proprio + hours dei figli (SQL SUM ignora i NULL, nessun clamp sui negativi).
     *
     * Esegue sempre una query per riga quando la story ha figli: nessun precaricamento batch
     * (vedi oc:8421 notes.md — un tentativo di anti-N+1 via subquery su Story::indexQuery() e'
     * stato scartato in review perche' rompeva altri filtri Nova che condividono la stessa query
     * e non era comunque ereditato dalle risorse Nova realmente usate in produzione).
     */
    public function hoursWithChildren(): ?float
    {
        if (! static::where('parent_id', $this->id)->exists()) {
            return $this->hours;
        }

        return (float) round(static::whereIn('id', static::idsWithChildren([$this->id]))->sum('hours'), 2);
    }


    /**
     * Register a spatie media collection
     * @return void
     * @link https://spatie.be/docs/laravel-medialibrary/v9/working-with-media-collections/defining-media-collections
     */
    public function registerMediaCollections(): void
    {
        // The 'wmfe' S3 disk has no credentials in this env, so route
        // Story attachments to the local 'public' disk instead.
        $this->addMediaCollection('documents')
            ->useDisk('public')
            ->acceptsMimeTypes(array_merge(
                config('services.media-library.allowed_document_formats'),
                config('services.media-library.allowed_image_formats')
            ));
    }

    /**
     * Add a response to the story customer_request field
     * @return void
     */
    public function addResponse($response, bool $persist = true)
    {
        $sender = auth()->user();
        $senderRoles = $sender->roles->toArray();
        $style = '';
        $divider = "<div style='height: 2px; background-color: #e2e8f0; margin: 20px 0;'></div>";

        if (array_search(UserRole::Developer, $senderRoles) !== false) {
            $senderType = 'developer';
            $style = "style='background-color: #f8f9fa; border-left: 4px solid #6c757d; padding: 10px 20px;'";
        } else if ($sender->id == $this->tester_id) {
            $senderType = 'tester';
            $style = "style='background-color: #e6f7ff; border-left: 4px solid #1890ff; padding: 10px 20px;'";
        } else if (array_search(UserRole::Customer, $senderRoles) !== false) {
            $senderType = 'customer';
            $style = "style='background-color: #fff7e6; border-left: 4px solid #ffa940; padding: 10px 20px;'";
        } else {
            $senderType = 'other';
            $style = "style='background-color: #d7f7de; border-left: 4px solid #6c757d; padding: 10px 20px;'";
            $string = '';
            foreach ($senderRoles as $role) {
                $string .= $role->value . ', ';
            }
            Log::info('Sender answering to story with id: ' . $this->id .  ' has roles: ' . $string);
        }

        $formattedResponse = $sender->name . ' ha risposto il: ' . now()->format('d-m-Y H:i') . "\n <div $style> <p>" . $response . ' </p> </div>' . $divider;
        $this->customer_request = $formattedResponse . $this->customer_request;

        // Log activity before saving
        log_story_activity('response_added', $this, $sender, [
            'sender_type' => $senderType,
            'response_preview' => substr(strip_tags($response), 0, 100),
        ]);

        if ($persist) {
            $this->save();
        }

        // Add sender as participant
        $this->participants()->syncWithoutDetaching([$sender->id]);

        // Collect all unique recipients
        $recipients = $this->participants->pluck('id')->toArray();
        if ($this->creator_id && !in_array($this->creator_id, $recipients)) {
            $recipients[] = $this->creator_id;
        }
        if ($this->user_id && !in_array($this->user_id, $recipients)) {
            $recipients[] = $this->user_id;
        }
        if ($this->tester_id && !in_array($this->tester_id, $recipients)) {
            $recipients[] = $this->tester_id;
        }

        // Remove sender from recipients and check duplicates, e allarga agli altri utenti
        // del cliente che ha aperto il ticket (oc:9187, R6).
        $recipients = $this->notificationRecipientIds($recipients, $sender->id);

        // Send email to all unique recipients
        foreach ($recipients as $recipientId) {
            $recipient = User::find($recipientId);
            if ($recipient) {
                try {
                    Mail::to($recipient->email)->send(new \App\Mail\StoryResponse($this, $recipient, $sender, $response));
                } catch (\Exception $e) {
                    Log::error($e->getMessage());
                }
            }
        }
    }

    /**
     * Destinatari di una risposta arrivata via email.
     *
     * Parte da chi quel ticket lo lavora — assegnatario, tester, partecipanti, creatore —
     * e si allarga agli utenti del cliente. Senza la base, una risposta del cliente non
     * raggiungerebbe nessuno in Webmapp.
     *
     * @return array<int>
     */
    public function inboundResponseRecipientIds(?int $excludeUserId = null): array
    {
        $base = $this->participants()->pluck('users.id')->all();

        foreach ([$this->creator_id, $this->user_id, $this->tester_id] as $id) {
            if ($id && ! in_array($id, $base, true)) {
                $base[] = $id;
            }
        }

        return $this->notificationRecipientIds($base, $excludeUserId);
    }

    /**
     * Risposta arrivata via email, da un mittente che può non essere un utente (oc:9187, R7).
     *
     * A differenza di addResponse() non legge l'utente autenticato: il job della posta gira
     * in coda, senza sessione. Il testo va in testa a `customer_request`, come le altre
     * risposte, e la notifica raggiunge gli utenti del cliente.
     */
    public function addInboundResponse(string $senderEmail, string $response, bool $persist = true): void
    {
        $divider = "<div style='height: 2px; background-color: #e2e8f0; margin: 20px 0;'></div>";
        $style = "style='background-color: #fff7e6; border-left: 4px solid #ffa940; padding: 10px 20px;'";

        $formatted = $senderEmail . ' ha risposto via email il: ' . now()->format('d-m-Y H:i')
            . "\n <div $style> <p>" . $response . ' </p> </div>' . $divider;
        $this->customer_request = $formatted . $this->customer_request;

        if ($persist) {
            $this->save();
        }

        $sender = User::where('email', $senderEmail)->first();

        // Una risposta del cliente riporta il ticket in lavorazione, come già fa una risposta
        // scritta dall'interfaccia: senza questo, una segnalazione «non è risolto» resterebbe
        // in uno stato chiuso e nessuno la lavorerebbe.
        if (in_array($this->status instanceof StoryStatus ? $this->status->value : $this->status,
            [StoryStatus::Released->value, StoryStatus::Done->value, StoryStatus::Rejected->value], true)) {
            $this->status = StoryStatus::Todo;
            $this->saveQuietly();
        }

        foreach ($this->inboundResponseRecipientIds($sender?->id) as $recipientId) {
            $recipient = User::find($recipientId);
            if (! $recipient) {
                continue;
            }

            try {
                Mail::to($recipient->email)->send(
                    new \App\Mail\StoryResponse($this, $recipient, $sender ?? $recipient, $response)
                );
            } catch (\Exception $e) {
                Log::error('Notifica di risposta via email non inviata a ' . $recipient->email . ': ' . $e->getMessage());
            }
        }
    }

    public function addDevNote(string $note, bool $persist = true): void
    {
        $sender = auth()->user();
        $divider = "<div style='height: 2px; background-color: #e2e8f0; margin: 20px 0;'></div>";
        $style = "style='background-color: #f8f9fa; border-left: 4px solid #6c757d; padding: 10px 20px;'";

        $formatted = $sender->name . ' ha aggiunto una nota il: ' . now()->format('d-m-Y H:i') . "\n <div $style> <p>" . $note . ' </p> </div>' . $divider;
        $this->description = $formatted . $this->description;

        if ($persist) {
            $this->save();
        }
    }

    public function views()
    {
        return $this->hasMany(StoryLog::class);
    }

    // Metodo generico per filtrare per anno e trimestre
    public static function filterByYearAndQuarter($year, $quarter)
    {
        return self::whereRaw('EXTRACT(YEAR FROM created_at) = ?', [$year])
            ->whereRaw('EXTRACT(QUARTER FROM created_at) = ?', [$quarter]);
    }

    // Metodo per il totale filtrato per tipo
    public static function getTotalByType($year, $quarter, $type = null)
    {
        $query = self::filterByYearAndQuarter($year, $quarter);

        if ($type) {
            $query->where('type', $type);
        }

        return $query->select('type', DB::raw('COUNT(*) as total'))
            ->groupBy('type')
            ->get();
    }

    // Metodo per ottenere dati aggregati con una percentuale rispetto al totale
    public static function getAggregatedData($year, $quarter)
    {
        $totalStoriesSubquery = '(SELECT COUNT(*) FROM stories WHERE EXTRACT(YEAR FROM created_at) = ? AND EXTRACT(QUARTER FROM created_at) = ?)';

        return self::filterByYearAndQuarter($year, $quarter)
            ->select(
                'type',
                DB::raw('COUNT(*) as total'),
                DB::raw("COUNT(*) / $totalStoriesSubquery * 100 as percentage")
            )
            ->setBindings([$year, $quarter, $year, $quarter])
            ->groupBy('type')
            ->get();
    }
    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    // Metodo per aggiungere un partecipante
    protected function addParticipant($userId)
    {
        $participants = $this->participants ?? [];
        if (!in_array($userId, $participants)) {
            $participants[] = $userId;
            $this->participants = $participants;
            $this->save();
        }
    }

    // Metodo per notificare tutti i partecipanti
    protected function notifyParticipants($response, $sender)
    {
        $participants = $this->participants;
        foreach ($participants as $participant) {
            if ($participant->id !== $sender->id) {
                try {
                    Mail::to($participant->email)->send(new \App\Mail\StoryResponse($this, $participant, $sender, $response));
                } catch (\Exception $e) {
                    Log::error($e->getMessage());
                }
            }
        }
    }

    /**
     * Minuti trascorsi in stato `progress`, sommando tutti gli intervalli attivi.
     * Alimenta solo la dashboard Team Performance — NON è la fonte delle ore effettive
     * lette da Nova/Tag SAL/report/API (quella è la colonna `hours`, vedi docs/calcolo-ore-effettive-stimate.md).
     * Restituisce null se non ci sono mai stati log di progress.
     */
    public function effectiveMinutes(): ?int
    {
        return self::effectiveMinutesForStory($this->id);
    }

    /**
     * Versione statica di effectiveMinutes() per uso da servizi esterni.
     */
    public static function effectiveMinutesForStory(int $storyId): ?int
    {
        $logs = StoryLog::where('story_id', $storyId)
            ->whereRaw("changes::jsonb ?? 'status'")
            ->orderBy('viewed_at')
            ->get(['changes', 'viewed_at'])
            ->map(fn($log) => [
                'status'    => $log->changes['status'] ?? null,
                'viewed_at' => $log->viewed_at,
            ])
            ->filter(fn($l) => !is_null($l['status']))
            ->values();

        $totalMinutes = 0;
        $progressStart = null;
        $hasProgress = false;

        foreach ($logs as $log) {
            if ($log['status'] === 'progress') {
                $progressStart = \Carbon\Carbon::parse($log['viewed_at']);
                $hasProgress = true;
            } elseif ($progressStart !== null) {
                $totalMinutes += $progressStart->diffInMinutes(\Carbon\Carbon::parse($log['viewed_at']));
                $progressStart = null;
            }
        }

        return $hasProgress ? max(0, $totalMinutes) : null;
    }
}
