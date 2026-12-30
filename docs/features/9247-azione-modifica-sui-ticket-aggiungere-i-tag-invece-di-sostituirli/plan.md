> Ticket: oc:9247
> Stato: seguito, con 2 divergenze annotate in notes.md

# Azione «Modifica» sui ticket: aggiungere i tag invece di sostituirli — piano di implementazione

> **Per chi esegue:** i task si fanno in ordine, uno alla volta. **Nessun commit durante
> l'esecuzione**: le righe «Commit» sono istruzioni testuali, il commit del codice lo fa il dev
> dopo aver letto il diff.

**Obiettivo:** nell'action «Modifica» i tag si scelgono con `Choice` e si aggiungono a quelli già
presenti sui ticket.

**Architettura:** `EditStories::fields()` usa `Choice` di `wm-package`, `EditStories::handle()` ne
legge il valore con `Choice::valuesOf()` e salva con `syncWithoutDetaching()`. Una regola in
`public/nova-custom.css` rende la tendina visibile nel modale. In locale si lavora con `wm-package`
su `develop`; l'aggiornamento in Orchestrator lo fa un'altra persona.

**Spec:** [overview.md](overview.md)

## Vincoli globali

- Identificatori in inglese; commenti e documentazione in italiano.
- `wm-package` non si modifica e non entra nei commit: né il puntatore del submodule né
  `composer.lock`.
- Nessuno `StoryLog` scritto a mano nell'action.
- Test: `docker exec php81_orchestrator php artisan test --filter=<Classe>`, mai con
  `DB_DATABASE=orchestrator`.
- `git add` solo di file nominati.
- La PR si mergia dopo l'aggiornamento di `wm-package` in `develop` di Orchestrator.
  ⚠️ L'aggiornamento è stato fatto in questa PR: vedi [notes.md](notes.md#aggiornamento-di-wm-package)

## Punti da guardare in review

1. Due o più tag inviati come `"12,15"`: devono arrivare entrambi sul ticket (Task 1).
2. Nessun tag scelto: i tag non cambiano, gli altri campi si salvano (Task 1).
3. Nel diff non compaiono `wm-package` né `composer.lock`.

---

### Task 1: selezione e salvataggio dei tag

