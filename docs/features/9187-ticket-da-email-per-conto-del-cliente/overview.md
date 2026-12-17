> Ticket: oc:9187
> Stato: chiusa il 2026-12-17 (approvata il 2026-12-17)

# Più utenti per lo stesso cliente: ticket condivisi, da Orchestrator e da email

## Cosa cambia

Un cliente può avere **più utenti**, uno per persona. Tutti vedono gli stessi ticket — quelli
del cliente — indipendentemente da chi li ha aperti, e ricevono le comunicazioni che li
riguardano. Di conseguenza una segnalazione inviata via email da una qualsiasi di quelle persone
diventa un ticket del cliente, perché il mittente è un utente riconosciuto: il meccanismo di
lettura della posta non va modificato per questo.

## Perché

Il cliente Forestas ha due persone che segnalano. Una usa Orchestrator e apre i ticket dalla
piattaforma; l'altra scrive all'indirizzo dei ticket, e le sue email vengono scartate perché il
mittente non è un utente. Dare un account anche alla seconda, oggi, non risolve: il cliente è
legato a **un solo** utente, quindi i ticket del secondo non risulterebbero suoi e lui non
vedrebbe quelli del primo.

Il problema vero non è l'email: è che il modello non sa esprimere «un cliente, più persone».
Risolto quello, il caso dell'email si chiude da sé.

## Punto di partenza

- `customers.associated_user_id` è un singolo utente
  (`database/migrations/2026_03_03_100000_add_associated_user_id_to_customers_table.php`), e
  `app/Models/Customer.php:117-119` lo espone come `associatedUser()` (`belongsTo`). Dal lato
  opposto, `app/Models/User.php:176-179` ha `associatedCustomer()` come `hasOne`.
- `app/Models/Customer.php:142` — `hasMany(Story::class, 'creator_id', 'associated_user_id')`:
  i ticket di un cliente sono quelli creati dal suo unico utente. Su `stories` non esiste alcuna
  colonna `customer_id`.
- Il cliente vede i propri ticket, non quelli del cliente, e il filtro è ripetuto in **tre**
  punti: `app/Nova/StoryShowedByCustomer.php:61`,
  `app/Nova/ArchivedStoryShowedByCustomer.php:28` e `app/Nova/Story.php:138`. Le due
  schermate del menu `CUSTOMER` sono riservate al ruolo cliente
  (`app/Providers/NovaServiceProvider.php:190`), mentre alla Resource `Story` il cliente
  arriva dai link delle mail, costruiti come `url('/nova/resources/stories/'.$id)`
  (`app/Nova/Story.php:285`).
- `app/Services/TagService.php:48-56` — il tag del cliente si attacca al ticket passando da
  `$creator->associatedCustomer`: un utente senza quella relazione produce ticket senza tag.
- `app/Console/Commands/AlignTagsCommand.php:55-60` — riscrive `associated_user_id` cercando il
  cliente con `Customer::where('email', $user->email)`: con due utenti-cliente, l'ultimo
  elaborato si prende il campo.
- `app/Jobs/ProcessInboundEmails.php:77-83` — il job cerca `User::where('email', $userEmail)` e,
  se non trova nulla, chiama `handleUnregisteredUser()`, marca il messaggio `Seen` e ritorna
  `null`: nessuna Story, e il messaggio non verrà più riletto.
- `app/Jobs/ProcessInboundEmails.php:152` — la conferma di apertura ticket parte con un
  `Mail::to($user->email)` verso il solo mittente; `app/Models/Story.php:484` manda il rilascio
  al solo `creator_id`; le risposte (`addResponse`) vanno ai `participants` più creator, user e
  tester, tutti identificati per id utente.
- `app/Models/Story.php:468` — `addResponse` **antepone** il testo a `customer_request`.
- Il job non legge `In-Reply-To` né `References`, e su `stories` non esiste una colonna con
  l'identificativo del messaggio: verificato con una ricerca su `app/` e `database/migrations/`,
  senza alcun riscontro. Ogni email produce sempre una Story nuova.
- Il comando `orchestrator:process-inbound-emails` non risulta schedulato in
  `app/Console/Kernel.php`.

## Requisiti

- <a id="r1"></a>**R1** — Un cliente può avere più utenti. L'appartenenza di un utente a un
  cliente è un dato esplicito, gestibile dall'interfaccia; resta distinto da essa il referente
  principale del cliente, che continua a essere uno solo e a governare preventivi e tagging
  come oggi.
  <br>**Verifica:** `users.customer_id` (migration `2026_12_17_100000`), relazioni `User::customer()` e `Customer::members()`, campo nella scheda utente e elenco Members nella scheda cliente. `CustomerMembershipTest` — 3 test.
