> Ticket: oc:9247
> Overview approvata il 2026-12-29 · impronta `65af4e1bf76aa7fa4ce0c82bad4600674d314be9`

# Notes — Azione «Modifica» sui ticket: aggiungere i tag invece di sostituirli

## Modifiche ai requisiti

Le voci spiegano le differenze dalla prima versione dell'overview nella PR (`bed6a2d6`). Sono tutte
precedenti alla scrittura del codice.

### 2026-12-29 — L'elenco dei tag deve vedersi per intero nel modale
- **Requisito:** [R1](overview.md#r1)
- **Effetto:** modificato
- **Decide:** dev
- **Perché:** dalla review dell'overview: il form del modale taglia la tendina di `Choice`.
- **Testo nuovo:**
  > I tag si scelgono con il field `Choice` di `wm-package`: se ne può selezionare più di uno e si cercano per nome. Nel modale dell'action l'elenco dei tag è visibile e si scorre per intero.

### 2026-12-29 — L'aggiornamento di `wm-package` non fa parte del ticket
- **Requisito:** [R6](overview.md#r6)
- **Effetto:** tolto
- **Decide:** dev
- **Perché:** lo fa un'altra persona, prima del merge di questa PR.

### 2026-12-29 — Le verifiche sull'aggiornamento passano a chi lo fa
- **Requisito:** [R7](overview.md#r7)
- **Effetto:** tolto
- **Decide:** dev
- **Perché:** riguarda gli effetti dell'aggiornamento di `wm-package`, uscito dal ticket.

### 2026-12-30 — L'aggiornamento di `wm-package` rientra nel ticket
- **Requisito:** [R6](overview.md#r6)
- **Effetto:** ripristinato
- **Decide:** dev
- **Perché:** dalla review del codice: senza `Choice` la PR non è mergiabile, e l'aggiornamento non era assegnato a nessuno.
- **Testo nuovo:**
  > Il submodule `wm-package` punta al commit `b80ee2f7` di `main`, senza modifiche al codice del package.

### 2026-12-30 — Tornano le verifiche sull'aggiornamento
- **Requisito:** [R7](overview.md#r7)
- **Effetto:** ripristinato
- **Decide:** dev
- **Perché:** segue il rientro di [R6](overview.md#r6).
- **Testo nuovo:**
  > Il resto di Orchestrator funziona come prima dell'aggiornamento: login e accesso a Nova, gestione degli utenti da parte degli admin, allegati dei ticket.

## Divergenze dal piano, task per task

### Aggiornamento di `wm-package`
Il piano lo lasciava a un'altra persona: è stato fatto in questa PR dopo la review del 2026-12-30.

### Task 2 — Tendina
Un commit solo insieme al Task 1, invece di due: codice scritto e provato nella stessa sessione.

## Bug trovati

- **Esc con l'elenco dei tag aperto chiude tutto il modale**, non solo l'elenco: `ChoicePicker` non
  ferma l'evento. È un comportamento di `wm-package`, non corretto qui.

## Decisioni

- **2026-12-29 — L'aggiornamento di `wm-package` esce dal ticket.** Lo decide il dev: lo fa un'altra
  persona, e la PR si mergia dopo. In locale si lavora con il submodule su `develop` (`326e4de7`) e
  le dipendenze installate con `composer update wm/wm-package`; puntatore e `composer.lock` restano
  fuori dai commit. **Scartato:** aggiornare qui il package a `main` (`b80ee2f7`), come previsto
  dalla versione dell'overview nei primi tre commit della PR.
  **⚠️ Superata il 2026-12-30**, vedi la voce seguente.
- **2026-12-30 — `wm-package` si aggiorna in questa PR, a `main` (`b80ee2f7`).** **Scartato:**
  `develop` (`326e4de7`), perché registra una propria `UserPolicy` al posto di quella di Orchestrator.
  In `composer.lock` le versioni dei componenti locali restano quelle di prima: Composer ci scrive
  il nome del branch corrente, e non serve.
- **2026-12-29 — Tag associati al ticket:** `orchestrator`.
- **2026-12-29 — Il nome dell'asset CSS segue la data di modifica del file** in
  `NovaServiceProvider`, così la cache del browser si aggiorna a ogni modifica. **Scartato:** un nome
  nuovo scritto a mano, da ricordarsi di cambiare ogni volta.
- **2026-12-29 — Tag in ordine alfabetico nell'elenco:** prima non avevano un ordine definito.

## Follow-up

- `wm-package`: Esc in `ChoicePicker` dovrebbe chiudere solo l'elenco.
