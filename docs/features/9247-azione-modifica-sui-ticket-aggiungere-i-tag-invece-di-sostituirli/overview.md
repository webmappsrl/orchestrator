> Ticket: oc:9247
> Stato: approvata dal dev il 2026-12-29, in attesa della revisione tecnica

# Azione «Modifica» sui ticket: aggiungere i tag invece di sostituirli, con il selettore con ricerca del wm-package

## Cosa cambia

Nell'action «Modifica» su uno o più ticket, i tag si scelgono con il field `Choice` di
`wm-package`: selezione multipla con campo di ricerca. I tag scelti si aggiungono a quelli già
presenti sui ticket, senza toglierne nessuno. Per avere `Choice`, il submodule `wm-package` passa
alla versione di `main`.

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

### Action «Modifica»

- <a id="r1"></a>**R1** — I tag si scelgono con il field `Choice` di `wm-package`: se ne può selezionare più di uno e si cercano per nome. Nel modale dell'action l'elenco dei tag è visibile e si scorre per intero.
- <a id="r2"></a>**R2** — Alla conferma, ogni ticket selezionato ha tutti i tag scelti: quelli mancanti si aggiungono, quelli già presenti non si duplicano.
- <a id="r3"></a>**R3** — I tag che un ticket aveva prima dell'action restano al loro posto.
- <a id="r4"></a>**R4** — Se non si sceglie nessun tag, i tag dei ticket non cambiano e gli altri campi dell'action si salvano come prima.
- <a id="r5"></a>**R5** — Il testo del campo di ricerca parla di tag e ha la traduzione in italiano e in inglese.

### Aggiornamento di `wm-package`

- <a id="r6"></a>**R6** — Il submodule `wm-package` punta al commit `b80ee2f7` di `main`, senza modifiche al codice del package.
- <a id="r7"></a>**R7** — Dopo l'aggiornamento continuano a funzionare: login e accesso a Nova; creazione e modifica di un utente da parte di un admin; caricamento e apertura degli allegati di un ticket.
- <a id="r8"></a>**R8** — Il deploy in produzione arriva in fondo anche se `php artisan down` fallisce perché le dipendenze non sono ancora aggiornate.

## Rischi

- **Il deploy in produzione si fermerebbe con il sito in errore.** Il package a `b80ee2f7` registra
  un provider (`TranslationsBuilder`) che l'autoload attuale non conosce. `scripts/deploy_prod.sh`
  ha `set -e` e lancia `php artisan down` prima di `composer install`: il comando fallisce e lo
  script si interrompe. *Soluzione proposta:* `(php artisan down) || true`, come fa già
  `scripts/deploy_dev.sh`. Lo script arriva in fondo, ma al rilascio resta una breve interruzione:
  il sito dà errore dall'aggiornamento del submodule alla fine di `composer install`.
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
- **Il package porta migration nuove**, che il deploy non esegue da solo perché vanno prima
  pubblicate. Non si pubblicano, salvo che una serva per [R7](#r7).
- **Il package aggiunge processi a Horizon in produzione.** Sono `supervisor-print` e
  `supervisor-ugc-track-matching`, fino a 2 processi ciascuno, per code che Orchestrator non usa.
  *Da decidere:* accettarli, oppure toglierli in `AppServiceProvider::register()`, dove si ripristina
  già la configurazione di `media-library`.
- **Il package pianifica un comando giornaliero nuovo.** `wm:print-cleanup` lavora sul disco S3
  `wmfe`: senza credenziali valide termina con un errore, ogni giorno. *Da verificare* prima del
  rilascio: le credenziali di quel disco in produzione.
- **Il package carica in Nova script e traduzioni nuovi.** Dopo l'aggiornamento si controllano
  nel browser le pagine principali e gli errori in console.
- **`composer update` può toccare più del necessario.** Si aggiorna solo `wm/wm-package` con le
  dipendenze nuove che richiede, e si controlla il diff di `composer.lock`.

## Out of scope

- Togliere tag da più ticket insieme. Allo scrum del 29/12/2026: «non c'è nessuna azione che
  toglie i tag al momento e va bene così».
- Ruoli e permessi: il ticket riguarda solo la selezione dei tag. Le novità del package su questo
  tema (oc:9158, oc:9209) sono in `develop` e non in `main`, quindi non entrano.
- Gli altri campi dell'action e le altre select di Orchestrator.

## Moduli toccati

Previsti, tutti nel repo principale:

- `app/Nova/Actions/EditStories.php`
- `lang/it.json` e `lang/en.json`
- `public/nova-custom.css` e `app/Providers/NovaServiceProvider.php`
- `scripts/deploy_prod.sh`
- `composer.lock` e il puntatore del submodule `wm-package`
- `tests/Feature/`: un test nuovo per l'action
