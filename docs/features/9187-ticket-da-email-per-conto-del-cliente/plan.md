> Ticket: oc:9187
> Stato: approvato il 2026-12-17 — eseguito

# Più utenti per lo stesso cliente — piano implementativo

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Un cliente può avere più utenti, che condividono la visibilità dei ticket e le notifiche; di conseguenza le email di ciascuno diventano ticket del cliente.

**Architecture:** Si aggiunge `users.customer_id` come appartenenza esplicita, lasciando `customers.associated_user_id` come referente principale. Tutti i punti che oggi derivano «i ticket di questo cliente» da `creator_id = associated_user_id` passano agli utenti del cliente, e l'isolamento si sposta dalla sola `indexQuery` alla `StoryPolicy`. Sul fronte email si aggiunge `stories.inbound_message_id` per riconoscere i messaggi già lavorati e agganciare le risposte al ticket esistente, più un comando di recupero per mittente e data.

**Tech Stack:** Laravel 12, Laravel Nova, PostgreSQL, Webklex IMAP, PHPUnit.

**Spec:** [overview.md](overview.md)

## Global Constraints

- Identificatori di codice **sempre in inglese**: variabili, metodi, classi, colonne, chiavi. Italiano solo in commenti, docblock e messaggi di commit.
- I test girano sul DB `orchestrator_test`, mai su `orchestrator`: `docker exec php81_orchestrator php artisan test --filter=NomeClasse`. Mai passare `DB_DATABASE=orchestrator`. Procedura: [docs/howto/eseguire-i-test.md](../../howto/eseguire-i-test.md).
- Preferire `DatabaseTransactions` a `RefreshDatabase`: il secondo droppa e rimigra il DB di test.
- Non scrivere `StoryLog` a mano dopo un `save()` su una Story: l'override di `Story::save()` lo crea già.
- **Nessun `git commit` durante l'esecuzione.** I passi «Commit» qui sotto sono istruzioni testuali: il primo commit lo fa il dev alla chiusura.
- `customers.associated_user_id` non si rimuove e non cambia significato: resta il referente principale.

## Review Focus

- **Utente senza cliente** (developer, admin): ogni query nuova deve continuare a funzionare con `customer_id` NULL, senza degradare a «nessun filtro» — coperto in Task 2.
- **Cliente senza utenti**: `Customer::openTickets()` con zero utenti deve restituire vuoto, non tutto — coperto in Task 3.
- **Mittente con utente ma senza cliente**: l'email crea la Story come oggi, senza tag cliente e senza notifiche allargate — coperto in Task 4.
- **Messaggio senza `Message-ID`** (client difettoso): non deve far fallire il job né violare il vincolo di unicità — coperto in Task 6.
- **Risposta a un ticket cancellato**: `In-Reply-To` punta a un messaggio la cui Story non esiste più; deve ricadere sulla creazione di un ticket nuovo, non andare in errore — coperto in Task 6.

---

### Task 1: Appartenenza di un utente a un cliente