- <a id="r2"></a>**R2** — Un utente di un cliente vede tutti i ticket di quel cliente, chiunque
  li abbia aperti, e non vede quelli di altri clienti.
  <br>**Verifica:** `Story::scopeVisibleToCustomerUser()` applicato ai tre elenchi (`StoryShowedByCustomer`, `ArchivedStoryShowedByCustomer`, `Story`). `CustomerStoryVisibilityTest` — 9 test, compreso l'utente di un altro cliente che non vede nulla.
- <a id="r3"></a>**R3** — Un ticket aperto da un qualsiasi utente di un cliente risulta fra i
  ticket di quel cliente ovunque il cliente sia il punto di partenza: elenchi, conteggi e
  relazioni.
  <br>**Verifica:** `Customer::openTickets()` passa dagli utenti del cliente (`hasManyThrough`) e la metrica di `CustomerTickets` partiziona per cliente. `CustomerOpenTicketsTest` — 3 test.
- <a id="r4"></a>**R4** — Un ticket aperto da un qualsiasi utente di un cliente riceve il tag
  del cliente, come accade oggi per il referente principale.
  <br>**Verifica:** `TagService::attachCustomerTagToStory()` ricava il cliente dall'appartenenza del creatore. `CustomerTagForMembersTest` — 3 test, compreso che `tags:align` non riscriva più il referente.
- <a id="r5"></a>**R5** — Un'email inviata da una persona che ha un utente appartenente a un
  cliente produce un ticket di quel cliente, senza che il meccanismo di lettura della posta
  debba riconoscere l'indirizzo in altro modo.
  <br>**Verifica:** Invariato il riconoscimento del mittente in `ProcessInboundEmails`: il ticket nasce dall'utente che ha scritto, e il cliente arriva dalla sua appartenenza ([R3](overview.md#r3), [R4](overview.md#r4)). Coperto da `CustomerTagForMembersTest` e `CustomerOpenTicketsTest`.
- <a id="r6"></a>**R6** — Le comunicazioni via email relative a un ticket di un cliente —
  conferma di apertura, rilascio, cambio di stato, risposta — raggiungono tutti gli utenti di
  quel cliente, non il solo creatore del ticket.
  <br>**Verifica:** `Story::notificationRecipientIds()`, usata da `sendStatusUpdatedEmail()`, `addResponse()` e dalla conferma di apertura in `ProcessInboundEmails`. `CustomerNotificationFanoutTest` — 6 test.