Realizza [R1](overview.md#r1), [R2](overview.md#r2), [R3](overview.md#r3), [R4](overview.md#r4),
[R5](overview.md#r5).

**File:**
- Crea: `tests/Feature/EditStoriesActionTest.php`
- Modifica: `app/Nova/Actions/EditStories.php`, `lang/it.json`, `lang/en.json`

- [x] **1. Scrivere il test.** Passa dall'endpoint di Nova, perché è lì che il valore arriva come
  testo. L'`uriKey` si legge dall'action: dipende dal nome tradotto. Alla creazione una Story può
  ricevere tag automatici, quindi si confronta con i tag che aveva prima.

  ```php
  <?php

  namespace Tests\Feature;

  use App\Enums\StoryStatus;
  use App\Enums\StoryType;
  use App\Enums\UserRole;
  use App\Models\Story;
  use App\Models\Tag;
  use App\Models\User;
  use App\Nova\Actions\EditStories;
  use Illuminate\Foundation\Testing\DatabaseTransactions;
  use Illuminate\Support\Facades\Mail;
  use Illuminate\Support\Facades\Notification;
  use Laravel\Nova\Http\Requests\NovaRequest;
  use Tests\TestCase;
  use Wm\WmPackage\Nova\Fields\Choice\Choice;

  /**
   * I tag scelti nell'action «Modifica» si aggiungono a quelli presenti (oc:9247).
   *
   * I test passano dall'endpoint di Nova e non da handle(): Choice invia i valori
   * come testo ("12,15"), ed è quella la forma da dimostrare.
   */
  class EditStoriesActionTest extends TestCase
  {
      use DatabaseTransactions;

      private User $developer;

      protected function setUp(): void
      {
          parent::setUp();

          Mail::fake();
          Notification::fake();
          $this->developer = User::factory()->create(['roles' => [UserRole::Developer]]);
      }

      private function makeStory(array $tagIds = []): Story
      {
          $story = Story::factory()->create([
              'status' => StoryStatus::New->value,
              'type' => StoryType::Feature->value,
              'user_id' => null,
              'tester_id' => null,
              'epic_id' => null,
          ]);
          $story->tags()->syncWithoutDetaching($tagIds);

          return $story;
      }

      private function tagIds(Story $story): array
      {
          return $story->tags()->pluck('tags.id')->sort()->values()->all();
      }

      private function runAction(array $stories, array $fields): void
      {
          $uriKey = (new EditStories)->uriKey();

          $this->actingAs($this->developer)
              ->postJson("/nova-api/stories/action?action={$uriKey}", array_merge([
                  'resources' => array_map(fn (Story $story) => $story->id, $stories),
              ], $fields))
              ->assertOk();
      }

      public function test_selected_tags_are_added_and_existing_ones_are_kept(): void
      {
          [$first, $second, $existing] = Tag::factory()->count(3)->create()->all();
          $stories = [
              $this->makeStory([$existing->id]),
              $this->makeStory([$existing->id, $first->id]),
              $this->makeStory([$first->id, $second->id]),
          ];
          $before = array_map(fn (Story $story) => $this->tagIds($story), $stories);

          $this->runAction($stories, ['tags' => "{$first->id},{$second->id}"]);

          foreach ($stories as $index => $story) {
              $expected = collect($before[$index])
                  ->merge([$first->id, $second->id])->unique()->sort()->values()->all();
              // Il confronto sull'elenco intero esclude anche i duplicati sul pivot.
              $this->assertSame($expected, $this->tagIds($story));
          }
      }

      public function test_without_tags_only_the_other_fields_change(): void
      {
          $story = $this->makeStory([Tag::factory()->create()->id]);
          $before = $this->tagIds($story);

          $this->runAction([$story], ['tags' => '', 'type' => StoryType::Bug->value]);

          $this->assertSame($before, $this->tagIds($story));
          $this->assertSame(StoryType::Bug->value, $story->fresh()->type);
      }

      public function test_tags_field_is_a_multiple_choice_with_string_values(): void
      {
          $tag = Tag::factory()->create();

          $field = collect((new EditStories)->fields(NovaRequest::create('/')))
              ->first(fn ($field) => $field->attribute === 'tags');

          $this->assertInstanceOf(Choice::class, $field);
          $this->assertTrue($field->meta['multiple']);
          $this->assertSame(__('Search tags...'), $field->meta['searchPlaceholder']);
          $this->assertContains(
              ['value' => (string) $tag->id, 'label' => $tag->name],
              $field->meta['options']
          );
      }

      public function test_search_placeholder_is_translated(): void
      {
          $this->assertSame('Cerca un tag...', __('Search tags...', [], 'it'));
          $this->assertSame('Search tags...', __('Search tags...', [], 'en'));
      }
  }
  ```

- [x] **2. Eseguirlo e vederlo fallire:**
  `docker exec php81_orchestrator php artisan test --filter=EditStoriesActionTest`

- [x] **3. Modificare `EditStories.php`.** In `handle()`, prima del `foreach`:

  ```php
  // Choice invia i valori come testo separato da virgole, non come array (oc:9247).
  $tagIds = Choice::valuesOf($fields['tags'] ?? null);
  ```

  Al posto del blocco che chiama `tags()->sync()`:

  ```php
  if ($tagIds !== []) {
      $model->tags()->syncWithoutDetaching($tagIds);
  }
  ```

  In `fields()`, al posto del `MultiSelect`:

  ```php
  Choice::make('Tags', 'tags')
      ->options(
          \App\Models\Tag::query()->orderBy('name')->get(['id', 'name'])
              // La ricerca del componente lavora su stringhe: un id intero la manda in errore.
              ->map(fn ($tag) => ['value' => (string) $tag->id, 'label' => $tag->name])
              ->all()
      )
      ->multiple()
      ->searchPlaceholder(__('Search tags...'))
      ->nullable(),
  ```

  Aggiungere `use Wm\WmPackage\Nova\Fields\Choice\Choice;` e togliere l'import di `MultiSelect`,
  che non serve più. Gli altri import inutilizzati restano: non sono di questo ticket.

- [x] **4. Traduzioni.** Chiave `Search tags...`: «Cerca un tag...» in `lang/it.json`,
  «Search tags...» in `lang/en.json`. Verificare che i due JSON siano validi.

- [x] **5. Rieseguire il test:** 4 su 4 passano.

- [x] **Commit:** `feat(oc:9247): l'action «Modifica» aggiunge i tag senza togliere quelli presenti`

---

### Task 2: tendina visibile nel modale

Completa [R1](overview.md#r1).

**File:** `public/nova-custom.css`, `app/Providers/NovaServiceProvider.php`

- [x] **1. Aggiungere in fondo a `public/nova-custom.css`:**

  ```css
  /* oc:9247: nel modale di un'action la tendina di Choice (wm-package) è sovrapposta al contenuto e
     il form del modale la taglia. Messa nel flusso, il modale cresce e l'elenco si vede tutto. */
  .modal .choice-picker-dropdown {
      position: static;
  }

  /* Con il tema scuro la tendina resta bianca ma eredita il testo chiaro. */
  .dark .modal .choice-picker-dropdown {
      color: rgb(51, 65, 85);
  }
  ```

- [x] **2. Far arrivare subito il CSS nuovo.** Nova serve il file da un indirizzo fatto con il nome
  dell'asset. In `NovaServiceProvider::boot()` il nome cambia a ogni modifica del file:

  ```php
  // Il nome fa parte dell'indirizzo: cambiandolo, il browser non usa la copia in cache (oc:9247).
  $novaCustomCss = public_path('/nova-custom.css');
  Nova::style('nova-custom-' . filemtime($novaCustomCss), $novaCustomCss);
  ```

- [x] **3. Provare nel browser**, da developer, su ticket di prova creati in locale:
  - selezionare più ticket, aprire «Modifica» e cercare un tag per nome;
  - l'elenco si vede per intero, si scorre e non copre «Annulla» e «Conferma»;
  - scegliere due tag, toglierne uno, confermare, controllare i tag dei ticket;
  - ripetere con il tema scuro e dalla lista `ArchivedStoryShowedByCustomer`;
  - premere Esc con l'elenco aperto: se si chiude anche il modale, annotarlo in `notes.md` come
    comportamento del package.

- [x] **Commit:** `fix(oc:9247): tendina dei tag visibile nel modale dell'action`
  ⚠️ Unito al commit del Task 1: vedi [notes.md](notes.md#task-2--tendina)

---

### Task 3: documentazione

- [x] `docs/knowledge/tag-e-tagging-automatico.md`: l'action «Modifica» aggiunge i tag e non li
  toglie; `Choice` nei modali ha bisogno della regola in `public/nova-custom.css`, con il motivo.
- [x] `notes.md`: esito delle prove, eventuali divergenze.
