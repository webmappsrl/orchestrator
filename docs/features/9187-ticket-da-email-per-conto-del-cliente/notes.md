> Ticket: oc:9187
> Overview approvata il 2026-12-17 · impronta `b98ba7723a43f48c6d6155395d60fba21ea4e4ae`

# Notes — Più utenti per lo stesso cliente

## Modifiche ai requisiti

Nessuna finora.

## Divergenze dal piano, task per task

### Task 2: Visibilità dei ticket per gli utenti del cliente

Il piano (Step 3) prescriveva che un utente con ruolo cliente e **senza** cliente di
appartenenza non vedesse alcun risultato. Applicato alla lettera, ha mandato in rosso 5 test di
`CloseOwnStoriesActionTest`: quel test crea un utente cliente senza `customer_id` e gli fa
chiudere le **proprie** Story, e la policy glielo negava.

Non è un difetto del test. Dopo la migration il backfill associa al cliente i soli referenti
principali, quindi in produzione esistono utenti cliente senza `customer_id`: con la regola del
piano avrebbero perso l'accesso ai propri stessi ticket.

La regola applicata è «le proprie Story sempre, più quelle degli altri utenti del proprio
cliente», sia nello scope `Story::scopeVisibleToCustomerUser()` sia in `StoryPolicy`.
L'isolamento non si indebolisce: il creatore confrontato è l'utente stesso.

## Bug trovati