- <a id="r7"></a>**R7** — La risposta via email a un messaggio già diventato ticket si attacca a
  quel ticket come risposta, invece di produrne uno nuovo. Vale anche quando a rispondere è un
  indirizzo che non appartiene ad alcun utente: il ticket esiste già e il suo cliente è noto,
  quindi [R10](#r10) non si applica a una risposta dentro un thread già lavorato. Ogni messaggio in ingresso che genera
  una Story resta riconoscibile per il proprio identificativo, e lo stesso messaggio non produce
  mai due Story.
  <br>**Verifica:** `stories.inbound_message_id` (migration `2026_12_17_120000`), `App\Support\InboundEmailThread` e `Story::addInboundResponse()`, che non richiede un utente autenticato. `InboundEmailThreadingTest` — 7 test, compreso il mittente sconosciuto.
- <a id="r8"></a>**R8** — Esiste un modo di recuperare i messaggi già arrivati da un **mittente
  indicato**, a partire da una **data indicata**, e creare le Story mancanti, senza produrre un
  doppione di una Story già esistente per lo stesso messaggio. Il recupero non manda nessuna
  email: né la conferma di apertura al cliente, né avvisi al mittente.
  <br>**Verifica:** `php artisan orchestrator:recover-inbound-emails <mittente> --since=AAAA-MM-GG`: salta i messaggi già recuperati e le risposte a ticket esistenti, e non invia nessuna email. `RecoverInboundEmailsCommandTest` — 4 test, con `Mail::assertNothingSent()`.
- <a id="r9"></a>**R9** — Il recupero di [R8](#r8) si può eseguire in prova: in quella forma
  non scrive nulla — né Story, né flag sui messaggi, né email — ed elenca, messaggio per
  messaggio, che cosa farebbe: quale Story creerebbe, per quale cliente, e quali salterebbe con
  il motivo. È la forma predefinita: scrivere richiede di chiederlo esplicitamente.
  <br>**Verifica:** `--write` è un interruttore: senza, il comando dichiara l'esecuzione di prova e non scrive. Verificato in `RecoverInboundEmailsCommandTest::test_the_command_runs_in_dry_run_by_default`.
- <a id="r10"></a>**R10** — Un'email **che apre un thread nuovo** proveniente da un indirizzo
  che non appartiene ad alcun utente conserva il comportamento attuale: nessuna Story, avviso al
  mittente e ai developer.
  <br>**Verifica:** Il percorso del mittente sconosciuto resta `handleUnregisteredUser()`, raggiunto solo quando nessun ticket corrisponde agli id citati. Verificato in `InboundEmailThreadingTest::test_no_story_is_found_for_unknown_message_ids`.
- <a id="r11"></a>**R11** — L'isolamento fra clienti vale anche aprendo un ticket per
  indirizzo diretto, non solo negli elenchi: a un utente cliente è negato vedere e modificare una
  Story che non appartiene al suo cliente.
  <br>**Verifica:** `StoryPolicy::view()` e `update()` negano a un utente cliente le Story di un altro cliente. `CustomerStoryVisibilityTest` — due test per indirizzo diretto; `CloseOwnStoriesActionTest` conferma che una Story altrui non si chiude.

## Rischi

- **L'isolamento fra clienti oggi non esiste come permesso.** `app/Policies/StoryPolicy.php`
  ritorna `true` su `view` e `update`: un utente cliente che apre `/nova/resources/stories/{id}`
  di un altro cliente lo vede e lo modifica. È un problema **precedente a questo lavoro**, che
  però qui si aggrava, perché moltiplichiamo gli utenti con ruolo cliente, aumentiamo le mail
  che contengono un link con un id (`app/Nova/Story.php:285`) e riscriviamo proprio il codice
  della visibilità. Mitigato da [R11](#r11): la barriera passa dalla lista al permesso.
- **Il filtro della visibilità è ripetuto in tre punti** e cambiarne due su tre lascia due
  schermate in disaccordo. Mitigato elencandoli tutti nei moduli toccati e verificandoli uno a
  uno.
- **Il recupero dello storico può produrre doppioni** dei ticket creati a mano in questi giorni,
  che non portano l'identificativo del messaggio. Mitigato da [R9](#r9): la prova a secco è la
  forma predefinita, e l'intervallo lo sceglie il dev leggendo l'elenco.
- **Il recupero può generare una raffica di email** su segnalazioni vecchie di settimane.
  Mitigato da [R8](#r8): il recupero non manda nessuna email, e il cliente viene avvisato a mano.
- **`AlignTagsCommand.php:55-60` riscrive `associated_user_id`** cercando il cliente con
  `Customer::where('email', $user->email)`: con due utenti-cliente l'ultimo elaborato si prende
  il campo, de-sincronizzando il referente a ogni esecuzione. Va messo in sicurezza nel piano.
- **Un messaggio che solleva un'eccezione viene rielaborato a ogni esecuzione**, perché
  `createOrchestratorStoryFromMail` cattura l'errore e ritorna `null` senza marcare il messaggio.
  Esiste già oggi; con il recupero dello storico diventa più probabile incontrarne uno.
- **Il testo citato gonfia la richiesta del cliente.** Con [R7](#r7) ogni risposta porta dentro
  il messaggio precedente, e `app/Models/Story.php:468` antepone al campo: dopo qualche scambio
  diventa illeggibile. Si taglia la parte citata nel piano.
- **Le comunicazioni di [R6](#r6) partono in un ciclo sincrono** dentro la richiesta
  (`app/Models/Story.php:481-505`): con più utenti per cliente il tempo di risposta cresce con
  il loro numero.

Ipotetici, non mitigati di proposito: lo spostamento di una persona da un cliente a un altro, che
riscriverebbe a quale cliente appartengono i suoi ticket passati; e il confronto dell'indirizzo
sensibile alle maiuscole, che richiede un client che non normalizzi il mittente.

## Out of scope

- **La sanatoria vera e propria.** Il recupero delle email già arrivate si esegue **dopo** che
  questa modifica è in produzione, altrimenti la finestra scartata si riapre per ogni email che
  arriva nel frattempo. Qui si costruisce lo strumento ([R8](#r8), [R9](#r9)), non si lancia.
- **Lo scheduling del comando di lettura della posta**, che non risulta in `Kernel.php` e resta
  com'è.
- **Un utente che appartiene a più clienti**: l'appartenenza è a un cliente solo.
- **Le risposte ai ticket recuperati**, che restano una decisione del dev ticket per ticket.

## Moduli toccati

Repo principale `orchestrator` (nessun submodule):

- migration per l'appartenenza di un utente a un cliente
- `app/Models/User.php`, `app/Models/Customer.php` — relazioni
- `app/Nova/StoryShowedByCustomer.php`, `app/Nova/ArchivedStoryShowedByCustomer.php`,
  `app/Nova/Story.php` — i tre filtri su `creator_id` che decidono cosa vede il cliente
- `app/Nova/User.php`, `app/Nova/Customer.php` — gestione dell'appartenenza
- `app/Services/TagService.php` — tag del cliente per ogni suo utente
- `app/Models/Story.php` — destinatari delle comunicazioni
- `app/Jobs/ProcessInboundEmails.php` — identificativo del messaggio e risposte via email
- nuovo comando artisan per la rilettura dei messaggi già letti