Realizza [R1](overview.md#r1).

**Files:**
- Create: `database/migrations/2026_12_17_100000_add_customer_id_to_users_table.php`
- Modify: `app/Models/User.php`, `app/Models/Customer.php`
- Modify: `app/Nova/User.php`, `app/Nova/Customer.php`
- Test: `tests/Feature/CustomerMembershipTest.php`

**Interfaces:**
- Produces: `User::customer(): BelongsTo` (cliente di appartenenza, nullable); `Customer::members(): HasMany` (utenti del cliente); `Customer::memberIds(): array` (id degli utenti del cliente, usato da tutte le query successive).

- [ ] **Step 1: Scrivi il test che fallisce**

```php
public function test_a_customer_has_many_members_and_a_user_belongs_to_one_customer()
{
    $customer = Customer::factory()->create();
    $first = User::factory()->create(['customer_id' => $customer->id]);
    $second = User::factory()->create(['customer_id' => $customer->id]);

    $this->assertEqualsCanonicalizing([$first->id, $second->id], $customer->memberIds());
    $this->assertSame($customer->id, $first->customer->id);
}

public function test_member_ids_is_empty_for_a_customer_without_members()
{
    $this->assertSame([], Customer::factory()->create()->memberIds());
}
```

- [ ] **Step 2: Esegui il test e verifica che fallisca**

Run: `docker exec php81_orchestrator php artisan test --filter=CustomerMembershipTest`
Atteso: FAIL, colonna `customer_id` inesistente.

- [ ] **Step 3: Scrivi la migration**

`$table->foreignId('customer_id')->nullable()->after('email')->constrained('customers')->nullOnDelete();` più un indice sulla colonna.

- [ ] **Step 4: Implementa le relazioni**

In `User`: `customer()` come `belongsTo(Customer::class)`. In `Customer`: `members()` come `hasMany(User::class)` e `memberIds(): array` che ne restituisce gli id. Aggiungi `customer_id` a `$fillable` di `User`.

- [ ] **Step 5: Esponi il campo in Nova**

In `app/Nova/User.php` un `BelongsTo` verso `Customer`, visibile solo ad Admin e Manager. In `app/Nova/Customer.php` un `HasMany` verso gli utenti del cliente. Non toccare il `BelongsTo` «Associated User» esistente (`app/Nova/Customer.php:214`).

- [ ] **Step 6: Esegui i test e verifica che passino**

Run: `docker exec php81_orchestrator php artisan test --filter=CustomerMembershipTest`
Atteso: PASS.

- [ ] **Step 7: Backfill del referente principale**

Nella stessa migration, dopo la creazione della colonna: per ogni `Customer` con `associated_user_id` non nullo, valorizza `users.customer_id` di quell'utente. Così chi oggi è referente diventa anche membro, e l'invariante «il referente è un membro» vale dal primo deploy.

- [ ] **Step 8: Commit**

```
feat(oc:9187): aggiunge l'appartenenza di un utente a un cliente
```

---

### Task 2: Visibilità dei ticket per gli utenti del cliente

> ⚠️ L'implementazione ha deviato da questo task: [notes.md](notes.md#task-2-visibilità-dei-ticket-per-gli-utenti-del-cliente)

Realizza [R2](overview.md#r2) e [R11](overview.md#r11).

**Files:**
- Modify: `app/Nova/StoryShowedByCustomer.php:56-63`, `app/Nova/ArchivedStoryShowedByCustomer.php:24-30`, `app/Nova/Story.php:136-141`
- Modify: `app/Policies/StoryPolicy.php`
- Test: `tests/Feature/CustomerStoryVisibilityTest.php`

**Interfaces:**
- Consumes: `Customer::memberIds()` da Task 1.
- Produces: `Story::visibleToCustomerUser(Builder $query, User $user): Builder`, scope riusato dalle tre `indexQuery`.

- [ ] **Step 1: Scrivi i test che falliscono**

```php
public function test_a_customer_user_sees_tickets_opened_by_another_user_of_the_same_customer()
public function test_a_customer_user_does_not_see_tickets_of_another_customer()
public function test_a_customer_user_cannot_view_a_story_of_another_customer()   // StoryPolicy::view
public function test_a_customer_user_cannot_update_a_story_of_another_customer() // StoryPolicy::update
public function test_a_developer_without_customer_keeps_seeing_every_story()
public function test_archived_list_applies_the_same_rule()
```

Ogni test crea due `Customer`, due utenti con ruolo `UserRole::Customer` su clienti diversi, e una Story per ciascuno.

- [ ] **Step 2: Esegui i test e verifica che falliscano**

Run: `docker exec php81_orchestrator php artisan test --filter=CustomerStoryVisibilityTest`
Atteso: FAIL sui casi «vede quelli del collega» e sui due casi di policy.

- [ ] **Step 3: Implementa lo scope**

In `App\Models\Story`, uno scope che filtra `creator_id` sugli id restituiti da `memberIds()` del cliente dell'utente. Se l'utente non ha cliente, il filtro **non deve sparire**: restituisce nessun risultato per un utente con ruolo cliente e senza cliente associato.

- [ ] **Step 4: Sostituisci i tre filtri**

Nelle tre `indexQuery`, al posto di `->where('creator_id', $request->user()->id)`, usa lo scope. In `ArchivedStoryShowedByCustomer::indexQuery` aggiungi il controllo di ruolo oggi assente, per non cambiare il comportamento di chi non è cliente.

- [ ] **Step 5: Implementa l'isolamento nella policy**

In `StoryPolicy::view()` e `StoryPolicy::update()`: se l'utente ha ruolo `Customer`, consenti solo se il `creator_id` della Story è fra i `memberIds()` del suo cliente. Per gli altri ruoli il comportamento resta `true`.

- [ ] **Step 6: Esegui i test e verifica che passino**

Run: `docker exec php81_orchestrator php artisan test --filter=CustomerStoryVisibilityTest`
Atteso: PASS.

- [ ] **Step 7: Commit**

```
feat(oc:9187): estende la visibilità dei ticket agli utenti dello stesso cliente
```

---

### Task 3: I ticket del cliente dal lato cliente

Realizza [R3](overview.md#r3).

**Files:**
- Modify: `app/Models/Customer.php:140-146`
- Modify: `app/Nova/CustomerTickets.php:44-61`
- Test: `tests/Feature/CustomerOpenTicketsTest.php`

**Interfaces:**
- Consumes: `Customer::memberIds()` da Task 1.

- [ ] **Step 1: Scrivi il test che fallisce**

```php
public function test_open_tickets_include_stories_created_by_every_member()
public function test_open_tickets_is_empty_for_a_customer_without_members()
```

- [ ] **Step 2: Esegui il test e verifica che fallisca**

Run: `docker exec php81_orchestrator php artisan test --filter=CustomerOpenTicketsTest`
Atteso: FAIL, vengono contati solo i ticket del referente.

- [ ] **Step 3: Riscrivi `openTickets()`**

Da `hasMany(Story::class, 'creator_id', 'associated_user_id')` a una `HasMany` basata sugli utenti del cliente, conservando i filtri esistenti su stato e ordinamento.

- [ ] **Step 4: Correggi la metrica dei ticket per cliente**

In `app/Nova/CustomerTickets.php:57` la partizione è su `creator_id` con etichetta presa da `User::name`: con due utenti per cliente lo stesso cliente comparirebbe come due fette distinte. Partiziona sul cliente dell'utente creatore, in modo che una fetta corrisponda a un cliente.

- [ ] **Step 5: Esegui i test e verifica che passino**

Run: `docker exec php81_orchestrator php artisan test --filter=CustomerOpenTicketsTest`
Atteso: PASS.

- [ ] **Step 6: Commit**

```
feat(oc:9187): i ticket di un cliente includono quelli di tutti i suoi utenti
```

---

### Task 4: Tag del cliente per ogni suo utente

Realizza [R4](overview.md#r4) e mette in sicurezza `AlignTagsCommand`.

**Files:**
- Modify: `app/Services/TagService.php:42-61`
- Modify: `app/Console/Commands/AlignTagsCommand.php:51-63`
- Test: `tests/Feature/CustomerTagForMembersTest.php`

**Interfaces:**
- Consumes: `User::customer()` da Task 1.

- [ ] **Step 1: Scrivi i test che falliscono**

```php
public function test_a_story_created_by_a_member_receives_the_customer_tag()
public function test_a_story_created_by_a_user_without_customer_receives_no_customer_tag()
public function test_align_tags_does_not_overwrite_the_associated_user_when_several_members_exist()
```

- [ ] **Step 2: Esegui i test e verifica che falliscano**

Run: `docker exec php81_orchestrator php artisan test --filter=CustomerTagForMembersTest`
Atteso: FAIL, il tag arriva solo per il referente principale.

- [ ] **Step 3: Risolvi il cliente dal creatore in `attachCustomerTagToStory`**

Sostituisci `$creator->associatedCustomer` con il cliente di appartenenza del creatore, mantenendo l'uscita anticipata quando il creatore non ha cliente.

- [ ] **Step 4: Metti in sicurezza `alignCustomerUsers()`**

Oggi `Customer::where('email', $user->email)` riscrive `associated_user_id` a ogni esecuzione: con più utenti-cliente l'ultimo elaborato vince. Il comando non deve più cambiare il referente principale di un cliente che ne ha già uno valido.

- [ ] **Step 5: Esegui i test e verifica che passino**

Run: `docker exec php81_orchestrator php artisan test --filter=CustomerTagForMembersTest`
Atteso: PASS.

- [ ] **Step 6: Commit**

```
fix(oc:9187): il tag del cliente arriva sui ticket di tutti i suoi utenti
```

---

### Task 5: Comunicazioni a tutti gli utenti del cliente

Realizza [R6](overview.md#r6).

**Files:**
- Modify: `app/Models/Story.php:481-505` e il secondo punto d'invio intorno a `:589`
- Modify: `app/Models/Story.php:136-143` (mail di rilascio) e `app/Jobs/ProcessInboundEmails.php:152` (conferma di apertura)
- Test: `tests/Feature/CustomerNotificationRecipientsTest.php`

**Interfaces:**
- Consumes: `Customer::memberIds()` da Task 1.
- Produces: `Story::notificationRecipientIds(?int $excludeUserId = null): array`, usato da tutti i punti d'invio.

- [ ] **Step 1: Scrivi i test che falliscono**

```php
public function test_release_mail_reaches_every_member_of_the_customer()
public function test_response_mail_reaches_every_member_except_the_sender()
public function test_inbound_confirmation_reaches_every_member_of_the_customer()
public function test_recipients_are_unique_when_creator_and_member_overlap()
```

Usa `Mail::fake()` e asserisci sui destinatari.

- [ ] **Step 2: Esegui i test e verifica che falliscano**

Run: `docker exec php81_orchestrator php artisan test --filter=CustomerNotificationRecipientsTest`
Atteso: FAIL, riceve solo il `creator_id`.

- [ ] **Step 3: Implementa `notificationRecipientIds()`**

Unisce i destinatari attuali (participants, `creator_id`, `user_id`, `tester_id`) con gli utenti del cliente del creatore, elimina i duplicati ed esclude l'id passato.

- [ ] **Step 4: Usa il metodo nei punti d'invio**

Sostituisci le liste costruite a mano nei due punti di `addResponse`, nella mail di rilascio e nella conferma di apertura del job email.

- [ ] **Step 5: Esegui i test e verifica che passino**

Run: `docker exec php81_orchestrator php artisan test --filter=CustomerNotificationRecipientsTest`
Atteso: PASS.

- [ ] **Step 6: Commit**

```
feat(oc:9187): le comunicazioni di un ticket raggiungono tutti gli utenti del cliente
```

---

### Task 6: Identificativo del messaggio e risposte via email

Realizza [R5](overview.md#r5) e [R7](overview.md#r7), e restringe [R10](overview.md#r10) ai soli thread nuovi.

**Files:**
- Create: `database/migrations/2026_12_17_110000_add_inbound_message_id_to_stories_table.php`
- Modify: `app/Jobs/ProcessInboundEmails.php:68-100` e `:141-153`
- Test: `tests/Feature/Jobs/InboundEmailThreadingTest.php`

**Interfaces:**
- Produces: `Story::findByInboundMessageIds(array $ids): ?Story`, usato dal comando di recupero del Task 7.

- [ ] **Step 1: Scrivi i test che falliscono**

```php
public function test_an_email_from_a_member_creates_a_story_for_that_customer()
public function test_a_reply_to_a_known_thread_is_appended_to_the_existing_story()
public function test_a_reply_from_an_unknown_sender_to_a_known_thread_is_appended_too()
public function test_a_new_thread_from_an_unknown_sender_creates_no_story()
public function test_a_message_without_message_id_still_creates_a_story()
public function test_a_reply_whose_story_no_longer_exists_creates_a_new_story()
public function test_quoted_text_is_stripped_from_an_appended_reply()
```

- [ ] **Step 2: Esegui i test e verifica che falliscano**

Run: `docker exec php81_orchestrator php artisan test --filter=InboundEmailThreadingTest`
Atteso: FAIL, ogni messaggio crea una Story nuova.

- [ ] **Step 3: Scrivi la migration**

`inbound_message_id` stringa nullable con indice unico. Nullable perché le Story esistenti e quelle aperte da Nova non ne hanno una; l'indice unico impedisce che lo stesso messaggio generi due Story.

- [ ] **Step 4: Valorizza l'identificativo alla creazione**

In `createStory`, leggi il `Message-ID` del messaggio e salvalo. Se manca, lascia NULL e prosegui: un messaggio senza identificativo non deve far fallire il job.

- [ ] **Step 5: Aggancia le risposte**

Prima del lookup dell'utente, leggi `In-Reply-To` e `References`: se una Story ha uno di quegli identificativi, aggiungi il corpo con `addResponse()` su quella Story e termina, **anche se il mittente non è un utente**. Il ramo del mittente sconosciuto resta solo per i messaggi che aprono un thread nuovo.

- [ ] **Step 6: Taglia il testo citato**

Nel corpo aggiunto a una Story esistente, rimuovi la parte citata del messaggio precedente prima di scriverla: `addResponse` antepone al campo (`app/Models/Story.php:468`), e senza il taglio la richiesta del cliente raddoppia a ogni scambio.

- [ ] **Step 7: Esegui i test e verifica che passino**

Run: `docker exec php81_orchestrator php artisan test --filter=InboundEmailThreadingTest`
Atteso: PASS.

- [ ] **Step 8: Commit**

```
feat(oc:9187): le risposte via email si agganciano al ticket esistente
```

---

### Task 7: Comando di recupero dei messaggi già arrivati

Realizza [R8](overview.md#r8) e [R9](overview.md#r9).

**Files:**
- Create: `app/Console/Commands/RecoverInboundEmailsCommand.php`
- Test: `tests/Feature/Console/RecoverInboundEmailsCommandTest.php`

**Interfaces:**
- Consumes: `Story::findByInboundMessageIds()` da Task 6.

- [ ] **Step 1: Scrivi i test che falliscono**

```php
public function test_dry_run_is_the_default_and_writes_nothing()
public function test_dry_run_lists_what_it_would_create_and_what_it_would_skip_with_a_reason()
public function test_it_skips_messages_whose_story_already_exists()
public function test_it_creates_stories_for_the_given_sender_since_the_given_date()
public function test_it_sends_no_mail_at_all()
public function test_it_ignores_messages_from_other_senders()
```

- [ ] **Step 2: Esegui i test e verifica che falliscano**

Run: `docker exec php81_orchestrator php artisan test --filter=RecoverInboundEmailsCommandTest`
Atteso: FAIL, il comando non esiste.

- [ ] **Step 3: Implementa il comando**

Firma: `orchestrator:recover-inbound-emails {sender} {--since=} {--write}`. Interroga `INBOX` filtrando per mittente e data, **senza** il vincolo `unseen()` che usa il job normale (`ProcessInboundEmails::getUnseenMessages`), perché i messaggi da recuperare sono già marcati come letti.

- [ ] **Step 4: La prova a secco è la forma predefinita**

Senza `--write` il comando non crea Story, non tocca i flag dei messaggi e non manda email: stampa una riga per messaggio con data, oggetto, cliente a cui andrebbe attribuito, e l'azione (creare / saltare, con il motivo).

- [ ] **Step 5: Crea le Story in silenzio**

Con `--write`, crea le Story riusando la logica del Task 6 ma **senza inviare alcuna email**: né la conferma di apertura, né gli avvisi al mittente sconosciuto.

- [ ] **Step 6: Esegui i test e verifica che passino**

Run: `docker exec php81_orchestrator php artisan test --filter=RecoverInboundEmailsCommandTest`
Atteso: PASS.

- [ ] **Step 7: Commit**

```
feat(oc:9187): aggiunge il comando di recupero delle email già arrivate
```

---

### Task 8: Regressione sui percorsi che non devono cambiare

**Files:**
- Test: `tests/Feature/CustomerMembershipRegressionTest.php`

- [ ] **Step 1: Scrivi i test**

```php
public function test_a_story_opened_from_nova_by_the_main_contact_behaves_as_before()
public function test_a_developer_sees_every_story_as_before()
public function test_an_unknown_sender_opening_a_new_thread_still_gets_the_notice()
public function test_quotes_keep_using_the_main_contact()
```

- [ ] **Step 2: Esegui la suite dei file toccati**

Run: `docker exec php81_orchestrator php artisan test --filter=Customer`
Atteso: PASS. `tests/Feature/StoryChildFieldTest.php` è noto come flaky e dipendente dall'ordine: un suo fallimento nella suite completa non è una regressione di questo lavoro.

- [ ] **Step 3: Commit**

```
test(oc:9187): regressione sui percorsi esistenti del cliente
```