### 2026-12-17 — L'isolamento fra clienti non esiste come permesso
`app/Policies/StoryPolicy.php` ritorna `true` su `view` e `update`: un utente cliente che apre
`/nova/resources/stories/{id}` di un altro cliente lo vede e lo modifica. È precedente a questo
lavoro; il dev ha scelto di correggerlo qui invece di aprire un ticket a parte, perché il ticket
riscrive comunque la logica «quali ticket sono di questo utente». Coperto da
[R11](overview.md#r11).

### 2026-12-17 — `AlignTagsCommand` de-sincronizza il referente principale
`app/Console/Commands/AlignTagsCommand.php:55-60` riscrive `associated_user_id` cercando il
cliente con `Customer::where('email', $user->email)`: con più utenti-cliente l'ultimo elaborato
si prende il campo. Messo in sicurezza nel Task 4 del piano.

### 2026-12-17 — Un messaggio che va in errore viene rielaborato per sempre
`ProcessInboundEmails::createOrchestratorStoryFromMail` cattura l'eccezione e ritorna `null`
senza marcare il messaggio come letto; `processMessage` mette il flag solo se la Story esiste.
Un allegato illeggibile o un encoding anomalo bastano a far rilavorare lo stesso messaggio a
ogni esecuzione. Non è coperto da un requisito: resta in «Follow-up».

## Decisioni

### 2026-12-17 — Multi-utente per cliente invece dei referenti per indirizzo email
- **Decide:** dev
- **Perché:** il problema non è l'email ma il modello, che non sa esprimere «un cliente, più
  persone». Con utenti veri il riconoscimento del mittente non va scritto (il job fa già un
  lookup per email), la tracciabilità è gratis e la pipeline delle notifiche, che lavora su id
  utente, non va ristrutturata.
- **Scartato:** una lista di indirizzi dei referenti sul cliente (nuova tabella o il campo
  `customers.email` esistente). Il campo esistente avrebbe reso autorizzato ad aprire ticket
  ogni indirizzo già scritto lì, in tutti i clienti, senza che nessuno avesse deciso di dargli
  quel permesso; e in entrambi i casi un «indirizzo referente» non è un destinatario, quindi [R6](overview.md#r6)
  avrebbe richiesto di cambiare la struttura dati dei destinatari in cinque punti.

### 2026-12-17 — Il legame ticket-cliente resta derivato, senza colonna su `stories`
- **Decide:** dev
- **Perché:** dato il ticket si risale al cliente dal creatore, e il tag del cliente è già
  scritto sul ticket alla creazione.
- **Scartato:** `stories.customer_id` valorizzato alla creazione. Proteggerebbe lo storico se una
  persona passasse da un cliente a un altro, caso che non si verifica.

### 2026-12-17 — Prima il fix, poi la sanatoria
- **Decide:** dev
- **Perché:** finché il fix non è in produzione ogni nuova email viene scartata, quindi una
  sanatoria fatta prima andrebbe rifatta identica dopo. Con il comando di recupero
  ([R8](overview.md#r8)) la sanatoria non è nemmeno un lavoro a parte.
- **Scartato:** recuperare subito a mano i ticket arretrati.

### 2026-12-17 — Fase dei tag Orchestrator saltata
- **Decide:** dev, per ragioni di tempo. Il ticket porta il solo tag `26Q4` assegnato in
  automatico alla creazione.

### 2026-12-17 — Utenti cliente senza cliente: rete di sicurezza, nessuna bonifica ora
- **Decide:** dev
- **Perché:** la regola voluta è «un utente cliente ha sempre un cliente associato», ma al
  17/12/2026 il database ne conta 58 con ruolo cliente, di cui **27 non collegati ad alcun
  cliente** (il backfill della migration associa i soli referenti principali). Applicare la
  regola subito avrebbe tolto a quei 27 l'accesso ai propri stessi ticket. Il codice lascia
  quindi sempre visibili le proprie Story, con un commento in `Story::scopeVisibleToCustomerUser()`
  e in `StoryPolicy::customerCanReach()` che spiega perché quel ramo esiste e quando si toglie.
- **Scartato:** imporre la regola con una validazione e collegare i 27 subito. Degli 11 account
  interni Webmapp o di test un cliente non esiste; dei 16 clienti veri l'abbinamento per nome
  sarebbe stato da confermare uno a uno, lavoro fuori dalla fretta di questo ticket.

## Esito della review finale

Una review su contesto fresco ha prodotto 11 finding. I cinque fra Critical e Important sono
stati corretti, ciascuno con un test che prima falliva:

1. **Critical** — `InboundEmailThread::referencedMessageIds()` non gestiva la forma che Webklex
   produce davvero: la libreria toglie già le parentesi angolari e unisce `References` con
   `", "`, quindi gli identificativi uscivano con la virgola attaccata e non corrispondevano a
   nessun ticket. Ogni risposta oltre il primo livello apriva un ticket nuovo: [R7](overview.md#r7)
   non funzionava. Il test che passava usava un input che Webklex non genera mai.
2. **Critical** — `Story::addInboundResponse()` notificava i soli utenti del cliente e non
   cambiava stato: una risposta «non è risolto» su un ticket in `released` non raggiungeva
   l'assegnatario e il ticket non tornava in lavorazione.
3. **Important** — `stripQuotedText()` non tagliava nulla sui corpi HTML su riga singola, cioè
   il caso normale, e svuotava la risposta quando la citazione stava in testa.
4. **Important** — cinque delle sette chiamate a `sendStatusUpdatedEmail()` indirizzano a un dev
   o a un tester: l'allargamento mandava ai clienti anche i passaggi di stato interni.
5. **Important** — `viewAny` resta `true` e le Resource derivate da Story sono nove, non tre:
   un utente cliente poteva leggere per URL le liste dei ticket di tutti i clienti. L'isolamento
   è passato quindi a un global scope sul model.

Restano cinque Minor non corretti, elencati nei follow-up.

### 2026-12-17 — La prova a secco del recupero sovrastima il numero di ticket

Simulando il comando con messaggi finti (`RecoverInboundEmailsSimulationTest`) è emerso che in
prova una risposta a un messaggio che la stessa passata creerebbe viene contata come ticket
nuovo: il ticket a cui risponde non esiste ancora, perché in prova non si scrive nulla. Con
`--write` il caso non si presenta, perché i messaggi si elaborano in ordine cronologico e il
ticket viene creato prima che arrivi la sua risposta. Il numero della prova va quindi letto
come un massimo, non come un conteggio esatto.

## Follow-up

- Un messaggio in ingresso che solleva un'eccezione viene rielaborato a ogni esecuzione del job:
  servirebbe un contatore di tentativi o una quarantena.
- Le comunicazioni di [R6](overview.md#r6) partono in un ciclo sincrono dentro la richiesta
  (`app/Models/Story.php:481-505`): con molti utenti per cliente il tempo di risposta cresce con
  il loro numero. Da spostare in coda se diventa percepibile.
- **Minor dalla review** — fetta con etichetta vuota nella metrica «Customer» per i ticket dei
  creatori senza cliente; un `Message-ID` duplicato viola l'indice unique e lascia il messaggio
  non letto, rielaborato a ogni esecuzione; la prova a secco del comando di recupero non stampa
  il cliente; un partecipante cliente di un altro cliente riceve la notifica e poi un 403 sul
  link; digest e reminder restano per-creatore, incoerenti con la visibilità per cliente.
- Collegare a un cliente i 27 utenti con ruolo cliente che oggi non lo sono, poi aggiungere la
  validazione che impedisce di salvarne di nuovi senza, e infine togliere la rete di sicurezza
  in `Story::scopeVisibleToCustomerUser()` e `StoryPolicy::customerCanReach()`.
- Il confronto dell'indirizzo del mittente è sensibile alle maiuscole
  (`User::where('email', ...)` su PostgreSQL): classificato ipotetico, non coperto.
