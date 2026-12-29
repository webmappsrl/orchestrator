> Ticket: oc:9247
> Stato: chiusa il 2026-12-29 · approvata il 2026-12-29

# Azione «Modifica» sui ticket: aggiungere i tag invece di sostituirli, con il selettore con ricerca del wm-package

## Cosa cambia

Nell'action «Modifica» su uno o più ticket, i tag si scelgono con il field `Choice` di
`wm-package`: selezione multipla con campo di ricerca. I tag scelti si aggiungono a quelli già
presenti sui ticket, senza toglierne nessuno. `Choice` richiede una versione di `wm-package` più
recente di quella registrata in Orchestrator: l'aggiornamento non fa parte di questo lavoro e deve
arrivare prima del merge.

## Perché

Con la select attuale trovare un tag è scomodo, perché i tag sono centinaia e manca un campo di
ricerca. Inoltre l'action cancella dati: chi seleziona dei ticket e sceglie un tag toglie a
quei ticket tutti gli altri.

*Fonte:* scrum del 29/12/2026. Il team ha chiesto di aggiornare `wm-package` in Orchestrator e di
usare nell'action «Modifica» la stessa `Choice` dei filtri, perché l'action toglieva tutti gli
altri tag e lasciava solo quelli scelti.

## Punto di partenza

- `app/Nova/Actions/EditStories.php`, `fields()`: i tag usano il `MultiSelect` nativo di Nova;
  `handle()` li salva con `$model->tags()->sync()`, che toglie quelli non selezionati.
- L'action è registrata in `app/Nova/Story.php` e in `app/Nova/ArchivedStoryShowedByCustomer.php`,
  in entrambi i casi non per il ruolo Customer. Non ha test.
- `wm-package` è al commit `82ee072a` dell'8 luglio 2026, che non contiene `Choice`. Il field c'è
  in `origin/main` (`b80ee2f7`, 18 dicembre 2026), con JS e CSS già compilati.
- `app/Models/User.php` estende `Wm\WmPackage\Models\User`. I ruoli di Orchestrator stanno nella
  colonna `users.roles`; le tabelle di ruoli e permessi di spatie sono vuote nel DB locale.
- `AppServiceProvider::register()` ripristina la configurazione di `media-library` che il package
  sovrascrive.

## Requisiti

- <a id="r1"></a>**R1** — I tag si scelgono con il field `Choice` di `wm-package`: se ne può selezionare più di uno e si cercano per nome. Nel modale dell'action l'elenco dei tag è visibile e si scorre per intero.
  - Verifica: [EditStoriesActionTest.php](../../../tests/Feature/EditStoriesActionTest.php) › `test_tags_field_is_a_multiple_choice_with_string_values`; a mano — agente, 2026-12-29: in locale, nel browser, su 3 ticket di prova per lista. Dalla lista dei ticket: ricerca per nome, elenco visto e scorso per intero, «Annulla» e «Conferma» liberi, un tag tolto prima di confermare, tema scuro. Dall'archivio (`ArchivedStoryShowedByCustomer`): ricerca, due tag scelti e salvati. Dev, 2026-12-29: action provata in locale
- <a id="r2"></a>**R2** — Alla conferma, ogni ticket selezionato ha tutti i tag scelti: quelli mancanti si aggiungono, quelli già presenti non si duplicano.
  - Verifica: [EditStoriesActionTest.php](../../../tests/Feature/EditStoriesActionTest.php) › `test_selected_tags_are_added_and_existing_ones_are_kept`
- <a id="r3"></a>**R3** — I tag che un ticket aveva prima dell'action restano al loro posto.
  - Verifica: [EditStoriesActionTest.php](../../../tests/Feature/EditStoriesActionTest.php) › `test_selected_tags_are_added_and_existing_ones_are_kept`
- <a id="r4"></a>**R4** — Se non si sceglie nessun tag, i tag dei ticket non cambiano e gli altri campi dell'action si salvano come prima.
  - Verifica: [EditStoriesActionTest.php](../../../tests/Feature/EditStoriesActionTest.php) › `test_without_tags_only_the_other_fields_change`
- <a id="r5"></a>**R5** — Il testo del campo di ricerca parla di tag e ha la traduzione in italiano e in inglese.
  - Verifica: [EditStoriesActionTest.php](../../../tests/Feature/EditStoriesActionTest.php) › `test_search_placeholder_is_translated`

## Rischi

- **Senza `wm-package` aggiornato le pagine dei ticket vanno in errore**, perché la classe `Choice`
  non esiste. La PR si mergia solo dopo l'aggiornamento del package in `develop` di Orchestrator.

Gli altri rischi (elenco tagliato dal modale, CSS in cache, valori inviati come testo) sono risolti: vedi
[la pagina sui tag](../../knowledge/tag-e-tagging-automatico.md) e [notes.md](notes.md).

## Out of scope

- **Aggiornare `wm-package` in Orchestrator** (puntatore del submodule e `composer.lock`): lo fa
  un'altra persona. Da sapere per chi lo fa:
  - `scripts/deploy_prod.sh` lancia `php artisan down` prima di `composer install`: con il package
    nuovo il comando fallisce, lo script si interrompe e il sito resta in errore;
  - da `develop` la `UserPolicy` del package prende il posto di quella di Orchestrator, e gli admin
    possono modificare solo la propria scheda utente;
  - arrivano due supervisor Horizon (`supervisor-print`, `supervisor-ugc-track-matching`) e il
    comando giornaliero `wm:print-cleanup`, che ha bisogno di credenziali valide per il disco `wmfe`;
  - fra `82ee072a` e `develop` (`326e4de7`) ci sono 19 migration nuove: vanno prima pubblicate nel
    progetto, il deploy lancia solo `php artisan migrate`;
  - cambiano `User`, `AuthController` e la gestione dei media: vanno provati login e allegati dei
    ticket, guardando anche gli errori in console.
- Togliere tag da più ticket insieme. Allo scrum del 29/12/2026: «non c'è nessuna azione che
  toglie i tag al momento e va bene così».
- Gli altri campi dell'action e le altre select di Orchestrator.

## Moduli toccati

Tutti nel repo principale:

- `app/Nova/Actions/EditStories.php`
- `app/Providers/NovaServiceProvider.php`
- `lang/it.json` e `lang/en.json`
- `public/nova-custom.css`
- `tests/Feature/EditStoriesActionTest.php`
- `docs/knowledge/tag-e-tagging-automatico.md`
