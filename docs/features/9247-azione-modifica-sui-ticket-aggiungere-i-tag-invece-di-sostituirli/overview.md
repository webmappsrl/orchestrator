> Ticket: oc:9247
> Stato: approvata il 2026-12-29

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
usare nell'action «Modifica» la stessa `Choice` dei filtri, perché oggi l'action toglie tutti gli
altri tag e lascia solo quelli scelti.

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
- <a id="r2"></a>**R2** — Alla conferma, ogni ticket selezionato ha tutti i tag scelti: quelli mancanti si aggiungono, quelli già presenti non si duplicano.
- <a id="r3"></a>**R3** — I tag che un ticket aveva prima dell'action restano al loro posto.
- <a id="r4"></a>**R4** — Se non si sceglie nessun tag, i tag dei ticket non cambiano e gli altri campi dell'action si salvano come prima.
- <a id="r5"></a>**R5** — Il testo del campo di ricerca parla di tag e ha la traduzione in italiano e in inglese.

## Rischi

- **Senza `wm-package` aggiornato le pagine dei ticket vanno in errore**, perché la classe `Choice`
  non esiste. La PR si mergia solo dopo l'aggiornamento del package in `develop` di Orchestrator.
- **L'elenco dei tag verrebbe tagliato dal modale.** La tendina di `Choice` è sovrapposta al
  contenuto (`absolute`), il form del modale di Nova ha `overflow-hidden` e «Tags» è l'ultimo
  campo. *Soluzione proposta:* una regola in `public/nova-custom.css` che, dentro i modali, mette
  la tendina nel flusso, come il package fa già nei filtri. Provata con un prototipo il 29/12/2026:
  senza la regola la tendina è tagliata e copre «Annulla», con la regola si vede tutta. Nel tema
  scuro il testo è grigio chiaro su fondo bianco e si legge male: la regola corregge anche i
  colori. Si riprova nel browser sul codice definitivo.
- **La regola CSS può non arrivare subito agli utenti.** Nova serve `nova-custom.css` da un
  indirizzo senza versione, e il browser può continuare a usare la copia in cache: è successo nella
  prova. *Soluzione proposta:* cambiare il nome dell'asset in `NovaServiceProvider`, così cambia
  anche l'indirizzo.
- **`Choice` invia i valori come testo** (`"12,15"`), non come array. Si leggono con
  `Choice::valuesOf()`, e il test usa almeno due tag inviati in quella forma. Anche gli id dei tag
  nelle opzioni vanno passati come testo: con id interi la ricerca può andare in errore.

## Out of scope

- **Aggiornare `wm-package` in Orchestrator** (puntatore del submodule e `composer.lock`): lo fa
  un'altra persona. Da sapere per chi lo fa:
  - `scripts/deploy_prod.sh` lancia `php artisan down` prima di `composer install`: con il package
    nuovo il comando fallisce, lo script si interrompe e il sito resta in errore;
  - da `develop` la `UserPolicy` del package prende il posto di quella di Orchestrator, e gli admin
    possono modificare solo la propria scheda utente;
  - arrivano due supervisor Horizon (`supervisor-print`, `supervisor-ugc-track-matching`) e il
    comando giornaliero `wm:print-cleanup`, che ha bisogno di credenziali valide per il disco `wmfe`.
- Togliere tag da più ticket insieme. Allo scrum del 29/12/2026: «non c'è nessuna azione che
  toglie i tag al momento e va bene così».
- Gli altri campi dell'action e le altre select di Orchestrator.

## Moduli toccati

Previsti, tutti nel repo principale:

- `app/Nova/Actions/EditStories.php`
- `lang/it.json` e `lang/en.json`
- `public/nova-custom.css` e `app/Providers/NovaServiceProvider.php`
- `tests/Feature/`: un test nuovo per l'action
